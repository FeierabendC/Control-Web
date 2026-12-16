<?php
/**
 * Menú principal del sistema — acceso por sector.
 * Login contra SBDABSRL.dbo.ContraUsuarios (Codigo / Password).
 */
date_default_timezone_set('America/Argentina/Buenos_Aires');

require_once __DIR__ . '/menu_sistema_auth.inc.php';
require_once __DIR__ . '/menu_sistema_modulos.inc.php';
require_once __DIR__ . '/portal_litoral_nav.inc.php';

menu_sistema_boot_session();

function h($s)
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * @return array{ok:bool, codigo?:string, nombre?:string, modulos?:string[], error?:string}
 */
function menu_login_contra(PDO $conn, $usuario, $clave)
{
    $usuario = strtoupper(trim((string)$usuario));
    $clave = (string)$clave;
    if ($usuario === '' || $clave === '') {
        return ['ok' => false, 'error' => 'Completá usuario y contraseña.'];
    }
    $buscado = menu_alias_codigo($usuario);
    $st = $conn->prepare("
        SELECT TOP 1
            RTRIM(Codigo) AS Codigo,
            RTRIM(ISNULL(Nombre, '')) AS Nombre,
            RTRIM(ISNULL(Password, '')) AS Password
        FROM ContraUsuarios
        WHERE UPPER(RTRIM(Codigo)) = UPPER(?)
           OR UPPER(RTRIM(Nombre)) = UPPER(?)
           OR UPPER(RTRIM(Codigo)) = UPPER(?)
           OR UPPER(RTRIM(Nombre)) = UPPER(?)
    ");
    $st->execute([$usuario, $usuario, $buscado, $buscado]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return ['ok' => false, 'error' => 'Usuario o contraseña incorrectos.'];
    }
    $passDb = (string)($row['Password'] ?? '');
    if ($passDb === '' || !hash_equals($passDb, $clave)) {
        return ['ok' => false, 'error' => 'Usuario o contraseña incorrectos.'];
    }
    $codigo = (string)$row['Codigo'];
    $modulos = menu_modulos_por_codigo($codigo);
    if (!$modulos) {
        return ['ok' => false, 'error' => 'Tu usuario no tiene módulos asignados en este menú.'];
    }
    $nombre = trim((string)$row['Nombre']);
    if ($nombre === '') {
        $nombre = $codigo;
    }
    return [
        'ok' => true,
        'codigo' => $codigo,
        'nombre' => $nombre,
        'modulos' => $modulos,
    ];
}

if (isset($_GET['salir'])) {
    menu_sistema_logout_local();
    if ((string)($_GET['motivo'] ?? '') === 'pestana') {
        $_SESSION['menu_sistema_aviso'] = 'La sesión se cerró al salir de la pestaña. Volvé a ingresar.';
    }
    header('Location: menu_sistema.php');
    exit;
}

$error = null;
$aviso = null;
if (!empty($_SESSION['menu_sistema_aviso'])) {
    $aviso = (string)$_SESSION['menu_sistema_aviso'];
    unset($_SESSION['menu_sistema_aviso']);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $user = strtoupper(trim((string)($_POST['usuario'] ?? '')));
    $pass = (string)($_POST['clave'] ?? '');
    try {
        /** @var PDO $conn */
        $conn = require __DIR__ . '/conexionQr.php';
        $res = menu_login_contra($conn, $user, $pass);
        if (!empty($res['ok'])) {
            $_SESSION['menu_sistema_user'] = $res['codigo'];
            $_SESSION['menu_sistema_nombre'] = $res['nombre'];
            $_SESSION['menu_sistema_modulos'] = $res['modulos'];
            $_SESSION['menu_sistema_bind_tab'] = 1;
            $next = (string)($_SESSION['menu_sistema_next'] ?? '');
            unset($_SESSION['menu_sistema_next']);
            $nextFile = strtolower(basename(parse_url($next, PHP_URL_PATH) ?: $next));
            $destino = 'menu_sistema.php';
            foreach (menu_modulos_def() as $key => $m) {
                if (empty($m['url'])) {
                    continue;
                }
                if (strtolower(basename((string)$m['url'])) === $nextFile && in_array($key, $res['modulos'], true)) {
                    $destino = (string)$m['url'];
                    break;
                }
            }
            header('Location: ' . $destino);
            exit;
        }
        $error = $res['error'] ?? 'Usuario o contraseña incorrectos.';
    } catch (Throwable $e) {
        $error = 'No se pudo validar el usuario. Probá de nuevo.';
        @file_put_contents(
            __DIR__ . '/log_portal_litoral',
            '[' . date('Y-m-d H:i:s') . '] menu_sistema: ' . $e->getMessage() . PHP_EOL,
            FILE_APPEND
        );
    }
}

$logueado = menu_sistema_logueado();
$nombre = (string)($_SESSION['menu_sistema_nombre'] ?? '');
$modsOk = array_fill_keys(menu_sistema_modulos_sesion(), true);
$modsSoon = $logueado
    ? array_fill_keys(menu_modulos_proximamente((string)($_SESSION['menu_sistema_user'] ?? '')), true)
    : [];
$modulos = menu_modulos_def();

header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>Menú sistema — Barrios</title>
<link rel="icon" href="favicon.ico" sizes="any">
<link rel="icon" type="image/png" href="assets/favicon-32.png?v=5" sizes="32x32">
<link rel="apple-touch-icon" href="assets/apple-touch-icon.png?v=5">
<link rel="stylesheet" href="assets/portal_litoral_nav.css?v=5">
<style>
  :root {
    --bg: #f3f7fb;
    --ink: #16324a;
    --muted: #5b6f82;
    --card: #ffffff;
    --line: #d7e2ec;
    --accent: #0d74d1;
    --due: #8a2b1a;
  }
  * { box-sizing: border-box; }
  body {
    margin: 0;
    font-family: "Segoe UI", system-ui, sans-serif;
    background: var(--bg);
    color: var(--ink);
    min-height: 100vh;
  }
  main {
    width: min(720px, 100%);
    margin: 0 auto;
    padding: 1rem .85rem 2.5rem;
  }
  .card {
    background: var(--card);
    border: 1px solid var(--line);
    border-radius: 16px;
    padding: 1.15rem 1.2rem 1.25rem;
    box-shadow: 0 10px 28px rgba(10, 50, 90, .06);
  }
  .card h2 {
    margin: 0 0 .35rem;
    font-size: 1.15rem;
  }
  .meta { color: var(--muted); font-size: .92rem; line-height: 1.5; }
  .err {
    background: #f8e8e4; color: var(--due); border: 1px solid #e5c3bb;
    padding: .75rem 1rem; border-radius: 10px; margin-bottom: 1rem;
  }
  .aviso {
    background: #fff6e8; color: #7a4a10; border: 1px solid #f0d7a8;
    padding: .75rem 1rem; border-radius: 10px; margin-bottom: 1rem;
    font-weight: 600;
  }
  label { display:block; font-size:.85rem; color:var(--muted); margin: .65rem 0 .3rem; font-weight: 600; }
  input[type=text], input[type=password] {
    width: 100%;
    padding: .75rem .8rem;
    border: 1px solid var(--line);
    border-radius: 10px;
    font-size: 1.05rem;
    background: #fff;
  }
  .login-actions {
    margin-top: 1rem;
    display: flex;
    gap: .55rem;
    flex-wrap: wrap;
  }
  button, .btn {
    border: 0;
    background: var(--accent);
    color: #fff;
    padding: .75rem 1.15rem;
    border-radius: 10px;
    font-weight: 700;
    cursor: pointer;
    text-decoration: none;
    display: inline-flex;
    align-items: center;
    justify-content: center;
  }
  button:hover, .btn:hover { filter: brightness(1.06); }
  .btn-salir {
    background: transparent;
    color: var(--muted);
    border: 1px solid var(--line);
    font-size: .88rem;
    padding: .45rem .8rem;
  }
  .head-user {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: .75rem;
    flex-wrap: wrap;
    margin-bottom: 1rem;
  }
  .menu-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: .75rem;
  }
  main.ancho { width: min(1080px, 100%); }
  .menu-grid.tres { grid-template-columns: repeat(3, 1fr); }
  @media (max-width: 900px) {
    .menu-grid.tres { grid-template-columns: 1fr 1fr; }
  }
  @media (max-width: 560px) {
    .menu-grid, .menu-grid.tres { grid-template-columns: 1fr; }
  }
  .mod {
    display: flex;
    flex-direction: row;
    align-items: center;
    justify-content: space-between;
    gap: .85rem;
    padding: .95rem 1.05rem;
    border-radius: 14px;
    border: 1px solid var(--line);
    background: linear-gradient(165deg, #fff 0%, #f4f9ff 100%);
    text-decoration: none;
    color: inherit;
    min-height: 0;
    transition: transform .12s ease, box-shadow .15s ease, border-color .15s ease;
    position: relative;
  }
  a.mod:hover {
    border-color: #9cc7ef;
    box-shadow: 0 10px 22px rgba(10, 90, 168, .12);
    transform: translateY(-2px);
  }
  .mod-body {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: .2rem;
    min-width: 0;
    flex: 1;
  }
  .mod-icon {
    width: 2.4rem;
    height: 2.4rem;
    flex-shrink: 0;
    border-radius: 12px;
    background: #e8f3fc;
    color: #0d74d1;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    margin: 0;
  }
  .mod-icon svg {
    width: 1.25rem;
    height: 1.25rem;
    fill: none;
    stroke: currentColor;
    stroke-width: 1.9;
    stroke-linecap: round;
    stroke-linejoin: round;
  }
  .mod strong {
    font-size: 1.12rem;
    font-weight: 800;
    color: #0a4f96;
    letter-spacing: .01em;
  }
  .mod .mod-desc {
    color: var(--muted);
    font-size: .88rem;
  }
  .mod.off {
    opacity: .72;
    cursor: default;
    background: #f7f9fb;
  }
  .mod.off .mod-icon {
    background: #eef2f6;
    color: #7a8b9c;
  }
  .mod.off strong { color: #5b6f82; }
  .mod .soon {
    margin-top: .15rem;
    font-size: .72rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: .04em;
    color: #8a5a12;
    background: #fff6e8;
    border: 1px solid #f0d7a8;
    border-radius: 999px;
    padding: .15rem .5rem;
  }
</style>
<?php menu_sistema_tab_script($logueado); ?>
</head>
<body>
<?php portal_litoral_nav('Sistema Barrios'); ?>
<?php $tresColumnas = $logueado && menu_alias_codigo((string)($_SESSION['menu_sistema_user'] ?? '')) === MENU_ADMIN; ?>
<main<?= $tresColumnas ? ' class="ancho"' : '' ?>>
<?php if ($aviso): ?>
  <div class="aviso"><?= h($aviso) ?></div>
<?php endif; ?>
<?php if (!$logueado): ?>
  <div class="card">
    <h2>Ingresar</h2>
    <p class="meta">Mismo usuario y contraseña que en el Litoral.</p>
    <?php if ($error): ?><div class="err"><?= h($error) ?></div><?php endif; ?>
    <form method="post" action="menu_sistema.php" autocomplete="off">
      <label for="usuario">Usuario</label>
      <input id="usuario" name="usuario" type="text" required autofocus maxlength="50" autocomplete="username" style="text-transform:uppercase" oninput="this.value=this.value.toUpperCase()">
      <label for="clave">Contraseña</label>
      <input id="clave" name="clave" type="password" required maxlength="50" autocomplete="current-password">
      <div class="login-actions">
        <button type="submit">Entrar</button>
      </div>
    </form>
  </div>
<?php else: ?>
  <div class="head-user">
    <div>
      <strong>Hola, <?= h($nombre !== '' ? $nombre : (string)$_SESSION['menu_sistema_user']) ?></strong>
      <div class="meta">Elegí el módulo</div>
    </div>
    <a class="btn btn-salir" href="menu_sistema.php?salir=1">Salir</a>
  </div>
  <div class="menu-grid<?= $tresColumnas ? ' tres' : '' ?>">
    <?php foreach ($modulos as $key => $m): ?>
      <?php
        $activo = !empty($modsOk[$key]);
        $soon = !empty($modsSoon[$key]);
        if (!$activo && !$soon) {
            continue;
        }
        $iconHtml = menu_icon_svg((string)($m['icon'] ?? 'box'));
      ?>
      <?php if ($activo && !empty($m['url'])): ?>
        <a class="mod" href="<?= h($m['url']) ?>">
          <span class="mod-body">
            <strong><?= h($m['titulo']) ?></strong>
            <span class="mod-desc"><?= h($m['desc']) ?></span>
          </span>
          <span class="mod-icon"><?= $iconHtml ?></span>
        </a>
      <?php else: ?>
        <div class="mod off" aria-disabled="true">
          <span class="mod-body">
            <strong><?= h($m['titulo']) ?></strong>
            <span class="mod-desc"><?= h($m['desc']) ?></span>
            <span class="soon">Próximamente</span>
          </span>
          <span class="mod-icon"><?= $iconHtml ?></span>
        </div>
      <?php endif; ?>
    <?php endforeach; ?>
  </div>
<?php endif; ?>
</main>
</body>
</html>
