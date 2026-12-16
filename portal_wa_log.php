<?php
/**
 * Historial de envíos WhatsApp del portal (CtaCte / Litoral).
 * Tabla AAPortalWaEnvio en serversql.
 */
function portal_wa_log_asegurar(PDO $conn)
{
    $conn->exec("
        IF OBJECT_ID(N'dbo.AAPortalWaEnvio', N'U') IS NULL
        BEGIN
            CREATE TABLE dbo.AAPortalWaEnvio (
                Id INT IDENTITY(1,1) NOT NULL PRIMARY KEY,
                cli_Cod VARCHAR(15) NOT NULL,
                fecha DATETIME NOT NULL,
                origen VARCHAR(20) NOT NULL,
                telefono VARCHAR(30) NULL,
                saldo DECIMAL(18,2) NULL,
                mensaje NVARCHAR(2000) NULL,
                usuario VARCHAR(30) NULL
            );
            CREATE INDEX IX_AAPortalWaEnvio_cli_fecha
                ON dbo.AAPortalWaEnvio (cli_Cod, fecha DESC);
        END
    ");
}

function portal_wa_log_guardar(PDO $conn, $cli, $origen, $mensaje, $telefono = '', $saldo = null)
{
    portal_wa_log_asegurar($conn);
    $cli = substr(trim((string)$cli), 0, 15);
    if ($cli === '' || !preg_match('/^\d{1,15}$/', $cli)) {
        throw new InvalidArgumentException('Cliente inválido');
    }
    $origen = substr(trim((string)$origen), 0, 20);
    if ($origen === '') {
        $origen = 'ctacte';
    }
    $msg = trim((string)$mensaje);
    if (mb_strlen($msg) > 2000) {
        $msg = mb_substr($msg, 0, 1997) . '…';
    }
    $tel = substr(preg_replace('/\D+/', '', (string)$telefono), 0, 30);
    $st = $conn->prepare("
        INSERT INTO AAPortalWaEnvio (cli_Cod, fecha, origen, telefono, saldo, mensaje, usuario)
        VALUES (?, GETDATE(), ?, ?, ?, ?, 'PORTAL')
    ");
    $st->execute([
        $cli,
        $origen,
        $tel !== '' ? $tel : null,
        $saldo === null ? null : round((float)$saldo, 2),
        $msg !== '' ? $msg : null,
    ]);
}

function portal_wa_log_listar(PDO $conn, $cli, $limite = 30)
{
    portal_wa_log_asegurar($conn);
    $cli = substr(trim((string)$cli), 0, 15);
    $limite = max(1, min(50, (int)$limite));
    $st = $conn->prepare("
        SELECT TOP {$limite}
            Id,
            CONVERT(varchar(19), fecha, 120) AS fecha,
            RTRIM(origen) AS origen,
            RTRIM(ISNULL(telefono,'')) AS telefono,
            CAST(saldo AS decimal(18,2)) AS saldo,
            mensaje,
            RTRIM(ISNULL(usuario,'')) AS usuario
        FROM AAPortalWaEnvio
        WHERE RTRIM(cli_Cod) = ?
        ORDER BY fecha DESC, Id DESC
    ");
    $st->execute([$cli]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function portal_wa_log_origen_label($origen)
{
    $o = strtolower(trim((string)$origen));
    if ($o === 'ctacte_fc') {
        return 'Comprobante';
    }
    if ($o === 'ctacte') {
        return 'Cuenta / saldo';
    }
    if ($o === 'litoral') {
        return 'Litoral';
    }
    return $origen !== '' ? $origen : 'WhatsApp';
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    date_default_timezone_set('America/Argentina/Buenos_Aires');
    header('Content-Type: application/json; charset=utf-8');
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    try {
        /** @var PDO $conn */
        $conn = require __DIR__ . '/conexionQr.php';
        if ($method === 'POST') {
            $cli = trim((string)($_POST['cli'] ?? ''));
            $origen = trim((string)($_POST['origen'] ?? 'ctacte'));
            $mensaje = (string)($_POST['mensaje'] ?? '');
            $telefono = trim((string)($_POST['telefono'] ?? ''));
            $saldoRaw = trim((string)($_POST['saldo'] ?? ''));
            $saldo = $saldoRaw === '' ? null : (float)$saldoRaw;
            portal_wa_log_guardar($conn, $cli, $origen, $mensaje, $telefono, $saldo);
            echo json_encode(['ok' => true], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $cli = trim((string)($_GET['cli'] ?? ''));
        if ($cli === '') {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Falta cliente.', 'items' => []], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $items = [];
        foreach (portal_wa_log_listar($conn, $cli) as $r) {
            $items[] = [
                'id' => (int)$r['Id'],
                'fecha' => $r['fecha'],
                'fecha_txt' => date('d/m/Y H:i', strtotime((string)$r['fecha'])),
                'origen' => $r['origen'],
                'origen_txt' => portal_wa_log_origen_label($r['origen']),
                'telefono' => $r['telefono'],
                'saldo' => $r['saldo'] !== null ? (float)$r['saldo'] : null,
                'mensaje' => (string)($r['mensaje'] ?? ''),
                'usuario' => $r['usuario'],
            ];
        }
        echo json_encode(['ok' => true, 'items' => $items], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        @file_put_contents(
            __DIR__ . '/log_portal_litoral',
            '[' . date('Y-m-d H:i:s') . '] wa_log: ' . $e->getMessage() . PHP_EOL,
            FILE_APPEND
        );
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'No se pudo usar el historial.', 'items' => []], JSON_UNESCAPED_UNICODE);
    }
}
