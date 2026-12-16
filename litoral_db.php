<?php
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    http_response_code(403);
    exit('Acceso denegado');
}

// Pedidos AJAX: la pantalla espera JSON siempre. Los avisos de PHP van al log y un fatal (o timeout) responde JSON.
if (isset($_GET['ajax']) && PHP_SAPI !== 'cli' && !defined('LITORAL_AJAX')) {
    define('LITORAL_AJAX', true);
    ini_set('display_errors', '0');
    ob_start();
    register_shutdown_function(function () {
        $e = error_get_last();
        if (!$e || !in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
            return;
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        $hora = date('H:i:s');
        @file_put_contents(__DIR__ . '/data/litoral_errores.log', date('Y-m-d ') . $hora . ' ' . ($_SERVER['REQUEST_URI'] ?? '') . ' FATAL: '
            . $e['message'] . ' @ ' . basename($e['file']) . ':' . $e['line'] . PHP_EOL, FILE_APPEND);
        if (!headers_sent()) {
            http_response_code(200);
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode(['ok' => false, 'error' => 'El servidor falló o tardó demasiado (' . $hora . '). Si estabas grabando, revisá si quedó hecho antes de repetir. '
            . 'Quedó anotado en data/litoral_errores.log.'], JSON_UNESCAPED_UNICODE);
    });
}

/** Sesión entrada por loginLitoralWeb.php: empresa que eligió la base central. Null en la instalación local. */
function litoral_web_empresa()
{
    $e = $_SESSION['litoral_web'] ?? null;
    return is_array($e) && !empty($e['id']) && (string)($e['base'] ?? '') !== '' ? $e : null;
}

/** Servidor web: litoral_web_config.php fuera del webroot (server, user, pass, central). */
function litoral_web_cfg()
{
    static $w = false;
    if ($w === false) {
        $f = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'litoral_web_config.php';
        $c = is_file($f) ? include $f : null;
        $w = is_array($c) ? $c : null;
    }
    return $w;
}

function litoral_pdo(array $c)
{
    return new PDO(
        'sqlsrv:Server=' . $c['server'] . ';Database=' . $c['database'] . ';TrustServerCertificate=yes;LoginTimeout=8',
        $c['user'],
        $c['pass'],
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]
    );
}

/** Base central (usuarios web → empresa → base). */
function litoral_central_db()
{
    static $pdo = false;
    if ($pdo !== false) {
        return $pdo;
    }
    $w = litoral_web_cfg();
    $pdo = null;
    if ($w && (string)($w['central'] ?? '') !== '') {
        try {
            $pdo = litoral_pdo(['server' => (string)($w['server'] ?? ''), 'database' => (string)$w['central'], 'user' => (string)($w['user'] ?? ''), 'pass' => (string)($w['pass'] ?? '')]);
        } catch (Throwable $e) {
            $pdo = null;
        }
    }
    return $pdo;
}

/** Archivos propios de la empresa (overlay, clasificación, logs). En la web, una carpeta por empresa. */
function litoral_data_dir()
{
    $d = __DIR__ . DIRECTORY_SEPARATOR . 'data';
    $web = litoral_web_empresa();
    if ($web) {
        $d .= DIRECTORY_SEPARATOR . 'empresas' . DIRECTORY_SEPARATOR . (int)$web['id'];
    }
    if (!is_dir($d)) {
        @mkdir($d, 0700, true);
    }
    return $d;
}

// La conexión vive en litoral_config.php, fuera del webroot (la escribe el instalador). Sin archivo: entorno de desarrollo.
/** @return array{server:string,database:string,user:string,pass:string} */
function litoral_db_cfg($reset = false)
{
    static $cfg = null;
    if ($reset) {
        $cfg = null;
    }
    if ($cfg !== null) {
        return $cfg;
    }
    $web = litoral_web_empresa();
    if ($web) {
        $w = litoral_web_cfg() ?? [];
        $cfg = [
            'server' => (string)(($web['server'] ?? '') !== '' ? $web['server'] : ($w['server'] ?? '')),
            'database' => (string)$web['base'],
            'user' => (string)($w['user'] ?? ''),
            'pass' => (string)($w['pass'] ?? ''),
        ];
        return $cfg;
    }
    $cfg = ['server' => 'BEJERMANPR', 'database' => 'stockB', 'user' => 'sa', 'pass' => ''];
    $f = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'litoral_config.php';
    if (is_file($f)) {
        $c = include $f;
        if (is_array($c)) {
            foreach (['server', 'database', 'user', 'pass'] as $k) {
                if (isset($c[$k]) && is_string($c[$k])) {
                    $cfg[$k] = $c[$k];
                }
            }
        }
    }
    return $cfg;
}

/** Limpia PDO/cfg estáticos (login web al setear la empresa de la sesión). */
function litoral_db_reset()
{
    litoral_db_cfg(true);
    litoral_db(true);
}

function litoral_db($reset = false)
{
    static $pdo = false;
    if ($reset) {
        $pdo = false;
        return null;
    }
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    if ($pdo === null) {
        return null;
    }
    try {
        $pdo = litoral_pdo(litoral_db_cfg());
        return $pdo;
    } catch (Throwable $e) {
        $pdo = null;
        return null;
    }
}
