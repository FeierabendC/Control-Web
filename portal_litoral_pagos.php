<?php
/**
 * Control interno de pagos Litoral (chicas de seguimiento).
 * Deuda, sujeto a corte, envío WhatsApp/correo. Sin cobro. Base serversql.
 */
date_default_timezone_set('America/Argentina/Buenos_Aires');
require_once __DIR__ . '/menu_sistema_auth.inc.php';
require_once __DIR__ . '/portal_litoral_filtro.php';
require_once __DIR__ . '/portal_litoral_nav.inc.php';
require_once __DIR__ . '/portal_litoral_aviso.php';

$esSuggest = isset($_GET['suggest']);
menu_sistema_require('litoral', $esSuggest);

if ($esSuggest) {
    try {
        /** @var PDO $connSug */
        $connSug = require __DIR__ . '/conexionQr.php';
        portal_salida_suggest($connSug, portal_sql_es_abono());
    } catch (Throwable $e) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'items' => []], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

header('Content-Type: text/html; charset=utf-8');

function h($s) {
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function money_ar($n) {
    return '$ ' . number_format((float)$n, 2, ',', '.');
}

function normalize_codes($raw) {
    $raw = trim((string)$raw);
    $digits = preg_replace('/\D+/', '', $raw);
    if ($digits === '') {
        return [null, null, null];
    }
    $sinCeros = ltrim($digits, '0');
    if ($sinCeros === '') {
        $sinCeros = '0';
    }
    $pad6 = str_pad($sinCeros, 6, '0', STR_PAD_LEFT);
    return [$digits, $sinCeros, $pad6];
}

function period_from_detalle($detalle) {
    $d = mb_strtoupper(trim((string)$detalle), 'UTF-8');
    if (preg_match('/\b(ENERO|FEBRERO|MARZO|ABRIL|MAYO|JUNIO|JULIO|AGOSTO|SEPTIEMBRE|OCTUBRE|NOVIEMBRE|DICIEMBRE)(?:\s*\/\s*(ENERO|FEBRERO|MARZO|ABRIL|MAYO|JUNIO|JULIO|AGOSTO|SEPTIEMBRE|OCTUBRE|NOVIEMBRE|DICIEMBRE))?\b/u', $d, $m)) {
        return isset($m[2]) && $m[2] !== '' ? ($m[1] . '/' . $m[2]) : $m[1];
    }
    return null;
}

function estado_label($saldo, $total) {
    $saldo = (float)$saldo;
    $total = (float)$total;
    if ($saldo <= 0.009) {
        return ['Pagado', 'ok'];
    }
    if ($saldo + 0.009 < $total) {
        return ['Pago parcial', 'warn'];
    }
    return ['Debe', 'due'];
}

function pdf_exists($tipo, $letra, $pto, $num) {
    // FC1 (efectivo) no tiene PDF asociado en DATOSSQL
    if (strtoupper((string)$tipo) === 'FC1') {
        return false;
    }
    if ($letra === '' || $pto === '' || $num === '') {
        return false;
    }
    $fileName = $tipo . $letra . $pto . $num . '.PDF';
    $dirs = [
        'D:\\DATOSSQL\\Reportes\\BSRL\\Facturas',
        'D:\\DatosSQL111\\Reportes\\BSRL\\Facturas',
    ];
    foreach ($dirs as $dir) {
        if (is_file($dir . DIRECTORY_SEPARATOR . $fileName)) {
            return true;
        }
    }
    return false;
}

function pdf_url($cli, $tipo, $letra, $pto, $num) {
    return 'portal_litoral_pdf.php?' . http_build_query([
        'cli' => $cli,
        'tipo' => $tipo,
        'letra' => $letra,
        'pto' => $pto,
        'num' => $num,
    ]);
}

function pdf_btn_html($url) {
    if (!$url) {
        return '<span class="pdf-miss" title="Sin PDF">—</span>';
    }
    return '<a class="pdf-btn" href="' . h($url) . '" target="_blank" rel="noopener" title="Ver PDF" aria-label="Ver PDF">'
        . '<svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">'
        . '<path d="M14 2H7a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/>'
        . '<path d="M14 2v6h6"/>'
        . '<path d="M8 13h8M8 17h5"/>'
        . '</svg></a>';
}

function acc_btns_html($cli, array $r) {
    $html = '<div class="acc-btns">';
    $html .= pdf_btn_html($r['pdf_url'] ?? null);
    $html .= '</div>';
    return $html;
}

function public_base_url() {
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    // Si consultan en local, igual mandar links públicos por WhatsApp
    if ($host === '' || preg_match('/^(localhost|127\.0\.0\.1)(:\d+)?$/i', $host)) {
        return 'https://mpbarrios.ngrok.dev';
    }
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || ((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    return ($https ? 'https' : 'http') . '://' . $host;
}

/** Normaliza teléfono AR para wa.me (solo dígitos con código país 54). */
function wa_phone_ar($tel) {
    $d = preg_replace('/\D+/', '', (string)$tel);
    if ($d === '' || strlen($d) < 8) {
        return null;
    }
    if (str_starts_with($d, '549')) {
        return $d;
    }
    if (str_starts_with($d, '54')) {
        return $d;
    }
    $d = ltrim($d, '0');
    // móviles viejos 15XXXXXXXX → sacar 15
    if (strlen($d) >= 10 && substr($d, 2, 2) === '15') {
        $d = substr($d, 0, 2) . substr($d, 4);
    } elseif (str_starts_with($d, '15') && strlen($d) >= 10) {
        $d = substr($d, 2);
    }
    return '54' . $d;
}

function build_wa_debt_url(array $cliente, array $abiertos, $saldoTotal) {
    $phone = wa_phone_ar($cliente['Telefono'] ?? '');
    if ($phone === null) {
        return null;
    }
    $base = public_base_url();
    $nombre = rtrim((string)$cliente['RazonSocial'], " ,.;");
    $lines = [];
    $lines[] = "Hola {$nombre}, te compartimos el estado de tu cuenta *Litoral*:";
    $lines[] = "";
    if ($saldoTotal > 0.009) {
        $lines[] = "Saldo adeudado: *" . money_ar($saldoTotal) . "*";
        $lines[] = "";
        $lines[] = "Comprobantes pendientes:";
        foreach ($abiertos as $r) {
            $fac = trim($r['tipo'] . ' ' . $r['letra'] . ' ' . $r['factura']);
            $lines[] = "• {$r['periodo']} | {$fac} | " . money_ar($r['saldo']);
            if (!empty($r['pdf_url'])) {
                $lines[] = "  PDF: {$base}/" . ltrim($r['pdf_url'], '/');
            }
        }
    } else {
        $lines[] = "Según nuestros registros, *estás al día*. No tenés deuda pendiente de Litoral.";
    }
    $lines[] = "";
    $lines[] = "Barrios Computación";
    $text = implode("\n", $lines);
    return 'https://wa.me/' . $phone . '?text=' . rawurlencode($text);
}

function portal_wa_web_url($phone, $nombre, $cli, $deuda, $periodo = null, array $facturas = [])
{
    $base = public_base_url();
    $link = $base . '/portal_litoral.php?' . http_build_query(['cli' => $cli]);
    $mes = portal_aviso_titulo_periodo($periodo);
    $nombre = rtrim((string)$nombre, " ,.;");
    $lines = [
        "Buenas tardes, estimado cliente {$nombre}, le informamos de nuestra nueva forma de poder descargar y pagar sus facturas. La factura del abono del Litoral de " . mb_convert_case($mes, MB_CASE_TITLE, 'UTF-8'),
        '',
        'Saldo: *' . money_ar($deuda) . '*',
    ];
    if ($facturas) {
        $lines[] = '';
        $lines[] = count($facturas) === 1 ? 'Factura:' : 'Facturas:';
        foreach ($facturas as $f) {
            $fac = trim(($f['tipo'] ?? '') . ' ' . ($f['letra'] ?? '') . ' ' . ($f['pto'] ?? '') . '-' . (ltrim((string)($f['num'] ?? ''), '0') ?: (string)($f['num'] ?? '')));
            $fac = preg_replace('/\s+/', ' ', $fac);
            $lines[] = '• ' . $fac;
            if (!empty($f['pdf_url'])) {
                $lines[] = $base . '/' . ltrim((string)$f['pdf_url'], '/');
            }
        }
    }
    $lines[] = '';
    $lines[] = 'Consultá y pagá acá:';
    $lines[] = $link;
    $lines[] = '';
    $lines[] = '*Barrios Computación*';
    return 'https://web.whatsapp.com/send?phone=' . $phone . '&text=' . rawurlencode(implode("\n", $lines));
}

function portal_resumen_pagos(PDO $conn)
{
    $conn->setAttribute(PDO::SQLSRV_ATTR_QUERY_TIMEOUT, 20);
    $st = $conn->query("
        SELECT
            RTRIM(cli.cli_Cod) AS cli,
            MAX(RTRIM(cli.cli_RazSoc)) AS razon,
            CAST(SUM(CAST(ISNULL(v.cve_SaldoMonLoc, c.Total) AS decimal(18,2))) AS decimal(18,2)) AS deuda,
            COUNT(DISTINCT RTRIM(c.Tipo) + '|' + RTRIM(c.Pto) + '|' + RTRIM(c.Num)) AS n_fac_abiertas,
            MAX(RTRIM(ISNULL(cli.cli_Tel,''))) AS tel,
            MAX(RTRIM(ISNULL(cli.cli_EMail,''))) AS email
        FROM AACabFac c
        INNER JOIN AADetFac d ON d.Id = c.NroId
        INNER JOIN Clientes cli ON " . portal_sql_mismo_cli('cli.cli_Cod', 'c.Cod_Cli') . "
        LEFT JOIN CabVenta v
            ON RTRIM(v.cvetco_Cod) = RTRIM(c.Tipo)
           AND RTRIM(v.cve_CodPvt) = RTRIM(c.Pto)
           AND RTRIM(v.cve_Nro) = RTRIM(c.Num)
           AND " . portal_sql_mismo_cli('v.cve_CodCli', 'c.Cod_Cli') . "
           AND ISNULL(v.cve_Anulado, 0) = 0
        WHERE " . portal_sql_es_abono() . "
          AND RTRIM(c.Tipo) IN ('FC', 'FC1')
          AND ISNULL(v.cve_SaldoMonLoc, c.Total) > 0.009
        GROUP BY RTRIM(cli.cli_Cod)
    ");
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $out = [
        'n_deuda' => 0,
        'total' => 0.0,
        'n_vencidos' => 0,
        'n_sin_aviso' => 0,
        'avisar' => [],
        'completar' => [],
    ];
    foreach ($rows as $r) {
        $deuda = (float)$r['deuda'];
        if ($deuda <= 0.009) {
            continue;
        }
        $out['n_deuda']++;
        $out['total'] += $deuda;
        $telOk = wa_phone_ar($r['tel'] ?? '') !== null;
        $mailOk = trim((string)$r['email']) !== '' && filter_var(trim((string)$r['email']), FILTER_VALIDATE_EMAIL);
        $sujetoCorte = ((int)$r['n_fac_abiertas'] >= 2);
        if ($sujetoCorte) {
            $out['n_vencidos']++;
        }
        if (!$telOk && !$mailOk) {
            $out['n_sin_aviso']++;
        }
        $item = [
            'cli' => $r['cli'],
            'razon' => $r['razon'],
            'deuda' => $deuda,
            'vencido' => $sujetoCorte,
            'tel_ok' => $telOk,
            'mail_ok' => $mailOk,
            'tel' => $r['tel'] ?? '',
        ];
        if (!$telOk || !$mailOk) {
            $out['completar'][] = $item;
        }
        if ($telOk || $mailOk) {
            $out['avisar'][] = $item;
        }
    }
    $sortDeuda = static function ($a, $b) {
        return $b['deuda'] <=> $a['deuda'];
    };
    usort($out['avisar'], $sortDeuda);
    usort($out['completar'], $sortDeuda);
    $out['avisar'] = array_slice($out['avisar'], 0, 15);
    $out['completar'] = array_slice($out['completar'], 0, 15);
    return $out;
}

/** Últimos recibos online generados por el portal (usuario PORTAL en AACabRec). */
function portal_ultimos_pagos_online(PDO $conn, $limite = 10)
{
    $limite = max(1, min(50, (int)$limite));
    $conn->setAttribute(PDO::SQLSRV_ATTR_QUERY_TIMEOUT, 15);
    $st = $conn->query("
        SELECT TOP {$limite}
            RTRIM(r.Cod_cli) AS cli,
            RTRIM(ISNULL(cli.cli_RazSoc, '')) AS razon,
            CONVERT(varchar(19), r.Fecha, 120) AS fecha,
            RTRIM(r.Comprobante) AS rc,
            RTRIM(ISNULL(r.letra, 'X')) AS letra,
            CAST(r.Total AS decimal(18,2)) AS total
        FROM AACabRec r
        LEFT JOIN Clientes cli ON " . portal_sql_mismo_cli('cli.cli_Cod', 'r.Cod_cli') . "
        WHERE RTRIM(ISNULL(r.usuario, '')) = 'PORTAL'
          AND RTRIM(ISNULL(r.tipo, '')) = 'RC'
        ORDER BY r.Fecha DESC, r.NroId DESC
    ");
    $rows = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $ts = !empty($r['fecha']) ? strtotime((string)$r['fecha']) : false;
        $rows[] = [
            'cli' => $r['cli'],
            'razon' => $r['razon'] !== '' ? $r['razon'] : ('Cliente ' . $r['cli']),
            'fecha' => $ts ? date('d/m/Y H:i', $ts) : '—',
            'rc' => 'RC ' . $r['letra'] . ' ' . $r['rc'],
            'total' => (float)$r['total'],
        ];
    }
    return $rows;
}

function portal_campana_mes(PDO $conn, $periodo)
{
    $conn->setAttribute(PDO::SQLSRV_ATTR_QUERY_TIMEOUT, 20);
    $parts = explode('-', (string)$periodo);
    $anio = (int)($parts[0] ?? date('Y'));
    $mes = (int)($parts[1] ?? date('n'));
    $st = $conn->prepare("
        SELECT
            RTRIM(cli.cli_Cod) AS cli,
            MAX(RTRIM(cli.cli_RazSoc)) AS razon,
            MAX(RTRIM(ISNULL(cli.cli_Tel,''))) AS tel,
            RTRIM(c.Tipo) AS tipo,
            MAX(RTRIM(ISNULL(c.Letra,''))) AS letra,
            RTRIM(c.Pto) AS pto,
            RTRIM(c.Num) AS num,
            CAST(SUM(CAST(ISNULL(v.cve_SaldoMonLoc, c.Total) AS decimal(18,2))) AS decimal(18,2)) AS saldo
        FROM AACabFac c
        INNER JOIN Clientes cli ON " . portal_sql_mismo_cli('cli.cli_Cod', 'c.Cod_Cli') . "
        LEFT JOIN CabVenta v
            ON RTRIM(v.cvetco_Cod) = RTRIM(c.Tipo)
           AND RTRIM(v.cve_CodPvt) = RTRIM(c.Pto)
           AND RTRIM(v.cve_Nro) = RTRIM(c.Num)
           AND " . portal_sql_mismo_cli('v.cve_CodCli', 'c.Cod_Cli') . "
           AND ISNULL(v.cve_Anulado, 0) = 0
        WHERE RTRIM(c.Tipo) IN ('FC', 'FC1')
          AND YEAR(c.Fecha) = ?
          AND MONTH(c.Fecha) = ?
          AND ISNULL(v.cve_SaldoMonLoc, c.Total) > 0.009
          AND EXISTS (
              SELECT 1 FROM AADetFac d
              WHERE d.Id = c.NroId
                AND " . portal_sql_es_abono() . "
          )
        GROUP BY RTRIM(cli.cli_Cod), RTRIM(c.Tipo), RTRIM(c.Pto), RTRIM(c.Num)
        HAVING SUM(CAST(ISNULL(v.cve_SaldoMonLoc, c.Total) AS decimal(18,2))) > 0.009
        ORDER BY MAX(RTRIM(cli.cli_RazSoc)), RTRIM(c.Num)
    ");
    $st->execute([$anio, $mes]);
    $porCli = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $cli = trim((string)$r['cli']);
        $deudaFac = (float)$r['saldo'];
        if ($deudaFac <= 0.009) {
            continue;
        }
        if (!isset($porCli[$cli])) {
            if (wa_phone_ar($r['tel'] ?? '') === null) {
                continue;
            }
            $porCli[$cli] = [
                'cli' => $cli,
                'razon' => $r['razon'],
                'deuda' => 0.0,
                'tel' => $r['tel'],
                'facturas' => [],
            ];
        }
        $tipo = (string)$r['tipo'];
        $letra = (string)$r['letra'];
        $pto = (string)$r['pto'];
        $num = (string)$r['num'];
        $pdf = null;
        if (strtoupper($tipo) !== 'FC1') {
            $pdf = pdf_url($cli, $tipo, $letra, $pto, $num);
        }
        $porCli[$cli]['deuda'] += $deudaFac;
        $porCli[$cli]['facturas'][] = [
            'tipo' => $tipo,
            'letra' => $letra,
            'pto' => $pto,
            'num' => $num,
            'saldo' => $deudaFac,
            'pdf_url' => $pdf,
        ];
    }
    return array_values($porCli);
}

/**
 * Clientes Litoral con deuda de abono y sus facturas abiertas.
 * $soloCorte = true → solo los que tienen 2 o más facturas con saldo.
 */
function portal_listado_deuda(PDO $conn, $soloCorte = false)
{
    $conn->setAttribute(PDO::SQLSRV_ATTR_QUERY_TIMEOUT, 25);
    $st = $conn->query("
        SELECT
            RTRIM(cli.cli_Cod) AS cli,
            MAX(RTRIM(cli.cli_RazSoc)) AS razon,
            MAX(RTRIM(ISNULL(cli.cli_Tel,''))) AS tel,
            RTRIM(c.Tipo) AS tipo,
            MAX(RTRIM(ISNULL(c.Letra,''))) AS letra,
            RTRIM(c.Pto) AS pto,
            RTRIM(c.Num) AS num,
            MAX(c.Fecha) AS fecha,
            MAX(RTRIM(ISNULL(d.Detalle,''))) AS detalle,
            CAST(SUM(CAST(ISNULL(v.cve_SaldoMonLoc, c.Total) AS decimal(18,2))) AS decimal(18,2)) AS saldo
        FROM AACabFac c
        INNER JOIN AADetFac d ON d.Id = c.NroId
        INNER JOIN Clientes cli ON " . portal_sql_mismo_cli('cli.cli_Cod', 'c.Cod_Cli') . "
        LEFT JOIN CabVenta v
            ON RTRIM(v.cvetco_Cod) = RTRIM(c.Tipo)
           AND RTRIM(v.cve_CodPvt) = RTRIM(c.Pto)
           AND RTRIM(v.cve_Nro) = RTRIM(c.Num)
           AND " . portal_sql_mismo_cli('v.cve_CodCli', 'c.Cod_Cli') . "
           AND ISNULL(v.cve_Anulado, 0) = 0
        WHERE " . portal_sql_es_abono() . "
          AND RTRIM(c.Tipo) IN ('FC', 'FC1')
          AND ISNULL(v.cve_SaldoMonLoc, c.Total) > 0.009
        GROUP BY RTRIM(cli.cli_Cod), RTRIM(c.Tipo), RTRIM(c.Pto), RTRIM(c.Num)
        HAVING SUM(CAST(ISNULL(v.cve_SaldoMonLoc, c.Total) AS decimal(18,2))) > 0.009
        ORDER BY MAX(RTRIM(cli.cli_RazSoc)), MAX(c.Fecha) DESC, RTRIM(c.Num) DESC
    ");
    $porCli = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $cli = trim((string)$r['cli']);
        $saldo = (float)$r['saldo'];
        if ($saldo <= 0.009) {
            continue;
        }
        if (!isset($porCli[$cli])) {
            $porCli[$cli] = [
                'cli' => $cli,
                'razon' => $r['razon'],
                'tel' => $r['tel'] ?? '',
                'deuda' => 0.0,
                'facturas' => [],
            ];
        }
        $tipo = (string)$r['tipo'];
        $letra = (string)$r['letra'];
        $pto = (string)$r['pto'];
        $num = (string)$r['num'];
        $periodo = period_from_detalle($r['detalle'] ?? '');
        if ($periodo === null && !empty($r['fecha'])) {
            $ts = strtotime((string)$r['fecha']);
            $meses = [1=>'Enero',2=>'Febrero',3=>'Marzo',4=>'Abril',5=>'Mayo',6=>'Junio',7=>'Julio',8=>'Agosto',9=>'Septiembre',10=>'Octubre',11=>'Noviembre',12=>'Diciembre'];
            $periodo = $meses[(int)date('n', $ts)] . ' ' . date('Y', $ts);
        } elseif ($periodo !== null && !empty($r['fecha'])) {
            $periodo .= ' ' . date('Y', strtotime((string)$r['fecha']));
        }
        $pdf = null;
        if (strtoupper($tipo) !== 'FC1' && pdf_exists($tipo, $letra, $pto, $num)) {
            $pdf = pdf_url($cli, $tipo, $letra, $pto, $num);
        }
        $porCli[$cli]['deuda'] += $saldo;
        $porCli[$cli]['facturas'][] = [
            'tipo' => $tipo,
            'letra' => $letra,
            'pto' => $pto,
            'num' => $num,
            'fecha' => !empty($r['fecha']) ? date('d/m/Y', strtotime((string)$r['fecha'])) : '—',
            'periodo' => $periodo ?: '—',
            'saldo' => $saldo,
            'pdf_url' => $pdf,
        ];
    }
    $out = array_values($porCli);
    if ($soloCorte) {
        $out = array_values(array_filter($out, static function ($it) {
            return count($it['facturas']) >= 2;
        }));
    }
    usort($out, static function ($a, $b) {
        return $b['deuda'] <=> $a['deuda'];
    });
    return $out;
}

function portal_listado_activos(PDO $conn)
{
    $conn->setAttribute(PDO::SQLSRV_ATTR_QUERY_TIMEOUT, 25);
    $excel = portal_litoral_abonados_cuit();
    $st = $conn->query("
        SELECT
            RTRIM(cli_Cod) AS cli,
            RTRIM(cli_RazSoc) AS razon,
            RTRIM(ISNULL(cli_Tel,'')) AS tel,
            RTRIM(ISNULL(cli_Loc,'')) AS localidad,
            REPLACE(REPLACE(REPLACE(LTRIM(RTRIM(ISNULL(cli_CUIT,''))), '-', ''), ' ', ''), '.', '') AS cuit,
            UPPER(RTRIM(ISNULL(cli_Activo,''))) AS activo
        FROM Clientes
        WHERE LTRIM(RTRIM(ISNULL(cli_CUIT, ''))) <> ''
    ");
    $candidatosPorCuit = [];
    $codigos = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $key = portal_cuit_excel_de($r['cuit'] ?? '');
        if ($key === null) {
            continue;
        }
        $r['exacto'] = portal_cuit_solo_digitos($r['cuit'] ?? '') === $key;
        $candidatosPorCuit[$key][] = $r;
        $codigos[] = $r['cli'];
    }
    $ultimoPorCli = [];
    if ($codigos) {
        $stU = $conn->query("
            SELECT
                " . portal_sql_cli_pad('c.Cod_Cli') . " AS cli,
                CONVERT(varchar(10), MAX(c.Fecha), 120) AS ultimo
            FROM AACabFac c
            WHERE RTRIM(c.Tipo) IN ('FC', 'FC1')
              AND " . portal_sql_in_codigos($codigos, 'c.Cod_Cli') . "
              AND EXISTS (
                  SELECT 1 FROM AADetFac d
                  WHERE d.Id = c.NroId
                    AND d.Detalle LIKE '%ABONO%'
                    AND " . portal_sql_es_abono() . "
              )
            GROUP BY " . portal_sql_cli_pad('c.Cod_Cli') . "
        ");
        foreach ($stU->fetchAll(PDO::FETCH_ASSOC) as $u) {
            $ultimoPorCli[$u['cli']] = $u['ultimo'];
        }
    }

    // Un mismo abonado puede tener códigos viejos cargados solo con el DNI: gana el CUIT completo,
    // después el que tiene el abono más reciente, después el activo y por último el código más bajo.
    $porCuit = [];
    foreach ($candidatosPorCuit as $key => $lista) {
        usort($lista, static function ($a, $b) use ($ultimoPorCli) {
            if ($a['exacto'] !== $b['exacto']) {
                return $a['exacto'] ? -1 : 1;
            }
            $ua = $ultimoPorCli[$a['cli']] ?? '';
            $ub = $ultimoPorCli[$b['cli']] ?? '';
            if ($ua !== $ub) {
                return strcmp($ub, $ua);
            }
            if (($a['activo'] === 'T') !== ($b['activo'] === 'T')) {
                return $a['activo'] === 'T' ? -1 : 1;
            }
            return strcmp((string)$a['cli'], (string)$b['cli']);
        });
        $porCuit[$key] = $lista[0];
    }

    $out = [];
    foreach ($excel as $cuitExcel) {
        $r = $porCuit[$cuitExcel] ?? null;
        $cli = $r['cli'] ?? '';
        $ultimoRaw = ($cli !== '' && isset($ultimoPorCli[$cli])) ? $ultimoPorCli[$cli] : '';
        $ts = $ultimoRaw !== '' ? strtotime($ultimoRaw) : false;
        $out[] = [
            'cli' => $cli,
            'razon' => $r ? trim((string)$r['razon']) : ('CUIT ' . $cuitExcel),
            'tel' => $r ? trim((string)$r['tel']) : '',
            'localidad' => $r ? trim((string)$r['localidad']) : '',
            'ultimo' => $ts ? date('d/m/Y', $ts) : '—',
        ];
    }
    usort($out, static function ($a, $b) {
        return strcasecmp($a['razon'], $b['razon']);
    });
    return $out;
}

$error = null;
$cliente = null;
$candidatos = [];
$abiertos = [];
$pagados = [];
$saldoTotal = 0.0;
$waUrl = null;
$canEmail = false;
$telOk = false;
$mailOk = false;
$resumen = null;
$pagosOnline = [];
$campana = [];
$listado = [];
$listadoDeuda = [];
$modoAviso = (string)($_GET['aviso'] ?? '') === '1';
$modoListado = (string)($_GET['listado'] ?? '') === '1';
$modoDeuda = strtolower(trim((string)($_GET['deuda'] ?? '')));
if (!in_array($modoDeuda, ['1', 'corte'], true)) {
    $modoDeuda = '';
}
$avisoVer = strtolower(trim((string)($_GET['ver'] ?? 'pendientes')));
if (!in_array($avisoVer, ['pendientes', 'avisados', 'todos'], true)) {
    $avisoVer = 'pendientes';
}
$avisoPeriodo = portal_periodo_aviso();
$avisoMapa = [];
$codigoIngresado = isset($_GET['cli']) ? trim((string)$_GET['cli']) : '';

if ($codigoIngresado !== '') {
    try {
        /** @var PDO $conn */
        $conn = require __DIR__ . '/conexionQr.php';

        if (portal_es_busqueda_nombre($codigoIngresado)) {
            $txt = portal_like_texto($codigoIngresado);
            if (mb_strlen($txt) < 2) {
                $error = 'Escribí al menos 2 letras del nombre.';
            } else {
                $candidatos = portal_clientes_litoral_buscar($conn, $txt, portal_sql_es_abono());
            }
        } else {
            [$cod, $codSin, $codPad] = normalize_codes($codigoIngresado);
            if ($cod === null) {
                $error = 'Ingresá un número de cliente, DNI/CUIT o nombre.';
            } else {
            // Solo clientes Litoral VB6: tienen FC/FC1 con detalle %LITORAL%
            $stCli = $conn->prepare("
                SELECT
                    RTRIM(cli_Cod) AS NumeroCliente,
                    RTRIM(cli_RazSoc) AS RazonSocial,
                    RTRIM(ISNULL(cli_NomFantasia,'')) AS Fantasia,
                    RTRIM(ISNULL(cli_Tel,'')) AS Telefono,
                    RTRIM(ISNULL(cli_EMail,'')) AS Email,
                    RTRIM(ISNULL(cli_CUIT,'')) AS Cuit,
                    RTRIM(ISNULL(cli_Loc,'')) AS Localidad,
                    RTRIM(ISNULL(cli_Direc,'')) AS Direccion,
                    1 AS EsLitoral
                FROM Clientes
                WHERE (
                        RTRIM(cli_Cod) IN (?, ?, ?)
                     OR REPLACE(REPLACE(REPLACE(LTRIM(RTRIM(ISNULL(cli_CUIT,''))), '-', ''), ' ', ''), '.', '') IN (?, ?, ?)
                      )
                  AND EXISTS (
                        SELECT 1
                        FROM AACabFac c
                        INNER JOIN AADetFac d ON d.Id = c.NroId
                        WHERE " . portal_sql_mismo_cli('c.Cod_Cli', 'Clientes.cli_Cod') . "
                          AND " . portal_sql_es_abono() . "
                          AND RTRIM(c.Tipo) IN ('FC', 'FC1')
                      )
                ORDER BY RazonSocial
            ");
            $stCli->execute([$cod, $codSin, $codPad, $cod, $codSin, $codPad]);
            $candidatos = $stCli->fetchAll(PDO::FETCH_ASSOC);
            }
        }

        if ($error) {
            // ya hay mensaje
        } elseif (count($candidatos) === 0) {
            $error = portal_es_busqueda_nombre($codigoIngresado)
                ? 'No encontramos un cliente Litoral con ese nombre.'
                : 'No encontramos un cliente Litoral con ese dato.';
        } elseif (count($candidatos) === 1) {
            $cliente = $candidatos[0];
        }
            // si hay varios, quedan en $candidatos para elegir

            if ($cliente) {
                $cliReal = $cliente['NumeroCliente'];

                // LITORAL por detalle. Anulada solo si NC(s) cubren ~100% del total (no NC parcial).
                $stMov = $conn->prepare("
                    SELECT
                        RTRIM(c.Tipo) AS Tipo,
                        RTRIM(ISNULL(c.Letra,'')) AS Letra,
                        RTRIM(c.Pto) AS Pto,
                        RTRIM(c.Num) AS Factura,
                        c.Fecha,
                        CAST(c.Total AS decimal(18,2)) AS Total,
                        CAST(ISNULL(v.cve_SaldoMonLoc, c.Total) AS decimal(18,2)) AS Saldo,
                        MAX(RTRIM(d.Detalle)) AS Detalle
                    FROM AACabFac c
                    INNER JOIN AADetFac d ON d.Id = c.NroId
                    LEFT JOIN CabVenta v
                        ON RTRIM(v.cvetco_Cod) = RTRIM(c.Tipo)
                       AND RTRIM(v.cve_CodPvt) = RTRIM(c.Pto)
                       AND RTRIM(v.cve_Nro) = RTRIM(c.Num)
                       AND " . portal_sql_mismo_cli('v.cve_CodCli', 'c.Cod_Cli') . "
                       AND ISNULL(v.cve_Anulado, 0) = 0
                    WHERE " . portal_sql_es_abono() . "
                      AND RTRIM(c.Tipo) IN ('FC', 'FC1')
                      AND " . portal_sql_mismo_cli('c.Cod_Cli', '?') . "
                      AND ISNULL((
                            SELECT SUM(x.ImpAbs)
                            FROM (
                                SELECT DISTINCT nc.cve_ID,
                                       ABS(CAST(nc.cve_ImpMonLoc AS decimal(18,2))) AS ImpAbs
                                FROM RelCompVta r
                                INNER JOIN CabVenta nc
                                    ON nc.cve_ID IN (r.rcvcve_IDCol2, r.rcvcve_IDCol3, r.rcvcve_IDCol4)
                                WHERE r.rcvcve_IDCol1 = v.cve_ID
                                  AND RTRIM(nc.cvetco_Cod) LIKE 'NC%'
                            ) x
                        ), 0) < (CAST(c.Total AS decimal(18,2)) * 0.99)
                    GROUP BY
                        c.Tipo, c.Letra, c.Pto, c.Num, c.Fecha, c.Total, v.cve_SaldoMonLoc
                    ORDER BY c.Fecha DESC, c.Num DESC
                ");
                $stMov->execute([$cliReal]);
                $movs = $stMov->fetchAll(PDO::FETCH_ASSOC);

                foreach ($movs as $m) {
                    $periodo = period_from_detalle($m['Detalle']);
                    if ($periodo === null && !empty($m['Fecha'])) {
                        $ts = strtotime($m['Fecha']);
                        $meses = [1=>'Enero',2=>'Febrero',3=>'Marzo',4=>'Abril',5=>'Mayo',6=>'Junio',7=>'Julio',8=>'Agosto',9=>'Septiembre',10=>'Octubre',11=>'Noviembre',12=>'Diciembre'];
                        $periodo = $meses[(int)date('n', $ts)] . ' ' . date('Y', $ts);
                    } elseif ($periodo !== null && !empty($m['Fecha'])) {
                        $periodo .= ' ' . date('Y', strtotime($m['Fecha']));
                    }

                    $tienePdf = pdf_exists($m['Tipo'], $m['Letra'], $m['Pto'], $m['Factura']);

                    $row = [
                        'periodo' => $periodo ?: '—',
                        'factura' => $m['Factura'],
                        'tipo' => $m['Tipo'],
                        'letra' => $m['Letra'],
                        'pto' => $m['Pto'],
                        'medio' => ($m['Tipo'] === 'FC1') ? 'Efectivo' : 'Transferencia',
                        'fecha' => $m['Fecha'] ? date('d/m/Y', strtotime($m['Fecha'])) : '—',
                        'total' => (float)$m['Total'],
                        'saldo' => (float)$m['Saldo'],
                        'detalle' => $m['Detalle'],
                        'tiene_pdf' => $tienePdf,
                        'pdf_url' => $tienePdf ? pdf_url($cliReal, $m['Tipo'], $m['Letra'], $m['Pto'], $m['Factura']) : null,
                    ];
                    [$label, $cls] = estado_label($row['saldo'], $row['total']);
                    $row['estado'] = $label;
                    $row['estado_cls'] = $cls;

                    if ($row['saldo'] > 0.009) {
                        $abiertos[] = $row;
                        $saldoTotal += $row['saldo'];
                    } else {
                        $pagados[] = $row;
                    }
                }

                $waUrl = build_wa_debt_url($cliente, $abiertos, $saldoTotal);
                $emailCli = trim((string)($cliente['Email'] ?? ''));
                $canEmail = ($emailCli !== '' && filter_var($emailCli, FILTER_VALIDATE_EMAIL));
                $telOk = wa_phone_ar($cliente['Telefono'] ?? '') !== null;
                $mailOk = $canEmail;
            }
        } catch (Throwable $e) {
            $error = 'Error al consultar. Intentá de nuevo.';
            @file_put_contents(
                __DIR__ . '/log_portal_litoral',
                '[' . date('Y-m-d H:i:s') . '] ' . $e->getMessage() . PHP_EOL,
                FILE_APPEND
            );
        }
} elseif ($error === null) {
    try {
        /** @var PDO $connDash */
        $connDash = require __DIR__ . '/conexionQr.php';
        if ($modoListado) {
            $listado = portal_listado_activos($connDash);
        } elseif ($modoDeuda !== '') {
            $listadoDeuda = portal_listado_deuda($connDash, $modoDeuda === 'corte');
            $resumen = portal_resumen_pagos($connDash);
        } else {
            $resumen = portal_resumen_pagos($connDash);
            $pagosOnline = portal_ultimos_pagos_online($connDash, 10);
            $campana = portal_campana_mes($connDash, $avisoPeriodo);
            $avisoMapa = portal_aviso_mapa($connDash, $avisoPeriodo);
        }
    } catch (Throwable $e) {
        $error = 'No se pudo armar el resumen. Podés consultar un cliente igual.';
        @file_put_contents(
            __DIR__ . '/log_portal_litoral',
            '[' . date('Y-m-d H:i:s') . '] resumen: ' . $e->getMessage() . PHP_EOL,
            FILE_APPEND
        );
    }
}

function render_mov_cards(array $rows, $showSaldo = true, $cli = '') {
    foreach ($rows as $r) {
        echo '<article class="mov">';
        echo '<div class="mov-top"><strong>' . h($r['periodo']) . '</strong>';
        echo '<span class="badge ' . h($r['estado_cls']) . '">' . h($r['estado']) . '</span></div>';
        echo '<div class="mov-line">' . h($r['tipo'] . ' ' . $r['letra'] . ' ' . $r['factura']) . ' · ' . h($r['medio']) . '</div>';
        echo '<div class="mov-line meta">' . h($r['fecha']) . '</div>';
        echo '<div class="mov-bottom">';
        if ($showSaldo) {
            echo '<div class="amt">' . h(money_ar($r['saldo'])) . '</div>';
        } else {
            echo '<div class="amt">' . h(money_ar($r['total'])) . '</div>';
        }
        echo acc_btns_html($cli, $r);
        echo '</div></article>';
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>Control de pagos — Litoral</title>
<link rel="icon" href="favicon.ico" sizes="any">
<link rel="icon" type="image/png" href="assets/favicon-32.png?v=5" sizes="32x32">
<link rel="apple-touch-icon" href="assets/apple-touch-icon.png?v=5">
<link rel="stylesheet" href="assets/portal_litoral_nav.css?v=5">
<style>
  :root {
    --bg: #f3f7fb;
    --ink: #16324a;
    --muted: #5b6f82;
    --card: #ffffff;
    --line: #d7e2ec;
    --accent: #0d74d1;
    --accent-2: #1490e8;
    --due: #8a2b1a;
    --warn: #8a5a12;
    --ok: #0d74d1;
  }
  * { box-sizing: border-box; }
  body {
    margin: 0;
    font-family: "Segoe UI", system-ui, sans-serif;
    color: var(--ink);
    background: #e8eef5;
    min-height: 100vh;
  }
  main {
    width: min(860px, calc(100% - 1.25rem));
    margin: 1.15rem auto 2.5rem;
    position: relative;
    z-index: 2;
  }
  .card {
    background: var(--card);
    border: 1px solid var(--line);
    border-radius: 14px;
    padding: 1rem 1.1rem;
    margin-bottom: 1rem;
  }
  .cand-list { display: grid; gap: .55rem; margin-top: .75rem; }
  .cand {
    display: block;
    text-decoration: none;
    color: inherit;
    border: 1px solid var(--line);
    border-radius: 12px;
    padding: .75rem .85rem;
    background: #fff;
  }
  .cand:hover { border-color: var(--accent); box-shadow: 0 0 0 3px rgba(13,116,209,.12); }
  .cand strong { display:block; margin-bottom: .2rem; }
  .busca-wrap { position: relative; flex: 1; min-width: 180px; }
  .cli-suggest {
    position: absolute;
    left: 0; right: 0; top: 100%;
    z-index: 25;
    background: #fff;
    border: 1px solid var(--line);
    border-radius: 10px;
    box-shadow: 0 12px 28px rgba(5, 40, 90, .16);
    max-height: 280px;
    overflow: auto;
    margin-top: 4px;
  }
  .cli-suggest a {
    display: block;
    padding: .55rem .75rem;
    text-decoration: none;
    color: inherit;
    border-bottom: 1px solid var(--line);
  }
  .cli-suggest a:last-child { border-bottom: 0; }
  .cli-suggest a:hover, .cli-suggest a.activo { background: #f3f8fd; }
  .cli-suggest strong { display: block; }
  .cli-suggest .meta { font-size: .85rem; }
  .kpi a { color: inherit; text-decoration: none; display: flex; align-items: center; justify-content: space-between; gap: .75rem; width: 100%; }
  a.kpi,
  a.kpi:hover,
  a.kpi:visited,
  a.kpi:focus,
  a.kpi * {
    text-decoration: none !important;
  }
  .kpi-link {
    cursor: pointer;
    transition: border-color .15s ease, box-shadow .15s ease, transform .12s ease;
  }
  .kpi-link:hover {
    border-color: #9cc7ef;
    box-shadow: 0 8px 18px rgba(10, 90, 168, .12);
    transform: translateY(-1px);
  }
  .kpi-link.due:hover { border-color: #e0a090; }
  .kpi-link.on {
    border-color: #0a5aa8;
    box-shadow: 0 0 0 2px rgba(10, 90, 168, .18);
  }
  .deuda-cli {
    border: 1px solid var(--line);
    border-radius: 12px;
    padding: .85rem .9rem;
    margin: .65rem 0;
    background: #fff;
  }
  .deuda-cli-top {
    display: flex;
    justify-content: space-between;
    gap: .75rem;
    align-items: flex-start;
    flex-wrap: wrap;
  }
  .deuda-cli-top a {
    color: inherit;
    text-decoration: none;
  }
  .deuda-cli-top a:hover strong { color: #0a5aa8; }
  .deuda-cli .amt { font-weight: 800; color: #0a4f96; white-space: nowrap; }
  .deuda-facs { margin-top: .55rem; display: flex; flex-direction: column; gap: .35rem; }
  .deuda-fac {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: .5rem;
    flex-wrap: wrap;
    padding: .45rem .55rem;
    border-radius: 8px;
    background: #f7fbff;
    border: 1px solid #e5eef8;
    font-size: .9rem;
  }
  .deuda-fac .meta { margin: .1rem 0 0; }
  form {
    display: grid;
    grid-template-columns: 1fr auto;
    gap: .6rem;
    align-items: end;
  }
  label { display:block; font-size:.85rem; color:var(--muted); margin-bottom:.3rem; }
  input[type=text] {
    width: 100%;
    padding: .75rem .8rem;
    border: 1px solid var(--line);
    border-radius: 10px;
    font-size: 1.05rem;
    background: #fff;
  }
  button, .pdf-btn {
    border: 0;
    background: var(--accent);
    color: #fff;
    padding: .75rem 1.1rem;
    border-radius: 10px;
    font-weight: 600;
    cursor: pointer;
    text-decoration: none;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: .35rem;
    text-align: center;
  }
  button:hover, .pdf-btn:hover { filter: brightness(1.08); }
  .pdf-btn {
    width: 2.35rem;
    height: 2.35rem;
    padding: 0;
    border-radius: 999px;
    background: linear-gradient(145deg, #0a5aa8, #1490e8);
    box-shadow: 0 6px 14px rgba(10, 90, 168, .22);
  }
  .pdf-btn svg, .pay-btn svg { width: 1.15rem; height: 1.15rem; display: block; }
  .pdf-btn:hover, .pay-btn:hover { transform: translateY(-1px); }
  .pay-btn {
    width: 2.35rem;
    height: 2.35rem;
    padding: 0;
    border-radius: 999px;
    border: 0;
    cursor: pointer;
    color: #fff;
    background: linear-gradient(145deg, #009ee3, #00b1ea);
    box-shadow: 0 6px 14px rgba(0, 158, 227, .28);
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
  }
  .pay-btn:disabled { opacity: .65; cursor: wait; transform: none; }
  .acc-btns { display: inline-flex; align-items: center; gap: .4rem; }
  .pago-overlay {
    position: fixed; inset: 0; z-index: 40;
    background: rgba(10, 30, 55, .45);
    display: flex; align-items: center; justify-content: center;
    padding: 1rem;
  }
  .pago-overlay[hidden] { display: none !important; }
  .pago-box {
    width: min(420px, 100%);
    background: #fff;
    border-radius: 16px;
    padding: 1.15rem 1.2rem 1.25rem;
    box-shadow: 0 18px 40px rgba(5, 40, 90, .28);
  }
  .pago-box h2 { margin: 0 0 .35rem; font-size: 1.15rem; }
  .pago-qr {
    width: 220px; height: 220px; margin: .9rem auto;
    background: #fff; border: 1px solid var(--line); border-radius: 12px;
    padding: .45rem; display: flex; align-items: center; justify-content: center;
  }
  .pago-qr img, .pago-qr canvas { width: 200px !important; height: 200px !important; }
  .pago-cta {
    display: flex; width: 100%;
    background: #009ee3; color: #fff !important;
    border: 0; border-radius: 12px;
    padding: .8rem 1rem; font-weight: 700;
    text-decoration: none; justify-content: center; align-items: center; gap: .4rem;
    box-shadow: 0 8px 18px rgba(0, 158, 227, .28);
  }
  .pago-cta:hover { filter: brightness(1.06); }
  .pago-close {
    margin-top: .65rem; width: 100%;
    background: transparent; color: var(--muted);
    border: 1px solid var(--line);
  }
  .ok-pago {
    background: #e7f6ee; color: #0b6b3a; border: 1px solid #bfe8cf;
    padding: .75rem 1rem; border-radius: 10px; margin-bottom: 1rem;
  }
  .modo-prueba-banner {
    background: #fff6d8; color: #7a5b00; border: 1px solid #f0d48a;
    padding: .75rem 1rem; border-radius: 10px; margin-bottom: 1rem;
    font-weight: 700;
  }
  .top-tools {
    display: flex; align-items: center; gap: .65rem; flex-wrap: wrap;
    margin: 0 0 .75rem;
  }
  .btn-menu {
    display: inline-block; text-decoration: none; font-weight: 700; font-size: .9rem;
    color: #0a4f96; background: #fff; border: 1px solid #9eb0c4;
    border-radius: 999px; padding: .4rem .9rem;
  }
  .btn-menu:hover { background: #eef5fc; border-color: #0a4f96; }
  .pdf-miss {
    color: var(--muted);
    font-size: .85rem;
    display: inline-flex;
    width: 2.35rem;
    height: 2.35rem;
    align-items: center;
    justify-content: center;
  }
  .err {
    background: #f8e8e4;
    color: var(--due);
    border: 1px solid #e5c3bb;
    padding: .75rem 1rem;
    border-radius: 10px;
    margin-bottom: 1rem;
  }
  .head {
    display: flex;
    justify-content: space-between;
    gap: 1rem;
    flex-wrap: wrap;
    align-items: baseline;
  }
  .head h2 { margin: 0; font-size: clamp(1.05rem, 4vw, 1.25rem); }
  .meta { color: var(--muted); font-size: .92rem; line-height: 1.55; }
  .saldo {
    margin-top: 1rem;
    padding: 1rem 1.1rem;
    border-radius: 12px;
    background: linear-gradient(135deg, #0a5aa8, #0d74d1);
    color: #fff;
  }
  .saldo.al-dia {
    background: linear-gradient(135deg, #0d74d1, #2aa1ef);
  }
  .saldo.al-dia small { margin-top: .35rem; margin-bottom: 0; }
  .saldo small { opacity: .85; display:block; margin-bottom: .2rem; }
  .saldo strong { font-size: clamp(1.45rem, 6vw, 1.85rem); letter-spacing: -0.02em; display:block; }
  .actions {
    margin-top: .9rem;
    display: flex;
    flex-wrap: wrap;
    gap: .55rem;
    align-items: center;
  }
  .wa-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: .5rem;
    background: #25D366;
    color: #fff !important;
    text-decoration: none;
    font-weight: 700;
    line-height: 1;
    border-radius: 999px;
    padding: .72rem 1.1rem;
    box-shadow: 0 8px 18px rgba(37, 211, 102, .28);
  }
  .wa-btn svg {
    width: 1.25rem;
    height: 1.25rem;
    display: block;
    flex-shrink: 0;
    overflow: visible;
  }
  .wa-btn:hover { filter: brightness(1.06); transform: translateY(-1px); }
  .wa-miss, .mail-miss { color: var(--muted); font-size: .88rem; }
  .mail-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: .5rem;
    background: #0d74d1;
    color: #fff !important;
    text-decoration: none;
    font-weight: 700;
    line-height: 1;
    border: 0;
    cursor: pointer;
    border-radius: 999px;
    padding: .72rem 1.1rem;
    box-shadow: 0 8px 18px rgba(13, 116, 209, .28);
    font-family: inherit;
    font-size: inherit;
  }
  .mail-btn svg {
    width: 1.25rem;
    height: 1.25rem;
    display: block;
    flex-shrink: 0;
  }
  .mail-btn:hover:not(:disabled) { filter: brightness(1.06); transform: translateY(-1px); }
  .mail-btn:disabled { opacity: .65; cursor: wait; }
  .mail-test-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: .45rem;
    background: transparent;
    color: #0d74d1 !important;
    border: 1.5px solid #0d74d1;
    font-weight: 700;
    line-height: 1;
    cursor: pointer;
    border-radius: 999px;
    padding: .68rem 1rem;
    font-family: inherit;
    font-size: .92rem;
  }
  .mail-test-btn:hover:not(:disabled) { background: rgba(13,116,209,.08); }
  .mail-test-btn:disabled { opacity: .65; cursor: wait; }
  .wa-qr-box {
    margin-top: 1rem;
    padding-top: .9rem;
    border-top: 1px solid var(--line);
    display: flex;
    flex-wrap: wrap;
    gap: 1rem;
    align-items: center;
  }
  .wa-qr-box img {
    width: 180px;
    height: 180px;
    background: #fff;
    border-radius: 12px;
    border: 1px solid var(--line);
    padding: .4rem;
  }
  .wa-qr-canvas {
    width: 180px;
    height: 180px;
    background: #fff;
    border-radius: 12px;
    border: 1px solid var(--line);
    padding: .45rem;
    box-sizing: border-box;
    display: flex;
    align-items: center;
    justify-content: center;
  }
  .wa-qr-canvas img, .wa-qr-canvas canvas {
    width: 164px !important;
    height: 164px !important;
    display: block;
  }
  .wa-qr-box .wa-qr-help {
    flex: 1;
    min-width: 180px;
    color: var(--muted);
    font-size: .9rem;
    line-height: 1.45;
  }
  .wa-qr-box .wa-qr-help strong { color: var(--text); }
  .mov {
    border: 1px solid var(--line);
    border-radius: 12px;
    padding: .85rem .9rem;
    margin: .65rem 0;
    background: #fff;
  }
  .mov-top {
    display: flex;
    justify-content: space-between;
    gap: .5rem;
    align-items: center;
    margin-bottom: .35rem;
  }
  .mov-line { font-size: .92rem; }
  .mov-bottom {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: .75rem;
    margin-top: .65rem;
  }
  .amt { font-weight: 700; font-size: 1.05rem; white-space: nowrap; }
  .badge {
    display: inline-block;
    padding: .15rem .45rem;
    border-radius: 999px;
    font-size: .78rem;
    font-weight: 600;
    white-space: nowrap;
  }
  .badge.due { background: #f4ddd7; color: var(--due); }
  .badge.warn { background: #f3e6cc; color: var(--warn); }
  .badge.ok { background: #d9ecfb; color: #0a5aa8; }
  details { margin-top: .75rem; }
  summary { cursor: pointer; color: var(--muted); font-weight: 600; }

  /* desktop table */
  .desk { display: none; }
  @media (min-width: 720px) {
    main { margin-top: 1.35rem; width: min(860px, calc(100% - 2rem)); }
    .mobile { display: none; }
    .desk { display: block; }
    table { width: 100%; border-collapse: collapse; font-size: .92rem; }
    th, td {
      text-align: left;
      padding: .65rem .4rem;
      border-bottom: 1px solid var(--line);
      vertical-align: top;
    }
    th { color: var(--muted); font-weight: 600; font-size: .8rem; text-transform: uppercase; letter-spacing: .03em; }
    .right { text-align: right; white-space: nowrap; }
    form { display: flex; flex-wrap: wrap; }
    input[type=text] { width: min(240px, 100%); }
  }
  @media (max-width: 719px) {
    form { grid-template-columns: 1fr; }
    button { width: 100%; }
    button.pay-btn { width: 2.35rem; }
  }
  .dato-mal { color: #b42318; font-weight: 700; }
  .dato-fila {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: .55rem;
    flex-wrap: wrap;
    margin: .15rem 0;
  }
  .dato-fila > span { min-width: 0; }
  .contacto-mini {
    width: auto;
    margin: 0;
    padding: .28rem .65rem;
    font-size: .78rem;
    font-weight: 700;
    background: #0d74d1;
    border-radius: 999px;
    flex-shrink: 0;
  }
  .contacto-mini.alerta {
    background: #b42318;
    box-shadow: 0 4px 10px rgba(180, 35, 24, .2);
  }
  .wa-miss, .mail-miss { color: #b42318; font-size: .88rem; font-weight: 700; }
  .kpi-grid {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: .65rem;
    margin-bottom: 1rem;
  }
  .kpi {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: .75rem;
    background: #fff;
    border: 1px solid var(--line);
    border-radius: 12px;
    padding: .95rem 1.05rem;
  }
  .kpi-txt { min-width: 0; }
  .kpi small { display:block; color: var(--muted); font-size: .74rem; font-weight: 700; text-transform: uppercase; letter-spacing: .04em; }
  .kpi .meta { margin-top: .28rem; font-size: .78rem; line-height: 1.3; }
  .kpi strong {
    display: block;
    flex-shrink: 0;
    font-size: clamp(1.9rem, 5vw, 2.55rem);
    font-weight: 800;
    line-height: 1;
    letter-spacing: -.04em;
    font-variant-numeric: tabular-nums;
    color: #0a4f96;
  }
  .kpi.due { border-color: #e5c3bb; }
  .kpi.due strong { color: var(--due); }
  .lista-fold > summary {
    list-style: none;
    cursor: pointer;
    display: flex;
    align-items: center;
    gap: .55rem;
    flex-wrap: wrap;
    margin: 0;
    user-select: none;
  }
  .lista-fold > summary::-webkit-details-marker { display: none; }
  .lista-fold > summary::before {
    content: '';
    width: .45rem;
    height: .45rem;
    border-right: 2.5px solid var(--accent);
    border-bottom: 2.5px solid var(--accent);
    transform: rotate(-45deg);
    margin: 0 .1rem 0 .15rem;
    flex-shrink: 0;
    transition: transform .15s ease;
  }
  .lista-fold[open] > summary::before {
    transform: rotate(45deg);
    margin-top: -.2rem;
  }
  .lista-fold > summary h2 {
    margin: 0;
    font-size: 1.22rem;
    font-weight: 800;
    letter-spacing: .02em;
    color: #0a4f96;
  }
  .lista-fold .count {
    font-size: .78rem;
    font-weight: 800;
    color: #0a4f96;
    background: #e8f2fb;
    border-radius: 999px;
    padding: .12rem .5rem;
  }
  .lista-fold .nota {
    flex: 1 1 100%;
    margin: -.15rem 0 0 1.35rem;
    color: var(--muted);
    font-size: .8rem;
    font-weight: 500;
    letter-spacing: .01em;
  }
  .lista-fold[open] > summary {
    padding-bottom: .7rem;
    margin-bottom: .15rem;
    border-bottom: 1px solid var(--line);
  }
  .lista-cli a {
    display: flex;
    justify-content: space-between;
    align-items: baseline;
    gap: .75rem;
    padding: .5rem 0;
    border-bottom: 1px solid #eef3f7;
    text-decoration: none;
    color: inherit;
    font-size: .9rem;
    font-weight: 500;
  }
  .lista-cli a strong { font-size: .9rem; font-weight: 600; }
  .lista-cli a .meta { font-size: .8rem; font-weight: 400; }
  .lista-cli a:last-child { border-bottom: 0; }
  .lista-cli .tag { font-size: .72rem; font-weight: 700; color: var(--due); }
  .aviso-cta {
    display: flex; flex-wrap: wrap; gap: .65rem; align-items: center;
    justify-content: space-between;
    margin-bottom: 1rem;
  }
  .aviso-cta a.btn-aviso {
    display: inline-flex; align-items: center; gap: .4rem;
    background: #25D366; color: #fff !important; text-decoration: none;
    font-weight: 700; border-radius: 999px; padding: .7rem 1.1rem;
    box-shadow: 0 8px 18px rgba(37, 211, 102, .28);
  }
  .aviso-cta a.btn-listado {
    display: inline-flex; align-items: center; gap: .4rem;
    background: #0a5aa8; color: #fff !important; text-decoration: none;
    font-weight: 700; border-radius: 999px; padding: .7rem 1.1rem;
    box-shadow: 0 8px 18px rgba(10, 90, 168, .28);
  }
  .btn-imprimir {
    border: 0; background: #0a5aa8; color: #fff;
    font-weight: 700; border-radius: 999px; padding: .55rem 1rem;
    cursor: pointer;
  }
  .tabla-listado {
    width: 100%;
    table-layout: fixed;
    border-collapse: collapse;
    font-size: .88rem;
  }
  .tabla-listado th, .tabla-listado td {
    text-align: left;
    padding: .42rem .45rem;
    border-bottom: 1px solid #e6eef5;
    vertical-align: middle;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }
  .tabla-listado th {
    color: #fff;
    background: #0a5aa8;
    font-size: .78rem;
    text-transform: uppercase;
    letter-spacing: .03em;
    -webkit-print-color-adjust: exact;
    print-color-adjust: exact;
  }
  .listado-banner {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: .95rem;
    background: linear-gradient(90deg, #061A3A 0%, #1769C9 100%);
    color: #fff;
    border-radius: 14px;
    padding: .8rem 1rem;
    margin-bottom: .85rem;
    -webkit-print-color-adjust: exact;
    print-color-adjust: exact;
  }
  .listado-banner img {
    width: 148px;
    height: auto;
    flex-shrink: 0;
    object-fit: contain;
  }
  .listado-banner-txt { min-width: 0; flex: 1; }
  .listado-banner h1 {
    font-family: "Syne", "Segoe UI", system-ui, sans-serif;
    font-size: clamp(1.02rem, 2.6vw, 1.28rem);
    font-weight: 800;
    letter-spacing: .1em;
    text-transform: uppercase;
    margin: 0;
    line-height: 1.15;
  }
  .listado-banner p {
    margin: .22rem 0 0;
    font-size: .82rem;
    opacity: .88;
  }
  .listado-banner-n {
    margin-left: auto;
    text-align: center;
    background: rgba(255,255,255,.14);
    border: 1px solid rgba(255,255,255,.22);
    border-radius: 12px;
    padding: .45rem .85rem .4rem;
    min-width: 5.4rem;
    -webkit-print-color-adjust: exact;
    print-color-adjust: exact;
  }
  .listado-banner-n strong {
    display: block;
    font-size: 1.7rem;
    font-weight: 800;
    line-height: 1;
    letter-spacing: -0.02em;
  }
  .listado-banner-n span {
    display: block;
    margin-top: .18rem;
    font-size: .68rem;
    font-weight: 700;
    letter-spacing: .08em;
    text-transform: uppercase;
    opacity: .9;
  }
  .listado-toolbar {
    display: flex;
    flex-wrap: wrap;
    gap: .55rem 1rem;
    align-items: center;
    justify-content: space-between;
    margin: 0 0 .75rem;
  }
  .tabla-listado .col-n { width: 5.2rem; }
  .tabla-listado .col-razon { width: auto; }
  .tabla-listado td.col-razon { font-weight: 600; }
  .tabla-listado td.col-razon a {
    display: block;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    color: inherit;
    text-decoration: none;
    font-weight: 600;
  }
  .tabla-listado .col-tel { width: 9.5rem; }
  .tabla-listado .col-loc { width: 11rem; }
  .tabla-listado .col-ult { width: 7.2rem; }  .tabla-listado a { color: inherit; text-decoration: none; font-weight: 600; }
  .print-only { display: none; }
  @media print {
    @page { margin: 8mm 10mm; }
    .no-print, .hero-wrap, .modo-prueba-banner { display: none !important; }
    body { background: #fff; }
    main { width: 100% !important; margin: 0 !important; }
    .card { border: 0; padding: 0; margin: 0; }
    .listado-banner {
      border-radius: 6px;
      padding: .28rem .55rem;
      margin-bottom: .35rem;
      gap: .55rem;
    }
    .listado-banner img { width: 96px; }
    .listado-banner h1 { font-size: .92rem; letter-spacing: .08em; }
    .listado-banner p { font-size: .7rem; margin-top: .08rem; }
    .listado-banner-n { padding: .12rem .45rem; min-width: 3.8rem; border-radius: 8px; }
    .listado-banner-n strong { font-size: 1.1rem; }
    .listado-banner-n span { font-size: .58rem; margin-top: .08rem; }
    .tabla-listado { font-size: .7rem; }
    .tabla-listado th, .tabla-listado td {
      border-bottom: 1px solid #ccc;
      font-size: .7rem;
      padding: .12rem .28rem;
      line-height: 1.15;
      white-space: nowrap;
      overflow: hidden;
      text-overflow: ellipsis;
    }
    .tabla-listado th { font-size: .62rem; padding: .14rem .28rem; }
  }
  .aviso-tabs { display: flex; flex-wrap: wrap; gap: .4rem; margin: .35rem 0 .85rem; }
  .aviso-tabs a {
    text-decoration: none; color: var(--muted);
    border: 1px solid var(--line); border-radius: 999px;
    padding: .35rem .75rem; font-size: .88rem; font-weight: 600; background: #fff;
  }
  .aviso-tabs a.on { background: #0a5aa8; color: #fff; border-color: #0a5aa8; }
  .aviso-fila {
    display: flex; flex-wrap: wrap; gap: .55rem;
    align-items: center; justify-content: space-between;
    padding: .65rem 0; border-bottom: 1px solid #eef3f7;
  }
  .aviso-fila:last-child { border-bottom: 0; }
  .aviso-fila.ok { opacity: .72; }
  .aviso-fila .aviso-acciones { display: flex; gap: .4rem; align-items: center; flex-shrink: 0; }
  .aviso-fila .wa-btn { width: auto; padding: .55rem .9rem; font-size: .88rem; }
  .aviso-undo {
    background: transparent; color: var(--muted);
    border: 1px solid var(--line); border-radius: 999px;
    padding: .45rem .75rem; font-size: .82rem; font-weight: 600; cursor: pointer;
  }
  .aviso-undo[hidden] { display: none !important; }
  .aviso-estado { font-size: .8rem; color: #0b6b3a; font-weight: 700; }
  .contacto-box label { display: block; margin: .55rem 0 .2rem; font-weight: 600; font-size: .88rem; }
  .contacto-box input[type=text], .contacto-box input[type=email] {
    width: 100%;
    padding: .55rem .65rem;
    border: 1px solid var(--line);
    border-radius: 8px;
  }
  .contacto-box .hint { color: var(--muted); font-size: .8rem; margin: .15rem 0 0; }
  @media (max-width: 719px) {
    .kpi-grid { grid-template-columns: 1fr; }
  }
</style>
<?php menu_sistema_tab_script(true); ?>
</head>
<body>
<?php portal_litoral_nav('Control de pagos — Litoral'); ?>
<main>
  <div class="top-tools no-print">
    <a class="btn-menu" href="menu_sistema.php">← Menú</a>
  </div>
  <div class="modo-prueba-banner no-print">Uso interno — no es la página de pago de clientes. CtaCte general: <a href="portal_pagos_admin.php" style="color:inherit">portal_pagos_admin</a>.</div>
  <div class="card no-print">
    <form method="get" action="portal_litoral_pagos.php" autocomplete="off">
      <div class="busca-wrap">
        <label for="cli">N° de cliente, DNI/CUIT o nombre</label>
        <input id="cli" name="cli" type="text" autocomplete="off"
               data-suggest="portal_litoral_pagos.php?suggest=1"
               placeholder="ej. Vannela, 165324 o 27359117" value="<?= h($codigoIngresado) ?>" required>
        <div id="cliSuggest" class="cli-suggest" hidden></div>
      </div>
      <button type="submit">Consultar</button>
    </form>
  </div>

  <?php if ($modoListado): ?>
    <?php $nAbonados = count($listado); ?>
    <div class="card">
      <div class="listado-banner">
        <img src="assets/barrios-logo-2026-blanco.png?v=6" alt="Barrios Computación" width="420" height="140">
        <div class="listado-banner-txt">
          <h1>Clientes activos</h1>
          <p>Abono Litoral · <?= h(date('d/m/Y')) ?></p>
        </div>
        <div class="listado-banner-n">
          <strong><?= (int)$nAbonados ?></strong>
          <span>abonados</span>
        </div>
      </div>
      <div class="listado-toolbar no-print">
        <p class="meta" style="margin:0">Mismo listado que el Excel Barrios Computación (incluida la empresa).</p>
        <div>
          <button type="button" class="btn-imprimir" onclick="window.print()">Imprimir</button>
          · <a href="portal_litoral_pagos.php" style="color:inherit">Volver al resumen</a>
        </div>
      </div>
      <?php if (!$listado): ?>
        <p class="meta">No hay abonados activos para mostrar.</p>
      <?php else: ?>
        <div style="overflow:auto">
          <table class="tabla-listado">
            <thead>
              <tr>
                <th class="col-n">N°</th>
                <th class="col-razon">Razón social</th>
                <th class="col-tel">Teléfono</th>
                <th class="col-loc">Localidad</th>
                <th class="col-ult">Último abono</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($listado as $it): ?>
                <tr>
                  <td class="col-n"><?= h($it['cli'] !== '' ? $it['cli'] : '—') ?></td>
                  <td class="col-razon" title="<?= h($it['razon']) ?>"><?php if ($it['cli'] !== ''): ?><a href="?cli=<?= h(urlencode($it['cli'])) ?>"><?= h($it['razon']) ?></a><?php else: ?><?= h($it['razon']) ?><?php endif; ?></td>
                  <td class="col-tel"><?= h($it['tel'] !== '' ? $it['tel'] : '—') ?></td>
                  <td class="col-loc"><?= h($it['localidad'] !== '' ? $it['localidad'] : '—') ?></td>
                  <td class="col-ult"><?= h($it['ultimo']) ?></td>                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </div>
  <?php endif; ?>

  <?php if ($resumen): ?>
    <div class="kpi-grid">
      <a class="kpi kpi-link<?= $modoDeuda === '1' ? ' on' : '' ?>" href="portal_litoral_pagos.php?deuda=1">
        <div class="kpi-txt">
          <small>Con deuda</small>
          <div class="meta"><?= h(money_ar($resumen['total'])) ?></div>
        </div>
        <strong><?= (int)$resumen['n_deuda'] ?></strong>
      </a>
      <a class="kpi due kpi-link<?= $modoDeuda === 'corte' ? ' on' : '' ?>" href="portal_litoral_pagos.php?deuda=corte">
        <div class="kpi-txt">
          <small>Sujeto a corte</small>
          <div class="meta">2 o más facturas con saldo</div>
        </div>
        <strong><?= (int)$resumen['n_vencidos'] ?></strong>
      </a>
      <div class="kpi due">
        <div class="kpi-txt">
          <small>Sin WhatsApp ni mail</small>
        </div>
        <strong><?= (int)$resumen['n_sin_aviso'] ?></strong>
      </div>
    </div>

    <?php if ($modoDeuda !== ''): ?>
    <div class="card">
      <div class="head">
        <h2 style="margin:0"><?= $modoDeuda === 'corte' ? 'Sujeto a corte' : 'Con deuda' ?></h2>
        <div><a href="portal_litoral_pagos.php" style="color:inherit">Volver al resumen</a></div>
      </div>
      <p class="meta"><?php
        if ($modoDeuda === 'corte') {
            echo 'Clientes con 2 o más facturas de abono Litoral con saldo. Tocá el nombre para abrir la ficha.';
        } else {
            echo 'Todos los abonados Litoral con saldo. Tocá el nombre para abrir la ficha.';
        }
      ?></p>
      <?php if (!$listadoDeuda): ?>
        <p class="meta">Nadie en esta lista.</p>
      <?php else: ?>
        <?php foreach ($listadoDeuda as $it): ?>
          <article class="deuda-cli">
            <div class="deuda-cli-top">
              <div>
                <a href="?cli=<?= h(urlencode($it['cli'])) ?>">
                  <strong><?= h($it['razon']) ?></strong>
                </a>
                <div class="meta">N° <?= h($it['cli']) ?><?php if (trim((string)($it['tel'] ?? '')) !== ''): ?> · Tel <?= h($it['tel']) ?><?php endif; ?> · <?= (int)count($it['facturas']) ?> factura<?= count($it['facturas']) === 1 ? '' : 's' ?></div>
              </div>
              <div class="amt"><?= h(money_ar($it['deuda'])) ?></div>
            </div>
            <div class="deuda-facs">
              <?php foreach ($it['facturas'] as $fac): ?>
                <div class="deuda-fac">
                  <div>
                    <strong><?= h($fac['tipo'] . ' ' . $fac['letra'] . ' ' . $fac['pto'] . '-' . $fac['num']) ?></strong>
                    <div class="meta"><?= h($fac['fecha']) ?> · <?= h($fac['periodo']) ?></div>
                  </div>
                  <div style="display:flex;align-items:center;gap:.45rem">
                    <strong><?= h(money_ar($fac['saldo'])) ?></strong>
                    <?= pdf_btn_html($fac['pdf_url'] ?? null) ?>
                  </div>
                </div>
              <?php endforeach; ?>
            </div>
          </article>
        <?php endforeach; ?>
      <?php endif; ?>
    </div>
    <?php endif; ?>

    <?php if ($modoDeuda === ''): ?>
    <?php
      $nCamp = count($campana);
      $nAvisadosCamp = 0;
      foreach ($campana as $itF) {
          if (!empty($avisoMapa[trim((string)$itF['cli'])])) {
              $nAvisadosCamp++;
          }
      }
      $nPendAviso = $nCamp - $nAvisadosCamp;
    ?>
    <div class="card aviso-cta">
      <div>
        <strong>Avisar por WhatsApp</strong>
        <div class="meta">Abono de <?= h(portal_aviso_titulo_periodo($avisoPeriodo)) ?> · con deuda y teléfono</div>
      </div>
      <a class="btn-aviso" href="portal_litoral_pagos.php?aviso=1">
        <?= $nPendAviso ?> pendientes · <?= $nAvisadosCamp ?> avisados
      </a>
    </div>
    <div class="card aviso-cta">
      <div>
        <strong>Clientes activos</strong>
        <div class="meta">Abonados Litoral para ver e imprimir</div>
      </div>
      <a class="btn-listado" href="portal_litoral_pagos.php?listado=1">Ver listado</a>
    </div>
    <?php if ($modoAviso): ?>
    <div class="card" id="campanaAviso" data-periodo="<?= h($avisoPeriodo) ?>" data-ver="<?= h($avisoVer) ?>"
         data-n-pend="<?= (int)$nPendAviso ?>" data-n-avis="<?= (int)$nAvisadosCamp ?>" data-n-tot="<?= (int)$nCamp ?>">
      <div class="head">
        <h2 style="margin:0">WhatsApp — <?= h(portal_aviso_titulo_periodo($avisoPeriodo)) ?></h2>
        <div><a href="portal_litoral_pagos.php" style="color:inherit">Volver al resumen</a></div>
      </div>
      <p class="meta">Solo abonados con saldo. Tocá WhatsApp: se abre WhatsApp Web y queda marcado. El mes que viene arranca de cero.</p>
      <div class="aviso-tabs">
        <a class="<?= $avisoVer === 'pendientes' ? 'on' : '' ?>" href="?aviso=1&amp;ver=pendientes" data-tab="pendientes">Pendientes (<?= (int)$nPendAviso ?>)</a>
        <a class="<?= $avisoVer === 'avisados' ? 'on' : '' ?>" href="?aviso=1&amp;ver=avisados" data-tab="avisados">Avisados (<?= (int)$nAvisadosCamp ?>)</a>
        <a class="<?= $avisoVer === 'todos' ? 'on' : '' ?>" href="?aviso=1&amp;ver=todos" data-tab="todos">Todos (<?= (int)$nCamp ?>)</a>
      </div>
      <?php
        $filasAviso = [];
        foreach ($campana as $it) {
            $cliId = trim((string)$it['cli']);
            $fechaAv = $avisoMapa[$cliId] ?? null;
            $estaAv = $fechaAv !== null;
            if ($avisoVer === 'pendientes' && $estaAv) {
                continue;
            }
            if ($avisoVer === 'avisados' && !$estaAv) {
                continue;
            }
            $phone = wa_phone_ar($it['tel'] ?? '');
            if ($phone === null) {
                continue;
            }
            $it['_avisado'] = $estaAv;
            $it['_fecha'] = $fechaAv;
            $it['_url'] = portal_wa_web_url($phone, $it['razon'], $cliId, $it['deuda'], $avisoPeriodo, $it['facturas'] ?? []);
            $filasAviso[] = $it;
        }
      ?>
      <div id="avisoLista">
      <?php if (!$filasAviso): ?>
        <p class="meta" id="avisoVacio">Nadie con deuda de abono este mes y teléfono, o ya avisaste a todos.</p>
      <?php else: ?>
        <?php foreach ($filasAviso as $it): ?>
          <div class="aviso-fila<?= !empty($it['_avisado']) ? ' ok' : '' ?>" data-cli="<?= h($it['cli']) ?>" data-avisado="<?= !empty($it['_avisado']) ? '1' : '0' ?>">
            <div>
              <strong><?= h($it['razon']) ?></strong>
              <div class="meta">N° <?= h($it['cli']) ?> · saldo <?= h(money_ar($it['deuda'])) ?></div>
              <div class="aviso-estado"><?php
                if (!empty($it['_avisado']) && !empty($it['_fecha'])) {
                    echo 'Avisado ' . h(date('d/m H:i', strtotime((string)$it['_fecha'])));
                }
              ?></div>
            </div>
            <div class="aviso-acciones">
              <button type="button" class="wa-btn" data-aviso-wa
                      data-cli="<?= h($it['cli']) ?>"
                      data-url="<?= h($it['_url']) ?>">WhatsApp</button>
              <button type="button" class="aviso-undo" data-aviso-undo
                      data-cli="<?= h($it['cli']) ?>"<?= empty($it['_avisado']) ? ' hidden' : '' ?>>Desmarcar</button>
            </div>
          </div>
        <?php endforeach; ?>
      <?php endif; ?>
      </div>
    </div>
    <?php endif; ?>
    <?php if (!$modoAviso): ?>
    <?php /* A avisar: oculto por ahora
    <details class="card lista-fold">
      <summary>
        <h2>A avisar</h2>
        <span class="count"><?= count($resumen['avisar']) ?></span>
        <span class="nota">Deuda y se puede mandar WhatsApp o correo</span>
      </summary>
      <div class="lista-cli">
        <?php if (!$resumen['avisar']): ?>
          <p class="meta">Nadie en esta lista.</p>
        <?php else: ?>
          <?php foreach ($resumen['avisar'] as $it): ?>
            <a href="?cli=<?= h(urlencode($it['cli'])) ?>">
              <span>
                <strong><?= h($it['razon']) ?></strong>
                <span class="meta"> N° <?= h($it['cli']) ?></span>
                <?php if (!empty($it['vencido'])): ?><span class="tag"> sujeto a corte</span><?php endif; ?>
              </span>
              <span><?= h(money_ar($it['deuda'])) ?></span>
            </a>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
    </details>
    */ ?>
    <details class="card lista-fold">
      <summary>
        <h2>Completar ficha</h2>
        <span class="count"><?= count($resumen['completar']) ?></span>
        <span class="nota">Deuda y falta teléfono o correo válido</span>
      </summary>
      <div class="lista-cli">
        <?php if (!$resumen['completar']): ?>
          <p class="meta">Nadie en esta lista.</p>
        <?php else: ?>
          <?php foreach ($resumen['completar'] as $it): ?>
            <a href="?cli=<?= h(urlencode($it['cli'])) ?>">
              <span>
                <strong><?= h($it['razon']) ?></strong>
                <span class="meta"> N° <?= h($it['cli']) ?></span>
                <?php if (empty($it['tel_ok'])): ?><span class="tag"> tel</span><?php endif; ?>
                <?php if (empty($it['mail_ok'])): ?><span class="tag"> mail</span><?php endif; ?>
              </span>
              <span><?= h(money_ar($it['deuda'])) ?></span>
            </a>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
    </details>
    <details class="card lista-fold">
      <summary>
        <h2>Últimos pagos online</h2>
        <span class="count"><?= count($pagosOnline) ?></span>
        <span class="nota">Mercado Pago del portal (usuario PORTAL)</span>
      </summary>
      <div class="lista-cli">
        <?php if (!$pagosOnline): ?>
          <p class="meta">Todavía no hay pagos online registrados.</p>
        <?php else: ?>
          <?php foreach ($pagosOnline as $it): ?>
            <a href="?cli=<?= h(urlencode($it['cli'])) ?>">
              <span>
                <strong><?= h($it['razon']) ?></strong>
                <span class="meta"> N° <?= h($it['cli']) ?> · <?= h($it['fecha']) ?> · <?= h($it['rc']) ?></span>
              </span>
              <span><?= h(money_ar($it['total'])) ?></span>
            </a>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
    </details>
    <?php endif; ?>
    <?php endif; ?>
  <?php endif; ?>

  <?php if ($error): ?>
    <div class="err"><?= h($error) ?></div>
  <?php endif; ?>
  <?php if (($_GET['pago'] ?? '') === 'ok'): ?>
    <div class="ok-pago">Recibimos tu pago. Puede tardar unos minutos en verse en el saldo.</div>
  <?php elseif (($_GET['pago'] ?? '') === 'error'): ?>
    <div class="err">El pago no se completó. Podés intentar de nuevo.</div>
  <?php elseif (($_GET['pago'] ?? '') === 'pendiente'): ?>
    <div class="ok-pago">El pago quedó pendiente en Mercado Pago. Cuando se acredite, se va a ver en el saldo.</div>
  <?php endif; ?>

  <?php if (!$cliente && count($candidatos) > 1): ?>
    <div class="card">
      <h2 style="margin-top:0;font-size:1.05rem;">Elegí el cliente</h2>
      <p class="meta">Encontramos más de un resultado para “<?= h($codigoIngresado) ?>”.</p>
      <div class="cand-list">
        <?php foreach ($candidatos as $c): ?>
          <a class="cand" href="?cli=<?= h(urlencode($c['NumeroCliente'])) ?>">
            <strong><?= h($c['RazonSocial']) ?></strong>
            <span class="meta">N° <?= h($c['NumeroCliente']) ?><?= $c['Cuit'] !== '' ? ' · Doc ' . h($c['Cuit']) : '' ?></span>
          </a>
        <?php endforeach; ?>
      </div>
    </div>
  <?php endif; ?>

  <?php if ($cliente): ?>
    <div class="card">
      <div class="head">
        <h2><?= h($cliente['RazonSocial']) ?></h2>
        <div>N° <?= h($cliente['NumeroCliente']) ?> · <a href="portal_litoral_pagos.php" style="color:inherit">Volver al resumen</a></div>
      </div>
      <div class="meta">
        <?php if ($cliente['Cuit'] !== ''): ?>CUIT/DNI: <?= h($cliente['Cuit']) ?><br><?php endif; ?>
        <?php
          $telMostrar = trim((string)($cliente['Telefono'] ?? ''));
          $mailMostrar = trim((string)($cliente['Email'] ?? ''));
        ?>
        <div class="dato-fila">
          <?php if ($telOk): ?>
            <span>Tel: <?= h($telMostrar) ?></span>
          <?php else: ?>
            <span class="dato-mal"><?= $telMostrar === '' ? 'Tel: sin cargar' : ('Tel: ' . h($telMostrar) . ' (inválido)') ?></span>
          <?php endif; ?>
          <button type="button" class="contacto-mini<?= $telOk ? '' : ' alerta' ?>" data-campo="tel"
                  data-cli="<?= h($cliente['NumeroCliente']) ?>"
                  data-valor="<?= h($telMostrar) ?>">Actualizar</button>
        </div>
        <div class="dato-fila">
          <?php if ($mailOk): ?>
            <span>Email: <?= h($mailMostrar) ?></span>
          <?php else: ?>
            <span class="dato-mal"><?= $mailMostrar === '' ? 'Email: sin cargar' : ('Email: ' . h($mailMostrar) . ' (inválido)') ?></span>
          <?php endif; ?>
          <button type="button" class="contacto-mini<?= $mailOk ? '' : ' alerta' ?>" data-campo="email"
                  data-cli="<?= h($cliente['NumeroCliente']) ?>"
                  data-valor="<?= h($mailMostrar) ?>">Actualizar</button>
        </div>
        <?php if ($cliente['Localidad'] !== ''): ?>Localidad: <?= h($cliente['Localidad']) ?><?php if ($cliente['Direccion'] !== ''): ?> — <?= h($cliente['Direccion']) ?><?php endif; ?><br><?php endif; ?>
      </div>

      <?php if ($saldoTotal > 0.009): ?>
      <div class="saldo">
        <small>Saldo total adeudado</small>
        <strong><?= h(money_ar($saldoTotal)) ?></strong>
      </div>
      <?php else: ?>
      <div class="saldo al-dia">
        <strong>¡Estás al día!</strong>
        <small>No tenés deuda pendiente de Litoral.</small>
      </div>
      <?php endif; ?>

      <div class="actions">
        <?php if ($waUrl): ?>
          <a class="wa-btn" href="<?= h($waUrl) ?>" target="_blank" rel="noopener"
             data-marcar-aviso="<?= h($cliente['NumeroCliente']) ?>">
            <svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false">
              <path fill="#ffffff" d="M12.04 2C6.58 2 2.15 6.4 2.15 11.84c0 1.99.59 3.85 1.6 5.4L2 22l4.92-1.7a9.86 9.86 0 0 0 5.12 1.42h.01c5.46 0 9.89-4.4 9.89-9.84C21.94 6.4 17.5 2 12.04 2zm5.76 13.99c-.24.67-1.18 1.23-1.93 1.39-.51.11-1.18.2-3.43-.74-2.88-1.19-4.73-4.1-4.88-4.29-.14-.19-1.2-1.6-1.2-3.05 0-1.45.76-2.16 1.03-2.45.27-.29.59-.36.79-.36h.59c.19 0 .45-.07.7.54.24.61.83 2.02.9 2.17.07.15.12.32.02.52-.1.19-.14.32-.29.49-.14.17-.31.38-.44.51-.14.14-.29.29-.12.56.17.27.74 1.22 1.59 1.98 1.1.97 2.02 1.28 2.3 1.42.29.15.45.12.62-.07.17-.19.7-.81.89-1.09.19-.27.38-.23.64-.14.27.1 1.7.8 1.99.95.29.14.49.22.56.34.07.12.07.7-.17 1.37z"/>
            </svg>
            <span>Enviar por WhatsApp</span>
          </a>
        <?php else: ?>
          <span class="wa-miss" title="Cargá un teléfono válido en la ficha del cliente">WhatsApp no disponible (sin teléfono)</span>
        <?php endif; ?>

        <?php if ($canEmail): ?>
          <button type="button" class="mail-btn" id="btnMail"
                  data-cli="<?= h($cliente['NumeroCliente']) ?>"
                  data-email="<?= h($cliente['Email']) ?>">
            <svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false">
              <path fill="#ffffff" d="M20 4H4c-1.1 0-2 .9-2 2v12c0 1.1.9 2 2 2h16c1.1 0 2-.9 2-2V6c0-1.1-.9-2-2-2zm0 4-8 5L4 8V6l8 5 8-5v2z"/>
            </svg>
            <span>Enviar por correo</span>
          </button>
        <?php else: ?>
          <span class="mail-miss" title="Cargá un email válido en la ficha del cliente">Correo no disponible (sin email)</span>
        <?php endif; ?>

        <button type="button" class="mail-test-btn" id="btnMailTest"
                data-cli="<?= h($cliente['NumeroCliente']) ?>"
                title="Envía una copia de prueba a ">
          <span>Prueba correo</span>
        </button>
      </div>

      <?php if ($waUrl): ?>
      <div class="wa-qr-box">
        <div id="waQrCanvas" class="wa-qr-canvas" data-wa="<?= h($waUrl) ?>" aria-label="QR WhatsApp del cliente"></div>
        <div class="wa-qr-help">
          <strong>QR WhatsApp (este cliente)</strong><br>
          Escanealo con el celular que tenga el WhatsApp Business de Barrios.
          Se abre el chat con <em>este</em> cliente y el texto ya armado; solo tocás Enviar.<br>
          <span style="display:block;margin-top:.35rem;font-size:.82rem;">
            No hace falta “datos del celular” del cliente: el QR ya lleva su número de la ficha.
            Quien escanea es quien aparece como remitente.
          </span>
        </div>
      </div>
      <script src="assets/qrcode.min.js"></script>
      <script>
      (function () {
        var el = document.getElementById('waQrCanvas');
        if (!el || typeof QRCode === 'undefined') return;
        var url = el.getAttribute('data-wa') || '';
        if (!url) return;
        el.innerHTML = '';
        new QRCode(el, {
          text: url,
          width: 180,
          height: 180,
          correctLevel: QRCode.CorrectLevel.M
        });
      })();
      </script>
      <?php endif; ?>
    </div>

    <div class="card">
      <h2 style="margin-top:0;font-size:1.05rem;">Movimientos abiertos</h2>
      <?php if (!$abiertos): ?>
        <p class="meta">No hay deuda pendiente de Litoral.</p>
      <?php else: ?>
        <div class="mobile">
          <?php render_mov_cards($abiertos, true, $cliente['NumeroCliente']); ?>
        </div>
        <div class="desk">
          <table>
            <thead>
              <tr>
                <th>Período</th>
                <th>Factura</th>
                <th>Medio</th>
                <th>Estado</th>
                <th class="right">Saldo</th>
                <th>PDF</th>
              </tr>
            </thead>
            <tbody>
            <?php foreach ($abiertos as $r): ?>
              <tr>
                <td><?= h($r['periodo']) ?><div class="meta"><?= h($r['fecha']) ?></div></td>
                <td><?= h($r['tipo'] . ' ' . $r['letra'] . ' ' . $r['factura']) ?></td>
                <td><?= h($r['medio']) ?></td>
                <td><span class="badge <?= h($r['estado_cls']) ?>"><?= h($r['estado']) ?></span></td>
                <td class="right"><?= h(money_ar($r['saldo'])) ?></td>
                <td>
                  <?= pdf_btn_html($r['pdf_url'] ?? null) ?>
                </td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>

      <?php if ($pagados): ?>
        <details>
          <summary>Historial pagados (<?= count($pagados) ?>)</summary>
          <div class="mobile">
            <?php render_mov_cards($pagados, false); ?>
          </div>
          <div class="desk">
            <table>
              <thead>
                <tr>
                  <th>Período</th>
                  <th>Factura</th>
                  <th>Estado</th>
                  <th class="right">Monto</th>
                  <th>PDF</th>
                </tr>
              </thead>
              <tbody>
              <?php foreach ($pagados as $r): ?>
                <tr>
                  <td><?= h($r['periodo']) ?></td>
                  <td><?= h($r['tipo'] . ' ' . $r['letra'] . ' ' . $r['factura']) ?></td>
                  <td><span class="badge ok">Pagado</span></td>
                  <td class="right"><?= h(money_ar($r['total'])) ?></td>
                  <td>
                    <?= pdf_btn_html($r['pdf_url'] ?? null) ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </details>
      <?php endif; ?>
    </div>
  <?php endif; ?>
</main>
<?php if ($cliente): ?>
<div id="contactoOverlay" class="pago-overlay" hidden>
  <div class="pago-box contacto-box" role="dialog" aria-labelledby="contactoTitulo">
    <h2 id="contactoTitulo">Actualizar dato</h2>
    <p class="meta" id="contactoMeta">Se guarda en la ficha del cliente. El otro dato no se toca.</p>
    <div id="contactoBloqueTel">
      <label for="contactoTel">Teléfono</label>
      <input id="contactoTel" type="text" maxlength="30" inputmode="tel" autocomplete="tel">
      <p class="hint">Celular con código de área. Al menos 8 dígitos.</p>
    </div>
    <div id="contactoBloqueEmail">
      <label for="contactoEmail">Correo</label>
      <input id="contactoEmail" type="email" maxlength="50" autocomplete="email">
    </div>
    <button type="button" class="pago-cta" id="contactoGuardar" style="margin-top:1rem">Guardar</button>
    <button type="button" class="pago-close" id="contactoCerrar">Cerrar</button>
  </div>
</div>
<script>
(function () {
  function bindMail(btn, opts) {
    if (!btn) return;
    var label = btn.querySelector('span');
    var idle = label ? label.textContent : '';
    btn.addEventListener('click', function () {
      if (btn.disabled) return;
      var cli = btn.getAttribute('data-cli') || '';
      var msg = opts.confirm;
      if (!window.confirm(msg)) return;
      btn.disabled = true;
      if (label) label.textContent = 'Enviando…';
      var body = new FormData();
      body.append('cli', cli);
      if (opts.test) body.append('test', '1');
      if (opts.simple) body.append('simple', '1');
      fetch('portal_litoral_mail.php', { method: 'POST', body: body, credentials: 'same-origin' })
        .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, j: j }; }); })
        .then(function (res) {
          if (res.j && res.j.ok) {
            alert(res.j.message || 'Correo enviado');
          } else {
            alert((res.j && res.j.error) ? res.j.error : 'No se pudo enviar el correo');
          }
        })
        .catch(function () {
          alert('Error de red al enviar el correo');
        })
        .finally(function () {
          btn.disabled = false;
          if (label) label.textContent = idle;
        });
    });
  }

  var btnMail = document.getElementById('btnMail');
  if (btnMail) {
    var email = btnMail.getAttribute('data-email') || '';
    bindMail(btnMail, {
      test: false,
      confirm: '¿Enviar el estado de cuenta con los PDF a ' + email + '?'
    });
  }

  bindMail(document.getElementById('btnMailTest'), {
    test: true,
    confirm: '¿Enviar PRUEBA a ? (mismo contenido/PDF del cliente actual)'
  });

  var contactoOverlay = document.getElementById('contactoOverlay');
  var contactoTel = document.getElementById('contactoTel');
  var contactoEmail = document.getElementById('contactoEmail');
  var contactoGuardar = document.getElementById('contactoGuardar');
  var contactoCerrar = document.getElementById('contactoCerrar');
  var contactoTitulo = document.getElementById('contactoTitulo');
  var bloqueTel = document.getElementById('contactoBloqueTel');
  var bloqueEmail = document.getElementById('contactoBloqueEmail');
  var campoActivo = 'tel';
  var cliActivo = '';
  function cerrarContacto() {
    if (contactoOverlay) contactoOverlay.hidden = true;
  }
  function abrirContacto(btn) {
    campoActivo = btn.getAttribute('data-campo') || 'tel';
    cliActivo = btn.getAttribute('data-cli') || '';
    var valor = btn.getAttribute('data-valor') || '';
    if (contactoTitulo) {
      contactoTitulo.textContent = campoActivo === 'tel' ? 'Actualizar teléfono' : 'Actualizar correo';
    }
    if (bloqueTel) bloqueTel.hidden = campoActivo !== 'tel';
    if (bloqueEmail) bloqueEmail.hidden = campoActivo !== 'email';
    if (contactoTel) contactoTel.value = campoActivo === 'tel' ? valor : '';
    if (contactoEmail) contactoEmail.value = campoActivo === 'email' ? valor : '';
    if (contactoOverlay) contactoOverlay.hidden = false;
    if (campoActivo === 'tel' && contactoTel) contactoTel.focus();
    if (campoActivo === 'email' && contactoEmail) contactoEmail.focus();
  }
  document.querySelectorAll('.contacto-mini').forEach(function (btn) {
    btn.addEventListener('click', function () { abrirContacto(btn); });
  });
  if (contactoCerrar) contactoCerrar.addEventListener('click', cerrarContacto);
  if (contactoOverlay) {
    contactoOverlay.addEventListener('click', function (e) {
      if (e.target === contactoOverlay) cerrarContacto();
    });
  }
  if (contactoGuardar) {
    contactoGuardar.addEventListener('click', function () {
      if (contactoGuardar.disabled) return;
      contactoGuardar.disabled = true;
      var fd = new FormData();
      fd.append('cli', cliActivo);
      fd.append('campo', campoActivo);
      if (campoActivo === 'tel') {
        fd.append('tel', contactoTel ? contactoTel.value : '');
      } else {
        fd.append('email', contactoEmail ? contactoEmail.value : '');
      }
      fetch('portal_litoral_cliente.php', { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, j: j }; }); })
        .then(function (res) {
          var j = res.j || {};
          if (!j.ok) {
            alert(j.error || 'No se pudo guardar');
            return;
          }
          window.location.reload();
        })
        .catch(function () {
          alert('Error de red al guardar el contacto');
        })
        .finally(function () {
          contactoGuardar.disabled = false;
        });
    });
  }
})();
</script>
<?php endif; ?>
<script src="assets/portal_litoral_busca.js"></script>
<script>
(function () {
  var caja = document.getElementById('campanaAviso');
  if (!caja) {
    document.querySelectorAll('[data-marcar-aviso]').forEach(function (el) {
      el.addEventListener('click', function () {
        var fd = new FormData();
        fd.append('cli', el.getAttribute('data-marcar-aviso') || '');
        fd.append('accion', 'marcar');
        fetch('portal_litoral_aviso.php', { method: 'POST', body: fd, credentials: 'same-origin' });
      });
    });
    return;
  }
  var periodo = caja.getAttribute('data-periodo') || '';
  var ver = caja.getAttribute('data-ver') || 'pendientes';
  var lista = document.getElementById('avisoLista');
  var nPend = parseInt(caja.getAttribute('data-n-pend') || '0', 10) || 0;
  var nAvis = parseInt(caja.getAttribute('data-n-avis') || '0', 10) || 0;
  var nTot = parseInt(caja.getAttribute('data-n-tot') || '0', 10) || 0;

  function setTabCounts() {
    caja.querySelectorAll('.aviso-tabs a[data-tab]').forEach(function (a) {
      var t = a.getAttribute('data-tab');
      var n = t === 'pendientes' ? nPend : (t === 'avisados' ? nAvis : nTot);
      var label = t === 'pendientes' ? 'Pendientes' : (t === 'avisados' ? 'Avisados' : 'Todos');
      a.textContent = label + ' (' + n + ')';
    });
    caja.setAttribute('data-n-pend', String(nPend));
    caja.setAttribute('data-n-avis', String(nAvis));
  }

  function ensureVacio() {
    if (!lista) return;
    var hay = lista.querySelector('.aviso-fila');
    var vacio = document.getElementById('avisoVacio');
    if (hay) {
      if (vacio) vacio.remove();
      return;
    }
    if (!vacio) {
      vacio = document.createElement('p');
      vacio.className = 'meta';
      vacio.id = 'avisoVacio';
      vacio.textContent = ver === 'pendientes'
        ? 'No quedan pendientes con teléfono.'
        : (ver === 'avisados' ? 'No hay avisados en esta lista.' : 'Nadie en la lista.');
      lista.appendChild(vacio);
    }
  }

  function sacarFila(fila) {
    if (!fila || !fila.parentNode) return;
    fila.style.transition = 'opacity .18s ease, max-height .22s ease';
    fila.style.opacity = '0';
    fila.style.maxHeight = fila.offsetHeight + 'px';
    fila.style.overflow = 'hidden';
    requestAnimationFrame(function () {
      fila.style.maxHeight = '0';
      fila.style.margin = '0';
      fila.style.paddingTop = '0';
      fila.style.paddingBottom = '0';
    });
    setTimeout(function () {
      if (fila.parentNode) fila.parentNode.removeChild(fila);
      ensureVacio();
    }, 230);
  }

  function marcar(cli, accion, cb) {
    if (!cli) return;
    var fd = new FormData();
    fd.append('cli', cli);
    fd.append('accion', accion);
    if (periodo) fd.append('periodo', periodo);
    fetch('portal_litoral_aviso.php', { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (j) { if (cb) cb(j); })
      .catch(function () { alert('No se pudo guardar el aviso'); });
  }

  caja.addEventListener('click', function (e) {
    var wa = e.target.closest('[data-aviso-wa]');
    if (wa) {
      var url = wa.getAttribute('data-url') || '';
      var cli = wa.getAttribute('data-cli') || '';
      if (url) window.open(url, 'wa_barrios');
      marcar(cli, 'marcar', function (j) {
        if (!j || !j.ok) {
          alert((j && j.error) || 'No se pudo marcar');
          return;
        }
        var fila = wa.closest('.aviso-fila');
        if (!fila) return;
        var ya = fila.getAttribute('data-avisado') === '1';
        if (!ya) {
          nPend = Math.max(0, nPend - 1);
          nAvis += 1;
          setTabCounts();
        }
        fila.setAttribute('data-avisado', '1');
        fila.classList.add('ok');
        var est = fila.querySelector('.aviso-estado');
        if (est) est.textContent = 'Avisado ' + (j.fecha || '');
        var undo = fila.querySelector('[data-aviso-undo]');
        if (undo) undo.hidden = false;
        if (ver === 'pendientes') {
          sacarFila(fila);
        }
      });
      return;
    }
    var undoBtn = e.target.closest('[data-aviso-undo]');
    if (undoBtn) {
      var cliU = undoBtn.getAttribute('data-cli') || '';
      marcar(cliU, 'desmarcar', function (j) {
        if (!j || !j.ok) return;
        var fila = undoBtn.closest('.aviso-fila');
        if (!fila) return;
        var ya = fila.getAttribute('data-avisado') === '1';
        if (ya) {
          nAvis = Math.max(0, nAvis - 1);
          nPend += 1;
          setTabCounts();
        }
        fila.setAttribute('data-avisado', '0');
        fila.classList.remove('ok');
        var est = fila.querySelector('.aviso-estado');
        if (est) est.textContent = '';
        undoBtn.hidden = true;
        if (ver === 'avisados') {
          sacarFila(fila);
        }
      });
    }
  });
})();
</script>
</body>
</html>
