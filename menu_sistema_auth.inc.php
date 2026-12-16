<?php
/**
 * Auth del menú sistema: sesión, permisos por módulo y cookie de sesión (no persistente).
 */
if (!defined('MENU_SISTEMA_AUTH')) {
    define('MENU_SISTEMA_AUTH', 1);
}

function menu_sistema_boot_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    session_set_cookie_params([
        'lifetime' => 0, // se pierde al cerrar el navegador
        'path' => '/',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

/**
 * Relee módulos habilitados según el código en sesión.
 * @return string[]
 */
function menu_sistema_modulos_sesion(): array
{
    if (empty($_SESSION['menu_sistema_user'])) {
        return [];
    }
    if (!function_exists('menu_modulos_por_codigo')) {
        require_once __DIR__ . '/menu_sistema_modulos.inc.php';
    }
    $fresh = array_map('strval', (array)menu_modulos_por_codigo((string)$_SESSION['menu_sistema_user']));
    $_SESSION['menu_sistema_modulos'] = $fresh;
    return $fresh;
}

function menu_sistema_logueado(): bool
{
    return !empty($_SESSION['menu_sistema_user']);
}

function menu_sistema_tiene(string $modulo): bool
{
    $mods = menu_sistema_modulos_sesion();
    return in_array($modulo, $mods, true);
}

function menu_sistema_logout_local(): void
{
    unset(
        $_SESSION['menu_sistema_user'],
        $_SESSION['menu_sistema_modulos'],
        $_SESSION['menu_sistema_nombre'],
        $_SESSION['menu_sistema_bind_tab'],
        $_SESSION['menu_sistema_aviso']
    );
}

/**
 * Exige login + permiso de módulo. Si falla, redirige al menú con aviso.
 * Para APIs JSON: $json=true → 401/403 JSON.
 */
function menu_sistema_require(string $modulo, bool $json = false): void
{
    menu_sistema_boot_session();

    if (!menu_sistema_logueado()) {
        if ($json) {
            http_response_code(401);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => 'Tenés que ingresar por el menú.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $_SESSION['menu_sistema_aviso'] = 'Tenés que ingresar para acceder a esa página.';
        $_SESSION['menu_sistema_next'] = menu_sistema_request_uri();
        header('Location: menu_sistema.php');
        exit;
    }

    if (!menu_sistema_tiene($modulo)) {
        if ($json) {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => 'Sin permisos para esta página.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $_SESSION['menu_sistema_aviso'] = 'Usted no tiene los permisos necesarios para acceder a la página solicitada.';
        header('Location: menu_sistema.php');
        exit;
    }
}

function menu_sistema_request_uri(): string
{
    $uri = (string)($_SERVER['REQUEST_URI'] ?? '');
    if ($uri === '' || str_starts_with($uri, '/menu_sistema.php')) {
        return '';
    }
    // solo path local relativo
    $path = parse_url($uri, PHP_URL_PATH);
    $query = parse_url($uri, PHP_URL_QUERY);
    $base = ltrim((string)$path, '/');
    // quitar carpeta si corre en subpath — en raíz wamp es el nombre del archivo
    $file = basename((string)$path);
    if ($file === '' || $file === 'menu_sistema.php') {
        return '';
    }
    return $query ? ($file . '?' . $query) : $file;
}

/**
 * Script de vínculo pestaña ↔ sesión: al cerrar la pestaña, al volver pide login.
 * Debe imprimirse en páginas con sesión activa del menú.
 */
function menu_sistema_consume_bind_tab(): bool
{
    if (!empty($_SESSION['menu_sistema_bind_tab'])) {
        unset($_SESSION['menu_sistema_bind_tab']);
        return true;
    }
    return false;
}

function menu_sistema_tab_script(bool $logueado, ?bool $bindNow = null): void
{
    if ($bindNow === null) {
        $bindNow = $logueado && menu_sistema_consume_bind_tab();
    }
    $logueadoJs = $logueado ? 'true' : 'false';
    $bindJs = $bindNow ? 'true' : 'false';
    echo <<<HTML
<script>
(function () {
  var KEY = 'menu_sistema_tab';
  var logueado = {$logueadoJs};
  var bindNow = {$bindJs};
  if (!logueado) {
    try { sessionStorage.removeItem(KEY); } catch (e) {}
    return;
  }
  try {
    if (bindNow) {
      sessionStorage.setItem(KEY, '1');
      return;
    }
    if (sessionStorage.getItem(KEY) !== '1') {
      window.location.replace('/menu_sistema.php?salir=1&motivo=pestana');
    }
  } catch (e) {
    window.location.replace('/menu_sistema.php?salir=1&motivo=pestana');
  }
})();
</script>
HTML;
}
