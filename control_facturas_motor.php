<?php
/**
 * Motor Control Facturas del día (lectura; única escritura: control_facturas_ajustar, redondeos ItemVta/DetIvaVta).
 * NO controla stock (eso es control_remitos). ARCA online = botón (control_facturas_arca).
 * Base: serversql / SBDABSRL.
 */
if (!defined('CONTROL_FACTURAS_MOTOR')) {
    define('CONTROL_FACTURAS_MOTOR', 1);
}
require_once __DIR__ . '/arca_wsfe.inc.php';

class ControlFacturasMotor
{
    private const GRACIA_SEG = 20;
    private const TOL = 0.01;
    private const REDONDEO_DET = 0.05;
    private const MAX_AJUSTE = 1.00;
    /** Días hacia atrás para buscar números vecinos y comprobantes grabados hoy con fecha anterior. */
    private const DIAS_VECINOS = 15;
    /** Condición de venta AHORA MISIONES (CondVta.cvt_Cod / CabVenta.cvecvt_Cod). Cada FC genera una NC B por el reintegro (habitualmente 10%). */
    private const COND_AHORA_MISIONES = '011';
    private const PCT_AHORA_MISIONES = 10.0;
    /** Ahora Misiones solo se emite lunes, martes o miércoles (DateTime N = 1..3). */
    private const DIAS_AHORA_MISIONES = [1, 2, 3];
    /** Segundos desde la FC en los que todavía se espera que Litoral genere la NC (sin marcarla como faltante). */
    private const GRACIA_NC_SEG = 60;

    /** @var PDO */
    private $bej;

    public function __construct(PDO $bejerman)
    {
        $this->bej = $bejerman;
        $this->bej->setAttribute(PDO::SQLSRV_ATTR_QUERY_TIMEOUT, 90);
    }

    /** $dia (Y-m-d) solo para revisar un día pasado desde consola; el tablero usa hoy. */
    public function recorrerDia(?string $dia = null): array
    {
        $ahora = new DateTimeImmutable('now');
        $hoy = $dia ?? $ahora->format('Y-m-d');
        $ventana = $this->leerVentana($hoy);
        $relsRemVentana = $this->leerRelRem(array_column(array_filter($ventana, fn($r) => $this->esFactura($r)), 'nro_id'));
        $fechas = $this->controlFechas($ventana, $relsRemVentana, $hoy);
        $cabs = [];
        foreach ($ventana as $r) {
            if ($this->esFactura($r) && (substr($r['fecha'], 0, 10) === $hoy || !empty($fechas[$r['nro_id']]))) {
                $cabs[] = $r;
            }
        }
        if (!$cabs) {
            return [];
        }

        $nroIds = array_column($cabs, 'nro_id');
        $dets = $this->leerDets($nroIds);
        $detsPorId = [];
        foreach ($dets as $d) {
            $detsPorId[$d['id']][] = $d;
        }

        $cabVentas = $this->leerCabVentas($cabs);
        $cveIds = array_values(array_filter(array_map(static fn($x) => (int)($x['cve_id'] ?? 0), $cabVentas)));
        $itemsPorCve = $this->leerItemVta($cveIds);
        $ivaPorCve = $this->leerDetIva($cveIds);
        $relsRem = $relsRemVentana;
        $relsOr = $this->leerRelOr($nroIds);
        $caeUsados = $this->mapaCaeDuplicados($cabVentas);
        $dupNatural = $this->mapaDupNatural($cabs);
        $cveAhora = [];
        foreach ($cabs as $c) {
            $cvA = $cabVentas[$this->claveCabVenta($c)] ?? null;
            if ($cvA && $c['tipo'] === 'FC' && $c['est'] !== 'B' && ($cvA['cvt'] ?? '') === self::COND_AHORA_MISIONES) {
                $cveAhora[] = (int)$cvA['cve_id'];
            }
        }
        $ncAhora = $this->leerNcAhoraMisiones($cveAhora);

        $items = [];
        foreach ($cabs as $cab) {
            $item = $this->armarItem($cab);
            $claveNat = $this->claveNatural($cab);
            if (!empty($dupNatural[$claveNat]) && $dupNatural[$claveNat] > 1) {
                $this->add($item, 'Duplicado AACabFac', 2, 'hay ' . $dupNatural[$claveNat] . ' cabeceras con la misma clave Tipo+Pto+Letra+Num');
            }

            if ($cab['est'] === 'B') {
                $this->itemAnulada($item, $cab, $cabVentas[$this->claveCabVenta($cab)] ?? null,
                    $relsRem[$cab['nro_id']] ?? null, $relsOr[$cab['nro_id']] ?? null);
                $this->cerrar($item, $ahora);
                $items[] = $item;
                continue;
            }

            $this->add($item, 'AACabFac', 0, 'NroId ' . $cab['nro_id'] . '  ·  cli ' . $cab['cod_cli']);
            foreach ($fechas[$cab['nro_id']] ?? [] as $f) {
                $this->add($item, $f['tabla'], 3, $f['detalle'], $f['et']);
            }

            $rens = $detsPorId[$cab['nro_id']] ?? [];
            if (!$rens) {
                $this->add($item, 'AADetFac', 2, 'sin renglones');
                $sumDet = 0.0;
            } else {
                $sumDet = 0.0;
                foreach ($rens as $r) {
                    $sumDet += (float)$r['total'];
                }
                // Percepción IIBB (DGR): solo en AACabFac.dgr y DetIvaVta PIBB, no en renglones.
                $dgr = (float)($cab['dgr'] ?? 0);
                $dgrTxt = $dgr > self::TOL ? ' + DGR ' . $this->fmt($dgr) : '';
                $totCab = (float)$cab['total'] - $dgr;
                $diff = abs($sumDet - $totCab);
                if ($diff > self::TOL + 0.001) {
                    // Renglones > total = descuento de pie (efectivo, 1% a 15%). FC1 cualquier %, el resto hasta 20%.
                    $pct = $sumDet > 0.009 ? (($sumDet - $totCab) / $sumDet) * 100.0 : 0.0;
                    if ($sumDet > $totCab + self::TOL && ($cab['tipo'] === 'FC1' || ($pct >= 0.9 && $pct <= 20.0))) {
                        $pctTxt = (abs($pct - round($pct)) < 0.05)
                            ? (string)(int)round($pct)
                            : number_format($pct, 1, ',', '');
                        $this->add(
                            $item,
                            'AADetFac',
                            0,
                            'Descuento ' . $pctTxt . '% · ' . count($rens) . ' renglón(es) · suma ' .
                            $this->fmt($sumDet) . ' → Total ' . $this->fmt($totCab)
                        );
                    } elseif ($diff <= max(self::REDONDEO_DET, 0.01 * count($rens) + 0.001)) {
                        // El Litoral redondea el neto de la cabecera (y lo informa así a ARCA); los renglones quedan sin ese centavo.
                        // Con varios renglones el redondeo del IVA puede sumar hasta 1 centavo por renglón.
                        $this->add($item, 'AADetFac', 0, 'Redondeo ' . $this->fmt($diff) . ' · ' . count($rens) . ' renglón(es) · suma ' .
                            $this->fmt($sumDet) . $dgrTxt . ' vs Total ' . $this->fmt($cab['total']), 'REDONDEO');
                    } elseif ($diff <= self::MAX_AJUSTE) {
                        $this->add($item, 'AADetFac', 1, 'Diferencia chica · ' . count($rens) . ' renglón(es) · suma ' . $this->fmt($sumDet) . $dgrTxt . ' vs Total ' . $this->fmt($cab['total']) . ' (diff ' . $this->fmt($diff) . ')');
                    } else {
                        $this->add($item, 'AADetFac', 2, count($rens) . ' renglón(es) · suma ' . $this->fmt($sumDet) . $dgrTxt . ' vs Total ' . $this->fmt($cab['total']) . ' (diff ' . $this->fmt($diff) . ')');
                    }
                } else {
                    $this->add($item, 'AADetFac', 0, count($rens) . ' renglón(es) · suma ' . $this->fmt($sumDet) . $dgrTxt);
                }
            }

            $ck = $this->claveCabVenta($cab);
            $cv = $cabVentas[$ck] ?? null;
            if (!$cv) {
                $this->add($item, 'CabVenta', 2, 'no se encontró cta cte / cabecera Bejerman');
                $this->add($item, 'ItemVta', 2, 'sin CabVenta');
                $this->add($item, 'DetIvaVta', 2, 'sin CabVenta');
                $this->add($item, 'SegCabV', 2, 'sin CabVenta');
            } else {
                $item['cve_id'] = (int)$cv['cve_id'];
                $item['cae'] = trim((string)$cv['cae']);
                $diffImp = abs((float)$cv['imp'] - (float)$cab['total']);
                if ($diffImp >= self::TOL) {
                    $this->add($item, 'CabVenta', 1, 'Ajustar · ImpMonLoc ' . $this->fmt($cv['imp']) . ' vs Total ' . $this->fmt($cab['total']) . ' (diff ' . $this->fmt($diffImp) . ')');
                } else {
                    $this->add($item, 'CabVenta', 0, 'cve_ID ' . $cv['cve_id'] . ' · Imp ' . $this->fmt($cv['imp']) . ' · saldo ' . $this->fmt($cv['saldo']));
                }
                if ($cv['femision'] !== '' && $cv['femision'] !== substr($cab['fecha'], 0, 10)) {
                    $this->add($item, 'Fecha CabVenta', 3, 'emisión ' . $this->fmtFecha($cv['femision']) . ' ≠ AACabFac ' .
                        $this->fmtFecha(substr($cab['fecha'], 0, 10)) . ': una de las dos quedó mal', 'FECHA');
                }

                $itens = $itemsPorCve[(int)$cv['cve_id']] ?? [];
                if (!$itens) {
                    $this->add($item, 'ItemVta', 2, 'sin renglones ItemVta');
                } else {
                    $sumIve = 0.0;
                    foreach ($itens as $iv) {
                        $sumIve += (float)$iv;
                    }
                    $dgrIve = (float)($cab['dgr'] ?? 0);
                    $dgrIveTxt = $dgrIve > self::TOL ? ' + DGR ' . $this->fmt($dgrIve) : '';
                    $dIve = abs($sumIve + $dgrIve - (float)$cv['imp']);
                    if ($dIve > self::TOL + 0.001) {
                        $this->add(
                            $item,
                            'ItemVta',
                            1,
                            'Ajustar · ' . count($itens) . ' renglón(es) · suma ' . $this->fmt($sumIve) . $dgrIveTxt .
                            ' vs CabVenta ' . $this->fmt($cv['imp']) . ' (diff ' . $this->fmt($dIve) . ')'
                        );
                    } else {
                        $this->add($item, 'ItemVta', 0, count($itens) . ' renglón(es) · suma ' . $this->fmt($sumIve) . $dgrIveTxt);
                    }
                }

                $esElec = ($cab['tipo'] === 'FC' && in_array($cab['pto'], ['0003', '3', '00003'], true));
                $ivas = $ivaPorCve[(int)$cv['cve_id']] ?? null;
                if ($cab['tipo'] === 'FC1') {
                    $this->add($item, 'DetIvaVta', 0, 'FC1 · no aplica control IVA electrónico');
                } elseif ($ivas === null) {
                    // Sin filas sigue siendo problema de grabación (incompleto si es electrónica)
                    $this->add($item, 'DetIvaVta', $esElec ? 2 : 1, 'sin filas DetIvaVta');
                } else {
                    // Diferencia CabVenta vs DetIvaVta = naranja AJUSTAR (no incompleto)
                    $dIva = abs((float)$ivas['tot'] - (float)$cv['imp']);
                    if ($dIva > self::TOL + 0.001) {
                        $this->add(
                            $item,
                            'DetIvaVta',
                            1,
                            'Ajustar · neto+IVA ' . $this->fmt($ivas['tot']) . ' vs CabVenta ' . $this->fmt($cv['imp']) .
                            ' (diff ' . $this->fmt($dIva) . ')'
                        );
                    } else {
                        $this->add($item, 'DetIvaVta', 0, $ivas['n'] . ' fila(s) · ' . $this->fmt($ivas['tot']));
                    }
                }

                $scv = (int)($cv['scv_id'] ?? 0);
                if ($scv > 0) {
                    $this->add($item, 'SegCabV', 0, 'scv_ID ' . $scv);
                } else {
                    $this->add($item, 'SegCabV', 2, 'sin cvescv_ID');
                }

                // CAE
                if ($cab['tipo'] === 'FC1') {
                    $this->add($item, 'CAE / ARCA', 0, 'FC1 · no corresponde ARCA');
                } elseif ($esElec) {
                    $cae = trim((string)$cv['cae']);
                    if ($cae === '') {
                        $this->add($item, 'CAE / ARCA', 2, 'FC electrónica sin CAE en CabVenta');
                    } else {
                        $nCae = $caeUsados[$cae] ?? 1;
                        if ($nCae > 1) {
                            $this->add($item, 'CAE / ARCA', 2, 'CAE ' . $cae . ' repetido en ' . $nCae . ' facturas');
                        } else {
                            $vto = trim((string)($cv['cae_vto'] ?? ''));
                            $this->add($item, 'CAE / ARCA', 0, 'CAE ' . $cae . ($vto !== '' ? ' · vto ' . $vto : '') . ' (base · para comparar con ARCA: botón Consultar ARCA)');
                        }
                    }
                } else {
                    $this->add($item, 'CAE / ARCA', 0, 'pto ' . $cab['pto'] . ' · control CAE no exigido');
                }

                // Ahora Misiones: la FC tiene que generar su NC B (vinculada y con CAE)
                if ($cab['tipo'] === 'FC' && ($cv['cvt'] ?? '') === self::COND_AHORA_MISIONES) {
                    $this->controlNcAhoraMisiones($item, $cab, $cv, $ncAhora[(int)$cv['cve_id']] ?? [], $ahora);
                }
            }

            // Origen remito / OR
            $relR = $relsRem[$cab['nro_id']] ?? null;
            $relO = $relsOr[$cab['nro_id']] ?? null;
            if ($relR) {
                $item['origen'] = 'RT';
                $pend = $this->pendienteAac((int)$relR['id_remito']);
                $ncAnula = ($pend === 'S' && $cv) ? $this->ncQueAnula((int)$cv['cve_id'], (float)$cv['imp']) : null;
                if ($ncAnula !== null) {
                    $this->add($item, 'AARelRemFc', 0, 'FC anulada por ' . $ncAnula . ' · Rem ' . $relR['id_remito'] . ' vuelve a Pendiente=S para refacturar');
                } elseif ($pend === 'S') {
                    $this->add($item, 'AARelRemFc', 2, 'Rem ' . $relR['id_remito'] . ' sigue Pendiente=S');
                } else {
                    $this->add($item, 'AARelRemFc', 0, 'Rem ' . $relR['id_remito'] . ' · Pendiente=' . ($pend ?? '?'));
                }
            } elseif ($relO) {
                $item['origen'] = 'OR';
                $pend = $this->pendienteAac((int)$relO['id_orden']);
                if ($pend === 'S') {
                    $this->add($item, 'AARelOrFc', 2, 'OR ' . $relO['id_orden'] . ' sigue Pendiente=S');
                } else {
                    $this->add($item, 'AARelOrFc', 0, 'OR ' . $relO['id_orden'] . ' · Pendiente=' . ($pend ?? '?'));
                }
            } else {
                $item['origen'] = 'directa';
                $this->add($item, 'Origen', 0, 'sin vínculo Rem/OR (directa o ya no ligado)');
            }

            $this->cerrar($item, $ahora);
            if (empty($item['en_proceso'])) {
                $items[] = $item;
            }
        }

        // Orden de grabación: una factura con la fecha corrida queda en su lugar real y no al fondo.
        usort($items, static fn($a, $b) => $b['nro_id'] <=> $a['nro_id']);
        return $items;
    }

    private function armarItem(array $cab): array
    {
        $letra = trim((string)$cab['letra']);
        $comp = trim($cab['tipo'] . ' ' . ($letra !== '' ? $letra . ' ' : '') . $cab['pto'] . '-' . $cab['num']);
        return [
            'key' => $this->claveNatural($cab),
            'nro_id' => (int)$cab['nro_id'],
            'cve_id' => 0,
            'tipo' => $cab['tipo'],
            'tipo_nombre' => $cab['tipo'] === 'FC1' ? 'Factura contado (FC1)' : 'Factura (FC)',
            'letra' => $letra,
            'pto' => $cab['pto'],
            'num' => $cab['num'],
            'comprobante' => $comp,
            'cliente' => $cab['cod_cli'],
            'razon' => $cab['razon'] ?? '',
            'total' => (float)$cab['total'],
            'fecha' => $cab['fecha'],
            'hora' => substr($cab['fecha'], 11, 5),
            'cae' => '',
            'origen' => null,
            'anulada' => false,
            'ok' => true,
            'estado' => 'ok',
            'en_proceso' => false,
            'am' => null, // Ahora Misiones: estado de la NC asociada (cartel + detalle), no altera el estado de la FC
            'tablas' => [],
            'resumen_falla' => '',
        ];
    }

    /** Nivel 0 OK · 1 ajustar · 2 falta · 3 fecha/numeración. $et = etiqueta a mostrar si no es la del nivel. */
    private function add(array &$item, string $tabla, int $nivel, string $detalle, ?string $et = null): void
    {
        $fila = ['tabla' => $tabla, 'nivel' => $nivel, 'detalle' => $detalle];
        if ($et !== null) {
            $fila['et'] = $et;
        }
        $item['tablas'][] = $fila;
    }

    private function cerrar(array &$item, DateTimeImmutable $ahora): void
    {
        $hasErr = false;
        $hasDes = false;
        $hasFecha = false;
        foreach ($item['tablas'] as $t) {
            if ((int)$t['nivel'] === 2) {
                $hasErr = true;
            } elseif ((int)$t['nivel'] === 1) {
                $hasDes = true;
            } elseif ((int)$t['nivel'] === 3) {
                $hasFecha = true;
            }
        }
        if ($hasErr) {
            $item['estado'] = 'incompleto';
            $item['ok'] = false;
        } elseif ($hasFecha) {
            $item['estado'] = 'fecha';
            $item['ok'] = false;
        } elseif ($hasDes) {
            $item['estado'] = 'desfase';
            $item['ok'] = true;
        } else {
            $item['estado'] = 'ok';
            $item['ok'] = true;
        }
        $falls = [];
        foreach ($item['tablas'] as $t) {
            if ((int)$t['nivel'] !== 0) {
                $falls[] = $t['tabla'] . ': ' . $t['detalle'];
            }
        }
        $item['resumen_falla'] = implode(' · ', $falls);
        $edad = $ahora->getTimestamp() - strtotime((string)$item['fecha']);
        $item['en_proceso'] = ($item['estado'] === 'incompleto') && $edad >= 0 && $edad < self::GRACIA_SEG;
    }

    private function claveNatural(array $cab): string
    {
        return trim($cab['tipo']) . '|' . trim($cab['letra']) . '|' . trim($cab['pto']) . '|' . trim($cab['num']);
    }

    private function claveCabVenta(array $cab): string
    {
        return strtoupper(trim($cab['tipo']) . '|' . trim($cab['pto']) . '|' . trim($cab['num']) . '|' . trim($cab['cod_cli']));
    }

    private function fmt($n): string
    {
        return number_format((float)$n, 2, ',', '.');
    }

    private function inSql(array $ids): string
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        return $ids ? implode(',', $ids) : 'NULL';
    }

    private function esFactura(array $r): bool
    {
        return $r['tipo'] === 'FC' || $r['tipo'] === 'FC1';
    }

    private function fmtFecha(string $ymd): string
    {
        return strlen($ymd) >= 10 ? substr($ymd, 8, 2) . '/' . substr($ymd, 5, 2) . (strlen($ymd) >= 16 ? ' ' . substr($ymd, 11, 5) : '') : $ymd;
    }

    /**
     * Fecha y numeración de las FC/FC1 de la ventana. Devuelve [NroId => [['tabla','detalle','et'], ...]].
     * El Litoral graba la fecha/hora de cuando se abrió la venta: si se graba al otro día queda con la fecha de ayer
     * (ARCA la tiene con la del día que se autorizó). No hay hora real de grabación, así que se detecta por:
     *  - orden de grabación (NroId): grabada después de comprobantes con fecha posterior;
     *  - su remito (AARelRemFc) tiene fecha posterior;
     *  - numeración: se grabó un número menor que otro ya grabado del mismo talonario (registrada tarde);
     *  - salto: falta un número entre dos que sí están.
     */
    private function controlFechas(array $ventana, array $relsRem, string $hoy): array
    {
        $out = [];
        $porId = [];
        $porTal = [];
        foreach ($ventana as $r) {
            $porId[$r['nro_id']] = $r;
            if ($this->esFactura($r) && ctype_digit($r['num'])) {
                // FC1 numera A y B con un solo contador; las FC electrónicas, uno por letra.
                $tal = $r['tipo'] === 'FC1' ? 'FC1 ' . $r['pto'] : $r['tipo'] . ' ' . $r['letra'] . ' ' . $r['pto'];
                $porTal[$tal][(int)$r['num']] = $r;
            }
        }

        // Las OR no cuentan para el orden: se graban con la fecha de la orden.
        $previos = [];
        $maxNum = [];
        foreach ($ventana as $r) {
            if ($this->esFactura($r) && $r['est'] !== 'B') {
                $dia = substr($r['fecha'], 0, 10);
                $tal = $r['tipo'] === 'FC1' ? 'FC1 ' . $r['pto'] : $r['tipo'] . ' ' . $r['letra'] . ' ' . $r['pto'];
                $n = ctype_digit($r['num']) ? (int)$r['num'] : 0;
                if ($n > 0 && isset($maxNum[$tal]) && $n < $maxNum[$tal]['n']) {
                    $out[$r['nro_id']][] = ['tabla' => 'Numeración', 'et' => 'FECHA', 'detalle' =>
                        'número viejo grabado tarde: antes ya se había grabado el ' . $maxNum[$tal]['r']['num'] . ' (' .
                        $this->fmtFecha($maxNum[$tal]['r']['fecha']) . '). Esta dice ' . $this->fmtFecha($r['fecha']) . '; la fecha real está en ARCA'];
                }
                if ($n > 0 && (!isset($maxNum[$tal]) || $n > $maxNum[$tal]['n'])) {
                    $maxNum[$tal] = ['n' => $n, 'r' => $r];
                }
                $max = null;
                foreach ($previos as $p) {
                    if ($max === null || strcmp($p['fecha'], $max['fecha']) > 0) {
                        $max = $p;
                    }
                }
                if ($max !== null && substr($max['fecha'], 0, 10) > $dia && empty($out[$r['nro_id']])) {
                    $out[$r['nro_id']][] = ['tabla' => 'Fecha', 'et' => 'FECHA', 'detalle' =>
                        'grabada después de ' . $max['tipo'] . ' ' . $max['num'] . ' del ' . $this->fmtFecha($max['fecha']) .
                        ', pero tiene fecha ' . $this->fmtFecha($r['fecha']) . ' (la de cuando se abrió la venta). La fecha real está en ARCA'];
                }
                // Solo el remito de la misma venta (grabado enseguida): uno de días después es entrega posterior, válida.
                $rem = $relsRem[$r['nro_id']] ?? null;
                $remito = $rem ? ($porId[$rem['id_remito']] ?? null) : null;
                $mismaVenta = $remito && $remito['nro_id'] > $r['nro_id'] && $remito['nro_id'] <= $r['nro_id'] + 3;
                if ($mismaVenta && substr($remito['fecha'], 0, 10) > $dia && empty($out[$r['nro_id']])) {
                    $out[$r['nro_id']][] = ['tabla' => 'Fecha', 'et' => 'FECHA', 'detalle' =>
                        'su remito ' . $remito['tipo'] . ' ' . $remito['num'] . ' es del ' . $this->fmtFecha($remito['fecha']) .
                        ', la factura dice ' . $this->fmtFecha($r['fecha']) . '. La fecha real está en ARCA'];
                }
            }
            if ($r['tipo'] !== 'OR') {
                $previos[] = $r;
                if (count($previos) > 30) {
                    array_shift($previos);
                }
            }
        }

        foreach ($porTal as $tal => $nums) {
            ksort($nums);
            $min = array_key_first($nums);
            foreach ($nums as $n => $r) {
                if ($r['est'] === 'B') {
                    continue;
                }
                $dia = substr($r['fecha'], 0, 10);
                $ant = $nums[$n - 1] ?? null;
                if ($n > $min && !$ant && $dia === $hoy) {
                    $hueco = $n - 1;
                    while ($hueco > $min && !isset($nums[$hueco - 1])) {
                        $hueco--;
                    }
                    $falta = $hueco === $n - 1 ? 'el ' . ($n - 1) : 'del ' . $hueco . ' al ' . ($n - 1);
                    $out[$r['nro_id']][] = ['tabla' => 'Numeración', 'et' => 'SALTO', 'detalle' =>
                        'falta ' . $falta . ' en AACabFac (' . $tal . '): emitida y no grabada, o grabada con otro número'];
                }
            }
        }
        return $out;
    }

    /** Todo lo grabado desde el primer comprobante de los últimos DIAS_VECINOS días (cualquier tipo), en orden de grabación. */
    private function leerVentana(string $hoy): array
    {
        $hoy = preg_match('/^\d{4}-\d{2}-\d{2}$/', $hoy) ? $hoy : date('Y-m-d');
        $sql = "
            SELECT c.NroId, RTRIM(c.Tipo) tipo, RTRIM(ISNULL(c.Letra,'')) letra, RTRIM(c.Pto) pto, RTRIM(c.Num) num,
                   RTRIM(c.Cod_Cli) cli, CAST(ISNULL(c.Total,0) AS float) total,
                   CAST(ISNULL(c.dgr,0) AS float) dgr,
                   CONVERT(varchar(19), c.Fecha, 120) fecha,
                   RTRIM(ISNULL(cli.cli_RazSoc,'')) razon,
                   RTRIM(ISNULL(c.Estado,'')) est
            FROM AACabFac c
            LEFT JOIN Clientes cli ON RTRIM(cli.cli_Cod)=RTRIM(c.Cod_Cli)
            WHERE c.NroId >= (SELECT MIN(NroId) FROM AACabFac WHERE Fecha >= DATEADD(day, -" . self::DIAS_VECINOS . ", '$hoy'))
              AND c.NroId <= (SELECT MAX(NroId) FROM AACabFac WHERE Fecha < DATEADD(day, 1, '$hoy'))
            ORDER BY c.NroId";
        $list = [];
        foreach ($this->bej->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $rd) {
            $list[] = [
                'nro_id' => (int)$rd['NroId'],
                'tipo' => trim((string)$rd['tipo']),
                'letra' => trim((string)$rd['letra']),
                'pto' => trim((string)$rd['pto']),
                'num' => trim((string)$rd['num']),
                'cod_cli' => trim((string)$rd['cli']),
                'total' => (float)$rd['total'],
                'dgr' => (float)$rd['dgr'],
                'fecha' => (string)$rd['fecha'],
                'razon' => trim((string)$rd['razon']),
                'est' => strtoupper(trim((string)$rd['est'])),
            ];
        }
        return $list;
    }

    private function estadoAac(int $nroId): ?string
    {
        if ($nroId <= 0) {
            return null;
        }
        $st = $this->bej->prepare("SELECT RTRIM(ISNULL(Estado,'')) e FROM AACabFac WHERE NroId=?");
        $st->execute([$nroId]);
        $v = $st->fetchColumn();
        return $v === false ? null : strtoupper((string)$v);
    }

    /** Estado B en AACabFac = anulada desde "Eliminación de comprobantes" del Litoral (borra CabVenta). */
    private function itemAnulada(array &$item, array $cab, ?array $cv, ?array $relR, ?array $relO): void
    {
        $item['anulada'] = true;
        $this->add($item, 'AACabFac', 0, 'NroId ' . $cab['nro_id'] . ' · Estado ' . $cab['est'] . ' = anulada en Litoral (totales en 0)');
        if ($cv) {
            $this->add($item, 'CabVenta', 1, 'sigue en Bejerman (cve_ID ' . $cv['cve_id'] . ' · Imp ' . $this->fmt($cv['imp']) . '): la anulación no la borró');
        } else {
            $this->add($item, 'CabVenta', 0, 'borrada de Bejerman, correcto para una anulada');
        }
        if ($relR) {
            $idRem = (int)$relR['id_remito'];
            $item['origen'] = 'RT';
            $estRem = $this->estadoAac($idRem);
            $this->add($item, 'Remito', 0, 'Rem ' . $idRem . ($estRem === 'C' ? ' · anulado (Estado C): el stock vuelve con RTD' : ' · Estado ' . ($estRem ?? '?') . ' · Pendiente=' . ($this->pendienteAac($idRem) ?? '?')));
        } elseif ($relO) {
            $item['origen'] = 'OR';
            $this->add($item, 'Orden', 0, 'OR ' . $relO['id_orden'] . ' · Pendiente=' . ($this->pendienteAac((int)$relO['id_orden']) ?? '?'));
        } else {
            $item['origen'] = 'directa';
        }
    }

    private function leerDets(array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $sql = "SELECT Id, RTRIM(ISNULL(CodArt,'')) sku, CAST(ISNULL(Total,0) AS float) total
                FROM AADetFac WHERE Id IN (" . $this->inSql($ids) . ")";
        $list = [];
        foreach ($this->bej->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $rd) {
            $list[] = [
                'id' => (int)$rd['Id'],
                'sku' => trim((string)$rd['sku']),
                'total' => (float)$rd['total'],
            ];
        }
        return $list;
    }

    private function leerCabVentas(array $cabs): array
    {
        $dic = [];
        if (!$cabs) {
            return $dic;
        }
        // Por número (no por fecha): las grabadas hoy con fecha anterior también tienen que encontrar su CabVenta.
        $nums = array_values(array_unique(array_filter(array_map(static fn($c) => preg_replace('/\D/', '', $c['num']), $cabs))));
        if (!$nums) {
            return $dic;
        }
        $sql = "
            SELECT cve_ID, RTRIM(cvetco_Cod) tipo, RTRIM(ISNULL(cve_Letra,'')) letra,
                   RTRIM(cve_CodPvt) pto, RTRIM(cve_Nro) num, RTRIM(cve_CodCli) cli,
                   CAST(ISNULL(cve_ImpMonLoc,0) AS float) imp,
                   CAST(ISNULL(cve_SaldoMonLoc,0) AS float) saldo,
                   RTRIM(ISNULL(cve_NroCAITal,'')) cae,
                   CONVERT(varchar(10), cve_FVtoCAITal, 103) cae_vto,
                   CONVERT(varchar(10), cve_FEmision, 120) femision,
                   ISNULL(cvescv_ID,0) scv_id,
                   RTRIM(ISNULL(cvecvt_Cod,'')) cvt
            FROM CabVenta
            WHERE RTRIM(cvetco_Cod) IN ('FC','FC1')
              AND cve_Nro IN ('" . implode("','", $nums) . "')";
        foreach ($this->bej->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $rd) {
            $k = strtoupper(trim($rd['tipo']) . '|' . trim($rd['pto']) . '|' . trim($rd['num']) . '|' . trim($rd['cli']));
            $dic[$k] = [
                'cve_id' => (int)$rd['cve_ID'],
                'imp' => (float)$rd['imp'],
                'saldo' => (float)$rd['saldo'],
                'cae' => trim((string)$rd['cae']),
                'cae_vto' => trim((string)($rd['cae_vto'] ?? '')),
                'femision' => trim((string)($rd['femision'] ?? '')),
                'scv_id' => (int)$rd['scv_id'],
                'cvt' => trim((string)($rd['cvt'] ?? '')),
            ];
        }
        return $dic;
    }

    private function leerItemVta(array $cveIds): array
    {
        $dic = [];
        if (!$cveIds) {
            return $dic;
        }
        $sql = "SELECT ivecve_ID,
                       CAST(ISNULL(ive_NetoLoc,0)+ISNULL(ive_IInscLoc,0)+ISNULL(ive_INoInscLoc,0)+ISNULL(ive_INoGraLoc,0) AS float) tot
                FROM ItemVta WHERE ivecve_ID IN (" . $this->inSql($cveIds) . ")";
        foreach ($this->bej->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $rd) {
            $dic[(int)$rd['ivecve_ID']][] = (float)$rd['tot'];
        }
        return $dic;
    }

    private function leerDetIva(array $cveIds): array
    {
        $dic = [];
        if (!$cveIds) {
            return $dic;
        }
        $sql = "SELECT divcve_ID,
                       COUNT(*) n,
                       CAST(SUM(ISNULL(div_ImpNeto,0)+ISNULL(div_Imp1,0)+ISNULL(div_Imp2,0)) AS float) tot
                FROM DetIvaVta WHERE divcve_ID IN (" . $this->inSql($cveIds) . ")
                GROUP BY divcve_ID";
        foreach ($this->bej->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $rd) {
            $dic[(int)$rd['divcve_ID']] = ['n' => (int)$rd['n'], 'tot' => (float)$rd['tot']];
        }
        return $dic;
    }

    private function leerRelRem(array $facIds): array
    {
        $dic = [];
        if (!$facIds) {
            return $dic;
        }
        $sql = "SELECT IdFactura, IdRemito FROM AARelRemFc WHERE IdFactura IN (" . $this->inSql($facIds) . ")";
        foreach ($this->bej->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $rd) {
            $dic[(int)$rd['IdFactura']] = ['id_remito' => (int)$rd['IdRemito']];
        }
        return $dic;
    }

    private function leerRelOr(array $facIds): array
    {
        $dic = [];
        if (!$facIds) {
            return $dic;
        }
        $sql = "SELECT IdFactura, IdOrden FROM AARelOrFc WHERE IdFactura IN (" . $this->inSql($facIds) . ")";
        foreach ($this->bej->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $rd) {
            $dic[(int)$rd['IdFactura']] = ['id_orden' => (int)$rd['IdOrden']];
        }
        return $dic;
    }

    private function pendienteAac(int $nroId): ?string
    {
        if ($nroId <= 0) {
            return null;
        }
        $st = $this->bej->prepare("SELECT RTRIM(ISNULL(Pendiente,'N')) p FROM AACabFac WHERE NroId=?");
        $st->execute([$nroId]);
        $v = $st->fetchColumn();
        return $v === false ? null : (string)$v;
    }

    /**
     * NC vinculadas (RelCompVta) a cada FC Ahora Misiones. Devuelve [cve_ID de la FC => [NC...]].
     * 'rep' = cuántos CabVenta NC comparten ese mismo número (Litoral reutilizó numeración en lotes sin CAE).
     */
    private function leerNcAhoraMisiones(array $cveIds): array
    {
        $dic = [];
        if (!$cveIds) {
            return $dic;
        }
        $sql = "
            SELECT r.rcvcve_IDCol1 fc, n.cve_ID, RTRIM(n.cve_Letra) letra, RTRIM(n.cve_CodPvt) pto, RTRIM(n.cve_Nro) num,
                   CONVERT(varchar(10), n.cve_FEmision, 103) fecha,
                   RTRIM(ISNULL(n.cve_NroCAITal,'')) cae, CAST(ABS(ISNULL(n.cve_ImpMonLoc,0)) AS float) imp,
                   (SELECT COUNT(*) FROM CabVenta x
                     WHERE RTRIM(x.cvetco_Cod) = 'NC' AND x.cve_CodPvt = n.cve_CodPvt
                       AND x.cve_Letra = n.cve_Letra AND x.cve_Nro = n.cve_Nro) rep
            FROM RelCompVta r
            JOIN CabVenta n ON n.cve_ID = r.rcvcve_IDCol2 AND RTRIM(n.cvetco_Cod) = 'NC'
            WHERE r.rcvcve_IDCol1 IN (" . $this->inSql($cveIds) . ")
            ORDER BY r.rcvcve_IDCol1, n.cve_ID";
        foreach ($this->bej->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $rd) {
            $dic[(int)$rd['fc']][] = [
                'cve_id' => (int)$rd['cve_ID'],
                'nombre' => 'NC ' . trim((string)$rd['letra']) . ' ' . trim((string)$rd['pto']) . '-' . trim((string)$rd['num']),
                'fecha' => trim((string)$rd['fecha']),
                'cae' => trim((string)$rd['cae']),
                'imp' => (float)$rd['imp'],
                'rep' => (int)$rd['rep'],
            ];
        }
        return $dic;
    }

    /**
     * Día de emisión de la FC. Ahora Misiones (011) solo corresponde de lunes a miércoles.
     *
     * @return array{n:int,nombre:string,habil:bool}
     */
    private function diaAhoraMisiones(string $fecha): array
    {
        $n = (int)(new DateTimeImmutable(substr($fecha, 0, 10)))->format('N');
        $nombres = [1 => 'lunes', 2 => 'martes', 3 => 'miércoles', 4 => 'jueves', 5 => 'viernes', 6 => 'sábado', 7 => 'domingo'];
        return [
            'n' => $n,
            'nombre' => $nombres[$n] ?? '',
            'habil' => in_array($n, self::DIAS_AHORA_MISIONES, true),
        ];
    }

    /**
     * FC con condición AHORA MISIONES (011): debe existir su NC vinculada, con CAE y con número propio.
     * Si la fecha no es lunes, martes o miércoles, se marca aparte: ese día no corresponde emitirla.
     * El monto es solo informativo (habitualmente 10% de la FC, pero a veces tiene otro valor).
     */
    private function controlNcAhoraMisiones(array &$item, array $cab, array $cv, array $ncs, DateTimeImmutable $ahora): void
    {
        $imp = (float)$cv['imp'];
        $habitual = round($imp * self::PCT_AHORA_MISIONES / 100.0, 2);
        $dia = $this->diaAhoraMisiones((string)$cab['fecha']);
        $etiquetas = [];
        $avisos = [];
        $notas = [];
        $espera = false;
        $total = 0.0;
        $lista = [];

        if (!$dia['habil']) {
            $etiquetas[] = 'FUERA DE DÍA';
            $avisos[] = 'Emitida un ' . $dia['nombre'] . '. Ahora Misiones (condición 011) solo se hace de lunes a miércoles.';
        }

        if (trim((string)$cv['cae']) === '' && $cab['tipo'] === 'FC') {
            $etiquetas[] = 'FC SIN CAE';
            $avisos[] = 'La FC no tiene CAE en CabVenta.';
        }

        if (!$ncs) {
            $edad = $ahora->getTimestamp() - strtotime((string)$cab['fecha']);
            if ($edad >= 0 && $edad < self::GRACIA_NC_SEG) {
                $espera = true;
                $avisos[] = 'Recién emitida: todavía no se generó la NC asociada.';
            } else {
                $etiquetas[] = 'SIN NC';
                $avisos[] = 'No tiene NC asociada (se espera una NC B, habitualmente ' . $this->fmt($habitual) .
                    ' = ' . (int)self::PCT_AHORA_MISIONES . '% de la FC).';
            }
        }

        foreach ($ncs as $n) {
            $total += $n['imp'];
            $obs = [];
            if ($n['cae'] === '') {
                $obs[] = 'SIN CAE';
                $avisos[] = $n['nombre'] . ': no tiene CAE (no está autorizada en ARCA).';
                $etiquetas[] = 'NC SIN CAE';
            }
            if ($n['rep'] > 1) {
                $obs[] = 'REPETIDA';
                $avisos[] = $n['nombre'] . ': el número está repetido en ' . $n['rep'] . ' NC (de distintos clientes).';
                $etiquetas[] = 'NC REPETIDA';
            }
            $lista[] = [
                'nombre' => $n['nombre'],
                'cve_id' => $n['cve_id'],
                'fecha' => $n['fecha'],
                'cae' => $n['cae'],
                'imp' => $n['imp'],
                'pct' => $imp > self::TOL ? round(($n['imp'] / $imp) * 100.0, 2) : 0.0,
                'rep' => $n['rep'],
                'obs' => $obs,
            ];
        }
        if ($ncs && abs($total - $habitual) > 0.05) {
            $pct = $imp > self::TOL ? ($total / $imp) * 100.0 : 0.0;
            $notas[] = 'El importe de la NC es el ' . number_format($pct, 2, ',', '') . '% de la FC (habitual ' .
                (int)self::PCT_AHORA_MISIONES . '% = ' . $this->fmt($habitual) . ').';
        }

        $etiquetas = array_values(array_unique($etiquetas));
        if ($etiquetas) {
            $nivel = 'alerta';
            $titulo = implode(' · ', $etiquetas);
        } elseif ($espera) {
            $nivel = 'espera';
            $titulo = 'ESPERANDO NC';
        } else {
            $nivel = 'ok';
            $titulo = 'NC OK';
        }
        $item['am'] = [
            'nivel' => $nivel,
            'titulo' => $titulo,
            'avisos' => $avisos,
            'notas' => $notas,
            'dia' => $dia['nombre'],
            'dia_habil' => $dia['habil'],
            'fc_cae' => trim((string)$cv['cae']),
            'habitual' => $habitual,
            'total_nc' => round($total, 2),
            'ncs' => $lista,
        ];
    }

    /** NC aplicadas a la FC (RelCompVta) que cubren todo su importe: devuelve "NC A 0003-00000586" o null. */
    private function ncQueAnula(int $cveId, float $imp): ?string
    {
        if ($cveId <= 0 || $imp <= self::TOL) {
            return null;
        }
        $st = $this->bej->prepare("
            SELECT RTRIM(n.cve_Letra) letra, RTRIM(n.cve_CodPvt) pto, RTRIM(n.cve_Nro) nro, CAST(ABS(r.rcv_ImpMonLoc) AS float) imp
            FROM RelCompVta r
            JOIN CabVenta n ON n.cve_ID = r.rcvcve_IDCol2
            WHERE r.rcvcve_IDCol1 = ? AND RTRIM(n.cvetco_Cod) = 'NC'");
        $st->execute([$cveId]);
        $tot = 0.0;
        $nombres = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $n) {
            $tot += (float)$n['imp'];
            $nombres[] = 'NC ' . $n['letra'] . ' ' . $n['pto'] . '-' . $n['nro'];
        }
        return ($nombres && $tot >= $imp - self::TOL) ? implode(' + ', array_unique($nombres)) : null;
    }

    private function mapaCaeDuplicados(array $cabVentas): array
    {
        $cnt = [];
        foreach ($cabVentas as $cv) {
            $cae = trim((string)($cv['cae'] ?? ''));
            if ($cae === '') {
                continue;
            }
            $cnt[$cae] = ($cnt[$cae] ?? 0) + 1;
        }
        return $cnt;
    }

    private function mapaDupNatural(array $cabs): array
    {
        $cnt = [];
        foreach ($cabs as $c) {
            $k = $this->claveNatural($c);
            $cnt[$k] = ($cnt[$k] ?? 0) + 1;
        }
        return $cnt;
    }
}

function control_facturas_pdo(): PDO
{
    $dsn = 'sqlsrv:Server=serversql;Database=SBDABSRL;TrustServerCertificate=yes;LoginTimeout=12';
    return new PDO($dsn, 'sa', '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
}

function control_facturas_fecha_larga(?DateTimeInterface $dt = null): string
{
    $dt = $dt ?: new DateTimeImmutable('now');
    $dias = ['Sunday' => 'domingo', 'Monday' => 'lunes', 'Tuesday' => 'martes', 'Wednesday' => 'miércoles',
        'Thursday' => 'jueves', 'Friday' => 'viernes', 'Saturday' => 'sábado'];
    $meses = [1 => 'enero', 2 => 'febrero', 3 => 'marzo', 4 => 'abril', 5 => 'mayo', 6 => 'junio',
        7 => 'julio', 8 => 'agosto', 9 => 'septiembre', 10 => 'octubre', 11 => 'noviembre', 12 => 'diciembre'];
    $d = $dias[$dt->format('l')] ?? $dt->format('l');
    return $d . ' ' . $dt->format('j') . ' de ' . $meses[(int)$dt->format('n')] . ' de ' . $dt->format('Y');
}

function control_facturas_payload(?string $dia = null): array
{
    $motor = new ControlFacturasMotor(control_facturas_pdo());
    $items = $motor->recorrerDia($dia);
    $counts = ['todos' => 0, 'completos' => 0, 'desfase' => 0, 'fecha' => 0, 'incompletos' => 0];
    foreach ($items as $it) {
        $counts['todos']++;
        if ($it['estado'] === 'ok') {
            $counts['completos']++;
        } elseif ($it['estado'] === 'desfase') {
            $counts['desfase']++;
        } elseif ($it['estado'] === 'fecha') {
            $counts['fecha']++;
        } else {
            $counts['incompletos']++;
        }
    }
    return [
        'ok' => true,
        'generated_at' => date('c'),
        'fecha' => date('Y-m-d'),
        'fecha_txt' => control_facturas_fecha_larga(),
        'counts' => $counts,
        'items' => $items,
    ];
}

/**
 * Compara una factura electrónica (AACabFac NroId) contra lo que ARCA tiene registrado.
 */
function control_facturas_arca(int $nroId): array
{
    $pdo = control_facturas_pdo();
    $q = $pdo->prepare("
        SELECT RTRIM(c.Tipo) tipo, RTRIM(ISNULL(c.Letra,'')) letra, RTRIM(c.Pto) pto, RTRIM(c.Num) num,
               RTRIM(c.Cod_Cli) cli, CAST(ISNULL(c.Total,0) AS float) total, CAST(ISNULL(c.dgr,0) AS float) dgr,
               CONVERT(varchar(10), c.Fecha, 120) fecha,
               RTRIM(ISNULL(cl.cli_CUIT,'')) cuit
        FROM AACabFac c
        LEFT JOIN Clientes cl ON RTRIM(cl.cli_Cod) = RTRIM(c.Cod_Cli)
        WHERE c.NroId = ?
    ");
    $q->execute([$nroId]);
    $c = $q->fetch(PDO::FETCH_ASSOC);
    if (!$c) {
        return ['ok' => false, 'error' => 'No existe la factura ' . $nroId];
    }
    if ($c['tipo'] !== 'FC' || (int)$c['pto'] !== 3) {
        return ['ok' => false, 'error' => 'Solo se consultan en ARCA las FC electrónicas del punto 0003'];
    }

    $q = $pdo->prepare("
        SELECT TOP 1 cve_ID, RTRIM(ISNULL(cve_NroCAITal,'')) cae
        FROM CabVenta
        WHERE RTRIM(cvetco_Cod) = ? AND RTRIM(cve_CodPvt) = ? AND RTRIM(cve_Nro) = ? AND RTRIM(cve_CodCli) = ?
    ");
    $q->execute([$c['tipo'], $c['pto'], $c['num'], $c['cli']]);
    $cv = $q->fetch(PDO::FETCH_ASSOC) ?: ['cve_ID' => 0, 'cae' => ''];

    $neto = $iva = $pibb = null;
    if ((int)$cv['cve_ID'] > 0) {
        $q = $pdo->prepare("
            SELECT
              CAST(SUM(CASE WHEN LTRIM(RTRIM(ISNULL(divres_Cod,''))) = '' THEN ISNULL(div_ImpNeto,0) ELSE 0 END) AS float) neto,
              CAST(SUM(CASE WHEN LTRIM(RTRIM(ISNULL(divres_Cod,''))) = '' THEN ISNULL(div_Imp1,0)+ISNULL(div_Imp2,0) ELSE 0 END) AS float) iva,
              CAST(SUM(CASE WHEN RTRIM(divres_Cod) = 'PIBB' THEN ISNULL(div_Imp1,0) ELSE 0 END) AS float) pibb
            FROM DetIvaVta WHERE divcve_ID = ?
        ");
        $q->execute([(int)$cv['cve_ID']]);
        $d = $q->fetch(PDO::FETCH_ASSOC);
        if ($d) {
            $neto = (float)$d['neto'];
            $iva = (float)$d['iva'];
            $pibb = (float)$d['pibb'];
        }
    }

    $a = arca_consultar(arca_tipo_cbte($c['tipo'], $c['letra']), (int)$c['pto'], (int)$c['num']);
    $comp = trim($c['tipo'] . ' ' . $c['letra'] . ' ' . $c['pto'] . '-' . $c['num']);
    if (!$a['encontrado']) {
        return ['ok' => true, 'comprobante' => $comp, 'encontrado' => false, 'error' => $a['error'], 'filas' => []];
    }

    $dgrArca = 0.0;
    foreach ($a['tributos'] as $t) {
        if (stripos($t['desc'], 'D.G.R') !== false || stripos($t['desc'], 'IIBB') !== false || (int)$t['id'] === 2) {
            $dgrArca += $t['importe'];
        }
    }

    $filas = [];
    $mon = static function (string $campo, ?float $nuestro, float $arca, string $origen) use (&$filas) {
        $filas[] = [
            'campo' => $campo,
            'nuestro' => $nuestro === null ? null : round($nuestro, 2),
            'arca' => round($arca, 2),
            'tipo' => 'importe',
            'ok' => $nuestro !== null && abs($nuestro - $arca) <= 0.011,
            'origen' => $origen,
        ];
    };
    $txt = static function (string $campo, string $nuestro, string $arca, bool $ok, string $origen) use (&$filas) {
        $filas[] = ['campo' => $campo, 'nuestro' => $nuestro, 'arca' => $arca, 'tipo' => 'texto', 'ok' => $ok, 'origen' => $origen];
    };

    $txt('CAE', $cv['cae'], $a['cae'], $cv['cae'] !== '' && $cv['cae'] === $a['cae'], 'CabVenta');
    $mon('Total', $c['total'], $a['total'], 'AACabFac');
    $mon('Neto gravado', $neto, $a['neto'], 'DetIvaVta');
    $mon('IVA', $iva, $a['iva'], 'DetIvaVta');
    $mon('DGR (IIBB)', (float)$c['dgr'], $dgrArca, 'AACabFac.dgr');
    if ($pibb !== null && abs($pibb - (float)$c['dgr']) > 0.011) {
        $mon('DGR en DetIvaVta (PIBB)', $pibb, $dgrArca, 'DetIvaVta');
    }
    $cuitN = preg_replace('/\D+/', '', $c['cuit']);
    $docA = preg_replace('/\D+/', '', $a['doc_nro']);
    if ($a['doc_tipo'] === '80' || $a['doc_tipo'] === '86') {
        $txt('CUIT cliente', $cuitN, $docA, $cuitN !== '' && $cuitN === $docA, 'Clientes');
    } else {
        $txt('Documento cliente', $cuitN, $docA, true, 'ARCA doc tipo ' . $a['doc_tipo']);
    }
    $txt('Fecha', $c['fecha'], $a['fecha'], $c['fecha'] === $a['fecha'], 'AACabFac');

    $todoOk = true;
    foreach ($filas as $f) {
        $todoOk = $todoOk && $f['ok'];
    }
    return [
        'ok' => true,
        'comprobante' => $comp,
        'encontrado' => true,
        'coincide' => $todoOk,
        'resultado' => $a['resultado'],
        'cae_vto' => $a['cae_vto'],
        'filas' => $filas,
        'consultado' => date('H:i:s'),
    ];
}

/**
 * Corrige redondeos de ItemVta / DetIvaVta para que neto e IVA cierren con la cabecera
 * (con ARCA si es electrónica pto 0003). Solo una alícuota y diferencias ≤ $1.
 * Cada cambio queda en dbo._bak_ajuste_control_fc (valores antes/después) para poder volver atrás.
 */
function control_facturas_ajustar(int $nroId, string $usuario, bool $aplicar = true): array
{
    $maxDif = 1.00;
    $pdo = control_facturas_pdo();
    $q = $pdo->prepare("
        SELECT RTRIM(Tipo) tipo, RTRIM(ISNULL(Letra,'')) letra, RTRIM(Pto) pto, RTRIM(Num) num, RTRIM(Cod_Cli) cli,
               CAST(ISNULL(Total,0) AS float) total, CAST(ISNULL(Neto,0) AS float) neto,
               CAST(ISNULL(Iva,0) AS float) iva, CAST(ISNULL(dgr,0) AS float) dgr
        FROM AACabFac WHERE NroId = ?
    ");
    $q->execute([$nroId]);
    $c = $q->fetch(PDO::FETCH_ASSOC);
    if (!$c) {
        return ['ok' => false, 'error' => 'No existe la factura ' . $nroId];
    }
    $comp = trim($c['tipo'] . ' ' . $c['letra'] . ' ' . $c['pto'] . '-' . $c['num']);

    $q = $pdo->prepare("
        SELECT cve_ID, CAST(ISNULL(cve_ImpMonLoc,0) AS float) imp
        FROM CabVenta
        WHERE RTRIM(cvetco_Cod) = ? AND RTRIM(cve_CodPvt) = ? AND RTRIM(cve_Nro) = ?
          AND RIGHT('000000' + RTRIM(cve_CodCli), 6) = RIGHT('000000' + ?, 6)
    ");
    $q->execute([$c['tipo'], $c['pto'], $c['num'], $c['cli']]);
    $cvs = $q->fetchAll(PDO::FETCH_ASSOC);
    if (count($cvs) !== 1) {
        return ['ok' => false, 'error' => count($cvs) ? 'Hay más de un CabVenta para ' . $comp : 'No se encontró CabVenta de ' . $comp];
    }
    $cveId = (int)$cvs[0]['cve_ID'];
    $base = round($c['total'] - $c['dgr'], 2);
    if (abs((float)$cvs[0]['imp'] - $c['total']) > 0.011) {
        return ['ok' => false, 'error' => 'CabVenta tiene otro importe que la cabecera; eso no se corrige con este botón'];
    }

    $neto = round($c['neto'], 2);
    $iva = round($c['iva'], 2);
    $fuente = 'AACabFac';
    if ($c['tipo'] === 'FC' && (int)$c['pto'] === 3) {
        $a = arca_consultar(arca_tipo_cbte($c['tipo'], $c['letra']), (int)$c['pto'], (int)$c['num']);
        if (!$a['encontrado']) {
            return ['ok' => false, 'error' => 'ARCA no devolvió el comprobante: ' . ($a['error'] ?? '')];
        }
        $neto = round((float)$a['neto'], 2);
        $iva = round((float)$a['iva'], 2);
        $fuente = 'ARCA';
    }
    $referencia = [
        'fuente' => $fuente,
        'nota' => $fuente === 'ARCA'
            ? 'Electrónica: se toma lo que informó ARCA'
            : $c['tipo'] . ' pto ' . $c['pto'] . ' no se informa a ARCA: se toma la cabecera AACabFac',
        'neto' => $neto, 'iva' => $iva, 'total' => round($c['total'], 2), 'dgr' => round($c['dgr'], 2),
    ];
    if (abs($neto + $iva - $base) > 0.011) {
        return ['ok' => false, 'referencia' => $referencia, 'error' => "Neto + IVA de $fuente (" . number_format($neto + $iva, 2, ',', '.') .
            ') no cierra con el total ' . number_format($base, 2, ',', '.') . '; revisar a mano'];
    }

    $q = $pdo->prepare("
        SELECT ive_NReng reng, CAST(ISNULL(ive_NetoLoc,0) AS float) neto, CAST(ISNULL(ive_IInscLoc,0) AS float) iva,
               CAST(ISNULL(ive_INoInscLoc,0)+ISNULL(ive_INoGraLoc,0) AS float) otros, CAST(ISNULL(ive_TInsc,0) AS float) tasa
        FROM ItemVta WHERE ivecve_ID = ?
    ");
    $q->execute([$cveId]);
    $ives = $q->fetchAll(PDO::FETCH_ASSOC);

    $q = $pdo->prepare("
        SELECT CAST(ISNULL(div_Tasa1,0) AS float) tasa, CAST(ISNULL(div_ImpNeto,0) AS float) neto,
               CAST(ISNULL(div_Imp1,0)+ISNULL(div_Imp2,0) AS float) iva
        FROM DetIvaVta WHERE divcve_ID = ? AND LTRIM(RTRIM(ISNULL(divres_Cod,''))) = ''
    ");
    $q->execute([$cveId]);
    $divs = $q->fetchAll(PDO::FETCH_ASSOC);

    $clave = static fn($t) => sprintf('%.2f', (float)$t);
    $mal = static fn(string $msg) => ['ok' => false, 'referencia' => $referencia, 'error' => $msg];
    $fmt = static fn(float $v) => number_format($v, 2, ',', '.');

    // Objetivo por alícuota. Electrónica: base/IVA de cada AlicIva de ARCA. Si ARCA no cierra contra su propio
    // ImpNeto/ImpIVA (pasa por 1 centavo), el resto va a la alícuota más grande para que cierre con el total.
    $obj = [];
    if ($fuente === 'ARCA' && !empty($a['alicuotas'])) {
        foreach ($a['alicuotas'] as $al) {
            if ($al['tasa'] === null) {
                return $mal('ARCA informó una alícuota desconocida (Id ' . $al['id'] . '); ajuste manual');
            }
            $k = $clave($al['tasa']);
            $obj[$k] = ['neto' => round(($obj[$k]['neto'] ?? 0) + $al['base'], 2), 'iva' => round(($obj[$k]['iva'] ?? 0) + $al['importe'], 2)];
        }
        $rN = round($neto - array_sum(array_column($obj, 'neto')), 2);
        $rI = round($iva - array_sum(array_column($obj, 'iva')), 2);
        if (abs($rN) > 0.021 || abs($rI) > 0.021) {
            return $mal('Las alícuotas de ARCA no cierran con su neto/IVA total; ajuste manual');
        }
        uasort($obj, static fn($x, $y) => abs($y['neto']) <=> abs($x['neto']));
        $kMax = array_key_first($obj);
        $obj[$kMax]['neto'] = round($obj[$kMax]['neto'] + $rN, 2);
        $obj[$kMax]['iva'] = round($obj[$kMax]['iva'] + $rI, 2);
    } else {
        $tasasIve = array_unique(array_map(static fn($r) => $clave($r['tasa']), $ives));
        if (count($tasasIve) > 1) {
            return $mal('Más de una alícuota y sin detalle de ARCA para repartir; ajuste manual');
        }
        $obj[$tasasIve ? reset($tasasIve) : $clave(21)] = ['neto' => $neto, 'iva' => $iva];
    }
    $referencia['alicuotas'] = [];
    foreach ($obj as $k => $o) {
        $referencia['alicuotas'][] = ['tasa' => (float)$k, 'neto' => $o['neto'], 'iva' => $o['iva']];
    }

    $plan = [];
    $planificar = static function (string $tabla, array $filas, bool $porRenglon) use ($obj, $clave, $maxDif, $fmt, &$plan) {
        $grupos = [];
        foreach ($filas as $r) {
            $grupos[$clave($r['tasa'])][] = $r;
        }
        foreach ($grupos as $k => $rs) {
            $sN = round(array_sum(array_column($rs, 'neto')), 2);
            $sI = round(array_sum(array_column($rs, 'iva')), 2);
            if (!isset($obj[$k])) {
                if (abs($sN) < 0.005 && abs($sI) < 0.005) {
                    continue;
                }
                return "$tabla tiene alícuota $k% que no figura en la referencia; ajuste manual";
            }
            $dN = round($obj[$k]['neto'] - $sN, 2);
            $dI = round($obj[$k]['iva'] - $sI, 2);
            if (abs($dN) < 0.005 && abs($dI) < 0.005) {
                continue;
            }
            if (abs($dN) > $maxDif || abs($dI) > $maxDif) {
                return "La diferencia en $tabla alícuota $k% supera $" . $fmt($maxDif) . '; no es redondeo';
            }
            if (!$porRenglon && count($rs) !== 1) {
                return "$tabla tiene más de una fila al $k%; ajuste manual";
            }
            usort($rs, static fn($x, $y) => abs($y['neto']) <=> abs($x['neto']));
            $plan[] = ['tabla' => $tabla, 'reng' => $porRenglon ? (int)$rs[0]['reng'] : null, 'tasa' => (float)$k,
                       'neto' => (float)$rs[0]['neto'], 'iva' => (float)$rs[0]['iva'], 'dN' => $dN, 'dI' => $dI];
        }
        foreach ($obj as $k => $o) {
            if (!isset($grupos[$k]) && (abs($o['neto']) >= 0.005 || abs($o['iva']) >= 0.005)) {
                return "$tabla no tiene la alícuota $k% que figura en la referencia; ajuste manual";
            }
        }
        return null;
    };

    if ($ives) {
        if (array_sum(array_map(static fn($r) => abs((float)$r['otros']), $ives)) > 0.005) {
            return $mal('ItemVta tiene importes no inscriptos / no gravados; ajuste manual');
        }
        if ($err = $planificar('ItemVta', $ives, true)) {
            return $mal($err);
        }
    }
    if ($c['tipo'] !== 'FC1' && $divs) {
        if ($err = $planificar('DetIvaVta', $divs, false)) {
            return $mal($err);
        }
    }
    if (!$aplicar) {
        return ['ok' => true, 'comprobante' => $comp, 'referencia' => $referencia,
                'plan' => array_map(static fn($p) => [
                    'tabla' => $p['tabla'], 'reng' => $p['reng'], 'tasa' => $p['tasa'],
                    'neto_antes' => round($p['neto'], 2), 'neto_despues' => round($p['neto'] + $p['dN'], 2),
                    'iva_antes' => round($p['iva'], 2), 'iva_despues' => round($p['iva'] + $p['dI'], 2),
                ], $plan)];
    }
    if (!$plan) {
        return ['ok' => true, 'comprobante' => $comp, 'cambios' => [], 'mensaje' => 'No había nada para ajustar'];
    }

    $pdo->exec("
        IF OBJECT_ID('dbo._bak_ajuste_control_fc') IS NULL
        CREATE TABLE dbo._bak_ajuste_control_fc (
            id int IDENTITY PRIMARY KEY, fecha datetime NOT NULL DEFAULT GETDATE(), usuario varchar(30),
            nro_id int, cve_id int, comprobante varchar(40), tabla varchar(20), reng int NULL, fuente varchar(10),
            neto_antes float, iva_antes float, neto_despues float, iva_despues float)
    ");
    $log = $pdo->prepare("
        INSERT INTO dbo._bak_ajuste_control_fc
            (usuario, nro_id, cve_id, comprobante, tabla, reng, fuente, neto_antes, iva_antes, neto_despues, iva_despues)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $upIve = $pdo->prepare("
        UPDATE ItemVta SET ive_NetoLoc = ROUND(ive_NetoLoc + ?, 2), ive_NetoCC = ROUND(ive_NetoCC + ?, 2),
                           ive_IInscLoc = ROUND(ive_IInscLoc + ?, 2), ive_IInscCC = ROUND(ive_IInscCC + ?, 2)
        WHERE ivecve_ID = ? AND ive_NReng = ?
    ");
    $upDiv = $pdo->prepare("
        UPDATE DetIvaVta SET div_ImpNeto = ROUND(div_ImpNeto + ?, 2), div_Imp1 = ROUND(div_Imp1 + ?, 2)
        WHERE divcve_ID = ? AND LTRIM(RTRIM(ISNULL(divres_Cod,''))) = '' AND ROUND(ISNULL(div_Tasa1,0), 2) = ?
    ");

    $cambios = [];
    $pdo->beginTransaction();
    try {
        foreach ($plan as $p) {
            if ($p['tabla'] === 'ItemVta') {
                $upIve->execute([$p['dN'], $p['dN'], $p['dI'], $p['dI'], $cveId, $p['reng']]);
                $n = $upIve->rowCount();
            } else {
                $upDiv->execute([$p['dN'], $p['dI'], $cveId, $p['tasa']]);
                $n = $upDiv->rowCount();
            }
            if ($n !== 1) {
                throw new RuntimeException($p['tabla'] . ': se esperaba 1 fila y se tocaron ' . $n);
            }
            $log->execute([$usuario, $nroId, $cveId, $comp, $p['tabla'] . ' ' . $p['tasa'] . '%', $p['reng'], $fuente,
                           $p['neto'], $p['iva'], round($p['neto'] + $p['dN'], 2), round($p['iva'] + $p['dI'], 2)]);
            $cambios[] = $p['tabla'] . ' ' . $p['tasa'] . '%' . ($p['reng'] ? ' renglón ' . $p['reng'] : '') .
                ': neto ' . sprintf('%+.2f', $p['dN']) . ' · IVA ' . sprintf('%+.2f', $p['dI']);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        return ['ok' => false, 'error' => 'No se grabó nada: ' . $e->getMessage()];
    }

    return ['ok' => true, 'comprobante' => $comp, 'fuente' => $fuente, 'cambios' => $cambios,
            'mensaje' => 'Ajustado contra ' . $fuente . ' (neto ' . number_format($neto, 2, ',', '.') .
                         ' · IVA ' . number_format($iva, 2, ',', '.') . ')'];
}
