<?php
/**
 * Campaña de aviso WhatsApp del portal Litoral (uso interno).
 * Marca mensual en AAPortalAviso (serversql).
 */
function portal_periodo_aviso()
{
    return date('Y-m');
}

function portal_aviso_titulo_periodo($periodo = null)
{
    $periodo = $periodo ?: portal_periodo_aviso();
    $meses = [
        '01' => 'enero', '02' => 'febrero', '03' => 'marzo', '04' => 'abril',
        '05' => 'mayo', '06' => 'junio', '07' => 'julio', '08' => 'agosto',
        '09' => 'septiembre', '10' => 'octubre', '11' => 'noviembre', '12' => 'diciembre',
    ];
    $p = explode('-', (string)$periodo);
    $anio = $p[0] ?? date('Y');
    $mes = $meses[$p[1] ?? date('m')] ?? ($p[1] ?? '');
    return trim($mes . ' ' . $anio);
}

function portal_aviso_asegurar(PDO $conn)
{
    $conn->exec("
        IF OBJECT_ID(N'dbo.AAPortalAviso', N'U') IS NULL
        BEGIN
            CREATE TABLE dbo.AAPortalAviso (
                Id INT IDENTITY(1,1) NOT NULL PRIMARY KEY,
                cli_Cod VARCHAR(15) NOT NULL,
                periodo VARCHAR(7) NOT NULL,
                canal VARCHAR(10) NOT NULL,
                fecha DATETIME NOT NULL,
                usuario VARCHAR(30) NULL
            );
            CREATE UNIQUE INDEX UX_AAPortalAviso
                ON dbo.AAPortalAviso (cli_Cod, periodo, canal);
        END
    ");
}

function portal_aviso_mapa(PDO $conn, $periodo, $canal = 'wa')
{
    portal_aviso_asegurar($conn);
    $st = $conn->prepare("
        SELECT RTRIM(cli_Cod) AS cli, fecha
        FROM AAPortalAviso
        WHERE periodo = ? AND canal = ?
    ");
    $st->execute([$periodo, $canal]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[trim((string)$r['cli'])] = $r['fecha'];
    }
    return $out;
}

function portal_aviso_marcar(PDO $conn, $cli, $periodo, $canal = 'wa')
{
    portal_aviso_asegurar($conn);
    $cli = substr(trim((string)$cli), 0, 15);
    if ($cli === '' || !preg_match('/^\d{1,15}$/', $cli)) {
        throw new InvalidArgumentException('Cliente inválido');
    }
    $st = $conn->prepare("
        IF NOT EXISTS (
            SELECT 1 FROM AAPortalAviso
            WHERE RTRIM(cli_Cod) = ? AND periodo = ? AND canal = ?
        )
        INSERT INTO AAPortalAviso (cli_Cod, periodo, canal, fecha, usuario)
        VALUES (?, ?, ?, GETDATE(), 'PORTAL')
    ");
    $st->execute([$cli, $periodo, $canal, $cli, $periodo, $canal]);
}

function portal_aviso_desmarcar(PDO $conn, $cli, $periodo, $canal = 'wa')
{
    $cli = substr(trim((string)$cli), 0, 15);
    $st = $conn->prepare("
        DELETE FROM AAPortalAviso
        WHERE RTRIM(cli_Cod) = ? AND periodo = ? AND canal = ?
    ");
    $st->execute([$cli, $periodo, $canal]);
}

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    date_default_timezone_set('America/Argentina/Buenos_Aires');
    header('Content-Type: application/json; charset=utf-8');
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        echo json_encode(['ok' => false, 'error' => 'Usá POST.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    require_once __DIR__ . '/portal_litoral_filtro.php';
    $cli = trim((string)($_POST['cli'] ?? ''));
    $accion = strtolower(trim((string)($_POST['accion'] ?? 'marcar')));
    $periodo = trim((string)($_POST['periodo'] ?? portal_periodo_aviso()));
    if (!preg_match('/^\d{4}-\d{2}$/', $periodo)) {
        $periodo = portal_periodo_aviso();
    }
    try {
        /** @var PDO $conn */
        $conn = require __DIR__ . '/conexionQr.php';
        if ($accion === 'desmarcar') {
            portal_aviso_desmarcar($conn, $cli, $periodo);
        } else {
            portal_aviso_marcar($conn, $cli, $periodo);
        }
        echo json_encode([
            'ok' => true,
            'cli' => $cli,
            'avisado' => $accion !== 'desmarcar',
            'fecha' => date('d/m H:i'),
        ], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        @file_put_contents(
            __DIR__ . '/log_portal_litoral',
            '[' . date('Y-m-d H:i:s') . '] aviso: ' . $e->getMessage() . PHP_EOL,
            FILE_APPEND
        );
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'No se pudo guardar el aviso.'], JSON_UNESCAPED_UNICODE);
    }
}
