<?php
/**
 * Actualiza teléfono y mail en serversql / Clientes (portal de las chicas).
 */
date_default_timezone_set('America/Argentina/Buenos_Aires');
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/portal_litoral_filtro.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Usá POST.'], JSON_UNESCAPED_UNICODE);
    exit;
}

function portal_cli_log($msg)
{
    @file_put_contents(
        __DIR__ . '/log_portal_litoral',
        '[' . date('Y-m-d H:i:s') . '] contacto: ' . $msg . PHP_EOL,
        FILE_APPEND
    );
}

function portal_cli_tel_ok($tel)
{
    $d = preg_replace('/\D+/', '', (string)$tel);
    return $d !== '' && strlen($d) >= 8;
}

$cli = trim((string)($_POST['cli'] ?? ''));
$campo = strtolower(trim((string)($_POST['campo'] ?? '')));
$tel = trim((string)($_POST['tel'] ?? ''));
$email = trim((string)($_POST['email'] ?? ''));

if ($cli === '' || !preg_match('/^\d{1,15}$/', $cli)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Falta el cliente.'], JSON_UNESCAPED_UNICODE);
    exit;
}
if (!in_array($campo, ['tel', 'email'], true)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Indicá si actualizás teléfono o correo.'], JSON_UNESCAPED_UNICODE);
    exit;
}
if ($campo === 'tel') {
    if ($tel === '') {
        echo json_encode(['ok' => false, 'error' => 'Ingresá el teléfono.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (strlen($tel) > 30) {
        echo json_encode(['ok' => false, 'error' => 'El teléfono no puede superar 30 caracteres.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (!portal_cli_tel_ok($tel)) {
        echo json_encode(['ok' => false, 'error' => 'El teléfono no es válido. Usá un número de 8 dígitos o más.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
} else {
    if ($email === '') {
        echo json_encode(['ok' => false, 'error' => 'Ingresá el correo.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (strlen($email) > 50) {
        echo json_encode(['ok' => false, 'error' => 'El correo no puede superar 50 caracteres.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        echo json_encode(['ok' => false, 'error' => 'El correo no es válido.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

try {
    $dsn = 'sqlsrv:Server=serversql;Database=SBDABSRL;TrustServerCertificate=yes;LoginTimeout=8';
    $conn = new PDO($dsn, 'sa', '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    $st = $conn->prepare("
        SELECT TOP 1 RTRIM(cli_Cod) AS Cod
        FROM Clientes
        WHERE " . portal_sql_mismo_cli('cli_Cod', '?') . "
    ");
    $st->execute([$cli]);
    $codReal = $st->fetchColumn();
    if ($codReal === false) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'error' => 'No encontramos ese cliente.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($campo === 'tel') {
        $up = $conn->prepare("
            UPDATE Clientes
            SET cli_Tel = :tel,
                cli_FecMod = GETDATE(),
                cliusu_Codigo = 'PORTAL'
            WHERE RTRIM(cli_Cod) = :cod
        ");
        $up->execute([':tel' => $tel, ':cod' => $codReal]);
        portal_cli_log("cli=$codReal campo=tel tel=$tel");
        echo json_encode([
            'ok' => true,
            'message' => 'Teléfono actualizado.',
            'tel' => $tel,
        ], JSON_UNESCAPED_UNICODE);
    } else {
        $up = $conn->prepare("
            UPDATE Clientes
            SET cli_EMail = :email,
                cli_FecMod = GETDATE(),
                cliusu_Codigo = 'PORTAL'
            WHERE RTRIM(cli_Cod) = :cod
        ");
        $up->execute([':email' => $email, ':cod' => $codReal]);
        portal_cli_log("cli=$codReal campo=email email=$email");
        echo json_encode([
            'ok' => true,
            'message' => 'Correo actualizado.',
            'email' => $email,
        ], JSON_UNESCAPED_UNICODE);
    }
} catch (Throwable $e) {
    portal_cli_log($e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'No se pudo guardar en Clientes.'], JSON_UNESCAPED_UNICODE);
}
