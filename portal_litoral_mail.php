<?php
/**
 * Envía por email la deuda Litoral + PDFs adjuntos.
 * POST: cli=codigoCliente
 * POST: test=1     → fuerza destino a test_to_email (prueba)
 * POST: simple=1   → solo texto corto, sin PDF (diagnóstico)
 */
date_default_timezone_set('America/Argentina/Buenos_Aires');
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/portal_litoral_filtro.php';

function json_fail($code, $msg) {
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}

function json_ok($msg) {
    echo json_encode(['ok' => true, 'message' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    json_fail(405, 'Método no permitido');
}

$cfgPath = __DIR__ . '/portal_litoral_mail_config.php';
if (!is_file($cfgPath)) {
    json_fail(500, 'Falta configuración de correo');
}
$cfg = require $cfgPath;
if (trim((string)($cfg['smtp_pass'] ?? '')) === '') {
    json_fail(500, 'Falta configurar la contraseña SMTP del correo (portal_litoral_mail_config.php)');
}

$isSimple = isset($_POST['simple']) && (string)$_POST['simple'] === '1';
$isTest = isset($_POST['test']) && (string)$_POST['test'] === '1';

// Prueba simple: no necesita cliente ni Bejerman
if ($isSimple) {
    try {
        $email = trim((string)($cfg['test_to_email'] ?? ''));
        $toName = trim((string)($cfg['test_to_name'] ?? 'Prueba'));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            json_fail(500, 'Falta configurar test_to_email');
        }
        $subject = '[PRUEBA SIMPLE] Portal Litoral ' . date('H:i:s');
        $bodyText = "Prueba simple sin adjuntos.\r\n"
            . 'Hora servidor: ' . date('Y-m-d H:i:s') . "\r\n"
            . "Si recibís este mail, el SMTP de Hostinger funciona.\r\n";

        require_once __DIR__ . '/portal_litoral_smtp.php';
        $mailer = new PortalLitoralSmtp($cfg);
        $msgid = $mailer->send(
            $email,
            $toName,
            $subject,
            $bodyText,
            [],
            [$cfg['from_email']]
        );
        $tx = $mailer->getTranscript();
        $finalLine = '';
        foreach ($tx as $line) {
            if (strpos($line, 'FINAL ') === 0 || strpos($line, 'WROTE ') === 0) {
                $finalLine .= ' | ' . $line;
            }
        }
        @file_put_contents(
            __DIR__ . '/log_portal_litoral',
            '[' . date('Y-m-d H:i:s') . "] MAIL OK SIMPLE to={$email} msgid={$msgid}{$finalLine}" . PHP_EOL,
            FILE_APPEND
        );
        @file_put_contents(
            __DIR__ . '/log_portal_litoral_smtp_debug',
            '[' . date('Y-m-d H:i:s') . "] ---- simple to={$email} ----\n" . implode("\n", $tx) . "\n\n",
            FILE_APPEND
        );
        json_ok('Prueba simple enviada a ' . $email . ' (y copia a ' . $cfg['from_email'] . ')');
    } catch (Throwable $e) {
        @file_put_contents(
            __DIR__ . '/log_portal_litoral',
            '[' . date('Y-m-d H:i:s') . '] MAIL ERR SIMPLE: ' . $e->getMessage() . PHP_EOL,
            FILE_APPEND
        );
        json_fail(500, 'No se pudo enviar el correo: ' . $e->getMessage());
    }
}

$cliRaw = isset($_POST['cli']) ? trim((string)$_POST['cli']) : '';
$digits = preg_replace('/\D+/', '', $cliRaw);
if ($digits === '') {
    json_fail(400, 'Cliente inválido');
}
$sin = ltrim($digits, '0');
if ($sin === '') {
    $sin = '0';
}
$pad6 = str_pad($sin, 6, '0', STR_PAD_LEFT);

try {
    /** @var PDO $conn */
    $conn = require __DIR__ . (
        (isset($_POST['prueba']) && (string)$_POST['prueba'] === '1')
            ? '/pruebaImputacionQR_conexion.php'
            : '/conexionQr.php'
    );

    $stCli = $conn->prepare("
        SELECT TOP 1
            RTRIM(cli_Cod) AS NumeroCliente,
            RTRIM(cli_RazSoc) AS RazonSocial,
            RTRIM(ISNULL(cli_EMail,'')) AS Email
        FROM Clientes
        WHERE RTRIM(cli_Cod) IN (?, ?, ?)
          AND EXISTS (
                SELECT 1
                FROM AACabFac c
                INNER JOIN AADetFac d ON d.Id = c.NroId
                WHERE RTRIM(c.Cod_Cli) = RTRIM(Clientes.cli_Cod)
                  AND " . portal_sql_es_litoral() . "
                  AND RTRIM(c.Tipo) IN ('FC', 'FC1')
              )
    ");
    $stCli->execute([$digits, $sin, $pad6]);
    $cliente = $stCli->fetch(PDO::FETCH_ASSOC);
    if (!$cliente) {
        json_fail(404, 'Cliente Litoral no encontrado');
    }

    $emailCliente = trim((string)$cliente['Email']);
    $toName = $cliente['RazonSocial'];

    if ($isTest) {
        $email = trim((string)($cfg['test_to_email'] ?? ''));
        $toName = trim((string)($cfg['test_to_name'] ?? 'Prueba'));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            json_fail(500, 'Falta configurar test_to_email');
        }
    } else {
        $email = $emailCliente;
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            json_fail(400, 'El cliente no tiene un correo válido');
        }
    }

    $cliReal = $cliente['NumeroCliente'];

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
        WHERE " . portal_sql_es_litoral() . "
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
        GROUP BY c.Tipo, c.Letra, c.Pto, c.Num, c.Fecha, c.Total, v.cve_SaldoMonLoc
        ORDER BY c.Fecha DESC, c.Num DESC
    ");
    $stMov->execute([$cliReal]);
    $movs = $stMov->fetchAll(PDO::FETCH_ASSOC);

    $abiertos = [];
    $saldoTotal = 0.0;
    $attachments = [];
    $dirs = [
        'D:\\DATOSSQL\\Reportes\\BSRL\\Facturas',
        'D:\\DatosSQL111\\Reportes\\BSRL\\Facturas',
    ];

    foreach ($movs as $m) {
        $saldo = (float)$m['Saldo'];
        if ($saldo <= 0.009) {
            continue;
        }
        $abiertos[] = $m;
        $saldoTotal += $saldo;

        $tipo = $m['Tipo'];
        $letra = $m['Letra'];
        if ($tipo === 'FC1' || $letra === '') {
            continue;
        }
        $fileName = $tipo . $letra . $m['Pto'] . $m['Factura'] . '.PDF';
        foreach ($dirs as $dir) {
            $path = $dir . DIRECTORY_SEPARATOR . $fileName;
            if (is_file($path)) {
                $attachments[] = ['path' => $path, 'name' => $fileName];
                break;
            }
        }
    }

    $money = static function ($n) {
        return '$ ' . number_format((float)$n, 2, ',', '.');
    };

    $subject = 'Estado de cuenta Litoral - ' . $cliente['RazonSocial'];
    if ($isTest) {
        $subject = '[PRUEBA] ' . $subject;
    }
    // En pruebas, copia BCC al propio buzón Hostinger (Inbox, no Enviados)
    $extraRcpt = [];
    if ($isTest) {
        $extraRcpt[] = $cfg['from_email'];
    }
    $bodyLines = [];
    if ($isTest) {
        $bodyLines[] = '*** CORREO DE PRUEBA ***';
        $bodyLines[] = 'Destino real del cliente: ' . ($emailCliente !== '' ? $emailCliente : '(sin email)');
        $bodyLines[] = 'Cliente: ' . $cliente['RazonSocial'] . ' (N° ' . $cliReal . ')';
        $bodyLines[] = '';
    }
    $bodyLines[] = 'Hola ' . $cliente['RazonSocial'] . ',';
    $bodyLines[] = '';
    $bodyLines[] = 'Te compartimos el estado de tu cuenta Litoral.';
    $bodyLines[] = '';
    if ($saldoTotal > 0.009) {
        $bodyLines[] = 'Saldo adeudado: ' . $money($saldoTotal);
        $bodyLines[] = '';
        $bodyLines[] = 'Comprobantes pendientes:';
        foreach ($abiertos as $r) {
            $fac = trim($r['Tipo'] . ' ' . $r['Letra'] . ' ' . $r['Factura']);
            $bodyLines[] = '- ' . $fac . ' | ' . $money($r['Saldo']);
        }
        if ($attachments) {
            $bodyLines[] = '';
            $bodyLines[] = 'Adjuntamos los PDF de los comprobantes disponibles.';
        }
    } else {
        $bodyLines[] = 'Según nuestros registros, estás al día. No tenés deuda pendiente de Litoral.';
    }
    $bodyLines[] = '';
    $bodyLines[] = 'Barrios Computación';
    $bodyText = implode("\r\n", $bodyLines);

    require_once __DIR__ . '/portal_litoral_smtp.php';
    $mailer = new PortalLitoralSmtp($cfg);
    $msgid = $mailer->send(
        $email,
        $toName,
        $subject,
        $bodyText,
        $attachments,
        $extraRcpt
    );

    $tx = $mailer->getTranscript();
    $finalLine = '';
    foreach ($tx as $line) {
        if (strpos($line, 'FINAL ') === 0 || strpos($line, 'WROTE ') === 0) {
            $finalLine .= ' | ' . $line;
        }
    }

    @file_put_contents(
        __DIR__ . '/log_portal_litoral',
        '[' . date('Y-m-d H:i:s') . '] MAIL OK'
            . ($isTest ? ' TEST' : '')
            . " cli={$cliReal} to={$email} adj=" . count($attachments)
            . ' msgid=' . $msgid
            . $finalLine
            . PHP_EOL,
        FILE_APPEND
    );

    @file_put_contents(
        __DIR__ . '/log_portal_litoral_smtp_debug',
        '[' . date('Y-m-d H:i:s') . "] ---- send to={$email} ----\n" . implode("\n", $tx) . "\n\n",
        FILE_APPEND
    );

    json_ok(($isTest ? 'Prueba enviada a ' : 'Correo enviado a ') . $email);
} catch (Throwable $e) {
    @file_put_contents(
        __DIR__ . '/log_portal_litoral',
        '[' . date('Y-m-d H:i:s') . '] MAIL ERR: ' . $e->getMessage() . PHP_EOL,
        FILE_APPEND
    );
    json_fail(500, 'No se pudo enviar el correo: ' . $e->getMessage());
}
