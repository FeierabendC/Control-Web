<?php
/**
 * PDO a BEJERMANPR / SBDABSRL para la prueba de imputación.
 * Credenciales solo acá (mismo patrón que conexionQr.php), no en la página pública.
 */
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    http_response_code(403);
    exit('Acceso denegado');
}

$cfg = require __DIR__ . '/pruebaImputacionQR_config.php';

try {
    $dsn = "sqlsrv:Server={$cfg['db_host']};Database={$cfg['db_name']};TrustServerCertificate=yes";
    $conn = new PDO($dsn, $cfg['db_user'], $cfg['db_pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    return $conn;
} catch (PDOException $e) {
    $log = __DIR__ . '/log_pruebaImputacionQR';
    @file_put_contents(
        $log,
        '[' . date('Y-m-d H:i:s') . '] Error conexion: ' . $e->getMessage() . PHP_EOL,
        FILE_APPEND
    );
    throw $e;
}
