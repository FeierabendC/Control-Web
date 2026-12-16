<?php
/**
 * Análisis de operaciones de ventas (resumido), como el informe de Bejerman.
 * SBDABSRL · CabVenta + ItemVta (neto) + DetIvaVta (IVA de la DDJJ).
 *
 * Noviembre 2026, control:
 *   Neto general 254.874.163,59
 *   IVA general  43.256.668,67  (el papel da 43.256.668,95: Bejerman redondea al agrupar)
 *   Artículos + Servicio técnico = general, en neto y en IVA.
 */
if (!defined('LIBRO_IVA_BEJERMAN')) {
    define('LIBRO_IVA_BEJERMAN', 1);
}

function libiva_pdo(): PDO
{
    /** @var PDO $conn */
    $conn = require __DIR__ . '/conexionQr.php';
    return $conn;
}

function libiva_h($s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function libiva_money($n): string
{
    return number_format((float)$n, 2, ',', '.');
}

function libiva_fecha_larga(?DateTimeInterface $d = null): string
{
    $d = $d ?: new DateTimeImmutable('now');
    $dias = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];
    $meses = [1 => 'enero', 2 => 'febrero', 3 => 'marzo', 4 => 'abril', 5 => 'mayo', 6 => 'junio',
        7 => 'julio', 8 => 'agosto', 9 => 'septiembre', 10 => 'octubre', 11 => 'noviembre', 12 => 'diciembre'];
    return $dias[(int)$d->format('w')] . ', ' . (int)$d->format('j') . ' de '
        . $meses[(int)$d->format('n')] . ' de ' . $d->format('Y');
}

function libiva_mes_nombre(int $mes): string
{
    $meses = [1 => 'enero', 2 => 'febrero', 3 => 'marzo', 4 => 'abril', 5 => 'mayo', 6 => 'junio',
        7 => 'julio', 8 => 'agosto', 9 => 'septiembre', 10 => 'octubre', 11 => 'noviembre', 12 => 'diciembre'];
    return $meses[$mes] ?? (string)$mes;
}

/** @return array{mes:int,anio:int,desde:string,hasta:string,periodo:string} */
function libiva_periodo(int $mes, int $anio): array
{
    if ($mes < 1 || $mes > 12) {
        throw new InvalidArgumentException('Mes inválido.');
    }
    if ($anio < 2000 || $anio > 2100) {
        throw new InvalidArgumentException('Año fuera de rango.');
    }
    $desde = sprintf('%04d-%02d-01', $anio, $mes);
    $hasta = (new DateTimeImmutable($desde))->modify('+1 month')->format('Y-m-d');
    return [
        'mes' => $mes,
        'anio' => $anio,
        'desde' => $desde,
        'hasta' => $hasta,
        'periodo' => sprintf('%02d/%04d', $mes, $anio),
    ];
}

function libiva_cents($n): int
{
    if (is_string($n) && preg_match('/^(-?)(\d+)(?:\.(\d+))?/', trim($n), $m)) {
        $sign = $m[1] === '-' ? -1 : 1;
        $dec = substr(($m[3] ?? '') . '00', 0, 2);
        $c = ((int)$m[2]) * 100 + (int)$dec;
        $rest = substr($m[3] ?? '', 2, 1);
        if ($rest !== '' && $rest >= '5') {
            $c++;
        }
        return $sign * $c;
    }
    return (int)round(((float)$n) * 100);
}

function libiva_pesos(int $cents): float
{
    return $cents / 100;
}

/**
 * Reparte un importe (en centavos) en proporción a pesos positivos.
 * La parte más grande absorbe el redondeo, para que la suma cierre exacto.
 * @param array<string,int> $pesos
 * @return array<string,int>
 */
function libiva_repartir(int $importe, array $pesos): array
{
    $abs = [];
    foreach ($pesos as $k => $w) {
        $a = abs((int)$w);
        if ($a > 0) {
            $abs[$k] = $a;
        }
    }
    if (!$abs) {
        return [];
    }
    arsort($abs);
    $sum = array_sum($abs);
    $out = [];
    $acc = 0;
    $primero = null;
    foreach ($abs as $k => $a) {
        if ($primero === null) {
            $primero = $k;
            continue;
        }
        $c = (int)round($importe * ($a / $sum));
        $out[$k] = $c;
        $acc += $c;
    }
    $out[$primero] = $importe - $acc;
    return $out;
}

/** Comparación de texto como SQL Server (no distingue mayúsculas). Un código entra en un solo corte. */
function libiva_sql_corte(): string
{
    $q = static function (string $s): string {
        return "N'" . str_replace("'", "''", $s) . "'";
    };
    $rango = static function (string $a, string $b) use ($q): string {
        return '(RTRIM(i.iveart_CodGen) >= ' . $q($a) . ' AND RTRIM(i.iveart_CodGen) <= ' . $q($b) . ')';
    };
    $in = static function (array $cods) use ($q): string {
        return 'RTRIM(i.iveart_CodGen) IN (' . implode(',', array_map($q, $cods)) . ')';
    };
    $serv = $in([
        'JV', 'S20-SF', '101AA', 'S100', '1203', '1205', '1206', '1207', '1208',
        '1515', '151501', '151502', '15151', '151515', '15151515', '15151515017', '15151515018',
        '15152', '99', 'BEJECURSO', 'LITORAL', 'LITORALX',
    ]) . ' OR ' . implode(' OR ', [
        $rango('S101', 'S106'),
        $rango('S107', 'S130'),
        $rango('S200', 'S209'),
        $rango('S210', 'S233'),
        $rango('S300', 'S324'),
        $rango('S400', 'S488'),
    ]);
    $prod = $in(['S209D5', '#500']) . ' OR ' . implode(' OR ', [
        $rango('0001901AMM248', '1201442A000'),
        $rango('120MM BULK', '15-FB2063DX'),
        $rango('15827', '987408575172'),
        $rango('99140', 'BEBSOP02'),
        $rango('BEL662437B', 'LIMPIADORPANT'),
        $rango('LKSP-1005', 'S-245'),
        $rango('S143 SP', 'S147-SP'),
        $rango('S24AG30ANL', 'S27AG30ANL'),
        $rango('S32AG32ANL', 'S3SSDA240'),
        $rango('S5506ma-ws76', 'ZX750-GZ'),
    ]);
    return "CASE WHEN ($serv) THEN 'S' WHEN RTRIM(i.iveart_CodGen) IN (N'101AA', N'JV') THEN 'X' WHEN ($prod) THEN 'P' ELSE 'X' END";
}

function libiva_tipos_sql(): string
{
    return "RTRIM(c.cvetco_Cod) IN ('FC','NC','ND','FCA','NCA','NDA')";
}

/**
 * @return array{
 *   periodo:array,vistas:array,sin_corte:array,control:array,comprobantes:int
 * }
 */
function libiva_consultar(PDO $cn, int $mes, int $anio): array
{
    $p = libiva_periodo($mes, $anio);
    $corte = libiva_sql_corte();
    $tipos = libiva_tipos_sql();
    $universo = "EXISTS (SELECT 1 FROM DetIvaVta d WHERE d.divcve_ID = c.cve_ID"
        . " AND d.div_FDDJJ >= ? AND d.div_FDDJJ < ? AND NULLIF(RTRIM(d.divres_Cod), '') IS NULL)";

    $sqlItems = "SELECT i.ivecve_ID id, RTRIM(c.cvesiv_Cod) siv, CAST(i.ive_TInsc AS decimal(8,2)) tasa,"
        . " RTRIM(i.iveart_CodGen) cod, $corte corte, CAST(SUM(i.ive_NetoLoc) AS decimal(18,2)) neto"
        . " FROM ItemVta i JOIN CabVenta c ON c.cve_ID = i.ivecve_ID"
        . " WHERE $tipos AND $universo"
        . " GROUP BY i.ivecve_ID, RTRIM(c.cvesiv_Cod), CAST(i.ive_TInsc AS decimal(8,2)), RTRIM(i.iveart_CodGen), $corte";

    $st = $cn->prepare($sqlItems);
    $st->execute([$p['desde'], $p['hasta']]);
    $items = $st->fetchAll();

    $sqlIva = "SELECT d.divcve_ID id, RTRIM(c.cvesiv_Cod) siv, CAST(d.div_Tasa1 AS decimal(8,2)) tasa,"
        . " CAST(SUM(d.div_Imp1) AS decimal(18,2)) iva"
        . " FROM DetIvaVta d JOIN CabVenta c ON c.cve_ID = d.divcve_ID"
        . " WHERE $tipos AND d.div_FDDJJ >= ? AND d.div_FDDJJ < ? AND NULLIF(RTRIM(d.divres_Cod), '') IS NULL"
        . " GROUP BY d.divcve_ID, RTRIM(c.cvesiv_Cod), CAST(d.div_Tasa1 AS decimal(8,2))";
    $st = $cn->prepare($sqlIva);
    $st->execute([$p['desde'], $p['hasta']]);
    $ivas = $st->fetchAll();

    $porComp = [];
    $netoCod = [];
    foreach ($items as $r) {
        $id = (int)$r['id'];
        $tasa = libiva_tasa_key($r['tasa']);
        $corte = $r['corte'] === 'S' || $r['corte'] === 'P' ? $r['corte'] : 'X';
        $neto = libiva_cents($r['neto']);
        $siv = trim((string)$r['siv']);
        if (!isset($porComp[$id])) {
            $porComp[$id] = ['siv' => $siv, 'netos' => [], 'cortes' => []];
        }
        $porComp[$id]['netos'][$tasa][$corte] = ($porComp[$id]['netos'][$tasa][$corte] ?? 0) + $neto;
        $porComp[$id]['cortes'][$corte] = true;
        $cod = trim((string)$r['cod']);
        if ($cod === '') {
            $cod = '(sin código)';
        }
        if ($corte === 'X') {
            $netoCod[$cod] = ($netoCod[$cod] ?? 0) + $neto;
        }
    }

    $ivaComp = [];
    foreach ($ivas as $r) {
        $id = (int)$r['id'];
        $tasa = libiva_tasa_key($r['tasa']);
        $ivaComp[$id][$tasa] = ($ivaComp[$id][$tasa] ?? 0) + libiva_cents($r['iva']);
        if (!isset($porComp[$id])) {
            $porComp[$id] = ['siv' => trim((string)$r['siv']), 'netos' => [], 'cortes' => []];
        }
    }

    $vistas = [
        'general' => libiva_vista_vacia(),
        'articulos' => libiva_vista_vacia(),
        'servicios' => libiva_vista_vacia(),
    ];
    $mapCorte = ['P' => 'articulos', 'S' => 'servicios', 'X' => null];

    foreach ($porComp as $id => $comp) {
        $siv = $comp['siv'];
        foreach ($comp['netos'] as $tasa => $porCorte) {
            foreach ($porCorte as $corte => $neto) {
                libiva_sumar($vistas['general'], $siv, $tasa, $neto, 0);
                $dest = $mapCorte[$corte] ?? null;
                if ($dest) {
                    libiva_sumar($vistas[$dest], $siv, $tasa, $neto, 0);
                } else {
                    libiva_sumar_extra($vistas, $neto, 0);
                }
            }
        }
        $cortes = array_keys($comp['cortes']);
        foreach ($ivaComp[$id] ?? [] as $tasa => $imp) {
            if (!$cortes) {
                libiva_sumar($vistas['general'], $siv, $tasa, 0, $imp);
                libiva_sumar_extra($vistas, 0, $imp);
                continue;
            }
            if (count($cortes) === 1) {
                $partes = [$cortes[0] => $imp];
            } else {
                $pesos = $comp['netos'][$tasa] ?? [];
                $partes = libiva_repartir($imp, $pesos);
                if (!$partes) {
                    $todos = [];
                    foreach ($comp['netos'] as $porCorte) {
                        foreach ($porCorte as $corte => $neto) {
                            $todos[$corte] = ($todos[$corte] ?? 0) + $neto;
                        }
                    }
                    $partes = libiva_repartir($imp, $todos);
                }
                if (!$partes) {
                    $partes = [$cortes[0] => $imp];
                }
            }
            libiva_sumar($vistas['general'], $siv, $tasa, 0, $imp);
            foreach ($partes as $corte => $cents) {
                $dest = $mapCorte[$corte] ?? null;
                if ($dest) {
                    libiva_sumar($vistas[$dest], $siv, $tasa, 0, $cents);
                } else {
                    libiva_sumar_extra($vistas, 0, $cents);
                }
            }
        }
    }

    $sinArts = [];
    foreach ($netoCod as $cod => $neto) {
        if ($neto === 0) {
            continue;
        }
        $sinArts[] = ['cod' => $cod, 'neto' => libiva_pesos($neto)];
    }
    usort($sinArts, static function ($a, $b) {
        return strcmp($a['cod'], $b['cod']);
    });

    $armadas = [];
    foreach (['general' => 'General', 'articulos' => 'Artículos', 'servicios' => 'Servicio técnico'] as $k => $tit) {
        $armadas[$k] = libiva_armar_vista($vistas[$k], $tit);
    }

    $netoPartes = $armadas['articulos']['neto_cents'] + $armadas['servicios']['neto_cents'] + $vistas['general']['extra_neto'];
    $ivaPartes = $armadas['articulos']['iva_cents'] + $armadas['servicios']['iva_cents'] + $vistas['general']['extra_iva'];
    $netoDif = $netoPartes - $armadas['general']['neto_cents'];
    $ivaDif = $ivaPartes - $armadas['general']['iva_cents'];

    return [
        'periodo' => $p,
        'vistas' => $armadas,
        'sin_corte' => [
            'neto' => libiva_pesos($vistas['general']['extra_neto']),
            'iva' => libiva_pesos($vistas['general']['extra_iva']),
            'articulos' => $sinArts,
        ],
        'control' => [
            'neto_ok' => abs($netoDif) <= 1,
            'iva_ok' => abs($ivaDif) <= 1,
            'neto_dif' => libiva_pesos($netoDif),
            'iva_dif' => libiva_pesos($ivaDif),
        ],
        'comprobantes' => count($porComp),
    ];
}

function libiva_tasa_key($tasa): string
{
    if ($tasa === null || $tasa === '') {
        return '0';
    }
    return number_format((float)$tasa, 2, '.', '');
}

function libiva_vista_vacia(): array
{
    return ['celdas' => [], 'extra_neto' => 0, 'extra_iva' => 0];
}

function libiva_siv_key(string $siv): string
{
    return 's' . $siv;
}

function libiva_sumar(array &$vista, string $siv, string $tasa, int $neto, int $iva): void
{
    $k = libiva_siv_key($siv);
    if (!isset($vista['celdas'][$tasa][$k])) {
        $vista['celdas'][$tasa][$k] = ['siv' => $siv, 'neto' => 0, 'iva' => 0];
    }
    $vista['celdas'][$tasa][$k]['neto'] += $neto;
    $vista['celdas'][$tasa][$k]['iva'] += $iva;
}

function libiva_sumar_extra(array &$vistas, int $neto, int $iva): void
{
    $vistas['general']['extra_neto'] += $neto;
    $vistas['general']['extra_iva'] += $iva;
}

function libiva_armar_vista(array $vista, string $titulo): array
{
    $nombres = [
        '1' => 'Inscripto',
        '3' => 'Consumidor Final',
        '5' => 'Exento',
        '6' => 'Responsable Monotributo',
    ];
    $tasas = array_keys($vista['celdas']);
    usort($tasas, static function ($a, $b) {
        return ((float)$a <=> (float)$b);
    });
    $bloques = [];
    $neto = 0;
    $iva = 0;
    foreach ($tasas as $tasa) {
        $sives = $vista['celdas'][$tasa];
        $orden = ['s1', 's3', 's5', 's6'];
        foreach (array_keys($sives) as $k) {
            if (!in_array($k, $orden, true)) {
                $orden[] = $k;
            }
        }
        $filas = [];
        $tn = 0;
        $ti = 0;
        foreach ($orden as $k) {
            $c = $sives[$k] ?? ['siv' => substr($k, 1), 'neto' => 0, 'iva' => 0];
            $siv = (string)$c['siv'];
            if (!isset($nombres[$siv]) && $c['neto'] === 0 && $c['iva'] === 0) {
                continue;
            }
            $filas[] = [
                'siv' => $siv,
                'nombre' => $nombres[$siv] ?? ('Situación ' . $siv),
                'neto' => libiva_pesos($c['neto']),
                'iva' => libiva_pesos($c['iva']),
            ];
            $tn += $c['neto'];
            $ti += $c['iva'];
        }
        if ($tn === 0 && $ti === 0) {
            continue;
        }
        $bloques[] = [
            'tasa' => (float)$tasa,
            'tasa_txt' => number_format((float)$tasa, 2, ',', '.'),
            'filas' => $filas,
            'neto' => libiva_pesos($tn),
            'iva' => libiva_pesos($ti),
        ];
        $neto += $tn;
        $iva += $ti;
    }
    return [
        'titulo' => $titulo,
        'bloques' => $bloques,
        'neto' => libiva_pesos($neto),
        'iva' => libiva_pesos($iva),
        'neto_cents' => $neto,
        'iva_cents' => $iva,
    ];
}
