<?php
/**
 * Conexión PDO usada por webhookPruebaPR.php
 * SQL Server: serversql / SBDABSRL
 */

$dbHost = "serversql";
$dbName = "SBDABSRL";
$dbUser = "sa";
$dbPass = ""; // completar en el servidor; no va en el repositorio

try {
    // TrustServerCertificate=yes evita fallos de SSL con SQL Server local/interno
    $dsn = "sqlsrv:Server={$dbHost};Database={$dbName};TrustServerCertificate=yes";

    $conn = new PDO($dsn, $dbUser, $dbPass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    return $conn;
} catch (PDOException $e) {
    $logFile = __DIR__ . "/log_webhook";
    file_put_contents(
        $logFile,
        "[" . date("Y-m-d H:i:s") . "] Error conexionQr: " . $e->getMessage() . PHP_EOL,
        FILE_APPEND
    );
    http_response_code(200);
    echo json_encode(["status" => "db_error"]);
    exit;
}
