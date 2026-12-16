<?php
/**
 * PDF de FC / ND de CtaCte (cualquier cliente).
 * FC → DATOSSQL\Reportes\BSRL\Facturas
 * ND → DATOSSQL\Reportes\BSRL\NotasdeDebito
 * FC1 no tiene PDF.
 */
date_default_timezone_set('America/Argentina/Buenos_Aires');
require_once __DIR__ . '/portal_litoral_filtro.php';

function fail($code, $msg) {
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    echo $msg;
    exit;
}

$cli = isset($_GET['cli']) ? preg_replace('/\D+/', '', (string)$_GET['cli']) : '';
$tipo = isset($_GET['tipo']) ? strtoupper(trim((string)$_GET['tipo'])) : '';
$letra = isset($_GET['letra']) ? strtoupper(trim((string)$_GET['letra'])) : '';
$pto = isset($_GET['pto']) ? preg_replace('/\D+/', '', (string)$_GET['pto']) : '';
$num = isset($_GET['num']) ? preg_replace('/\D+/', '', (string)$_GET['num']) : '';

if ($cli === '' || $tipo === '' || !preg_match('/^[A-Z]$/', $letra) || $pto === '' || $num === '') {
    fail(400, 'Parámetros inválidos');
}
if ($tipo === 'FC1') {
    fail(404, 'Las facturas FC1 (efectivo) no tienen PDF asociado');
}

$pto = str_pad($pto, 4, '0', STR_PAD_LEFT);
$num = str_pad($num, 8, '0', STR_PAD_LEFT);
$cliPad = str_pad(ltrim($cli, '0') ?: '0', 6, '0', STR_PAD_LEFT);

try {
    /** @var PDO $conn */
    $conn = require __DIR__ . '/conexionQr.php';

    $st = $conn->prepare("
        SELECT TOP 1 1 AS ok
        FROM (
            SELECT 1 AS ok
            FROM CabVenta v
            WHERE RTRIM(v.cvetco_Cod) = ?
              AND RTRIM(ISNULL(v.cve_Letra,'')) = ?
              AND RTRIM(v.cve_CodPvt) = ?
              AND RTRIM(v.cve_Nro) = ?
              AND " . portal_sql_mismo_cli('v.cve_CodCli', '?') . "
              AND ISNULL(v.cve_Anulado, 0) = 0
            UNION ALL
            SELECT 1 AS ok
            FROM AACabFac c
            WHERE RTRIM(c.Tipo) = ?
              AND RTRIM(c.Letra) = ?
              AND RTRIM(c.Pto) = ?
              AND RTRIM(c.Num) = ?
              AND " . portal_sql_mismo_cli('c.Cod_Cli', '?') . "
        ) x
    ");
    $st->execute([$tipo, $letra, $pto, $num, $cliPad, $tipo, $letra, $pto, $num, $cliPad]);
    if (!$st->fetch(PDO::FETCH_ASSOC)) {
        fail(403, 'Factura no disponible para este cliente');
    }
} catch (Throwable $e) {
    @file_put_contents(__DIR__ . '/log_portal_litoral', '[' . date('Y-m-d H:i:s') . '] pdf admin: ' . $e->getMessage() . PHP_EOL, FILE_APPEND);
    fail(500, 'Error al validar factura');
}

$fileName = $tipo . $letra . $pto . $num . '.PDF';
$path = portal_pdf_ruta($tipo, $letra, $pto, $num);

if ($path === null) {
    fail(404, 'PDF no encontrado');
}

header('Content-Type: application/pdf');
header('Content-Disposition: inline; filename="' . $fileName . '"');
header('Content-Length: ' . filesize($path));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=300');
readfile($path);
exit;
