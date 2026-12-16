<?php
/**
 * CtaCte general para las chicas de pagos.
 * Misma lógica que Litoral Pago de Cliente: solo Marca 2 (CtaCte).
 * Contado/tarjeta (Marca 1) no se lista aunque el saldo en CabVenta haya quedado mal.
 * FC1 de CtaCte se ven (efectivo, sin cobro MP).
 */
date_default_timezone_set('America/Argentina/Buenos_Aires');
require_once __DIR__ . '/menu_sistema_auth.inc.php';
require_once __DIR__ . '/portal_litoral_filtro.php';
require_once __DIR__ . '/portal_litoral_nav.inc.php';

$esSuggest = isset($_GET['suggest']);
menu_sistema_require('pagos', $esSuggest);

$puedePdfFc1 = portal_usuario_puede_pdf_fc1();

if ($esSuggest) {
    try {
        /** @var PDO $connSug */
        $connSug = require __DIR__ . '/conexionQr.php';
        portal_salida_suggest_todos($connSug);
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

function medio_tipo($tipo) {
    $t = strtoupper(rtrim((string)$tipo));
    if ($t === 'FC1') {
        return 'Efectivo';
    }
    if ($t === 'ND' || $t === 'ND1') {
        return 'Nota de débito';
    }
    if ($t === 'AJC') {
        return 'Ajuste';
    }
    return 'CtaCte';
}

function proyecto_label(array $r) {
    $nom = trim((string)($r['proyecto_nom'] ?? ''));
    $cod = trim((string)($r['proyecto'] ?? ''));
    if ($nom !== '') {
        return $nom;
    }
    if ($cod !== '') {
        return $cod;
    }
    return 'sin proyecto';
}

function tipo_pasa_filtro_ver($tipo, $ver)
{
    $t = strtoupper(rtrim((string)$tipo));
    if ($ver === 'fc1') {
        return $t === 'FC1';
    }
    if ($ver === 'fc') {
        return $t !== 'FC1';
    }
    return true;
}

function deuda_flags($nNoFc1, $nFc1)
{
    return [
        'tiene_fc' => (int)$nNoFc1 > 0,
        'tiene_fc1' => (int)$nFc1 > 0,
    ];
}

function pdf_exists($tipo, $letra, $pto, $num) {
    global $puedePdfFc1;
    $t = strtoupper(rtrim((string)$tipo));
    if ($t === 'FC1') {
        return !empty($puedePdfFc1);
    }
    return portal_pdf_existe($tipo, $letra, $pto, $num);
}

function pdf_url($cli, $tipo, $letra, $pto, $num) {
    $t = strtoupper(rtrim((string)$tipo));
    $script = ($t === 'FC1') ? 'portal_pagos_fc1_pdf.php' : 'portal_pagos_pdf.php';
    return $script . '?' . http_build_query([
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

function wa_icon_svg() {
    return '<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false">'
        . '<path fill="currentColor" d="M12.04 2C6.58 2 2.15 6.4 2.15 11.84c0 1.99.59 3.85 1.6 5.4L2 22l4.92-1.7a9.86 9.86 0 0 0 5.12 1.42h.01c5.46 0 9.89-4.4 9.89-9.84C21.94 6.4 17.5 2 12.04 2zm5.76 13.99c-.24.67-1.18 1.23-1.93 1.39-.51.11-1.18.2-3.43-.74-2.88-1.19-4.73-4.1-4.88-4.29-.14-.19-1.2-1.6-1.2-3.05 0-1.45.76-2.16 1.03-2.45.27-.29.59-.36.79-.36h.59c.19 0 .45-.07.7.54.24.61.83 2.02.9 2.17.07.15.12.32.02.52-.1.19-.14.32-.29.49-.14.17-.31.38-.44.51-.14.14-.29.29-.12.56.17.27.74 1.22 1.59 1.98 1.1.97 2.02 1.28 2.3 1.42.29.15.45.12.62-.07.17-.19.7-.81.89-1.09.19-.27.38-.23.64-.14.27.1 1.7.8 1.99.95.29.14.49.22.56.34.07.12.07.7-.17 1.37z"/>'
        . '</svg>';
}

function wa_icon_html($url, array $meta = []) {
    if (!$url) {
        return '<span class="wa-icon miss" title="Completá el teléfono para enviar">'. wa_icon_svg() . '</span>';
    }
    $attrs = ' class="wa-icon js-wa-send" href="' . h($url) . '" target="wa_barrios" rel="noopener"'
        . ' title="Enviar esta factura por WhatsApp" aria-label="Enviar esta factura por WhatsApp"';
    foreach (['cli', 'origen', 'mensaje', 'telefono', 'saldo'] as $k) {
        if (!array_key_exists($k, $meta) || $meta[$k] === null || $meta[$k] === '') {
            continue;
        }
        $attrs .= ' data-' . $k . '="' . h((string)$meta[$k]) . '"';
    }
    return '<a' . $attrs . '>' . wa_icon_svg() . '</a>';
}

function acc_btns_html(array $r) {
    $meta = [
        'cli' => $r['wa_cli'] ?? '',
        'origen' => 'ctacte_fc',
        'mensaje' => $r['wa_msg'] ?? '',
        'telefono' => $r['wa_tel'] ?? '',
        'saldo' => isset($r['saldo']) ? (string)round((float)$r['saldo'], 2) : '',
    ];
    return '<div class="acc-btns">' . pdf_btn_html($r['pdf_url'] ?? null) . wa_icon_html($r['wa_url'] ?? null, $meta) . '</div>';
}

function fac_label(array $r) {
    $fac = trim(($r['tipo'] ?? '') . ' ' . ($r['letra'] ?? '') . ' ' . ($r['pto'] ?? '') . '-' . ($r['factura'] ?? ''));
    return preg_replace('/\s+/', ' ', $fac);
}

function public_base_url() {
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    if ($host === '' || preg_match('/^(localhost|127\.0\.0\.1)(:\d+)?$/i', $host)) {
        return 'https://mpbarrios.ngrok.dev';
    }
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || ((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    return ($https ? 'https' : 'http') . '://' . $host;
}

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
    if (strlen($d) >= 10 && substr($d, 2, 2) === '15') {
        $d = substr($d, 0, 2) . substr($d, 4);
    } elseif (str_starts_with($d, '15') && strlen($d) >= 10) {
        $d = substr($d, 2);
    }
    return '54' . $d;
}

function build_wa_ctacte_mensaje(array $cliente, array $abiertos, $saldoTotal) {
    $base = public_base_url();
    $cli = $cliente['NumeroCliente'];
    $link = $base . '/portal_pagos.php?' . http_build_query(['cli' => $cli]);
    $nombre = $cliente['RazonSocial'];
    $lines = [];
    $lines[] = "Hola {$nombre}, te compartimos el estado de tu cuenta:";
    $lines[] = '';
    if ($saldoTotal > 0.009) {
        $lines[] = 'Saldo adeudado: *' . money_ar($saldoTotal) . '*';
        $lines[] = '';
        $lines[] = 'Comprobantes pendientes:';
        $max = 12;
        $n = count($abiertos);
        $slice = $n > $max ? array_slice($abiertos, 0, $max) : $abiertos;
        foreach ($slice as $r) {
            $fac = trim($r['tipo'] . ' ' . $r['letra'] . ' ' . $r['pto'] . '-' . $r['factura']);
            $fac = preg_replace('/\s+/', ' ', $fac);
            $extra = (strtoupper((string)$r['tipo']) === 'FC1') ? ' (efectivo)' : '';
            $lines[] = "• {$r['fecha']} | {$fac} | " . money_ar($r['saldo']) . $extra;
        }
        if ($n > $max) {
            $lines[] = '• y ' . ($n - $max) . ' comprobantes más';
        }
        $lines[] = '';
        $lines[] = 'Consultá y pagá acá:';
        $lines[] = $link;
    } else {
        $lines[] = 'Según nuestros registros, *estás al día*.';
        $lines[] = '';
        $lines[] = 'Tu cuenta:';
        $lines[] = $link;
    }
    $lines[] = '';
    $lines[] = 'Barrios Computación';
    return implode("\n", $lines);
}

function build_wa_ctacte_url(array $cliente, array $abiertos, $saldoTotal) {
    $phone = wa_phone_ar($cliente['Telefono'] ?? '');
    if ($phone === null) {
        return null;
    }
    $text = build_wa_ctacte_mensaje($cliente, $abiertos, $saldoTotal);
    return 'https://web.whatsapp.com/send?phone=' . $phone . '&text=' . rawurlencode($text);
}

function build_wa_fc_mensaje(array $cliente, array $r) {
    $base = public_base_url();
    $nombre = $cliente['RazonSocial'];
    $fac = fac_label($r);
    $extra = (strtoupper((string)($r['tipo'] ?? '')) === 'FC1') ? ' (efectivo)' : '';
    $lines = [
        "Hola {$nombre}, te enviamos este comprobante:",
        '',
        "• {$r['fecha']} | {$fac} | " . money_ar($r['saldo']) . $extra,
    ];
    if (!empty($r['pdf_url'])) {
        $lines[] = $base . '/' . ltrim((string)$r['pdf_url'], '/');
    }
    $lines[] = '';
    $lines[] = 'Consultá y pagá tu cuenta acá:';
    $lines[] = $base . '/portal_pagos.php?' . http_build_query(['cli' => $cliente['NumeroCliente']]);
    $lines[] = '';
    $lines[] = 'Barrios Computación';
    return implode("\n", $lines);
}

function build_wa_fc_url(array $cliente, array $r) {
    $phone = wa_phone_ar($cliente['Telefono'] ?? '');
    if ($phone === null) {
        return null;
    }
    $text = build_wa_fc_mensaje($cliente, $r);
    return 'https://web.whatsapp.com/send?phone=' . $phone . '&text=' . rawurlencode($text);
}

function period_from_detalle($detalle, $fecha) {
    $d = mb_strtoupper(trim((string)$detalle), 'UTF-8');
    $periodo = null;
    if (preg_match('/\b(ENERO|FEBRERO|MARZO|ABRIL|MAYO|JUNIO|JULIO|AGOSTO|SEPTIEMBRE|OCTUBRE|NOVIEMBRE|DICIEMBRE)(?:\s*\/\s*(ENERO|FEBRERO|MARZO|ABRIL|MAYO|JUNIO|JULIO|AGOSTO|SEPTIEMBRE|OCTUBRE|NOVIEMBRE|DICIEMBRE))?\b/u', $d, $m)) {
        $periodo = isset($m[2]) && $m[2] !== '' ? ($m[1] . '/' . $m[2]) : $m[1];
    }
    $ts = $fecha ? strtotime((string)$fecha) : false;
    if ($periodo !== null && $ts) {
        return $periodo . ' ' . date('Y', $ts);
    }
    if ($ts) {
        $meses = [1=>'Enero',2=>'Febrero',3=>'Marzo',4=>'Abril',5=>'Mayo',6=>'Junio',7=>'Julio',8=>'Agosto',9=>'Septiembre',10=>'Octubre',11=>'Noviembre',12=>'Diciembre'];
        return $meses[(int)date('n', $ts)] . ' ' . date('Y', $ts);
    }
    return $periodo ?: '—';
}

function portal_ctacte_deudores(PDO $conn)
{
    // Listado = misma base que Litoral cargarImpagos: Marca 2 + saldo > 0.
    // Solo FC = FC + ND/FCA/etc. (todo menos FC1). Solo FC1 = efectivo CtaCte.
    $conn->setAttribute(PDO::SQLSRV_ATTR_QUERY_TIMEOUT, 25);
    $tipos = portal_sql_tipos_ctacte('v.cvetco_Cod');
    $marca = portal_sql_es_marca_ctacte('v.cve_MarcaCdoCtaCteBcoTarj');
    $st = $conn->query("
        SELECT
            RTRIM(cli.cli_Cod) AS cli,
            MAX(RTRIM(cli.cli_RazSoc)) AS razon,
            MAX(RTRIM(ISNULL(cli.cli_Tel,''))) AS tel,
            MAX(RTRIM(ISNULL(cli.cli_Loc,''))) AS loc,
            CAST(SUM(CAST(v.cve_SaldoMonLoc AS decimal(18,2))) AS decimal(18,2)) AS cta,
            CONVERT(varchar(10), MAX(v.cve_FEmision), 120) AS ult_compra,
            CAST(DATEDIFF(day, MAX(v.cve_FEmision), GETDATE()) AS int) AS dias,
            CAST(SUM(CASE WHEN RTRIM(v.cvetco_Cod) <> 'FC1' THEN CAST(v.cve_SaldoMonLoc AS decimal(18,2)) ELSE 0 END) AS decimal(18,2)) AS saldo_fc,
            CAST(SUM(CASE WHEN RTRIM(v.cvetco_Cod) = 'FC1' THEN CAST(v.cve_SaldoMonLoc AS decimal(18,2)) ELSE 0 END) AS decimal(18,2)) AS saldo_fc1,
            SUM(CASE WHEN RTRIM(v.cvetco_Cod) = 'FC' THEN 1 ELSE 0 END) AS n_fc,
            SUM(CASE WHEN RTRIM(v.cvetco_Cod) = 'FC1' THEN 1 ELSE 0 END) AS n_fc1,
            SUM(CASE WHEN RTRIM(v.cvetco_Cod) NOT IN ('FC', 'FC1') THEN 1 ELSE 0 END) AS n_otros,
            SUM(CASE WHEN RTRIM(v.cvetco_Cod) <> 'FC1' THEN 1 ELSE 0 END) AS n_no_fc1
        FROM CabVenta v
        INNER JOIN Clientes cli ON " . portal_sql_mismo_cli('cli.cli_Cod', 'v.cve_CodCli') . "
        WHERE ISNULL(v.cve_Anulado, 0) = 0
          AND ISNULL(v.cve_SaldoMonLoc, 0) > 0.009
          AND {$marca}
          AND {$tipos}
        GROUP BY RTRIM(cli.cli_Cod)
        HAVING SUM(CAST(v.cve_SaldoMonLoc AS decimal(18,2))) > 0.009
        ORDER BY SUM(CAST(v.cve_SaldoMonLoc AS decimal(18,2))) DESC
    ");
    $rows = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $flags = deuda_flags($r['n_no_fc1'] ?? 0, $r['n_fc1'] ?? 0);
        $r['tiene_fc'] = $flags['tiene_fc'];
        $r['tiene_fc1'] = $flags['tiene_fc1'];
        $rows[] = $r;
    }
    return $rows;
}

function portal_ctacte_saldo_cli(PDO $conn, $cli)
{
    // CtaCte neta = solo Marca 2 (como damemontoctacte / cargarImpagos de Litoral).
    // NO usar AACtaCteSaldo (tabla auxiliar que a veces queda vieja).
    // NO sumar Contado/tarjeta (Marca 1) aunque el saldo haya quedado abierto por error.
    $marca = portal_sql_es_marca_ctacte('v.cve_MarcaCdoCtaCteBcoTarj');
    $tipos = portal_sql_tipos_ctacte('v.cvetco_Cod');
    $st = $conn->prepare("
        SELECT
            CAST(ISNULL(SUM(CASE
                WHEN {$marca} AND {$tipos} AND ISNULL(v.cve_SaldoMonLoc, 0) > 0.009
                THEN ISNULL(v.cve_SaldoMonLoc, 0) ELSE 0 END), 0) AS decimal(18,2)) AS cta,
            CONVERT(varchar(10), MAX(CASE
                WHEN {$tipos}
                THEN v.cve_FEmision END), 120) AS ult_compra,
            CONVERT(varchar(10), MAX(CASE
                WHEN RTRIM(v.cvetco_Cod) LIKE 'RC%'
                THEN v.cve_FEmision END), 120) AS ult_pago
        FROM CabVenta v
        WHERE " . portal_sql_mismo_cli('v.cve_CodCli', '?') . "
          AND ISNULL(v.cve_Anulado, 0) = 0
    ");
    $st->execute([$cli]);
    $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    return [
        'cta' => (float)($r['cta'] ?? 0),
        'ult_compra' => trim((string)($r['ult_compra'] ?? '')),
        'ult_pago' => trim((string)($r['ult_pago'] ?? '')),
        'dias' => null,
        'proyectos' => [],
    ];
}

$error = null;
$cliente = null;
$candidatos = [];
$abiertos = [];
$pagados = [];
$saldoComp = 0.0;
$ctaCli = null;
$deudores = [];
$waUrl = null;
$waMsg = '';
$waPhone = '';
$saldoWa = 0.0;
$telOk = false;
$mailOk = false;
$codigoIngresado = isset($_GET['cli']) ? trim((string)$_GET['cli']) : '';
$ver = strtolower(trim((string)($_GET['ver'] ?? 'todos')));
if (!in_array($ver, ['todos', 'fc', 'fc1'], true)) {
    $ver = 'todos';
}

if ($codigoIngresado !== '') {
    try {
        /** @var PDO $conn */
        $conn = require __DIR__ . '/conexionQr.php';

        if (portal_es_busqueda_nombre($codigoIngresado)) {
            $txt = portal_like_texto($codigoIngresado);
            if (mb_strlen($txt) < 2) {
                $error = 'Escribí al menos 2 letras del nombre.';
            } else {
                $candidatos = portal_clientes_buscar_todos($conn, $txt);
            }
        } else {
            [$cod, $codSin, $codPad] = normalize_codes($codigoIngresado);
            if ($cod === null) {
                $error = 'Ingresá un número de cliente, DNI/CUIT o nombre.';
            } else {
                $stCli = $conn->prepare("
                    SELECT
                        RTRIM(cli_Cod) AS NumeroCliente,
                        RTRIM(cli_RazSoc) AS RazonSocial,
                        RTRIM(ISNULL(cli_NomFantasia,'')) AS Fantasia,
                        RTRIM(ISNULL(cli_Tel,'')) AS Telefono,
                        RTRIM(ISNULL(cli_EMail,'')) AS Email,
                        RTRIM(ISNULL(cli_CUIT,'')) AS Cuit,
                        RTRIM(ISNULL(cli_Loc,'')) AS Localidad,
                        RTRIM(ISNULL(cli_Direc,'')) AS Direccion
                    FROM Clientes
                    WHERE RTRIM(cli_Cod) IN (?, ?, ?)
                       OR REPLACE(REPLACE(REPLACE(LTRIM(RTRIM(ISNULL(cli_CUIT,''))), '-', ''), ' ', ''), '.', '') IN (?, ?, ?)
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
                ? 'No encontramos un cliente con ese nombre.'
                : 'No encontramos un cliente con ese dato.';
        } elseif (count($candidatos) === 1) {
            $cliente = $candidatos[0];
        }

        if ($cliente) {
            $cliReal = $cliente['NumeroCliente'];
            $ctaCli = portal_ctacte_saldo_cli($conn, $cliReal);

            $stMov = $conn->prepare("
                SELECT
                    RTRIM(v.cvetco_Cod) AS Tipo,
                    RTRIM(ISNULL(NULLIF(RTRIM(ISNULL(v.cve_Letra,'')), ''), ISNULL(c.Letra,''))) AS Letra,
                    RTRIM(v.cve_CodPvt) AS Pto,
                    RTRIM(v.cve_Nro) AS Factura,
                    v.cve_FEmision AS Fecha,
                    CAST(v.cve_ImpMonLoc AS decimal(18,2)) AS Total,
                    CAST(v.cve_SaldoMonLoc AS decimal(18,2)) AS Saldo,
                    MAX(RTRIM(ISNULL(d.Detalle,''))) AS Detalle,
                    RTRIM(ISNULL(v.cvepry_Cod,'')) AS Proyecto,
                    MAX(RTRIM(ISNULL(p.pry_Desc,''))) AS ProyectoNom
                FROM CabVenta v
                LEFT JOIN AACabFac c
                    ON RTRIM(c.Tipo) = RTRIM(v.cvetco_Cod)
                   AND RTRIM(c.Pto) = RTRIM(v.cve_CodPvt)
                   AND RTRIM(c.Num) = RTRIM(v.cve_Nro)
                   AND " . portal_sql_mismo_cli('c.Cod_Cli', 'v.cve_CodCli') . "
                LEFT JOIN AADetFac d ON d.Id = c.NroId
                LEFT JOIN Proyectos p ON RTRIM(p.pry_Cod) = RTRIM(ISNULL(v.cvepry_Cod, ''))
                WHERE " . portal_sql_mismo_cli('v.cve_CodCli', '?') . "
                  AND ISNULL(v.cve_Anulado, 0) = 0
                  AND ISNULL(v.cve_SaldoMonLoc, 0) > 0.009
                  AND " . portal_sql_es_marca_ctacte('v.cve_MarcaCdoCtaCteBcoTarj') . "
                  AND RTRIM(v.cvetco_Cod) IN ('FC', 'FC1', 'ND', 'ND1', 'FCA', 'FCV', 'AJC')
                GROUP BY
                    v.cvetco_Cod, v.cve_Letra, c.Letra, v.cve_CodPvt, v.cve_Nro,
                    v.cve_FEmision, v.cve_ImpMonLoc, v.cve_SaldoMonLoc, v.cvepry_Cod
                ORDER BY v.cve_FEmision DESC, v.cve_Nro DESC
            ");
            $stMov->execute([$cliReal]);

            foreach ($stMov->fetchAll(PDO::FETCH_ASSOC) as $m) {
                if (!tipo_pasa_filtro_ver($m['Tipo'] ?? '', $ver)) {
                    continue;
                }
                $tienePdf = pdf_exists($m['Tipo'], $m['Letra'], $m['Pto'], $m['Factura']);
                $row = [
                    'periodo' => period_from_detalle($m['Detalle'] ?? '', $m['Fecha'] ?? null),
                    'factura' => $m['Factura'],
                    'tipo' => $m['Tipo'],
                    'letra' => $m['Letra'],
                    'pto' => $m['Pto'],
                    'medio' => medio_tipo($m['Tipo']),
                    'fecha' => $m['Fecha'] ? date('d/m/Y', strtotime($m['Fecha'])) : '—',
                    'total' => (float)$m['Total'],
                    'saldo' => (float)$m['Saldo'],
                    'detalle' => $m['Detalle'] ?? '',
                    'proyecto' => trim((string)($m['Proyecto'] ?? '')),
                    'proyecto_nom' => trim((string)($m['ProyectoNom'] ?? '')),
                    'pdf_url' => $tienePdf ? pdf_url($cliReal, $m['Tipo'], $m['Letra'], $m['Pto'], $m['Factura']) : null,
                ];
                [$label, $cls] = estado_label($row['saldo'], $row['total']);
                $row['estado'] = $label;
                $row['estado_cls'] = $cls;
                $abiertos[] = $row;
                $saldoComp += $row['saldo'];
            }

            $saldoWa = $saldoComp;
            $waMsg = build_wa_ctacte_mensaje($cliente, $abiertos, $saldoWa);
            $waUrl = build_wa_ctacte_url($cliente, $abiertos, $saldoWa);
            $waPhone = (string)(wa_phone_ar($cliente['Telefono'] ?? '') ?? '');
            $telOk = $waPhone !== '';
            $emailCli = trim((string)($cliente['Email'] ?? ''));
            $mailOk = ($emailCli !== '' && filter_var($emailCli, FILTER_VALIDATE_EMAIL));
            foreach ($abiertos as &$rowWa) {
                $rowWa['wa_url'] = build_wa_fc_url($cliente, $rowWa);
                $rowWa['wa_msg'] = build_wa_fc_mensaje($cliente, $rowWa);
                $rowWa['wa_cli'] = $cliente['NumeroCliente'];
                $rowWa['wa_tel'] = $waPhone;
            }
            unset($rowWa);

            $stPag = $conn->prepare("
                SELECT TOP 20
                    RTRIM(v.cvetco_Cod) AS Tipo,
                    RTRIM(ISNULL(NULLIF(RTRIM(ISNULL(v.cve_Letra,'')), ''), ISNULL(c.Letra,''))) AS Letra,
                    RTRIM(v.cve_CodPvt) AS Pto,
                    RTRIM(v.cve_Nro) AS Factura,
                    v.cve_FEmision AS Fecha,
                    CAST(v.cve_ImpMonLoc AS decimal(18,2)) AS Total,
                    CAST(v.cve_SaldoMonLoc AS decimal(18,2)) AS Saldo,
                    MAX(RTRIM(ISNULL(d.Detalle,''))) AS Detalle,
                    RTRIM(ISNULL(v.cvepry_Cod,'')) AS Proyecto,
                    MAX(RTRIM(ISNULL(p.pry_Desc,''))) AS ProyectoNom
                FROM CabVenta v
                LEFT JOIN AACabFac c
                    ON RTRIM(c.Tipo) = RTRIM(v.cvetco_Cod)
                   AND RTRIM(c.Pto) = RTRIM(v.cve_CodPvt)
                   AND RTRIM(c.Num) = RTRIM(v.cve_Nro)
                   AND " . portal_sql_mismo_cli('c.Cod_Cli', 'v.cve_CodCli') . "
                LEFT JOIN AADetFac d ON d.Id = c.NroId
                LEFT JOIN Proyectos p ON RTRIM(p.pry_Cod) = RTRIM(ISNULL(v.cvepry_Cod, ''))
                WHERE " . portal_sql_mismo_cli('v.cve_CodCli', '?') . "
                  AND ISNULL(v.cve_Anulado, 0) = 0
                  AND " . portal_sql_es_marca_ctacte('v.cve_MarcaCdoCtaCteBcoTarj') . "
                  AND ISNULL(v.cve_SaldoMonLoc, 0) <= 0.009
                  AND RTRIM(v.cvetco_Cod) IN ('FC', 'FC1', 'ND', 'ND1', 'FCA', 'FCV', 'AJC')
                GROUP BY
                    v.cvetco_Cod, v.cve_Letra, c.Letra, v.cve_CodPvt, v.cve_Nro,
                    v.cve_FEmision, v.cve_ImpMonLoc, v.cve_SaldoMonLoc, v.cvepry_Cod
                ORDER BY v.cve_FEmision DESC, v.cve_Nro DESC
            ");
            $stPag->execute([$cliReal]);
            foreach ($stPag->fetchAll(PDO::FETCH_ASSOC) as $m) {
                if (!tipo_pasa_filtro_ver($m['Tipo'] ?? '', $ver)) {
                    continue;
                }
                $tienePdf = pdf_exists($m['Tipo'], $m['Letra'], $m['Pto'], $m['Factura']);
                $pagados[] = [
                    'periodo' => period_from_detalle($m['Detalle'] ?? '', $m['Fecha'] ?? null),
                    'factura' => $m['Factura'],
                    'tipo' => $m['Tipo'],
                    'letra' => $m['Letra'],
                    'pto' => $m['Pto'],
                    'medio' => medio_tipo($m['Tipo']),
                    'fecha' => $m['Fecha'] ? date('d/m/Y', strtotime($m['Fecha'])) : '—',
                    'total' => (float)$m['Total'],
                    'saldo' => 0.0,
                    'detalle' => $m['Detalle'] ?? '',
                    'proyecto' => trim((string)($m['Proyecto'] ?? '')),
                    'proyecto_nom' => trim((string)($m['ProyectoNom'] ?? '')),
                    'pdf_url' => $tienePdf ? pdf_url($cliReal, $m['Tipo'], $m['Letra'], $m['Pto'], $m['Factura']) : null,
                    'estado' => 'Pagado',
                    'estado_cls' => 'ok',
                ];
                if (count($pagados) >= 5) {
                    break;
                }
            }
        }
    } catch (Throwable $e) {
        $error = 'Error al consultar. Intentá de nuevo.';
        @file_put_contents(
            __DIR__ . '/log_portal_litoral',
            '[' . date('Y-m-d H:i:s') . '] admin: ' . $e->getMessage() . PHP_EOL,
            FILE_APPEND
        );
    }
} elseif ($error === null) {
    try {
        /** @var PDO $connDash */
        $connDash = require __DIR__ . '/conexionQr.php';
        $deudores = portal_ctacte_deudores($connDash);
    } catch (Throwable $e) {
        $error = 'No se pudo armar el listado de CtaCte. Podés consultar un cliente igual.';
        @file_put_contents(
            __DIR__ . '/log_portal_litoral',
            '[' . date('Y-m-d H:i:s') . '] admin list: ' . $e->getMessage() . PHP_EOL,
            FILE_APPEND
        );
    }
}

$kpiN = count($deudores);
$kpiTot = 0.0;
$kpiFc = 0;
$kpiFcImp = 0.0;
$kpiFc1 = 0;
$kpiFc1Imp = 0.0;
foreach ($deudores as $d) {
    $kpiTot += (float)$d['cta'];
    if (!empty($d['tiene_fc'])) {
        $kpiFc++;
        $kpiFcImp += (float)($d['saldo_fc'] ?? 0);
    }
    if (!empty($d['tiene_fc1'])) {
        $kpiFc1++;
        $kpiFc1Imp += (float)($d['saldo_fc1'] ?? 0);
    }
}

$listaFiltrada = [];
foreach ($deudores as $d) {
    if ($ver === 'fc' && empty($d['tiene_fc'])) {
        continue;
    }
    if ($ver === 'fc1' && empty($d['tiene_fc1'])) {
        continue;
    }
    $row = $d;
    if ($ver === 'fc') {
        $row['cta_mostrar'] = (float)($d['saldo_fc'] ?? 0);
    } elseif ($ver === 'fc1') {
        $row['cta_mostrar'] = (float)($d['saldo_fc1'] ?? 0);
    } else {
        $row['cta_mostrar'] = (float)$d['cta'];
    }
    $listaFiltrada[] = $row;
}

function render_mov_cards(array $rows, $cli = '', $esHistorial = false) {
    foreach ($rows as $r) {
        echo '<article class="mov">';
        echo '<div class="mov-top"><strong>' . h($r['periodo']) . '</strong>';
        echo '<span class="badge ' . h($r['estado_cls']) . '">' . h($r['estado']) . '</span></div>';
        echo '<div class="mov-line">' . h($r['tipo'] . ' ' . $r['letra'] . ' ' . $r['pto'] . '-' . $r['factura']) . ' · ' . h($r['medio']) . '</div>';
        echo '<div class="mov-line meta">' . h($r['fecha']);
        echo ' · ' . h(proyecto_label($r));
        if (!empty($r['detalle'])) {
            echo ' · ' . h(mb_strimwidth((string)$r['detalle'], 0, 80, '…', 'UTF-8'));
        }
        echo '</div>';
        echo '<div class="mov-bottom">';
        echo '<div class="amt">' . h(money_ar($esHistorial ? ($r['total'] ?? 0) : ($r['saldo'] ?? 0))) . '</div>';
        if ($esHistorial) {
            echo pdf_btn_html($r['pdf_url'] ?? null);
        } else {
            echo acc_btns_html($r);
        }
        echo '</div></article>';
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>CtaCte — pagos</title>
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
    --due: #8a2b1a;
    --warn: #8a5a12;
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
    width: min(960px, calc(100% - 1.25rem));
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
    display: block; text-decoration: none; color: inherit;
    border: 1px solid var(--line); border-radius: 12px;
    padding: .75rem .85rem; background: #fff;
  }
  .cand:hover { border-color: var(--accent); box-shadow: 0 0 0 3px rgba(13,116,209,.12); }
  .cand strong { display:block; margin-bottom: .2rem; }
  .busca-wrap { position: relative; flex: 1; min-width: 180px; }
  .cli-suggest {
    position: absolute; left: 0; right: 0; top: 100%; z-index: 25;
    background: #fff; border: 1px solid var(--line); border-radius: 10px;
    box-shadow: 0 12px 28px rgba(5, 40, 90, .16);
    max-height: 280px; overflow: auto; margin-top: 4px;
  }
  .cli-suggest a {
    display: block; padding: .55rem .75rem; text-decoration: none;
    color: inherit; border-bottom: 1px solid var(--line);
  }
  .cli-suggest a:last-child { border-bottom: 0; }
  .cli-suggest a:hover, .cli-suggest a.activo { background: #f3f8fd; }
  .cli-suggest strong { display: block; }
  .cli-suggest .meta { font-size: .85rem; }
  form { display: grid; grid-template-columns: 1fr auto; gap: .6rem; align-items: end; }
  label { display:block; font-size:.85rem; color:var(--muted); margin-bottom:.3rem; }
  input[type=text] {
    width: 100%; padding: .75rem .8rem; border: 1px solid var(--line);
    border-radius: 10px; font-size: 1.05rem; background: #fff;
  }
  button, .pdf-btn {
    border: 0; background: var(--accent); color: #fff;
    padding: .75rem 1.1rem; border-radius: 10px; font-weight: 600;
    cursor: pointer; text-decoration: none;
    display: inline-flex; align-items: center; justify-content: center; gap: .35rem;
  }
  .pdf-btn {
    width: 2.35rem; height: 2.35rem; padding: 0; border-radius: 999px;
    background: linear-gradient(145deg, #0a5aa8, #1490e8);
  }
  .pdf-btn svg { width: 1.15rem; height: 1.15rem; display: block; }
  .acc-btns { display: inline-flex; align-items: center; gap: .4rem; }
  .wa-icon {
    width: 2.35rem; height: 2.35rem; padding: 0; border-radius: 999px;
    background: #25D366; color: #fff;
    display: inline-flex; align-items: center; justify-content: center;
    text-decoration: none; flex-shrink: 0;
    box-shadow: 0 6px 14px rgba(37, 211, 102, .28);
  }
  .wa-icon svg { width: 1.15rem; height: 1.15rem; display: block; }
  .wa-icon:hover { filter: brightness(1.06); transform: translateY(-1px); }
  .wa-icon.miss {
    background: #e8eef5; color: #b42318; box-shadow: none;
    cursor: default; transform: none;
  }
  .pdf-miss {
    color: var(--muted); font-size: .85rem;
    display: inline-flex; width: 2.35rem; height: 2.35rem;
    align-items: center; justify-content: center;
  }
  .err {
    background: #f8e8e4; color: var(--due); border: 1px solid #e5c3bb;
    padding: .75rem 1rem; border-radius: 10px; margin-bottom: 1rem;
  }
  .head { display: flex; justify-content: space-between; gap: 1rem; flex-wrap: wrap; align-items: baseline; }
  .head h2 { margin: 0; font-size: clamp(1.05rem, 4vw, 1.25rem); }
  .meta { color: var(--muted); font-size: .92rem; line-height: 1.55; }
  .saldo {
    margin-top: 1rem; padding: 1rem 1.1rem; border-radius: 12px;
    background: linear-gradient(135deg, #0a5aa8, #0d74d1); color: #fff;
  }
  .saldo.al-dia { background: linear-gradient(135deg, #0d74d1, #2aa1ef); }
  .saldo small { opacity: .85; display:block; margin-bottom: .2rem; }
  .saldo strong { font-size: clamp(1.45rem, 6vw, 1.85rem); letter-spacing: -0.02em; display:block; }
  .aviso-cta { font-size: .88rem; margin-top: .55rem; opacity: .9; }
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
  .wa-btn svg { width: 1.25rem; height: 1.25rem; display: block; flex-shrink: 0; }
  .wa-btn:hover { filter: brightness(1.06); transform: translateY(-1px); }
  .wa-miss { color: #b42318; font-size: .88rem; font-weight: 700; }
  .panel-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: .4rem;
    background: #fff;
    color: #0a5aa8;
    border: 1px solid var(--line);
    font-weight: 700;
    line-height: 1;
    border-radius: 999px;
    padding: .72rem 1.1rem;
    cursor: pointer;
    font-size: .92rem;
  }
  .panel-btn:hover { background: #eef6ff; }
  .panel-btn.active {
    background: #0a5aa8;
    color: #fff;
    border-color: #0a5aa8;
  }
  .panel-btn.active:hover { background: #084a8c; filter: none; }
  .ficha-panel[hidden] { display: none !important; }
  .hist-pagados {
    margin-top: .85rem;
    border-top: 1px solid var(--line);
    padding-top: .65rem;
  }
  .hist-pagados > summary {
    cursor: pointer;
    font-weight: 700;
    color: #0a5aa8;
    list-style: none;
    user-select: none;
  }
  .hist-pagados > summary::-webkit-details-marker { display: none; }
  .hist-pagados[hidden] { display: none !important; }
  .conv-msg {
    white-space: pre-wrap;
    font-size: .88rem;
    line-height: 1.45;
    color: #1a2a3a;
    max-height: 6.5rem;
    overflow: auto;
  }
  .conv-empty { color: var(--muted); font-size: .92rem; padding: .5rem 0; }
  /* Guardado por si hace falta: Ver como el cliente */
  .ver-cli {
    display: none;
    align-items: center;
    font-weight: 700;
    color: var(--accent);
    text-decoration: none;
    font-size: .92rem;
    padding: .55rem .85rem;
    border: 1px solid var(--line);
    border-radius: 999px;
    background: #fff;
  }
  .ver-cli:hover { background: #eef6ff; }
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
  .pago-cta {
    display: flex; width: 100%;
    background: #009ee3; color: #fff !important;
    border: 0; border-radius: 12px;
    padding: .8rem 1rem; font-weight: 700;
    text-decoration: none; justify-content: center; align-items: center;
  }
  .pago-close {
    margin-top: .65rem; width: 100%;
    background: transparent; color: var(--muted);
    border: 1px solid var(--line);
  }
  .contacto-box label { display: block; margin: .55rem 0 .2rem; font-weight: 600; font-size: .88rem; }
  .contacto-box input[type=text], .contacto-box input[type=email] {
    width: 100%;
    padding: .55rem .65rem;
    border: 1px solid var(--line);
    border-radius: 8px;
  }
  .contacto-box .hint { color: var(--muted); font-size: .8rem; margin: .15rem 0 0; }
  .mov {
    border: 1px solid var(--line); border-radius: 12px;
    padding: .85rem .9rem; margin: .65rem 0; background: #fff;
  }
  .mov-top { display: flex; justify-content: space-between; gap: .5rem; align-items: center; margin-bottom: .35rem; }
  .mov-line { font-size: .92rem; }
  .mov-bottom { display: flex; justify-content: space-between; align-items: center; gap: .75rem; margin-top: .65rem; }
  .amt { font-weight: 700; font-size: 1.05rem; white-space: nowrap; }
  .badge {
    display: inline-block; padding: .15rem .45rem; border-radius: 999px;
    font-size: .78rem; font-weight: 600; white-space: nowrap;
  }
  .badge.due { background: #f4ddd7; color: var(--due); }
  .badge.warn { background: #f3e6cc; color: var(--warn); }
  .badge.ok { background: #d9ecfb; color: #0a5aa8; }
  .badge.cash { background: #ece8f8; color: #5b3d9a; }
  .desk { display: none; }
  @media (min-width: 720px) {
    main { margin-top: 1.35rem; width: min(960px, calc(100% - 2rem)); }
    .mobile { display: none; }
    .desk { display: block; }
    table { width: 100%; border-collapse: collapse; font-size: .92rem; }
    th, td {
      text-align: left; padding: .65rem .4rem;
      border-bottom: 1px solid var(--line); vertical-align: top;
    }
    th { color: var(--muted); font-weight: 600; font-size: .8rem; text-transform: uppercase; letter-spacing: .03em; }
    .right { text-align: right; white-space: nowrap; }
    form { display: flex; flex-wrap: wrap; }
    input[type=text] { width: min(280px, 100%); }
  }
  @media (max-width: 719px) {
    form { grid-template-columns: 1fr; }
    button { width: 100%; }
    button.contacto-mini, button.pago-close { width: auto; }
    .wa-btn { width: 100%; }
    .panel-btn { width: 100%; }
  }
  .modo-prueba-banner {
    background: #fff6d8; color: #7a5b00; border: 1px solid #f0d48a;
    padding: .75rem 1rem; border-radius: 10px; margin-bottom: 1rem; font-weight: 700;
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
  .nav-switch { font-weight: 600; }
  .kpi-grid {
    display: grid; grid-template-columns: repeat(3, 1fr);
    gap: .65rem; margin-bottom: 1rem;
  }
  .kpi {
    display: flex; align-items: center; justify-content: space-between; gap: .75rem;
    background: #fff; border: 1px solid var(--line); border-radius: 12px; padding: .95rem 1.05rem;
  }
  .kpi small { display:block; color: var(--muted); font-size: .74rem; font-weight: 700; text-transform: uppercase; letter-spacing: .04em; }
  .kpi .meta { margin-top: .28rem; font-size: .78rem; line-height: 1.3; }
  .kpi strong {
    display: block; flex-shrink: 0;
    font-size: clamp(1.5rem, 4.5vw, 2.2rem); font-weight: 800; line-height: 1;
    letter-spacing: -.04em; font-variant-numeric: tabular-nums; color: #0a4f96;
  }
  .kpi.due strong { color: var(--due); }
  .aviso-tabs { display: flex; flex-wrap: wrap; gap: .4rem; margin: .35rem 0 .85rem; }
  .aviso-tabs a {
    text-decoration: none; color: var(--muted);
    border: 1px solid var(--line); border-radius: 999px;
    padding: .35rem .75rem; font-size: .88rem; font-weight: 600; background: #fff;
  }
  .aviso-tabs a.on { background: #0a5aa8; color: #fff; border-color: #0a5aa8; }
  .lista-cli a {
    display: flex; justify-content: space-between; align-items: baseline; gap: .75rem;
    padding: .55rem 0; border-bottom: 1px solid #eef3f7;
    text-decoration: none; color: inherit; font-size: .9rem;
  }
  .lista-cli a:last-child { border-bottom: 0; }
  .lista-cli a strong { font-weight: 600; }
  .tag { font-size: .72rem; font-weight: 700; color: var(--due); }
  .tag.cash { color: #5b3d9a; }
  .tag.mix { color: #8a5a12; }
  .tabla-deu { width: 100%; table-layout: fixed; }
  .tabla-deu td.razon {
    overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-weight: 600;
  }
  .tabla-deu td.razon a { color: inherit; text-decoration: none; }
  @media (max-width: 719px) {
    .kpi-grid { grid-template-columns: 1fr 1fr; }
  }
</style>
<?php menu_sistema_tab_script(true); ?>
</head>
<body>
<?php portal_litoral_nav('CtaCte — pagos'); ?>
<main>
  <div class="top-tools no-print">
    <a class="btn-menu" href="menu_sistema.php">← Menú</a>
  </div>
  <div class="modo-prueba-banner">Uso interno — cuenta corriente general. El abono Litoral sigue en <a class="nav-switch" href="portal_litoral_pagos.php">Control de pagos Litoral</a>.</div>
  <div class="card">
    <form method="get" action="portal_pagos_admin.php" autocomplete="off">
      <div class="busca-wrap">
        <label for="cli">N° de cliente, DNI/CUIT o nombre</label>
        <input id="cli" name="cli" type="text" autocomplete="off"
               data-suggest="portal_pagos_admin.php?suggest=1"
               placeholder="ej. Pérez, 010000 o CUIT" value="<?= h($codigoIngresado) ?>" required>
        <div id="cliSuggest" class="cli-suggest" hidden></div>
      </div>
      <button type="submit">Consultar</button>
    </form>
  </div>

  <?php if ($deudores): ?>
    <div class="kpi-grid">
      <div class="kpi">
        <div>
          <small>Con saldo</small>
          <div class="meta"><?= h(money_ar($kpiTot)) ?></div>
        </div>
        <strong><?= (int)$kpiN ?></strong>
      </div>
      <div class="kpi">
        <div>
          <small>FC / ND / otros</small>
          <div class="meta"><?= h(money_ar($kpiFcImp)) ?></div>
        </div>
        <strong><?= (int)$kpiFc ?></strong>
      </div>
      <div class="kpi due">
        <div>
          <small>FC1 efectivo</small>
          <div class="meta"><?= h(money_ar($kpiFc1Imp)) ?></div>
        </div>
        <strong><?= (int)$kpiFc1 ?></strong>
      </div>
    </div>
    <div class="card">
      <div class="head">
        <h2>Deudores</h2>
        <div class="meta">Solo FC = FC + ND/FCA/etc. · Solo FC1 = efectivo. Un cliente puede estar en los dos.</div>
      </div>
      <div class="aviso-tabs">
        <a class="<?= $ver === 'todos' ? 'on' : '' ?>" href="?ver=todos">Todos (<?= (int)$kpiN ?>)</a>
        <a class="<?= $ver === 'fc' ? 'on' : '' ?>" href="?ver=fc">Solo FC (<?= (int)$kpiFc ?>)</a>
        <a class="<?= $ver === 'fc1' ? 'on' : '' ?>" href="?ver=fc1">Solo FC1 (<?= (int)$kpiFc1 ?>)</a>
      </div>
      <?php if (!$listaFiltrada): ?>
        <p class="meta">Nadie en este filtro.</p>
      <?php else: ?>
        <div class="mobile lista-cli">
          <?php foreach ($listaFiltrada as $it): ?>
            <a href="?cli=<?= h(urlencode($it['cli'])) ?><?= $ver !== 'todos' ? '&amp;ver=' . h(urlencode($ver)) : '' ?>">
              <span>
                <strong><?= h($it['razon']) ?></strong>
                <span class="meta"> N° <?= h($it['cli']) ?></span>
                <?php if (!empty($it['tiene_fc1'])): ?><span class="tag cash"> FC1</span><?php endif; ?>
                <?php if ((int)($it['n_otros'] ?? 0) > 0): ?><span class="tag"> ND/otros</span><?php endif; ?>
              </span>
              <span><?= h(money_ar($it['cta_mostrar'] ?? $it['cta'])) ?></span>
            </a>
          <?php endforeach; ?>
        </div>
        <div class="desk" style="overflow:auto">
          <table class="tabla-deu">
            <thead>
              <tr>
                <th style="width:5.4rem">N°</th>
                <th>Cliente</th>
                <th>Comprobantes</th>
                <th>Últ. compra</th>
                <th class="right">Saldo</th>
              </tr>
            </thead>
            <tbody>
            <?php foreach ($listaFiltrada as $it): ?>
              <?php
                $comp = [];
                if ($ver === 'fc1') {
                    if ((int)$it['n_fc1'] > 0) {
                        $comp[] = (int)$it['n_fc1'] . ' FC1';
                    }
                } elseif ($ver === 'fc') {
                    if ((int)$it['n_fc'] > 0) {
                        $comp[] = (int)$it['n_fc'] . ' FC';
                    }
                    if ((int)$it['n_otros'] > 0) {
                        $comp[] = (int)$it['n_otros'] . ' ND/otros';
                    }
                } else {
                    if ((int)$it['n_fc'] > 0) {
                        $comp[] = (int)$it['n_fc'] . ' FC';
                    }
                    if ((int)$it['n_fc1'] > 0) {
                        $comp[] = (int)$it['n_fc1'] . ' FC1';
                    }
                    if ((int)$it['n_otros'] > 0) {
                        $comp[] = (int)$it['n_otros'] . ' ND/otros';
                    }
                }
                $ult = $it['ult_compra'] ? date('d/m/Y', strtotime((string)$it['ult_compra'])) : '—';
                $saldoLista = $it['cta_mostrar'] ?? $it['cta'];
              ?>
              <tr>
                <td><?= h($it['cli']) ?></td>
                <td class="razon" title="<?= h($it['razon']) ?>"><a href="?cli=<?= h(urlencode($it['cli'])) ?><?= $ver !== 'todos' ? '&amp;ver=' . h(urlencode($ver)) : '' ?>"><?= h($it['razon']) ?></a></td>
                <td><?= h($comp ? implode(' · ', $comp) : '—') ?></td>
                <td><?= h($ult) ?><?php if ($it['dias'] !== null && $it['dias'] !== ''): ?><div class="meta"><?= (int)$it['dias'] ?> días</div><?php endif; ?></td>
                <td class="right"><?= h(money_ar($saldoLista)) ?></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </div>
  <?php endif; ?>

  <?php if ($error): ?>
    <div class="err"><?= h($error) ?></div>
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
    <?php
      // Saldo operativo = suma de comprobantes abiertos en CabVenta (no AACtaCteSaldo).
      $ctaMostrar = (float)($ctaCli['cta'] ?? 0);
      $saldoTitulo = $saldoComp;
      $alDia = $saldoTitulo <= 0.009;
      $diffCta = abs($ctaMostrar - $saldoComp) > 1;
      $avisoDiff = '';
      if ($diffCta) {
          if ($saldoComp > 0.009 && $ctaMostrar + 1 < $saldoComp) {
              $avisoDiff = 'CtaCte neta ' . money_ar($ctaMostrar) . ' (posible NC u otro crédito sin imputar a comprobantes)';
          } elseif ($saldoComp > 0.009 && $ctaMostrar > $saldoComp + 1) {
              $avisoDiff = 'CtaCte neta ' . money_ar($ctaMostrar) . ' (mayor que la suma de comprobantes listados)';
          }
      }
      $porProy = [];
      foreach ($abiertos as $rAb) {
          $nomProy = proyecto_label($rAb);
          $porProy[$nomProy] = ($porProy[$nomProy] ?? 0) + (float)$rAb['saldo'];
      }
    ?>
    <div class="card">
      <div class="head">
        <h2><?= h($cliente['RazonSocial']) ?></h2>
        <div>N° <?= h($cliente['NumeroCliente']) ?> · <a href="portal_pagos_admin.php<?= $ver !== 'todos' ? ('?ver=' . h(urlencode($ver))) : '' ?>" style="color:inherit">Volver al listado</a></div>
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
        <?php if (!empty($ctaCli['ult_compra'])): ?>Últ. compra: <?= h(date('d/m/Y', strtotime((string)$ctaCli['ult_compra']))) ?><?php endif; ?>
        <?php if (!empty($ctaCli['ult_pago'])): ?> · Últ. pago: <?= h(date('d/m/Y', strtotime((string)$ctaCli['ult_pago']))) ?><?php endif; ?>
      </div>

      <?php if ($alDia): ?>
      <div class="saldo al-dia">
        <strong>Sin comprobantes con saldo</strong>
        <small>No hay FC/ND de CtaCte (Marca 2) abiertas. Contado/tarjeta no se listan acá.</small>
        <?php if ($avisoDiff !== ''): ?>
          <div class="aviso-cta"><?= h($avisoDiff) ?></div>
        <?php endif; ?>
      </div>
      <?php else: ?>
      <div class="saldo">
        <small>Saldo comprobantes</small>
        <strong><?= h(money_ar($saldoTitulo)) ?></strong>
        <?php
          $notaCta = '';
          if (count($porProy) > 0 && ($saldoComp > 0.009)) {
              $partes = [];
              foreach ($porProy as $nomProy => $impProy) {
                  $partes[] = $nomProy . ' ' . money_ar($impProy);
              }
              $notaCta = implode(' · ', $partes);
          }
        ?>
        <?php if ($notaCta !== ''): ?>
          <div class="aviso-cta"><?= h($notaCta) ?></div>
        <?php endif; ?>
        <?php if ($avisoDiff !== ''): ?>
          <div class="aviso-cta"><?= h($avisoDiff) ?></div>
        <?php endif; ?>
      </div>
      <?php endif; ?>

      <div class="actions">
        <a class="ver-cli" href="portal_pagos.php?cli=<?= h(urlencode($cliente['NumeroCliente'])) ?>" target="_blank" rel="noopener" hidden>Ver como el cliente</a>
        <button type="button" class="panel-btn active" data-panel="comp" id="btnPanelComp">Comprobantes</button>
        <button type="button" class="panel-btn" data-panel="conv" id="btnPanelConv"
                data-cli="<?= h($cliente['NumeroCliente']) ?>">Conversaciones</button>
        <?php if ($waUrl): ?>
          <a class="wa-btn js-wa-send" href="<?= h($waUrl) ?>" target="wa_barrios" rel="noopener"
             data-cli="<?= h($cliente['NumeroCliente']) ?>"
             data-origen="ctacte"
             data-mensaje="<?= h($waMsg) ?>"
             data-telefono="<?= h($waPhone) ?>"
             data-saldo="<?= h((string)round((float)$saldoWa, 2)) ?>">
            <svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false">
              <path fill="#ffffff" d="M12.04 2C6.58 2 2.15 6.4 2.15 11.84c0 1.99.59 3.85 1.6 5.4L2 22l4.92-1.7a9.86 9.86 0 0 0 5.12 1.42h.01c5.46 0 9.89-4.4 9.89-9.84C21.94 6.4 17.5 2 12.04 2zm5.76 13.99c-.24.67-1.18 1.23-1.93 1.39-.51.11-1.18.2-3.43-.74-2.88-1.19-4.73-4.1-4.88-4.29-.14-.19-1.2-1.6-1.2-3.05 0-1.45.76-2.16 1.03-2.45.27-.29.59-.36.79-.36h.59c.19 0 .45-.07.7.54.24.61.83 2.02.9 2.17.07.15.12.32.02.52-.1.19-.14.32-.29.49-.14.17-.31.38-.44.51-.14.14-.29.29-.12.56.17.27.74 1.22 1.59 1.98 1.1.97 2.02 1.28 2.3 1.42.29.15.45.12.62-.07.17-.19.7-.81.89-1.09.19-.27.38-.23.64-.14.27.1 1.7.8 1.99.95.29.14.49.22.56.34.07.12.07.7-.17 1.37z"/>
            </svg>
            <span>Enviar por WhatsApp</span>
          </a>
        <?php else: ?>
          <span class="wa-miss">WhatsApp no disponible (sin teléfono) — completalo arriba</span>
        <?php endif; ?>
      </div>
    </div>

    <div class="card">
      <h2 id="fichaPanelTitulo" style="margin-top:0;font-size:1.05rem;">Comprobantes con saldo</h2>
      <p class="meta" id="fichaPanelMetaComp"><?php
        if ($ver === 'fc') {
            echo 'Filtro Solo FC: FC, ND, FCA y demás (sin FC1).';
        } elseif ($ver === 'fc1') {
            echo 'Filtro Solo FC1: solo efectivo. No se cobran por Mercado Pago.';
        } else {
            echo 'Incluye FC, FC1 (efectivo) y ND de CtaCte (Marca 2). Contado/tarjeta no se listan. Las FC1 no se cobran por Mercado Pago: van por caja en Bejerman.';
        }
      ?> El WhatsApp manda el link para que el cliente vea y pague en su portal.</p>
      <p class="meta" id="fichaPanelMetaConv" hidden>Últimos envíos de WhatsApp desde el portal (fecha y texto armado).</p>

      <div id="panelComp" class="ficha-panel">
      <?php if (!$abiertos): ?>
        <p class="meta">No hay comprobantes abiertos en CabVenta. El saldo de CtaCte puede venir de otro movimiento.</p>
      <?php else: ?>
        <div class="mobile">
          <?php render_mov_cards($abiertos, $cliente['NumeroCliente']); ?>
        </div>
        <div class="desk">
          <table>
            <thead>
              <tr>
                <th>Fecha</th>
                <th>Comprobante</th>
                <th>Medio</th>
                <th>Estado</th>
                <th class="right">Saldo</th>
                <th></th>
              </tr>
            </thead>
            <tbody>
            <?php foreach ($abiertos as $r): ?>
              <tr>
                <td><?= h($r['fecha']) ?><div class="meta"><?= h($r['periodo']) ?></div></td>
                <td><?= h($r['tipo'] . ' ' . $r['letra'] . ' ' . $r['pto'] . '-' . $r['factura']) ?>
                  <div class="meta"><?= h(proyecto_label($r)) ?></div>
                  <?php if ($r['tipo'] === 'FC1'): ?><div class="meta"><?= !empty($puedePdfFc1) ? 'Efectivo · PDF disponible' : 'Sin PDF · no se abona por MP' ?></div><?php endif; ?>
                  <?php if (!empty($r['detalle'])): ?><div class="meta" title="<?= h($r['detalle']) ?>"><?= h(mb_strimwidth((string)$r['detalle'], 0, 48, '…', 'UTF-8')) ?></div><?php endif; ?>
                </td>
                <td><?php if ($r['tipo'] === 'FC1'): ?><span class="badge cash">Efectivo</span><?php else: ?><?= h($r['medio']) ?><?php endif; ?></td>
                <td><span class="badge <?= h($r['estado_cls']) ?>"><?= h($r['estado']) ?></span></td>
                <td class="right"><?= h(money_ar($r['saldo'])) ?></td>
                <td><?= acc_btns_html($r) ?></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
      </div>

      <?php if ($pagados): ?>
        <details class="hist-pagados" id="histPagados">
          <summary>Últimas 5 pagadas</summary>
          <div class="mobile">
            <?php render_mov_cards($pagados, $cliente['NumeroCliente'], true); ?>
          </div>
          <div class="desk">
            <table>
              <thead>
                <tr>
                  <th>Fecha</th>
                  <th>Comprobante</th>
                  <th>Estado</th>
                  <th class="right">Monto</th>
                  <th>PDF</th>
                </tr>
              </thead>
              <tbody>
              <?php foreach ($pagados as $r): ?>
                <tr>
                  <td><?= h($r['fecha']) ?><div class="meta"><?= h($r['periodo']) ?></div></td>
                  <td><?= h($r['tipo'] . ' ' . $r['letra'] . ' ' . $r['pto'] . '-' . $r['factura']) ?>
                    <div class="meta"><?= h(proyecto_label($r)) ?></div>
                  </td>
                  <td><span class="badge ok">Pagado</span></td>
                  <td class="right"><?= h(money_ar($r['total'])) ?></td>
                  <td><?= pdf_btn_html($r['pdf_url'] ?? null) ?></td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </details>
      <?php endif; ?>

      <div id="panelConv" class="ficha-panel" hidden data-cli="<?= h($cliente['NumeroCliente']) ?>">
        <div class="mobile" id="convMobile"></div>
        <div class="desk">
          <table>
            <thead>
              <tr>
                <th>Fecha</th>
                <th>Tipo</th>
                <th>Mensaje</th>
                <th class="right">Saldo</th>
              </tr>
            </thead>
            <tbody id="convTbody">
              <tr><td colspan="4" class="meta">Cargando…</td></tr>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  <?php endif; ?>
</main>
<?php if ($cliente): ?>
<div id="contactoOverlay" class="pago-overlay" hidden>
  <div class="pago-box contacto-box" role="dialog" aria-labelledby="contactoTitulo">
    <h2 id="contactoTitulo">Actualizar dato</h2>
    <p class="meta">Se guarda en la ficha del cliente. El otro dato no se toca.</p>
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

  function esc(s) {
    return String(s == null ? '' : s)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  function moneyJs(n) {
    if (n == null || n === '') return '—';
    return '$ ' + Number(n).toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  }

  var panelActivo = 'comp';
  var convCargado = false;
  var panelComp = document.getElementById('panelComp');
  var panelConv = document.getElementById('panelConv');
  var convTbody = document.getElementById('convTbody');
  var convMobile = document.getElementById('convMobile');
  var tituloPanel = document.getElementById('fichaPanelTitulo');
  var metaComp = document.getElementById('fichaPanelMetaComp');
  var metaConv = document.getElementById('fichaPanelMetaConv');
  var btnComp = document.getElementById('btnPanelComp');
  var btnConv = document.getElementById('btnPanelConv');
  var histPagados = document.getElementById('histPagados');

  function renderConv(items) {
    if (!convTbody || !convMobile) return;
    if (!items.length) {
      convTbody.innerHTML = '<tr><td colspan="4" class="meta">Todavía no hay envíos registrados para este cliente.</td></tr>';
      convMobile.innerHTML = '<p class="conv-empty">Todavía no hay envíos registrados para este cliente.</p>';
      return;
    }
    convTbody.innerHTML = items.map(function (it) {
      return '<tr>'
        + '<td>' + esc(it.fecha_txt || it.fecha) + '</td>'
        + '<td>' + esc(it.origen_txt || it.origen)
        + (it.telefono ? '<div class="meta">' + esc(it.telefono) + '</div>' : '')
        + '</td>'
        + '<td><div class="conv-msg">' + esc(it.mensaje || '(sin texto)') + '</div></td>'
        + '<td class="right">' + esc(moneyJs(it.saldo)) + '</td>'
        + '</tr>';
    }).join('');
    convMobile.innerHTML = items.map(function (it) {
      return '<article class="mov">'
        + '<div class="mov-top"><span class="badge ok">' + esc(it.origen_txt || it.origen) + '</span>'
        + '<span class="meta">' + esc(it.fecha_txt || it.fecha) + '</span></div>'
        + '<div class="mov-line"><div class="conv-msg">' + esc(it.mensaje || '(sin texto)') + '</div></div>'
        + '<div class="mov-bottom"><span class="meta">' + esc(it.telefono || '') + '</span>'
        + '<span class="amt">' + esc(moneyJs(it.saldo)) + '</span></div>'
        + '</article>';
    }).join('');
  }

  function cargarConv(forzar) {
    if (!panelConv || !convTbody) return;
    if (convCargado && !forzar) return;
    var cli = panelConv.getAttribute('data-cli') || (btnConv ? btnConv.getAttribute('data-cli') : '') || '';
    convTbody.innerHTML = '<tr><td colspan="4" class="meta">Cargando…</td></tr>';
    if (convMobile) convMobile.innerHTML = '<p class="conv-empty">Cargando…</p>';
    fetch('portal_wa_log.php?cli=' + encodeURIComponent(cli), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (j) {
        convCargado = true;
        renderConv((j && j.items) ? j.items : []);
      })
      .catch(function () {
        convCargado = false;
        convTbody.innerHTML = '<tr><td colspan="4" class="meta">No se pudo cargar el historial.</td></tr>';
        if (convMobile) convMobile.innerHTML = '<p class="conv-empty">No se pudo cargar el historial.</p>';
      });
  }

  function mostrarPanel(cual) {
    panelActivo = cual === 'conv' ? 'conv' : 'comp';
    if (panelComp) panelComp.hidden = panelActivo !== 'comp';
    if (panelConv) panelConv.hidden = panelActivo !== 'conv';
    if (histPagados) histPagados.hidden = panelActivo !== 'comp';
    if (metaComp) metaComp.hidden = panelActivo !== 'comp';
    if (metaConv) metaConv.hidden = panelActivo !== 'conv';
    if (tituloPanel) {
      tituloPanel.textContent = panelActivo === 'conv' ? 'Conversaciones WhatsApp' : 'Comprobantes con saldo';
    }
    if (btnComp) btnComp.classList.toggle('active', panelActivo === 'comp');
    if (btnConv) btnConv.classList.toggle('active', panelActivo === 'conv');
    if (panelActivo === 'conv') cargarConv(false);
  }

  if (btnComp) btnComp.addEventListener('click', function () { mostrarPanel('comp'); });
  if (btnConv) btnConv.addEventListener('click', function () { mostrarPanel('conv'); });

  function logWaThenOpen(el) {
    var href = el.getAttribute('href') || '';
    if (!href) return;
    var fd = new FormData();
    fd.append('cli', el.getAttribute('data-cli') || '');
    fd.append('origen', el.getAttribute('data-origen') || 'ctacte');
    fd.append('mensaje', el.getAttribute('data-mensaje') || '');
    fd.append('telefono', el.getAttribute('data-telefono') || '');
    fd.append('saldo', el.getAttribute('data-saldo') || '');
    window.open(href, 'wa_barrios');
    fetch('portal_wa_log.php', { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(function () {
        if (panelActivo === 'conv') cargarConv(true);
        else convCargado = false;
      })
      .catch(function () {});
  }

  document.querySelectorAll('.js-wa-send').forEach(function (a) {
    a.addEventListener('click', function (e) {
      e.preventDefault();
      logWaThenOpen(a);
    });
  });
})();
</script>
<?php endif; ?>
<script src="assets/portal_litoral_busca.js"></script>
</body>
</html>
