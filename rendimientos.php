<?php
/**
 * Administración → Rendimientos ST (tablero web).
 * Datos: rendimientos_motor.php (data/rendimientos_st.json). ?api=preparar&anio=&mes= / ?api=guardar (POST JSON).
 */
date_default_timezone_set('America/Argentina/Buenos_Aires');
@set_time_limit(180);
require_once __DIR__ . '/menu_sistema_auth.inc.php';
require_once __DIR__ . '/rendimientos_motor.php';

$api = (string)($_GET['api'] ?? '');
menu_sistema_require('admin', $api !== '');

if ($api !== '') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    try {
        if ($api === 'preparar') {
            $anio = (int)($_GET['anio'] ?? date('Y'));
            $mes = (int)($_GET['mes'] ?? 0);
            if ($mes < 1 || $mes > 12) {
                throw new InvalidArgumentException('Mes inválido');
            }
            $out = rend_preparar_mes($anio, $mes);
        } elseif ($api === 'guardar' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
            $anio = (int)($in['anio'] ?? 0);
            $mes = (int)($in['mes'] ?? 0);
            $primerDia = sprintf('%04d-%02d-01', $anio, $mes);
            if ($mes < 1 || $mes > 12 || $anio < 2026 || $primerDia > date('Y-m-01')) {
                throw new InvalidArgumentException('No se pueden cargar meses futuros');
            }
            $usuario = (string)($_SESSION['menu_sistema_user'] ?? '');
            $out = rend_guardar_mes($anio, $mes, (array)($in['tecnicos'] ?? []), $usuario);
        } else {
            http_response_code(400);
            $out = ['ok' => false, 'error' => 'Acción desconocida'];
        }
    } catch (Throwable $e) {
        $out = ['ok' => false, 'error' => $e->getMessage()];
    }
    echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

$htmlPath = __DIR__ . '/rendimientos/index.html';
if (!is_readable($htmlPath)) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo "No está el tablero en /rendimientos/index.html";
    exit;
}

$html = (string)file_get_contents($htmlPath);
$anioVer = (int)date('Y');
$filas = array_values(array_filter(rend_leer(), static fn($r) => (int)($r['anio'] ?? 2026) === $anioVer));
if (!$filas) {
    $anioVer--;
    $filas = array_values(array_filter(rend_leer(), static fn($r) => (int)($r['anio'] ?? 2026) === $anioVer));
}
$datos = '<script>window.FILAS = ' . json_encode($filas, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) .
    '; window.REND_ANIO = ' . $anioVer . ';</script>';
$html = str_replace('<script src="datos.js"></script>', $datos, $html);

$base = '<base href="rendimientos/">';
$back = '<a href="../menu_sistema.php" style="position:fixed;top:14px;left:14px;z-index:50;background:#10202c;color:#5ee4ff;border:1px solid rgba(140,196,214,.35);border-radius:10px;padding:.45rem .75rem;text-decoration:none;font:600 13px Outfit,Segoe UI,sans-serif;">← Menú</a>';
ob_start();
menu_sistema_tab_script(true);
$tabGuard = (string)ob_get_clean();

if (stripos($html, '<head>') !== false) {
    $html = preg_replace('/<head>/i', "<head>\n  $base\n  $tabGuard\n", $html, 1);
} else {
    $html = $base . $tabGuard . $html;
}
if (stripos($html, '<body>') !== false) {
    $html = preg_replace('/<body>/i', "<body>\n  $back\n", $html, 1);
} else {
    $html = $back . $html;
}

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
echo $html;
