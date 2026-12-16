<?php
/**
 * Buscador de movimientos de stock por artículo (Bejerman SBDABSRL).
 * Cruza los movimientos del artículo con las líneas comodín (1 / 105) cuya descripción lo nombra,
 * para encontrar por qué el stock del sistema no coincide con el físico.
 * ?format=json&buscar=TXT              -> artículos que coinciden
 * ?format=json&sku=X&desde=&hasta=&extra= -> análisis completo
 * ?format=json&cms=ID | &fac=NroId     -> detalle de un comprobante
 */
date_default_timezone_set('America/Argentina/Buenos_Aires');
@set_time_limit(180);

require_once __DIR__ . '/menu_sistema_auth.inc.php';

$esJson = isset($_GET['format']) && strtolower((string)$_GET['format']) === 'json';
menu_sistema_require('stock', $esJson);

const CM_COMODINES = ['1', '105'];
const CM_TIPOS_LITORAL = ['RT', 'RT1', 'REN', 'RTD'];

function cm_fecha_param($s, $def)
{
    $s = trim((string)$s);
    $d = DateTime::createFromFormat('Y-m-d', $s);
    return ($d && $d->format('Y-m-d') === $s) ? $s : $def;
}

function cm_norm($s)
{
    return preg_replace('/[^A-Z0-9]/', '', strtoupper((string)$s));
}

function cm_sql_norm($col)
{
    return "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(UPPER($col),'-',''),' ',''),'.',''),'/',''),'+','')";
}

function cm_txt($s)
{
    return trim(preg_replace('/\s+/', ' ', (string)$s));
}

/** Grupos de palabras: alcanza con que un grupo tenga todas sus palabras en la descripción. */
function cm_patrones($sku, $desc)
{
    $grupos = [];
    $vistos = [];
    $add = function (array $palabras, $origen) use (&$grupos, &$vistos) {
        $pal = [];
        foreach ($palabras as $p) {
            $n = cm_norm($p);
            if (strlen($n) >= 3) {
                $pal[] = $n;
            }
        }
        if (!$pal) {
            return;
        }
        $k = implode('|', $pal);
        if (isset($vistos[$k])) {
            return;
        }
        $vistos[$k] = true;
        $grupos[] = ['palabras' => $pal, 'texto' => implode(' + ', $pal), 'origen' => $origen];
    };
    $add([$sku], 'código');
    foreach (preg_split('/\s+/', strtoupper((string)$desc)) as $tok) {
        $tok = trim($tok, ".,;:()");
        if (strlen($tok) < 6 || !preg_match('/[A-Z]/', $tok) || !preg_match('/\d/', $tok)) {
            continue;
        }
        if (preg_match('/^\d+([.,]\d+)?(MBPS|GBPS|GB|TB|MB|W|V|VA|MM|CM|MTS|MT|M|HZ|MHZ|GHZ|PTOS|PUERTOS|P|MP|PULG|KG|MAH)\+?$/', $tok)) {
            continue;
        }
        $add([$tok], 'modelo en la descripción');
    }
    return $grupos;
}

function cm_where_patrones($col, array $grupos, array &$params)
{
    $or = [];
    $n = cm_sql_norm($col);
    foreach ($grupos as $g) {
        $and = [];
        foreach ($g['palabras'] as $p) {
            $and[] = "$n LIKE ?";
            $params[] = '%' . $p . '%';
        }
        $or[] = '(' . implode(' AND ', $and) . ')';
    }
    return $or ? '(' . implode(' OR ', $or) . ')' : '(1=0)';
}

function cm_que_patron($texto, array $grupos)
{
    $n = cm_norm($texto);
    foreach ($grupos as $g) {
        $ok = true;
        foreach ($g['palabras'] as $p) {
            if (strpos($n, $p) === false) {
                $ok = false;
                break;
            }
        }
        if ($ok) {
            return $g['texto'];
        }
    }
    return '';
}

function cm_comp($tipo, $letra, $pto, $nro)
{
    $s = trim((string)$tipo);
    if (trim((string)$letra) !== '') {
        $s .= ' ' . trim((string)$letra);
    }
    return $s . ' ' . trim((string)$pto) . '-' . trim((string)$nro);
}

function cm_f($v)
{
    if (!$v) {
        return '';
    }
    return substr((string)$v, 0, 10);
}

function cm_buscar_articulos(PDO $cn, $txt)
{
    $txt = cm_txt($txt);
    if ($txt === '') {
        return [];
    }
    $params = [strtoupper($txt)];
    $conds = [];
    foreach (preg_split('/\s+/', $txt) as $w) {
        $conds[] = "(UPPER(a.art_CodGen) LIKE ? OR UPPER(a.art_DescGen) LIKE ?)";
        $params[] = '%' . strtoupper($w) . '%';
        $params[] = '%' . strtoupper($w) . '%';
    }
    $ph = implode(',', array_fill(0, count(CM_COMODINES), '?'));
    $sql = "SELECT TOP 50 RTRIM(a.art_CodGen) sku, RTRIM(a.art_DescGen) descr,
                   CAST(ISNULL(a.art_StockPart,0) AS int) part,
                   (SELECT CAST(ISNULL(SUM(s.stk_CantUM1),0) AS float) FROM Stock s WHERE s.stkart_CodGen = a.art_CodGen) stock,
                   CASE WHEN UPPER(RTRIM(a.art_CodGen)) = ? THEN 0 ELSE 1 END orden
            FROM Articulos a
            WHERE " . implode(' AND ', $conds) . " AND RTRIM(a.art_CodGen) NOT IN ($ph)
            ORDER BY orden, a.art_CodGen";
    $q = $cn->prepare($sql);
    $q->execute(array_merge($params, CM_COMODINES));
    $out = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[] = ['sku' => $r['sku'], 'descr' => cm_txt($r['descr']), 'part' => (int)$r['part'], 'stock' => (float)$r['stock']];
    }
    return $out;
}

/** Comprobante del Litoral (AACabFac) que corresponde a un movimiento de ventas, con su FC vinculada. */
function cm_litoral(PDO $cn, $circ, $tipo, $pto, $nro)
{
    static $cache = [];
    if ($circ !== 'V' || !in_array($tipo, CM_TIPOS_LITORAL, true)) {
        return null;
    }
    $k = "$tipo|$pto|$nro";
    if (array_key_exists($k, $cache)) {
        return $cache[$k];
    }
    $q = $cn->prepare("SELECT TOP 1 NroId, RTRIM(ISNULL(Pendiente,'')) pend, RTRIM(ISNULL(Estado,'')) est
                       FROM AACabFac WHERE RTRIM(Tipo) = ? AND RTRIM(Pto) = ? AND RTRIM(Num) = ? ORDER BY NroId DESC");
    $q->execute([$tipo, $pto, $nro]);
    $r = $q->fetch(PDO::FETCH_ASSOC);
    if (!$r) {
        return $cache[$k] = ['nro_id' => null, 'fcs' => []];
    }
    $q = $cn->prepare("SELECT c.NroId, RTRIM(c.Tipo) tipo, RTRIM(c.Pto) pto, RTRIM(c.Num) num, c.Fecha
                       FROM AARelRemFc r JOIN AACabFac c ON c.NroId = r.IdFactura WHERE r.IdRemito = ?");
    $q->execute([(int)$r['NroId']]);
    $fcs = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $f) {
        $fcs[] = ['nro_id' => (int)$f['NroId'], 'comp' => cm_comp($f['tipo'], '', $f['pto'], $f['num']), 'fecha' => cm_f($f['Fecha'])];
    }
    return $cache[$k] = ['nro_id' => (int)$r['NroId'], 'pendiente' => $r['pend'], 'estado' => $r['est'], 'fcs' => $fcs];
}

function cm_analizar(PDO $cn, $sku, $desde, $hasta)
{
    $q = $cn->prepare("SELECT RTRIM(art_CodGen) sku, RTRIM(art_DescGen) descr, CAST(ISNULL(art_StockPart,0) AS int) part
                       FROM Articulos WHERE RTRIM(art_CodGen) = ?");
    $q->execute([$sku]);
    $art = $q->fetch(PDO::FETCH_ASSOC);
    if (!$art) {
        throw new RuntimeException('No existe el artículo ' . $sku);
    }
    $art['descr'] = cm_txt($art['descr']);
    $hastaExcl = (new DateTime($hasta))->modify('+1 day')->format('Ymd');
    $desdeP = str_replace('-', '', $desde);

    $q = $cn->prepare("SELECT RTRIM(stkdep_Cod) dep, CAST(stk_CantUM1 AS float) cant FROM Stock
                       WHERE RTRIM(stkart_CodGen) = ? AND stk_CantUM1 <> 0 ORDER BY stkdep_Cod");
    $q->execute([$sku]);
    $stockDep = $q->fetchAll(PDO::FETCH_ASSOC);
    $stockTotal = 0.0;
    foreach ($stockDep as $s) {
        $stockTotal += (float)$s['cant'];
    }

    $series = [];
    if ((int)$art['part'] === 1) {
        $q = $cn->prepare("SELECT RTRIM(stpdep_Cod) dep, RTRIM(stp_Partida) serie, CAST(stp_CantUM1 AS float) cant
                           FROM StockPar WHERE RTRIM(stpart_CodGen) = ? AND stp_CantUM1 <> 0 ORDER BY stp_Partida");
        $q->execute([$sku]);
        $series = $q->fetchAll(PDO::FETCH_ASSOC);
    }

    $q = $cn->prepare("SELECT CAST(ISNULL(SUM(m.mst_CantUM1),0) AS float) FROM MovStock m JOIN CabMovS c ON c.cms_ID = m.mstcms_ID
                       WHERE RTRIM(m.mstart_CodGen) = ? AND c.cms_FComp >= ?");
    $q->execute([$sku, $desdeP]);
    $desdeHoy = (float)$q->fetchColumn();
    $saldo = $stockTotal - $desdeHoy;
    $saldoInicial = $saldo;

    $sqlMov = "SELECT TOP 3000 m.mst_ID, c.cms_ID, RTRIM(c.cms_Circuito) circ, RTRIM(c.cmstco_Cod) tipo,
                      RTRIM(ISNULL(c.cms_Letra,'')) letra, RTRIM(ISNULL(c.cms_CodPvt,'')) pto, RTRIM(c.cms_Nro) nro,
                      c.cms_FComp, c.cms_FecMod, RTRIM(m.mstart_CodGen) sku, CAST(m.mst_CantUM1 AS float) cant,
                      RTRIM(ISNULL(m.mstdep_Cod,'')) dep, LTRIM(RTRIM(ISNULL(m.mststp_Partida,''))) serie,
                      RTRIM(ISNULL(c.cmsusu_Codigo,'')) usu,
                      RTRIM(ISNULL(c.cmscli_Cod,'')) cli, RTRIM(ISNULL(cl.cli_RazSoc,'')) cli_nom,
                      RTRIM(ISNULL(c.cmspro_Cod,'')) pro, RTRIM(ISNULL(pr.pro_RazSoc,'')) pro_nom %s
               FROM MovStock m
               JOIN CabMovS c ON c.cms_ID = m.mstcms_ID
               LEFT JOIN Clientes cl ON cl.cli_Cod = c.cmscli_Cod
               LEFT JOIN Proveed pr ON pr.pro_Cod = c.cmspro_Cod %s
               WHERE c.cms_FComp >= ? AND c.cms_FComp < ? AND %s
               ORDER BY c.cms_FComp, c.cms_ID, m.mst_ID";

    $fila = function (array $r) use ($cn) {
        $lit = cm_litoral($cn, $r['circ'], $r['tipo'], $r['pto'], $r['nro']);
        $quien = $r['cli'] !== '' ? trim($r['cli'] . ' ' . cm_txt($r['cli_nom'])) : ($r['pro'] !== '' ? trim('Prov. ' . $r['pro'] . ' ' . cm_txt($r['pro_nom'])) : '');
        return [
            'mst_id' => (int)$r['mst_ID'], 'cms_id' => (int)$r['cms_ID'], 'circ' => $r['circ'], 'tipo' => $r['tipo'],
            'comp' => cm_comp($r['tipo'], $r['letra'], $r['pto'], $r['nro']),
            'fecha' => cm_f($r['cms_FComp']), 'mod' => substr((string)$r['cms_FecMod'], 0, 16),
            'sku' => $r['sku'], 'cant' => (float)$r['cant'], 'dep' => $r['dep'], 'serie' => $r['serie'],
            'usu' => $r['usu'], 'quien' => $quien, 'litoral' => $lit,
        ];
    };

    $q = $cn->prepare(sprintf($sqlMov, '', '', 'RTRIM(m.mstart_CodGen) = ?'));
    $q->execute([$desdeP, $hastaExcl, $sku]);
    $movs = [];
    $entradas = 0.0;
    $salidas = 0.0;
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $f = $fila($r);
        $saldo += $f['cant'];
        $f['saldo'] = $saldo;
        if ($f['cant'] >= 0) {
            $entradas += $f['cant'];
        } else {
            $salidas += -$f['cant'];
        }
        $movs[] = $f;
    }

    $grupos = cm_patrones($art['sku'], $art['descr']);

    $params = [$desdeP, $hastaExcl];
    $ph = implode(',', array_fill(0, count(CM_COMODINES), '?'));
    $where = "RTRIM(m.mstart_CodGen) IN ($ph) AND " . cm_where_patrones('d.Dmst_descr', $grupos, $params);
    $params = array_merge([$desdeP, $hastaExcl], CM_COMODINES, array_slice($params, 2));
    $q = $cn->prepare(sprintf($sqlMov, ', RTRIM(d.Dmst_descr) descr', 'JOIN DtsMovStock d ON d.mst_ID = m.mst_ID', $where));
    $q->execute($params);
    $comodinStock = [];
    $cmsComodin = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $f = $fila($r);
        $f['descr'] = cm_txt($r['descr']);
        $f['patron'] = cm_que_patron($r['descr'], $grupos);
        $comodinStock[] = $f;
        $cmsComodin[$r['tipo'] . '|' . $r['pto'] . '|' . $r['nro']] = true;
    }

    $params = [];
    $wDet = cm_where_patrones('d.Detalle', $grupos, $params);
    $q = $cn->prepare("SELECT c.NroId, RTRIM(c.Tipo) tipo, RTRIM(c.Pto) pto, RTRIM(c.Num) num, c.Fecha,
                              RTRIM(ISNULL(c.Cod_Cli,'')) cli, RTRIM(ISNULL(cl.cli_RazSoc,'')) cli_nom,
                              RTRIM(ISNULL(c.Usuario,'')) usu, RTRIM(d.CodArt) art, CAST(d.Cant AS float) cant, RTRIM(d.Detalle) det
                       FROM AADetFac d
                       JOIN AACabFac c ON c.NroId = d.Id
                       LEFT JOIN Clientes cl ON cl.cli_Cod = c.Cod_Cli
                       WHERE c.Fecha >= ? AND c.Fecha < ? AND RTRIM(c.Tipo) IN ('FC','FC1')
                         AND RTRIM(d.CodArt) IN ($ph) AND $wDet
                       ORDER BY c.Fecha, c.NroId");
    $q->execute(array_merge([$desdeP, $hastaExcl], CM_COMODINES, $params));
    $comodinFac = [];
    $qRem = $cn->prepare("SELECT c.NroId, RTRIM(c.Tipo) tipo, RTRIM(c.Pto) pto, RTRIM(c.Num) num,
                                 (SELECT COUNT(*) FROM AADetFac x WHERE x.Id = c.NroId AND RTRIM(x.CodArt) = ?) con_sku
                          FROM AARelRemFc r JOIN AACabFac c ON c.NroId = r.IdRemito WHERE r.IdFactura = ?");
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $qRem->execute([$sku, (int)$r['NroId']]);
        $rems = [];
        $situacion = 'sin_remito';
        foreach ($qRem->fetchAll(PDO::FETCH_ASSOC) as $x) {
            $enStock = isset($cmsComodin[$x['tipo'] . '|' . $x['pto'] . '|' . $x['num']]);
            $rems[] = ['nro_id' => (int)$x['NroId'], 'comp' => cm_comp($x['tipo'], '', $x['pto'], $x['num']),
                       'con_sku' => (int)$x['con_sku'] > 0, 'comodin_arriba' => $enStock];
            if ((int)$x['con_sku'] > 0) {
                $situacion = 'remito_con_sku';
            } elseif ($enStock && $situacion !== 'remito_con_sku') {
                $situacion = 'remito_comodin';
            } elseif ($situacion === 'sin_remito') {
                $situacion = 'remito_otro';
            }
        }
        $comodinFac[] = [
            'nro_id' => (int)$r['NroId'], 'comp' => cm_comp($r['tipo'], '', $r['pto'], $r['num']), 'fecha' => cm_f($r['Fecha']),
            'quien' => trim($r['cli'] . ' ' . cm_txt($r['cli_nom'])), 'usu' => $r['usu'], 'art' => $r['art'],
            'cant' => (float)$r['cant'], 'descr' => cm_txt($r['det']), 'patron' => cm_que_patron($r['det'], $grupos),
            'remitos' => $rems, 'situacion' => $situacion,
        ];
    }

    return [
        'ok' => true,
        'articulo' => ['sku' => $art['sku'], 'descr' => $art['descr'], 'part' => (int)$art['part']],
        'desde' => $desde, 'hasta' => $hasta,
        'stock' => ['total' => $stockTotal, 'depositos' => $stockDep, 'series' => $series,
                    'inicial' => $saldoInicial, 'entradas' => $entradas, 'salidas' => $salidas,
                    'posteriores' => $hasta < date('Y-m-d')],
        'patrones' => $grupos,
        'movimientos' => $movs,
        'comodin_stock' => $comodinStock,
        'comodin_fac' => $comodinFac,
        'sugerencias' => cm_sugerencias($art, $stockTotal, $stockDep, $series, $movs, $comodinStock, $comodinFac),
    ];
}

function cm_n($v)
{
    $s = rtrim(rtrim(number_format((float)$v, 2, ',', '.'), '0'), ',');
    return $s === '-0' ? '0' : $s;
}

function cm_sugerencias(array $art, $stockTotal, array $stockDep, array $series, array $movs, array $cmStock, array $cmFac)
{
    $sug = [];
    $sku = $art['sku'];

    $salen = 0.0;
    $vuelven = 0.0;
    $comps = [];
    $codigos = [];
    foreach ($cmStock as $m) {
        if ($m['cant'] < 0) {
            $salen += -$m['cant'];
        } else {
            $vuelven += $m['cant'];
        }
        $comps[] = $m['comp'] . ' (' . $m['fecha'] . ', ' . cm_n(abs($m['cant'])) . ' u. del ' . $m['sku'] . ')';
        $codigos[$m['sku']] = true;
    }
    $neto = $salen - $vuelven;
    if ($cmStock) {
        $dep = $stockDep ? $stockDep[0]['dep'] : '000';
        if ($neto > 0) {
            $fisico = $stockTotal - $neto;
            $txt = 'Salieron ' . cm_n($neto) . ' unidad(es) con código comodín (' . implode(' / ', array_keys($codigos)) .
                ') cuya descripción nombra a ' . $sku . ': ' . implode('; ', $comps) . '. ' .
                'Esas salidas descontaron el comodín y no el artículo, por eso el sistema muestra ' . cm_n($stockTotal) .
                ' y en el físico deberían quedar ' . cm_n($fisico) . '.';
            $acc = 'Verificar en el físico. Si se confirma: ajuste SAL de ' . cm_n($neto) . ' de ' . $sku . ' (depósito ' . $dep .
                ') y ENT de ' . cm_n($neto) . ' del comodín, con observación "corrige ' . $cmStock[0]['comp'] . '".';
            if ($fisico < 0) {
                $acc .= ' Ojo: el resultado da negativo, así que alguna de esas líneas puede no ser este artículo o falta cargar un ingreso de compra.';
            }
            if ((int)$art['part'] === 1) {
                $acc .= ' El artículo lleva serie: la SAL tiene que indicar qué serie salió.';
            }
            $sug[] = ['nivel' => 'bad', 'titulo' => 'Salidas con comodín', 'texto' => $txt, 'accion' => $acc];
        } elseif ($neto < 0) {
            $sug[] = ['nivel' => 'warn', 'titulo' => 'Ingresos con comodín',
                'texto' => 'Volvieron ' . cm_n(-$neto) . ' unidad(es) por comodín nombrando a ' . $sku . ': ' . implode('; ', $comps) . '.',
                'accion' => 'Si físicamente están, falta el ENT de ' . $sku . ' y la SAL del comodín.'];
        } else {
            $sug[] = ['nivel' => 'info', 'titulo' => 'Comodín compensado',
                'texto' => 'Hay movimientos con comodín que nombran a ' . $sku . ' pero entradas y salidas se compensan: ' . implode('; ', $comps) . '.',
                'accion' => 'No cambian el stock neto; revisar solo si el físico no coincide.'];
        }
    }

    foreach ($cmFac as $f) {
        if ($f['situacion'] === 'sin_remito') {
            $sug[] = ['nivel' => 'warn', 'titulo' => 'Factura con comodín sin remito',
                'texto' => $f['comp'] . ' (' . $f['fecha'] . ', ' . $f['quien'] . ') facturó ' . cm_n($f['cant']) . ' u. con el comodín ' . $f['art'] .
                    ' ("' . $f['descr'] . '") y no tiene remito vinculado: no descontó stock.',
                'accion' => 'Si la mercadería se entregó, falta el remito: hacerlo con ' . $sku . ' (no con el comodín) para que descuente el artículo correcto.'];
        } elseif ($f['situacion'] === 'remito_otro') {
            $r = $f['remitos'][0]['comp'] ?? '';
            $sug[] = ['nivel' => 'warn', 'titulo' => 'Factura con comodín y remito sin el artículo',
                'texto' => $f['comp'] . ' facturó ' . cm_n($f['cant']) . ' u. con el comodín ' . $f['art'] . ' y su remito ' . $r .
                    ' no tiene ' . $sku . ' ni aparece arriba como salida con comodín.',
                'accion' => 'Abrir el remito y ver con qué código salió la mercadería.'];
        }
    }

    if ($stockTotal < 0) {
        $sug[] = ['nivel' => 'bad', 'titulo' => 'Stock negativo',
            'texto' => 'El sistema tiene ' . cm_n($stockTotal) . ' de ' . $sku . '.',
            'accion' => 'Salió más de lo que entró: buscar un ingreso de compra (RT del proveedor) que no se cargó o se cargó con comodín.'];
    }

    if ((int)$art['part'] === 1) {
        $sumSer = 0.0;
        foreach ($series as $s) {
            $sumSer += (float)$s['cant'];
        }
        if (abs($sumSer - $stockTotal) > 0.001) {
            $sug[] = ['nivel' => 'warn', 'titulo' => 'Series no cierran con el stock',
                'texto' => 'Stock ' . cm_n($stockTotal) . ' pero las series con stock (StockPar) suman ' . cm_n($sumSer) . '.',
                'accion' => 'Algún movimiento se grabó sin serie: revisarlo en el tablero de remitos (botón Arreglar) o con un ajuste por serie.'];
        }
    }

    $sinLit = [];
    $pend = [];
    foreach ($movs as $m) {
        if ($m['litoral'] === null) {
            continue;
        }
        if ($m['litoral']['nro_id'] === null) {
            $sinLit[] = $m['comp'] . ' (' . $m['fecha'] . ')';
        } elseif (($m['litoral']['estado'] ?? '') === 'C') {
            $sinLit[] = $m['comp'] . ' anulado en Litoral (' . $m['fecha'] . ')';
        } elseif (($m['litoral']['pendiente'] ?? '') === 'S' && in_array($m['tipo'], ['RT', 'RT1'], true)) {
            $pend[] = $m['comp'] . ' (' . $m['fecha'] . ')';
        }
    }
    if ($sinLit) {
        $sug[] = ['nivel' => 'warn', 'titulo' => 'Movimiento de ventas sin comprobante vivo en Litoral',
            'texto' => implode('; ', $sinLit) . '.',
            'accion' => 'Descontó stock en Bejerman pero en Litoral no está o está anulado: si se anuló, el stock tendría que haber vuelto (RTD o ENT).'];
    }
    if ($pend) {
        $sug[] = ['nivel' => 'info', 'titulo' => 'Remitos pendientes de facturar',
            'texto' => implode('; ', $pend) . '.',
            'accion' => 'Ya descontaron stock; al facturarlos no se vuelve a descontar.'];
    }

    if (!$sug) {
        $sug[] = ['nivel' => 'ok', 'titulo' => 'Sin diferencias detectadas',
            'texto' => 'No hay salidas con comodín que nombren a ' . $sku . ' en el período y los movimientos tienen su comprobante.',
            'accion' => 'Si el físico no coincide: ampliar el período o revisar compras con comodín (en compras el comodín no guarda descripción).'];
    }
    return $sug;
}

function cm_det_comprobante(PDO $cn, $cmsId)
{
    $q = $cn->prepare("SELECT c.cms_ID, RTRIM(c.cms_Circuito) circ, RTRIM(c.cmstco_Cod) tipo, RTRIM(ISNULL(c.cms_Letra,'')) letra,
                              RTRIM(ISNULL(c.cms_CodPvt,'')) pto, RTRIM(c.cms_Nro) nro, c.cms_FComp, c.cms_FecMod,
                              RTRIM(ISNULL(c.cmsusu_Codigo,'')) usu, RTRIM(ISNULL(c.cmscli_Cod,'')) cli, RTRIM(ISNULL(cl.cli_RazSoc,'')) cli_nom,
                              RTRIM(ISNULL(c.cmspro_Cod,'')) pro, RTRIM(ISNULL(pr.pro_RazSoc,'')) pro_nom
                       FROM CabMovS c LEFT JOIN Clientes cl ON cl.cli_Cod = c.cmscli_Cod LEFT JOIN Proveed pr ON pr.pro_Cod = c.cmspro_Cod
                       WHERE c.cms_ID = ?");
    $q->execute([$cmsId]);
    $c = $q->fetch(PDO::FETCH_ASSOC);
    if (!$c) {
        throw new RuntimeException('No existe el movimiento ' . $cmsId);
    }
    $q = $cn->prepare("SELECT m.mst_ID, RTRIM(m.mstart_CodGen) sku, RTRIM(ISNULL(a.art_DescGen,'')) art_desc, RTRIM(ISNULL(d.Dmst_descr,'')) dts,
                              CAST(m.mst_CantUM1 AS float) cant, RTRIM(ISNULL(m.mstdep_Cod,'')) dep, LTRIM(RTRIM(ISNULL(m.mststp_Partida,''))) serie
                       FROM MovStock m LEFT JOIN Articulos a ON a.art_CodGen = m.mstart_CodGen LEFT JOIN DtsMovStock d ON d.mst_ID = m.mst_ID
                       WHERE m.mstcms_ID = ? ORDER BY m.mst_ID");
    $q->execute([$cmsId]);
    $lineas = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $l) {
        $lineas[] = ['sku' => $l['sku'], 'descr' => cm_txt($l['dts'] !== '' ? $l['dts'] : $l['art_desc']), 'cant' => (float)$l['cant'],
                     'dep' => $l['dep'], 'serie' => $l['serie'], 'comodin' => in_array($l['sku'], CM_COMODINES, true)];
    }
    $circNom = ['V' => 'Ventas', 'C' => 'Compras', 'S' => 'Stock'][$c['circ']] ?? $c['circ'];
    $out = [
        'ok' => true, 'origen' => 'Bejerman · ' . $circNom, 'cms_id' => (int)$c['cms_ID'],
        'comp' => cm_comp($c['tipo'], $c['letra'], $c['pto'], $c['nro']),
        'fecha' => cm_f($c['cms_FComp']), 'mod' => substr((string)$c['cms_FecMod'], 0, 16), 'usu' => $c['usu'],
        'quien' => $c['cli'] !== '' ? trim($c['cli'] . ' ' . cm_txt($c['cli_nom'])) : trim('Prov. ' . $c['pro'] . ' ' . cm_txt($c['pro_nom'])),
        'lineas' => $lineas, 'litoral' => null,
    ];
    $lit = cm_litoral($cn, $c['circ'], $c['tipo'], $c['pto'], $c['nro']);
    if ($lit && $lit['nro_id']) {
        $out['litoral'] = cm_det_factura($cn, $lit['nro_id'], false);
    }
    return $out;
}

function cm_det_factura(PDO $cn, $nroId, $conRemitos = true)
{
    $q = $cn->prepare("SELECT c.NroId, RTRIM(c.Tipo) tipo, RTRIM(c.Pto) pto, RTRIM(c.Num) num, c.Fecha, CAST(ISNULL(c.Total,0) AS float) total,
                              RTRIM(ISNULL(c.Pendiente,'')) pend, RTRIM(ISNULL(c.Estado,'')) est, RTRIM(ISNULL(c.Usuario,'')) usu,
                              RTRIM(ISNULL(c.Cod_Cli,'')) cli, RTRIM(ISNULL(cl.cli_RazSoc,'')) cli_nom
                       FROM AACabFac c LEFT JOIN Clientes cl ON cl.cli_Cod = c.Cod_Cli WHERE c.NroId = ?");
    $q->execute([$nroId]);
    $c = $q->fetch(PDO::FETCH_ASSOC);
    if (!$c) {
        throw new RuntimeException('No existe el comprobante Litoral ' . $nroId);
    }
    $q = $cn->prepare("SELECT RTRIM(CodArt) art, RTRIM(Detalle) det, CAST(Cant AS float) cant, CAST(ISNULL(Total,0) AS float) total
                       FROM AADetFac WHERE Id = ? ORDER BY Renglon");
    $q->execute([$nroId]);
    $lineas = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $l) {
        $lineas[] = ['sku' => $l['art'], 'descr' => cm_txt($l['det']), 'cant' => (float)$l['cant'], 'total' => (float)$l['total'],
                     'comodin' => in_array($l['art'], CM_COMODINES, true)];
    }
    $out = [
        'ok' => true, 'origen' => 'Litoral', 'nro_id' => (int)$c['NroId'],
        'comp' => cm_comp($c['tipo'], '', $c['pto'], $c['num']), 'fecha' => cm_f($c['Fecha']), 'usu' => $c['usu'],
        'quien' => trim($c['cli'] . ' ' . cm_txt($c['cli_nom'])), 'total' => (float)$c['total'],
        'pendiente' => $c['pend'], 'anulado' => $c['est'] === 'C', 'lineas' => $lineas, 'vinculos' => [],
    ];
    if (in_array($c['tipo'], ['FC', 'FC1'], true)) {
        $q = $cn->prepare("SELECT x.NroId, RTRIM(x.Tipo) tipo, RTRIM(x.Pto) pto, RTRIM(x.Num) num
                           FROM AARelRemFc r JOIN AACabFac x ON x.NroId = r.IdRemito WHERE r.IdFactura = ?");
        $q->execute([$nroId]);
    } else {
        $q = $cn->prepare("SELECT x.NroId, RTRIM(x.Tipo) tipo, RTRIM(x.Pto) pto, RTRIM(x.Num) num
                           FROM AARelRemFc r JOIN AACabFac x ON x.NroId = r.IdFactura WHERE r.IdRemito = ?");
        $q->execute([$nroId]);
    }
    $qCms = $cn->prepare("SELECT TOP 1 cms_ID FROM CabMovS WHERE cms_Circuito = 'V' AND RTRIM(cmstco_Cod) = ? AND RTRIM(cms_CodPvt) = ? AND RTRIM(cms_Nro) = ?");
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $v) {
        $cms = null;
        if ($conRemitos && in_array($v['tipo'], CM_TIPOS_LITORAL, true)) {
            $qCms->execute([$v['tipo'], $v['pto'], $v['num']]);
            $cms = $qCms->fetchColumn() ?: null;
        }
        $out['vinculos'][] = ['nro_id' => (int)$v['NroId'], 'comp' => cm_comp($v['tipo'], '', $v['pto'], $v['num']), 'cms_id' => $cms ? (int)$cms : null];
    }
    return $out;
}

if ($esJson) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    try {
        /** @var PDO $conn */
        $conn = require __DIR__ . '/conexionQr.php';
        if (isset($_GET['cms'])) {
            $payload = cm_det_comprobante($conn, (int)$_GET['cms']);
        } elseif (isset($_GET['fac'])) {
            $payload = cm_det_factura($conn, (int)$_GET['fac']);
        } elseif (isset($_GET['sku'])) {
            $hoy = date('Y-m-d');
            $desde = cm_fecha_param($_GET['desde'] ?? '', date('Y-m-01', strtotime('-6 months')));
            $hasta = cm_fecha_param($_GET['hasta'] ?? '', $hoy);
            if ($hasta < $desde) {
                throw new RuntimeException('La fecha hasta es anterior a desde');
            }
            $payload = cm_analizar($conn, trim((string)$_GET['sku']), $desde, $hasta);
        } else {
            $payload = ['ok' => true, 'articulos' => cm_buscar_articulos($conn, (string)($_GET['buscar'] ?? ''))];
        }
    } catch (Throwable $e) {
        $payload = ['ok' => false, 'error' => $e->getMessage()];
    }
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

header('Content-Type: text/html; charset=utf-8');

function cm_h($s)
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$iniDesde = cm_fecha_param($_GET['desde'] ?? '', date('Y-m-01', strtotime('-6 months')));
$iniHasta = cm_fecha_param($_GET['hasta'] ?? '', date('Y-m-d'));
$iniQ = cm_txt($_GET['q'] ?? '');
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Buscar movimientos de stock</title>
<style>
  :root{
    --bg:#111827; --panel:#0f172a; --card:#1f2937; --card2:#273347;
    --txt:#ffffff; --txt2:#e5e7eb; --txt3:#9ca3af; --txt4:#6b7280;
    --ok:#34d399; --warn:#fbbf24; --bad:#f87171; --info:#93c5fd; --chipon:#334155;
  }
  *{box-sizing:border-box}
  body{margin:0;background:var(--bg);color:var(--txt);
       font-family:"Segoe UI",system-ui,-apple-system,Roboto,Arial,sans-serif;font-size:14px}
  header.top{background:var(--panel);padding:14px 20px 12px;position:sticky;top:0;z-index:5;
             box-shadow:0 2px 10px rgba(0,0,0,.35)}
  .titlerow{display:flex;align-items:baseline;gap:14px;flex-wrap:wrap}
  h1{margin:0;font-size:20px;letter-spacing:.5px;text-transform:uppercase}
  .back{display:inline-block;color:#e5e7eb;font-size:.9rem;font-weight:700;
        text-decoration:none;border:1px solid #64748b;border-radius:999px;
        padding:.4rem .9rem;background:#1e293b;line-height:1.2}
  .back:hover{color:#fff;border-color:#94a3b8;background:#334155}
  form.filtros{display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end;margin-top:12px}
  form.filtros label{display:flex;flex-direction:column;gap:4px;color:var(--txt3);font-size:11.5px;font-weight:700}
  form.filtros input{background:#0b1220;color:#fff;border:1px solid #475569;border-radius:8px;
                     padding:8px 10px;font-size:14px;font-family:inherit}
  form.filtros .q{flex:1 1 320px}
  form.filtros .q input{width:100%}
  form.filtros input[type=date]{color-scheme:dark;cursor:pointer;min-width:150px}
  form.filtros input[type=date]::-webkit-calendar-picker-indicator{cursor:pointer;opacity:1;padding:2px;border-radius:4px}
  form.filtros input[type=date]::-webkit-calendar-picker-indicator:hover{background:#334155}
  .acwrap{position:relative;display:block}
  .ac{position:absolute;left:0;right:0;top:calc(100% + 4px);z-index:20;background:#0b1220;border:1px solid #475569;
      border-radius:10px;max-height:360px;overflow-y:auto;box-shadow:0 10px 24px rgba(0,0,0,.5)}
  .ac .op{display:flex;gap:10px;align-items:baseline;padding:7px 12px;cursor:pointer;font-size:13px;color:var(--txt2);
          border-top:1px solid rgba(255,255,255,.05);font-weight:400}
  .ac .op:first-child{border-top:0}
  .ac .op b{color:#fff;min-width:140px;white-space:nowrap}
  .ac .op .ds{flex:1}
  .ac .op .sk{color:var(--txt3);white-space:nowrap;font-size:12px}
  .ac .op.on, .ac .op:hover{background:#1e3a8a}
  .ac .op mark{background:none;color:#fbbf24;font-weight:800}
  .ac .vac{padding:8px 12px;color:var(--txt3);font-size:12.5px;font-weight:400}
  form.filtros button{background:#2563eb;color:#fff;border:0;border-radius:8px;padding:9px 18px;
                      font-weight:800;cursor:pointer;font-size:14px}
  form.filtros button:disabled{opacity:.6;cursor:wait}
  .err{color:#fca5a5;font-size:12.5px;margin-top:8px;min-height:14px}
  main{padding:16px 20px 40px;display:flex;flex-direction:column;gap:16px}
  .box{background:var(--card);border-radius:14px;padding:14px 16px;border:1px solid rgba(255,255,255,.04)}
  .box h2{margin:0 0 10px;font-size:13px;letter-spacing:.5px;text-transform:uppercase;color:var(--txt3)}
  .box h2 .n{color:#fff;margin-left:6px}
  .muted{color:var(--txt3);font-size:12.5px}
  .arts{display:flex;flex-direction:column;gap:6px}
  .arts button{display:flex;gap:12px;align-items:baseline;text-align:left;background:#0b1220;color:var(--txt2);
               border:1px solid #334155;border-radius:10px;padding:8px 12px;cursor:pointer;font-family:inherit;font-size:13.5px}
  .arts button:hover{border-color:#64748b;background:#162032}
  .arts b{color:#fff;min-width:150px}
  .arts .stk{margin-left:auto;color:var(--txt3);white-space:nowrap}
  .resumen{display:flex;gap:12px;flex-wrap:wrap}
  .kpi{background:#0b1220;border-radius:10px;padding:10px 14px;min-width:130px}
  .kpi .l{color:var(--txt3);font-size:11px;font-weight:700;text-transform:uppercase}
  .kpi .v{font-size:20px;font-weight:800;margin-top:2px}
  .art-tit{font-size:18px;font-weight:800}
  .art-desc{color:var(--txt2);margin:2px 0 12px}
  .tw{overflow-x:auto}
  table.t{width:100%;border-collapse:collapse;font-size:12.5px}
  table.t th{text-align:left;color:var(--txt3);font-weight:700;font-size:11px;text-transform:uppercase;
             padding:6px 8px;border-bottom:1px solid #334155;white-space:nowrap}
  table.t td{padding:6px 8px;border-top:1px solid rgba(255,255,255,.06);vertical-align:top}
  table.t td.r, table.t th.r{text-align:right;white-space:nowrap}
  table.t tr:hover td{background:rgba(255,255,255,.03)}
  .neg{color:var(--bad)} .pos{color:var(--ok)}
  a.lk{color:#93c5fd;text-decoration:none;cursor:pointer;font-weight:700;white-space:nowrap}
  a.lk:hover{text-decoration:underline}
  .tag{display:inline-block;font-size:10.5px;font-weight:800;border-radius:6px;padding:1px 6px;margin-left:4px;
       background:#334155;color:var(--txt2);white-space:nowrap}
  .tag.bad{background:#7f1d1d;color:#fecaca} .tag.warn{background:#78350f;color:#fde68a}
  .tag.ok{background:#064e3b;color:#a7f3d0}
  .pat{color:var(--txt4);font-size:11px}
  .sug{border-left:5px solid #475569;background:#0b1220;border-radius:10px;padding:10px 14px;margin-top:10px}
  .sug.bad{border-color:#dc2626} .sug.warn{border-color:#d97706} .sug.ok{border-color:#059669} .sug.info{border-color:#3b82f6}
  .sug .st{font-weight:800;font-size:12.5px;letter-spacing:.3px;text-transform:uppercase}
  .sug.bad .st{color:var(--bad)} .sug.warn .st{color:var(--warn)} .sug.ok .st{color:var(--ok)} .sug.info .st{color:var(--info)}
  .sug .sx{color:var(--txt2);margin-top:4px;line-height:1.45}
  .sug .sa{color:#fff;margin-top:6px;line-height:1.45}
  .sug .sa:before{content:"Qué hacer: ";font-weight:800;color:var(--txt3)}
  dialog#det{border:0;border-radius:14px;background:var(--panel);color:var(--txt);width:min(760px,95vw);padding:0}
  dialog#det::backdrop{background:rgba(0,0,0,.6)}
  .dwrap{padding:18px 20px 16px}
  .dorig{font-size:11.5px;font-weight:800;letter-spacing:.4px;color:var(--txt3);text-transform:uppercase}
  .dcomp{font-size:20px;font-weight:800;margin-top:2px}
  .dmeta{color:var(--txt2);font-size:12.5px;margin-top:4px}
  .dsub{margin-top:16px;padding-top:12px;border-top:1px solid rgba(255,255,255,.1)}
  .dclose{margin-top:14px;text-align:right}
  .dclose button{background:var(--chipon);color:var(--txt2);border:0;border-radius:8px;padding:8px 16px;font-weight:700;cursor:pointer}
  tr.cmd td{background:rgba(220,38,38,.12)}
  tr.hit td{background:rgba(37,99,235,.15)}
</style>
<?php menu_sistema_tab_script(true); ?>
</head>
<body>
<header class="top">
  <div class="titlerow">
    <h1>Buscar movimientos</h1>
    <a class="back" href="control_remitos.php">← Control remitos</a>
    <a class="back" href="menu_sistema.php">Menú</a>
  </div>
  <form class="filtros" id="frm" autocomplete="off">
    <label>Desde<input type="date" id="desde" value="<?= cm_h($iniDesde) ?>" required></label>
    <label>Hasta<input type="date" id="hasta" value="<?= cm_h($iniHasta) ?>" required></label>
    <label class="q">Código o descripción del artículo
      <span class="acwrap"><input id="q" value="<?= cm_h($iniQ) ?>" placeholder="empezá a escribir: TL-SG108PE, switch poe…"
             role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="ac">
        <div class="ac" id="ac" role="listbox" hidden></div></span></label>
    <button type="submit" id="btn">Buscar</button>
  </form>
  <div class="err" id="err"></div>
</header>

<main id="out">
  <div class="box muted">Escribí el código o parte de la descripción. Se muestran los movimientos del artículo en el período,
    las salidas con código comodín (<?= cm_h(implode(' / ', CM_COMODINES)) ?>) cuya descripción lo nombra, y una sugerencia de qué corregir.</div>
</main>

<dialog id="det"><div class="dwrap" id="detBody"></div></dialog>

<script>
(function () {
  var out = document.getElementById('out');
  var err = document.getElementById('err');
  var btn = document.getElementById('btn');
  var dlg = document.getElementById('det');
  var skuActual = '';

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];
    });
  }
  function num(v) {
    var n = Number(v || 0);
    var s = n.toLocaleString('es-AR', { maximumFractionDigits: 2 });
    return s === '-0' ? '0' : s;
  }
  function fdm(f) {
    if (!f || f.length < 10) return f || '';
    return f.substr(8, 2) + '/' + f.substr(5, 2) + '/' + f.substr(0, 4);
  }
  function cantTd(c) {
    return '<td class="r ' + (c < 0 ? 'neg' : 'pos') + '">' + (c > 0 ? '+' : '') + num(c) + '</td>';
  }
  function lkCms(m) {
    return '<a class="lk" data-cms="' + m.cms_id + '">' + esc(m.comp) + '</a>';
  }
  function lkFac(id, txt) {
    return '<a class="lk" data-fac="' + id + '">' + esc(txt) + '</a>';
  }
  function litTxt(l) {
    if (!l) return '';
    if (!l.nro_id) return '<span class="tag warn">no está en Litoral</span>';
    var s = '';
    if (l.estado === 'C') s += '<span class="tag bad">anulado</span> ';
    if (l.fcs && l.fcs.length) {
      s += l.fcs.map(function (f) { return lkFac(f.nro_id, f.comp); }).join(' ');
    } else if (l.pendiente === 'S') {
      s += '<span class="tag warn">pendiente</span>';
    } else {
      s += lkFac(l.nro_id, 'ver Litoral');
    }
    return s;
  }
  function circTag(c) {
    var n = c === 'V' ? 'venta' : (c === 'C' ? 'compra' : (c === 'S' ? 'stock' : c));
    return '<span class="tag">' + esc(n) + '</span>';
  }

  function api(params) {
    var qs = Object.keys(params).map(function (k) { return k + '=' + encodeURIComponent(params[k]); }).join('&');
    return fetch('control_movimientos.php?format=json&' + qs, { cache: 'no-store', credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d || !d.ok) throw new Error(d && d.error ? d.error : 'sin respuesta');
        return d;
      });
  }

  function filtros() {
    return {
      desde: document.getElementById('desde').value,
      hasta: document.getElementById('hasta').value,
      q: document.getElementById('q').value.trim()
    };
  }

  function guardarUrl(f, sku) {
    var u = 'control_movimientos.php?desde=' + f.desde + '&hasta=' + f.hasta + '&q=' + encodeURIComponent(sku || f.q);
    history.replaceState(null, '', u);
  }

  function buscar() {
    var f = filtros();
    err.textContent = '';
    if (!f.q) { document.getElementById('q').focus(); return; }
    btn.disabled = true;
    out.innerHTML = '<div class="box muted">Buscando artículos…</div>';
    api({ buscar: f.q }).then(function (d) {
      btn.disabled = false;
      var a = d.articulos || [];
      if (!a.length) {
        out.innerHTML = '<div class="box muted">No hay artículos que coincidan con "' + esc(f.q) + '".</div>';
        return;
      }
      var exacto = a[0].sku.toUpperCase() === f.q.toUpperCase();
      if (a.length === 1 || exacto) { analizar(a[0].sku); return; }
      out.innerHTML = '<div class="box"><h2>Elegí el artículo<span class="n">' + a.length + (a.length === 50 ? '+' : '') + '</span></h2>' +
        '<div class="arts">' + a.map(function (x) {
          return '<button type="button" data-sku="' + esc(x.sku) + '"><b>' + esc(x.sku) + '</b><span>' + esc(x.descr) + '</span>' +
                 '<span class="stk">stock ' + num(x.stock) + (x.part ? ' · serie' : '') + '</span></button>';
        }).join('') + '</div></div>';
    }).catch(function (e) {
      btn.disabled = false;
      err.textContent = e.message;
      out.innerHTML = '';
    });
  }

  function analizar(sku) {
    var f = filtros();
    skuActual = sku;
    btn.disabled = true;
    err.textContent = '';
    out.innerHTML = '<div class="box muted">Leyendo movimientos de ' + esc(sku) + '…</div>';
    guardarUrl(f, sku);
    api({ sku: sku, desde: f.desde, hasta: f.hasta }).then(function (d) {
      btn.disabled = false;
      pintar(d);
    }).catch(function (e) {
      btn.disabled = false;
      err.textContent = e.message;
      out.innerHTML = '';
    });
  }

  function pintar(d) {
    var a = d.articulo, s = d.stock;
    var deps = (s.depositos || []).map(function (x) { return 'dep ' + esc(x.dep) + ': ' + num(x.cant); }).join(' · ') || 'sin stock';
    var html = '<div class="box"><div class="art-tit">' + esc(a.sku) + (a.part ? ' <span class="tag">lleva serie</span>' : '') + '</div>' +
      '<div class="art-desc">' + esc(a.descr) + '</div>' +
      '<div class="resumen">' +
        '<div class="kpi"><div class="l">Stock al ' + fdm(d.desde) + '</div><div class="v">' + num(s.inicial) + '</div></div>' +
        '<div class="kpi"><div class="l">Entradas</div><div class="v pos">+' + num(s.entradas) + '</div></div>' +
        '<div class="kpi"><div class="l">Salidas</div><div class="v neg">-' + num(s.salidas) + '</div></div>' +
        '<div class="kpi"><div class="l">Stock hoy (sistema)</div><div class="v">' + num(s.total) + '</div><div class="muted">' + deps + '</div></div>' +
        '<div class="kpi"><div class="l">Salidas con comodín</div><div class="v ' + (d.comodin_stock.length ? 'neg' : '') + '">' +
          d.comodin_stock.length + '</div></div>' +
      '</div>' +
      (s.posteriores ? '<div class="muted" style="margin-top:8px">El stock de hoy incluye movimientos posteriores al ' + fdm(d.hasta) + '.</div>' : '') +
      (a.part && s.series && s.series.length ? '<div class="muted" style="margin-top:8px">Series con stock: ' +
        s.series.map(function (x) { return esc(x.serie) + ' (' + num(x.cant) + ')'; }).join(', ') + '</div>' : '') +
      '</div>';

    html += '<div class="box"><h2>Movimientos del artículo<span class="n">' + d.movimientos.length + '</span></h2>';
    if (d.movimientos.length) {
      html += '<div class="tw"><table class="t"><thead><tr><th>Fecha</th><th>Comprobante</th><th>Cliente / proveedor</th><th>Usuario</th>' +
        '<th>Dep</th><th>Serie</th><th class="r">Cant</th><th class="r">Saldo</th><th>Litoral</th></tr></thead><tbody>' +
        d.movimientos.map(function (m) {
          return '<tr><td>' + fdm(m.fecha) + '</td><td>' + lkCms(m) + ' ' + circTag(m.circ) + '</td><td>' + esc(m.quien) + '</td>' +
            '<td>' + esc(m.usu) + '</td><td>' + esc(m.dep) + '</td><td>' + esc(m.serie) + '</td>' + cantTd(m.cant) +
            '<td class="r">' + num(m.saldo) + '</td><td>' + litTxt(m.litoral) + '</td></tr>';
        }).join('') + '</tbody></table></div>';
    } else {
      html += '<div class="muted">Sin movimientos de ' + esc(a.sku) + ' entre ' + fdm(d.desde) + ' y ' + fdm(d.hasta) + '.</div>';
    }
    html += '</div>';

    var pats = (d.patrones || []).map(function (p) { return esc(p.texto); }).join(' · ');
    html += '<div class="box"><h2>Stock movido con comodín que nombra al artículo<span class="n">' + d.comodin_stock.length + '</span></h2>' +
      '<div class="pat">Buscado en la descripción: ' + pats + '</div>';
    if (d.comodin_stock.length) {
      html += '<div class="tw"><table class="t" style="margin-top:8px"><thead><tr><th>Fecha</th><th>Comprobante</th><th>Cliente</th><th>Usuario</th>' +
        '<th>Código</th><th>Descripción en la línea</th><th class="r">Cant</th><th>Litoral</th></tr></thead><tbody>' +
        d.comodin_stock.map(function (m) {
          return '<tr class="cmd"><td>' + fdm(m.fecha) + '</td><td>' + lkCms(m) + '</td><td>' + esc(m.quien) + '</td><td>' + esc(m.usu) + '</td>' +
            '<td><b>' + esc(m.sku) + '</b></td><td>' + esc(m.descr) + '<div class="pat">coincide: ' + esc(m.patron) + '</div></td>' +
            cantTd(m.cant) + '<td>' + litTxt(m.litoral) + '</td></tr>';
        }).join('') + '</tbody></table></div>';
    } else {
      html += '<div class="muted" style="margin-top:6px">No hay movimientos de stock con comodín que nombren al artículo.</div>';
    }
    html += '</div>';

    if (d.comodin_fac.length) {
      var sit = {
        sin_remito: '<span class="tag warn">sin remito: no descontó stock</span>',
        remito_comodin: '<span class="tag bad">remito con comodín (arriba)</span>',
        remito_con_sku: '<span class="tag ok">remito con el artículo</span>',
        remito_otro: '<span class="tag warn">remito sin el artículo</span>'
      };
      html += '<div class="box"><h2>Facturas del Litoral con comodín que nombra al artículo<span class="n">' + d.comodin_fac.length + '</span></h2>' +
        '<div class="tw"><table class="t"><thead><tr><th>Fecha</th><th>Factura</th><th>Cliente</th><th>Usuario</th><th>Código</th>' +
        '<th>Detalle</th><th class="r">Cant</th><th>Remito</th></tr></thead><tbody>' +
        d.comodin_fac.map(function (f) {
          var rems = (f.remitos || []).map(function (r) { return lkFac(r.nro_id, r.comp); }).join(' ');
          return '<tr><td>' + fdm(f.fecha) + '</td><td>' + lkFac(f.nro_id, f.comp) + '</td><td>' + esc(f.quien) + '</td><td>' + esc(f.usu) + '</td>' +
            '<td><b>' + esc(f.art) + '</b></td><td>' + esc(f.descr) + '</td><td class="r">' + num(f.cant) + '</td>' +
            '<td>' + rems + ' ' + (sit[f.situacion] || '') + '</td></tr>';
        }).join('') + '</tbody></table></div></div>';
    }

    html += '<div class="box"><h2>Sugerencia</h2>' + (d.sugerencias || []).map(function (g) {
      return '<div class="sug ' + g.nivel + '"><div class="st">' + esc(g.titulo) + '</div>' +
        '<div class="sx">' + esc(g.texto) + '</div>' + (g.accion ? '<div class="sa">' + esc(g.accion) + '</div>' : '') + '</div>';
    }).join('') + '</div>';

    out.innerHTML = html;
  }

  function lineasHtml(lineas, conTotal) {
    return '<div class="tw"><table class="t" style="margin-top:8px"><thead><tr><th>Código</th><th>Descripción</th>' +
      (conTotal ? '' : '<th>Dep</th><th>Serie</th>') + '<th class="r">Cant</th>' + (conTotal ? '<th class="r">Total</th>' : '') +
      '</tr></thead><tbody>' + lineas.map(function (l) {
        var cls = l.comodin ? ' class="cmd"' : (l.sku === skuActual ? ' class="hit"' : '');
        return '<tr' + cls + '><td><b>' + esc(l.sku) + '</b>' + (l.comodin ? ' <span class="tag bad">comodín</span>' : '') + '</td>' +
          '<td>' + esc(l.descr) + '</td>' + (conTotal ? '' : '<td>' + esc(l.dep) + '</td><td>' + esc(l.serie) + '</td>') +
          (conTotal ? '<td class="r">' + num(l.cant) + '</td><td class="r">$ ' + num(l.total) + '</td>' : cantTd(l.cant)) + '</tr>';
      }).join('') + '</tbody></table></div>';
  }

  function facHtml(f, sub) {
    var est = (f.anulado ? ' <span class="tag bad">anulado</span>' : '') + (f.pendiente === 'S' ? ' <span class="tag warn">pendiente</span>' : '');
    var vinc = (f.vinculos || []).map(function (v) {
      return v.cms_id ? '<a class="lk" data-cms="' + v.cms_id + '">' + esc(v.comp) + '</a>' : lkFac(v.nro_id, v.comp);
    }).join(' ');
    return '<div class="' + (sub ? 'dsub' : '') + '"><div class="dorig">' + esc(f.origen) + ' · NroId ' + f.nro_id + '</div>' +
      '<div class="dcomp">' + esc(f.comp) + est + '</div>' +
      '<div class="dmeta">' + fdm(f.fecha) + ' · ' + esc(f.quien) + ' · ' + esc(f.usu) + ' · total $ ' + num(f.total) + '</div>' +
      (vinc ? '<div class="dmeta">Vinculado con: ' + vinc + '</div>' : '') +
      lineasHtml(f.lineas || [], true) + '</div>';
  }

  function mostrar(html) {
    document.getElementById('detBody').innerHTML = html +
      '<div class="dclose"><button type="button" id="detCerrar">Cerrar</button></div>';
    document.getElementById('detCerrar').onclick = function () { dlg.close(); };
    if (!dlg.open) {
      if (typeof dlg.showModal === 'function') { dlg.showModal(); } else { dlg.setAttribute('open', 'open'); }
    }
  }

  function abrirCms(id) {
    mostrar('<div class="muted">Leyendo comprobante…</div>');
    api({ cms: id }).then(function (d) {
      var html = '<div class="dorig">' + esc(d.origen) + ' · cms_ID ' + d.cms_id + '</div>' +
        '<div class="dcomp">' + esc(d.comp) + '</div>' +
        '<div class="dmeta">' + fdm(d.fecha) + ' · ' + esc(d.quien) + ' · ' + esc(d.usu) + ' · grabado ' + esc(d.mod) + '</div>' +
        lineasHtml(d.lineas || [], false);
      if (d.litoral) html += facHtml(d.litoral, true);
      mostrar(html);
    }).catch(function (e) { mostrar('<div class="err">' + esc(e.message) + '</div>'); });
  }

  function abrirFac(id) {
    mostrar('<div class="muted">Leyendo comprobante…</div>');
    api({ fac: id }).then(function (d) { mostrar(facHtml(d, false)); })
      .catch(function (e) { mostrar('<div class="err">' + esc(e.message) + '</div>'); });
  }

  ['desde', 'hasta'].forEach(function (id) {
    var el = document.getElementById(id);
    el.addEventListener('click', function () {
      if (typeof el.showPicker === 'function') {
        try { el.showPicker(); } catch (e) {}
      }
    });
  });

  var qIn = document.getElementById('q');
  var ac = document.getElementById('ac');
  var acItems = [];
  var acSel = -1;
  var acTimer = null;
  var acSeq = 0;

  function resaltar(txt, q) {
    txt = String(txt || '');
    var low = txt.toLowerCase();
    var on = [];
    q.toLowerCase().split(/\s+/).forEach(function (w) {
      if (w.length < 2) return;
      for (var p = low.indexOf(w); p >= 0; p = low.indexOf(w, p + 1)) {
        for (var k = p; k < p + w.length; k++) on[k] = true;
      }
    });
    var html = '', abierto = false;
    for (var i = 0; i < txt.length; i++) {
      if (on[i] && !abierto) { html += '<mark>'; abierto = true; }
      if (!on[i] && abierto) { html += '</mark>'; abierto = false; }
      html += esc(txt.charAt(i));
    }
    return html + (abierto ? '</mark>' : '');
  }

  function acCerrar() {
    ac.hidden = true;
    acSel = -1;
    qIn.setAttribute('aria-expanded', 'false');
  }

  function acPintar(q) {
    if (!acItems.length) {
      ac.innerHTML = '<div class="vac">Sin artículos que coincidan.</div>';
    } else {
      ac.innerHTML = acItems.map(function (x, i) {
        return '<div class="op' + (i === acSel ? ' on' : '') + '" role="option" data-i="' + i + '"><b>' + resaltar(x.sku, q) + '</b>' +
          '<span class="ds">' + resaltar(x.descr, q) + '</span><span class="sk">stock ' + num(x.stock) + (x.part ? ' · serie' : '') + '</span></div>';
      }).join('');
    }
    ac.hidden = false;
    qIn.setAttribute('aria-expanded', 'true');
    var on = ac.querySelector('.op.on');
    if (on && on.scrollIntoView) on.scrollIntoView({ block: 'nearest' });
  }

  function acElegir(i) {
    var x = acItems[i];
    if (!x) return;
    qIn.value = x.sku;
    acCerrar();
    analizar(x.sku);
  }

  qIn.addEventListener('input', function () {
    var q = qIn.value.trim();
    clearTimeout(acTimer);
    if (q.length < 2) { acItems = []; acCerrar(); return; }
    acTimer = setTimeout(function () {
      var mio = ++acSeq;
      api({ buscar: q }).then(function (d) {
        if (mio !== acSeq || qIn.value.trim() !== q) return;
        acItems = (d.articulos || []).slice(0, 25);
        acSel = acItems.length ? 0 : -1;
        acPintar(q);
      }).catch(function () {});
    }, 250);
  });

  qIn.addEventListener('keydown', function (ev) {
    if (ac.hidden || !acItems.length) return;
    if (ev.key === 'ArrowDown' || ev.key === 'ArrowUp') {
      ev.preventDefault();
      acSel = (acSel + (ev.key === 'ArrowDown' ? 1 : -1) + acItems.length) % acItems.length;
      acPintar(qIn.value.trim());
    } else if (ev.key === 'Enter' && acSel >= 0) {
      ev.preventDefault();
      acElegir(acSel);
    } else if (ev.key === 'Escape') {
      acCerrar();
    }
  });

  ac.addEventListener('mousedown', function (ev) {
    var op = ev.target.closest ? ev.target.closest('.op') : null;
    if (!op) return;
    ev.preventDefault();
    acElegir(Number(op.getAttribute('data-i')));
  });

  qIn.addEventListener('blur', function () { setTimeout(acCerrar, 150); });

  document.getElementById('frm').addEventListener('submit', function (ev) {
    ev.preventDefault();
    acCerrar();
    buscar();
  });

  document.body.addEventListener('click', function (ev) {
    var t = ev.target.closest ? ev.target.closest('[data-sku],[data-cms],[data-fac]') : null;
    if (!t) return;
    if (t.hasAttribute('data-sku')) { analizar(t.getAttribute('data-sku')); return; }
    if (t.hasAttribute('data-cms')) { abrirCms(t.getAttribute('data-cms')); return; }
    abrirFac(t.getAttribute('data-fac'));
  });

  dlg.addEventListener('click', function (ev) { if (ev.target === dlg) dlg.close(); });

  if (document.getElementById('q').value.trim()) buscar();
})();
</script>
</body>
</html>
