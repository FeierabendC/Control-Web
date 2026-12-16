<?php
/**
 * Datos de una factura de Barrios (SBDABSRL) con la forma que espera la plantilla del Litoral:
 * pipelines Cabecera, Datosvendedor y Detalle. Solo lectura.
 */

const FB_CARPETA_PDF = '\\\\serversql\\DATOSSQL\\Reportes\\BSRL\\Facturas';
const FB_TASAS = [0.0, 2.5, 5.0, 10.5, 21.0, 27.0];

function fb_conexion(): PDO
{
    $cn = require dirname(__DIR__, 2) . '/conexionQr.php';
    $cn->exec('SET LOCK_TIMEOUT 5000');
    return $cn;
}

function fb_nombre_pdf(string $tipo, string $letra, string $pto, string $num): string
{
    return $tipo . $letra . $pto . $num . '.PDF';
}

function fb_fecha($v, string $fmt = 'd/m/Y'): string
{
    if ($v === null || $v === '') {
        return '';
    }
    return (new DateTime((string)$v))->format($fmt);
}

function fb_tasa(float $total, float $iva): float
{
    $neto = $total - $iva;
    if (abs($neto) < 0.005) {
        return 0.0;
    }
    $t = $iva / $neto * 100;
    $mejor = 0.0;
    foreach (FB_TASAS as $c) {
        if (abs($c - $t) < abs($mejor - $t)) {
            $mejor = $c;
        }
    }
    return $mejor;
}

/** Importe como lo escribe el VB del Litoral al armar los textos de tarjeta / cheque. */
function fb_importe_vb(float $v): string
{
    $v = round($v, 2);
    return str_replace('.', ',', rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.'));
}

function fb_condicion_iva(string $cod): string
{
    $m = ['1' => 'RESPONSABLE INSCRIPTO', '2' => 'NO INSCRIPTO', '3' => 'CONSUMIDOR FINAL', '4' => 'NO RESPONSABLE',
          '5' => 'EXENTO', '6' => 'MONOTRIBUTISTA', '7' => 'IVA NO ALCANZADO'];
    return $m[trim($cod)] ?? '';
}

/**
 * @return array{id:int,tipo:string,letra:string,pto:string,num:string,plantilla:string,pdf:string,
 *               cab:array,vend:array,det:array,qr:string,avisos:string[]}
 */
function fb_factura(PDO $cn, int $nroId, string $tipo = ''): array
{
    // AACabFac.NroId no es único (hay números repetidos entre FC, FC1, NC y OR): con el tipo se elige el comprobante correcto.
    $st = $cn->prepare("
        SELECT f.NroId, RTRIM(f.Tipo) Tipo, RTRIM(f.Letra) Letra, f.Pto, f.Num, f.Fecha, f.Cod_Cli, f.Neto, f.Iva, f.Total,
               ISNULL(f.des, 0) des, ISNULL(f.dgr, 0) dgr, ISNULL(f.mun, 0) mun, RTRIM(ISNULL(f.Forma_Pago, '')) Forma_Pago,
               RTRIM(ISNULL(f.Estado, '')) Estado, f.Cod_Vend, f.Usuario,
               cv.cve_ID AS cvId, cv.cve_NroCAITal, cv.cve_FVtoCAITal, cv.cvetdc_Cod, RTRIM(ISNULL(cv.cvecvt_Cod, '')) cvecvt_Cod, cv.cvecli_CUIT, td.tdc_CodDGI,
               c.cli_RazSoc, c.cli_Direc, c.cli_Loc, c.clisiv_Cod, c.cli_CUIT, v.ven_Desc
        FROM AACabFac f WITH (NOLOCK)
        LEFT JOIN CabVenta cv WITH (NOLOCK) ON cv.cvetco_Cod = f.Tipo AND cv.cve_Letra = f.Letra AND cv.cve_CodPvt = f.Pto AND cv.cve_Nro = f.Num
                                         AND cv.cve_FEmision >= DATEADD(day, -3, f.Fecha) AND cv.cve_FEmision < DATEADD(day, 4, f.Fecha)
                                         AND (f.Tipo <> 'NC' OR RTRIM(cv.cve_CodCli) = RTRIM(f.Cod_Cli))
        LEFT JOIN manager.dbo.TipoDocum td WITH (NOLOCK) ON td.tdc_Cod = cv.cvetdc_Cod
        LEFT JOIN Clientes c WITH (NOLOCK) ON c.cli_Cod = f.Cod_Cli
        LEFT JOIN Vendedor v WITH (NOLOCK) ON v.ven_Cod = f.Cod_Vend
        WHERE f.NroId = ?" . ($tipo !== '' ? " AND RTRIM(f.Tipo) = ?" : ""));
    $st->execute($tipo !== '' ? [$nroId, $tipo] : [$nroId]);
    $f = $st->fetch();
    if (!$f) {
        throw new RuntimeException("No existe el comprobante NroId $nroId" . ($tipo !== '' ? " ($tipo)" : ''));
    }
    $esNC = $f['Tipo'] === 'NC';
    $esFCValida = $f['Tipo'] === 'FC' && in_array($f['Letra'], ['A', 'B'], true);
    if (!$esFCValida && !($esNC && $f['Letra'] === 'B')) {
        throw new RuntimeException("Por ahora solo FC A / FC B y NC B (es {$f['Tipo']} {$f['Letra']})");
    }
    // Algunas NC B están grabadas con la cabecera en negativo (renglones en positivo): se imprimen en positivo
    if ($esNC && (float)$f['Total'] < 0) {
        foreach (['Neto', 'Iva', 'Total', 'des', 'dgr', 'mun'] as $campo) {
            $f[$campo] = -(float)$f[$campo];
        }
    }
    $avisos = [];
    if ($f['Estado'] !== 'A') {
        $avisos[] = "El comprobante tiene Estado {$f['Estado']} (no activo).";
    }
    if (trim((string)$f['cve_NroCAITal']) === '') {
        $avisos[] = 'No tiene CAE en CabVenta: la factura no se puede reimprimir como válida.';
    }
    $letra = $f['Letra'];
    $esA = $letra === 'A';
    // NC: comprobante relacionado = la FC que cancela (RelCompVta: IDCol1 = FC, IDCol2 = NC)
    $relNC = '';
    if ($esNC && !empty($f['cvId'])) {
        $stRel = $cn->prepare("SELECT RTRIM(fc.cve_CodPvt) pvt, RTRIM(fc.cve_Nro) nro
                               FROM RelCompVta r WITH (NOLOCK)
                               JOIN CabVenta fc WITH (NOLOCK) ON fc.cve_ID = r.rcvcve_IDCol1 AND RTRIM(fc.cvetco_Cod) = 'FC'
                               WHERE r.rcvcve_IDCol2 = ? ORDER BY r.rcvcve_IDCol1");
        $stRel->execute([$f['cvId']]);
        $partesRel = [];
        foreach ($stRel->fetchAll() as $x) {
            // Igual que el Litoral: solo el número de la FC relacionada (sin el punto de venta)
            $partesRel[] = $x['nro'];
        }
        $relNC = implode(' / ', $partesRel);
    }

    // NC: los renglones salen de ItemVta (los mismos que imprime el Litoral). AADetFac.Id no es único:
    // puede traer renglones de otro comprobante con el mismo NroId.
    $renglones = [];
    if ($esNC && !empty($f['cvId'])) {
        $stIt = $cn->prepare("SELECT ive_NReng Renglon, RTRIM(ISNULL(iveart_CodGen, '')) CodArt, ive_Desc Detalle,
                                     ive_CantUM1 Cant, ABS(ive_NetoLoc + ive_IInscLoc) Total, ABS(ive_IInscLoc) MontoIva
                              FROM ItemVta WITH (NOLOCK) WHERE ivecve_ID = ? ORDER BY ive_NReng");
        $stIt->execute([(int)$f['cvId']]);
        foreach ($stIt->fetchAll() as $it) {
            $cant = (float)$it['Cant'] > 0 ? (float)$it['Cant'] : 1.0;
            $renglones[] = [
                'Renglon' => $it['Renglon'], 'CodArt' => $it['CodArt'], 'Detalle' => $it['Detalle'],
                'Cant' => $cant, 'PreUni' => round((float)$it['Total'] / $cant, 2),
                'MontoIva' => (float)$it['MontoIva'], 'Total' => (float)$it['Total'],
            ];
        }
    }
    if (!$renglones) {
        $st = $cn->prepare('SELECT Renglon, RTRIM(CodArt) CodArt, Detalle, Cant, PreUni, ISNULL(MontoIva, 0) MontoIva, Total
                            FROM AADetFac WITH (NOLOCK) WHERE Id = ? ORDER BY Renglon');
        $st->execute([$nroId]);
        $renglones = $st->fetchAll();
    }
    $det = [];
    $ivaPorTasa = [];
    $sumNeto = 0.0;
    $sumFinal = 0.0;
    foreach ($renglones as $d) {
        $cant = (float)$d['Cant'];
        $pre = (float)$d['PreUni'];
        $tasa = fb_tasa((float)$d['Total'], (float)$d['MontoIva']);
        $ivaPorTasa[(string)$tasa] = ($ivaPorTasa[(string)$tasa] ?? 0) + (float)$d['MontoIva'];
        $neto = round($pre / (1 + $tasa / 100), 2);
        $sumNeto += round($neto * $cant, 2);
        $sumFinal += $pre * $cant;
        $det[] = [
            'CodigoArt' => (string)$d['CodArt'],
            'DescripcionArt' => rtrim((string)$d['Detalle']),
            'Cantidad' => $cant,
            'Precio' => $esA ? $neto : $pre,
            'IVA' => $tasa,
            'Num1' => (float)$f['des'],
        ];
    }
    if (!$det) {
        $avisos[] = 'La factura no tiene renglones en AADetFac.';
    }

    $st = $cn->prepare("SELECT SUM(ISNULL(Efectivo,0)) ef, SUM(ISNULL(Tarjeta,0)) tj, SUM(ISNULL(CtaCte,0)) cc,
                               SUM(ISNULL(Cheque,0)) ch, SUM(ISNULL(Transferencia,0)) tr, COUNT(*) n
                        FROM AACaja WITH (NOLOCK)
                        WHERE TipComp = ? AND Letra = ? AND PtoComp = ? AND NroComp = ? AND ISNULL(anulado, 0) = 0"
                        // las NC B repiten número entre clientes: se separa por cliente
                        . ($esNC ? " AND RTRIM(Cod_cli) = ?" : ""));
    $paramsCaja = [$f['Tipo'], $letra, $f['Pto'], $f['Num']];
    if ($esNC) {
        $paramsCaja[] = rtrim((string)$f['Cod_Cli']);
    }
    $st->execute($paramsCaja);
    $caja = $st->fetch() ?: [];
    if ((int)($caja['n'] ?? 0) === 0) {
        $avisos[] = 'No hay movimiento en AACaja: no se pueden mostrar las formas de pago.';
    }
    $ef = abs((float)($caja['ef'] ?? 0));
    $cc = abs((float)($caja['cc'] ?? 0));
    $tj = abs((float)($caja['tj'] ?? 0));
    $ch = abs((float)($caja['ch'] ?? 0));
    $tr = abs((float)($caja['tr'] ?? 0));
    $pagoCtaCte = max($ef, $cc);

    $st = $cn->prepare("SELECT RTRIM(r.Tipo) Tipo, r.Num FROM AARelRemFc x WITH (NOLOCK)
                        JOIN AACabFac r WITH (NOLOCK) ON r.NroId = x.IdRemito
                        WHERE x.IdFactura = ? ORDER BY x.Id");
    $st->execute([$nroId]);
    $rts = '';
    $ren = '';
    foreach ($st->fetchAll() as $r) {
        if ($r['Tipo'] === 'RT') {
            $rts .= ' ' . $r['Num'] . ' ';
        } elseif ($r['Tipo'] === 'REN' && $ren === '') {
            $ren = (string)$r['Num'];
        }
    }

    $st = $cn->prepare("SELECT a.banco, a.nroCta, a.nroCheque, a.importe, b.bco_Descrip, ch.ch3_NroTarj, ch.ch3_Origen
                        FROM AACheques a WITH (NOLOCK)
                        LEFT JOIN manager.dbo.bco b WITH (NOLOCK) ON b.bco_codigo = a.banco
                        OUTER APPLY (SELECT TOP 1 c3.ch3_NroTarj, c3.ch3_Origen FROM Cheques3 c3 WITH (NOLOCK)
                                     WHERE c3.ch3bco_Cod = a.banco AND c3.ch3_NroCheq = a.nroCta
                                       AND c3.ch3_NroAut = a.nroCheque AND c3.ch3_Importe = a.importe
                                     ORDER BY c3.ch3_ID DESC) ch
                        WHERE a.compte = ? AND a.Letra = ? AND a.Pto = ? AND a.Num = ?
                        ORDER BY a.Id");
    $st->execute([$f['Tipo'], $letra, $f['Pto'], $f['Num']]);
    $txtTarjetas = '';
    $txtCheques = '';
    foreach ($st->fetchAll() as $c) {
        $banco = rtrim((string)$c['bco_Descrip']);
        $esTarjeta = $c['ch3_Origen'] === 'T' || ($ch == 0 && $tj > 0);
        if ($esTarjeta) {
            $txtTarjetas .= ' T.C ' . $banco . ' Cupón: ' . trim((string)$c['nroCta']) . ' Lote: ' . trim((string)$c['ch3_NroTarj'])
                . ' Cod. Auto.: ' . trim((string)$c['nroCheque']) . ' Importe: ' . fb_importe_vb((float)$c['importe']) . "\r\n";
        } else {
            $txtCheques .= ' Cheque NRO: ' . trim((string)$c['nroCheque']) . ' BANCO: ' . $banco
                . ' IMPORTE: ' . fb_importe_vb((float)$c['importe']) . "\r\n";
        }
    }

    $emp = $cn->query("SELECT e.emp_cuit, RTRIM(e.emp_calle) calle, RTRIM(e.emp_numero) numero, a.ead_NroIB
                       FROM manager.dbo.emp e WITH (NOLOCK)
                       LEFT JOIN EmpAdic a WITH (NOLOCK) ON a.eademp_Codigo = e.emp_codigo
                       WHERE e.emp_codigo = 'BSRL'")->fetch();
    $cuitEmisor = preg_replace('/\D/', '', (string)$emp['emp_cuit']);

    $mono = '';
    if (trim((string)$f['clisiv_Cod']) === '6') {
        $mono = (string)$cn->query('SELECT TOP 1 Descripcion FROM Mono WITH (NOLOCK)')->fetchColumn();
    }

    $neto = (float)$f['Neto'];
    $des = (float)$f['des'];
    if ($esA) {
        $iva105 = round(($ivaPorTasa['10.5'] ?? 0) * (1 - $des / 100), 2);
        $iva21 = round(($ivaPorTasa['21'] ?? 0) * (1 - $des / 100), 2);
        $descuento = round($sumNeto * $des / 100, 2);
        $subtotal = $neto + $descuento;
        foreach ($ivaPorTasa as $t => $v) {
            if (!in_array((string)$t, ['10.5', '21', '0'], true) && abs($v) > 0.004) {
                $avisos[] = "Hay renglones con IVA $t%: la plantilla solo muestra 10,5% y 21%.";
            }
        }
    } else {
        $iva105 = 0.0;
        $iva21 = (float)$f['Iva'];
        $descuento = round($sumFinal - ((float)$f['Total'] - (float)$f['dgr'] - (float)$f['mun']), 2);
        $subtotal = 0.0;
    }

    $info3 = '';
    if ($pagoCtaCte > 0) {
        $fp = $f['cvecvt_Cod'] !== '' ? $f['cvecvt_Cod'] : $f['Forma_Pago'];
        if ($fp === '002') {
            $info3 = 'Contado-Estado';
        } elseif (in_array($fp, ['000', '100', '105'], true)) {
            $info3 = 'Cta.Cte';
        } elseif ($fp === '001') {
            $info3 = 'Contado';
        }
    }

    $docNro = preg_replace('/\D/', '', (string)($f['cvecli_CUIT'] ?? $f['cli_CUIT']));
    $docTipo = (int)$f['tdc_CodDGI'];
    if ($docNro === '' || (int)$docNro <= 99 || $docTipo === 0) {
        $docTipo = 99;
        $docNro = '0';
    }
    $total = (float)$f['Total'];
    $jsonQr = [
        'ver' => 1,
        'fecha' => fb_fecha($f['Fecha'], 'Y-m-d H:i:s'),
        'cuit' => (int)$cuitEmisor,
        'ptoVta' => (int)$f['Pto'],
        'tipoCmp' => $esNC ? 8 : ($esA ? 1 : 6),
        'nroCmp' => (int)$f['Num'],
        'importe' => floor($total) == $total ? (int)$total : round($total, 2),
        'moneda' => 'PES',
        'ctz' => 1,
        'tipoDocRec' => $docTipo,
        'nroDocRec' => (int)$docNro,
        'tipoCodAut' => 'E',
        'codAut' => (int)trim((string)$f['cve_NroCAITal']),
    ];
    $qr = 'https://www.afip.gob.ar/fe/qr/?p=' . base64_encode(json_encode($jsonQr, JSON_UNESCAPED_SLASHES));

    $cab = [
        'TipoDoc' => $esNC ? 8 : ($esA ? 1 : 6), // 8 = NC B (la plantilla titula "Nota de Crédito Nro:")
        'Ptovta' => (int)$f['Pto'],
        'Nro' => (int)$f['Num'],
        'FechaComp' => fb_fecha($f['Fecha'], 'j/n/Y'),
        'RazonSocial' => $f['Cod_Cli'] . ' - ' . rtrim((string)$f['cli_RazSoc']),
        'Documento' => trim((string)$f['cli_CUIT']),
        'CondIVA' => fb_condicion_iva((string)$f['clisiv_Cod']),
        'CAE' => trim((string)$f['cve_NroCAITal']),
        'Vencimiento' => fb_fecha($f['cve_FVtoCAITal']),
        'Direccion' => rtrim((string)$f['cli_Direc']),
        'Total' => $total,
        'Info1' => $pagoCtaCte,
        'Info2' => $mono,
        'Info3' => '',
        'Info4' => $esNC ? $relNC : ($rts !== '' ? $rts : $ren),
        'Info5' => rtrim((string)$f['cli_Loc']),
        'Num1' => $neto,
        'Num2' => $iva105,
        'Num3' => $iva21,
        'Num4' => $tr,
        'Num5' => (float)$f['dgr'],
        'Num6' => (float)$f['mun'],
        'Num7' => $pagoCtaCte,
        'Num8' => $ch,
        'Num9' => $subtotal,
        'Num10' => $descuento,
        'Cotizacion' => $tj,
        'QR' => $qr,
    ];
    $vend = [
        'CUIT' => $cuitEmisor,
        'IngresosBrutos' => preg_replace('/\D/', '', (string)$emp['ead_NroIB']),
        'Direccion' => $emp['calle'] . '-' . $emp['numero'],
        'Telefono' => '',
        'Info1' => rtrim((string)$f['ven_Desc']),
        'Info2' => '',
        'Info3' => $info3,
        'Info4' => $txtCheques,
        'Info5' => $txtTarjetas,
    ];

    $conRen = $ren !== '';
    return [
        'id' => $nroId,
        'tipo' => $f['Tipo'],
        'letra' => $letra,
        'pto' => (string)$f['Pto'],
        'num' => (string)$f['Num'],
        'plantilla' => $esNC ? 'NCE' . $letra : 'FCE' . $letra . ($conRen ? '' : '2'),
        'fecha' => (string)$f['Fecha'],
        'pdf' => fb_nombre_pdf($f['Tipo'], $letra, (string)$f['Pto'], (string)$f['Num']),
        'cab' => $cab,
        'vend' => $vend,
        'det' => $det,
        'qr' => $qr,
        'qr_json' => $jsonQr,
        'avisos' => $avisos,
    ];
}
