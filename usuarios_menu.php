<?php
/**
 * Usuarios — qué módulos del menú ve cada usuario (solo MENU_ADMIN).
 * Usuarios = SBDABSRL.dbo.ContraUsuarios (mismo login). Permisos en menu_cfg/menu_permisos.json (fuera de www), con copia .bak por cada grabación.
 * ?format=json → usuarios + permisos · POST → grabar.
 */
date_default_timezone_set('America/Argentina/Buenos_Aires');

require_once __DIR__ . '/menu_sistema_auth.inc.php';
require_once __DIR__ . '/menu_sistema_modulos.inc.php';

$esPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$esJson = $esPost || (isset($_GET['format']) && strtolower((string)$_GET['format']) === 'json');
menu_sistema_require('usuarios', $esJson);
if (menu_alias_codigo((string)$_SESSION['menu_sistema_user']) !== MENU_ADMIN) {
    http_response_code(403);
    exit('Sin permisos.');
}
if (empty($_SESSION['um_token'])) {
    $_SESSION['um_token'] = bin2hex(random_bytes(16));
}

function um_usuarios(): array
{
    $pdo = new PDO('sqlsrv:Server=serversql;Database=SBDABSRL;TrustServerCertificate=yes;LoginTimeout=12', 'sa', '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $out = [];
    foreach ($pdo->query("SELECT RTRIM(Codigo) cod, RTRIM(ISNULL(Nombre, '')) nom FROM ContraUsuarios WITH (NOLOCK) ORDER BY Codigo")->fetchAll() as $r) {
        $cod = menu_alias_codigo($r['cod']);
        $out[$cod] = ['cod' => $cod, 'nom' => $r['nom'] !== '' ? $r['nom'] : $r['cod']];
    }
    foreach (array_keys(menu_permisos()) as $cod) {
        $out[$cod] ??= ['cod' => $cod, 'nom' => $cod . ' (no está en ContraUsuarios)'];
    }
    ksort($out);
    return array_values($out);
}

if ($esJson) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    try {
        if ($esPost) {
            $in = json_decode((string)file_get_contents('php://input'), true);
            if (!is_array($in) || !hash_equals((string)$_SESSION['um_token'], (string)($in['token'] ?? ''))) {
                throw new InvalidArgumentException('Sesión vencida: recargá la página.');
            }
            $validos = array_column(um_usuarios(), 'cod');
            $mapa = [];
            foreach ((array)($in['permisos'] ?? []) as $cod => $mods) {
                $cod = menu_alias_codigo((string)$cod);
                if (!in_array($cod, $validos, true)) {
                    throw new InvalidArgumentException('Usuario desconocido: ' . $cod);
                }
                $mapa[$cod] = array_map('strval', (array)$mods);
            }
            menu_permisos_grabar($mapa, (string)$_SESSION['menu_sistema_user']);
        }
        $arch = menu_permisos_archivo();
        $meta = is_file($arch) ? json_decode((string)file_get_contents($arch), true) : null;
        $mods = [];
        foreach (menu_modulos_def() as $k => $m) {
            $mods[] = ['k' => $k, 't' => $m['titulo'], 'd' => $m['desc']];
        }
        // menu_permisos() cachea en la request: después de grabar se relee el archivo.
        $perm = $esPost ? menu_permisos_normalizar((array)($meta['usuarios'] ?? [])) : menu_permisos();
        $payload = ['ok' => true, 'usuarios' => um_usuarios(), 'modulos' => $mods, 'permisos' => (object)$perm, 'admin' => MENU_ADMIN,
            'modificado' => $meta ? ($meta['modificado'] ?? '') . ' (' . ($meta['por'] ?? '') . ')' : ''];
    } catch (InvalidArgumentException $e) {
        $payload = ['ok' => false, 'error' => $e->getMessage()];
    } catch (Throwable $e) {
        $payload = ['ok' => false, 'error' => 'Error: ' . $e->getMessage()];
    }
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Usuarios del menú</title>
<style>
  :root{
    --bg:#e8eef5; --ink:#16324a; --muted:#5b6f82; --card:#ffffff; --line:#d7e2ec;
    --accent:#0d74d1; --accent2:#0a5aa8; --due:#8a2b1a; --ok:#0f7a3d;
  }
  *{box-sizing:border-box}
  body{margin:0;background:var(--bg);color:var(--ink);font-family:"Segoe UI",system-ui,sans-serif;font-size:14px;min-height:100vh}
  .stick{position:sticky;top:0;z-index:5;box-shadow:0 4px 16px rgba(5,40,90,.16)}
  header.top{background:linear-gradient(135deg,#0a5aa8,#0d74d1);color:#fff;padding:14px 20px}
  .titlerow{display:flex;align-items:center;gap:14px;flex-wrap:wrap}
  h1{margin:0;font-size:20px;letter-spacing:.3px}
  .fecha{color:rgba(255,255,255,.85);font-size:12.5px}
  .back{display:inline-block;color:#0a4f96;font-size:.9rem;font-weight:700;text-decoration:none;border:1px solid #fff;border-radius:999px;padding:.4rem .9rem;background:#fff;line-height:1.2}
  .back:hover{background:#eef5fc}
  .barra{background:var(--card);border-bottom:1px solid var(--line);padding:10px 20px;display:flex;gap:12px;align-items:center;flex-wrap:wrap}
  .buscar{background:#fff;color:var(--ink);border:1px solid var(--line);border-radius:10px;padding:8px 10px;font:inherit;width:16rem}
  .buscar:focus{outline:0;border-color:var(--accent);box-shadow:0 0 0 3px rgba(13,116,209,.14)}
  .btn{background:var(--accent);color:#fff;border:0;border-radius:10px;padding:8px 18px;font-weight:600;cursor:pointer;font-size:13px}
  .btn:disabled{opacity:.5;cursor:not-allowed}
  .btn.gris{background:#fff;color:#0a4f96;border:1px solid #9eb0c4}
  .pend{color:#8a5a12;font-weight:600;font-size:13px}
  .okmsg{color:var(--ok);font-weight:600;font-size:13px}
  .err{background:#f8e8e4;color:var(--due);border:1px solid #e5c3bb;padding:.6rem .9rem;border-radius:10px;font-size:13px}
  .err:empty{display:none}
  main{padding:16px;max-width:1100px;margin:0 auto}
  .user{background:var(--card);border:1px solid var(--line);border-radius:14px;padding:12px 14px;margin-bottom:10px}
  .user.cambio{border-color:#f0d48a;box-shadow:0 0 0 3px rgba(240,212,138,.35)}
  .user.sin{opacity:.8}
  .uhead{display:flex;align-items:baseline;gap:10px;flex-wrap:wrap;margin-bottom:8px}
  .uhead b{font-size:15px}
  .uhead .cod{color:var(--muted);font-size:12px;font-family:Consolas,monospace}
  .uhead .cnt{color:var(--muted);font-size:12px}
  .uhead .acc{margin-left:auto;display:flex;gap:6px}
  .mini{background:#fff;color:#0a4f96;border:1px solid #9eb0c4;border-radius:999px;padding:3px 10px;font-size:12px;font-weight:600;cursor:pointer}
  .mini:hover{background:#eef5fc}
  .chips{display:flex;flex-wrap:wrap;gap:6px}
  .chip{background:#fff;color:var(--muted);border:1px dashed #b8c7d6;border-radius:999px;padding:5px 12px;font-size:12.5px;font-weight:600;cursor:pointer;user-select:none}
  .chip:hover{border-color:var(--accent)}
  .chip.on{background:var(--accent2);color:#fff;border:1px solid var(--accent2)}
  .chip.fijo{cursor:not-allowed;opacity:.85}
  .vacio{text-align:center;color:var(--muted);padding:40px 12px;background:var(--card);border:1px solid var(--line);border-radius:14px}
</style>
</head>
<body>
<div class="stick">
<header class="top">
  <div class="titlerow">
    <a class="back" href="menu_sistema.php">← Menú</a>
    <h1>Usuarios del menú</h1>
    <span class="fecha" id="mod"></span>
  </div>
</header>
<div class="barra">
  <input class="buscar" id="q" placeholder="Buscar usuario" autocomplete="off">
  <label style="font-size:13px;color:var(--muted)"><input type="checkbox" id="soloCon"> Solo con acceso</label>
  <span style="flex:1"></span>
  <span id="estado"></span>
  <button class="btn gris" id="btnDeshacer" type="button" disabled>Descartar cambios</button>
  <button class="btn" id="btnGuardar" type="button" disabled>Guardar</button>
</div>
<div style="padding:0 20px"><div class="err" id="err"></div></div>
</div>
<main id="board"><div class="vacio">Cargando…</div></main>

<script>
(function () {
  var TOKEN = <?= json_encode($_SESSION['um_token']) ?>;
  var usuarios = [], modulos = [], admin = '', orig = {}, perm = {};
  var board = document.getElementById('board');

  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
  function copia(o) { return JSON.parse(JSON.stringify(o)); }
  function tiene(cod, k) { return (perm[cod] || []).indexOf(k) >= 0; }
  function igual(a, b) { return (a || []).slice().sort().join(',') === (b || []).slice().sort().join(','); }
  function cambiados() { return usuarios.filter(function (u) { return !igual(perm[u.cod], orig[u.cod]); }).map(function (u) { return u.cod; }); }

  function estado() {
    var c = cambiados();
    document.getElementById('btnGuardar').disabled = !c.length;
    document.getElementById('btnDeshacer').disabled = !c.length;
    document.getElementById('estado').innerHTML = c.length ? '<span class="pend">Cambios sin guardar: ' + esc(c.join(', ')) + '</span>' : '';
  }

  function pintar() {
    var t = document.getElementById('q').value.trim().toLowerCase();
    var soloCon = document.getElementById('soloCon').checked;
    var camb = cambiados();
    var lista = usuarios.filter(function (u) {
      return (!t || (u.cod + ' ' + u.nom).toLowerCase().indexOf(t) >= 0) && (!soloCon || (perm[u.cod] || []).length);
    });
    if (!lista.length) { board.innerHTML = '<div class="vacio">Sin usuarios.</div>'; estado(); return; }
    board.innerHTML = lista.map(function (u) {
      var n = (perm[u.cod] || []).length;
      return '<div class="user' + (camb.indexOf(u.cod) >= 0 ? ' cambio' : '') + (n ? '' : ' sin') + '" data-cod="' + esc(u.cod) + '">' +
        '<div class="uhead"><b>' + esc(u.nom) + '</b><span class="cod">' + esc(u.cod) + '</span><span class="cnt">' + (n ? n + ' módulos' : 'sin acceso al menú') + '</span>' +
        '<span class="acc"><button class="mini" data-acc="todos" type="button">Todos</button><button class="mini" data-acc="ninguno" type="button">Ninguno</button></span></div>' +
        '<div class="chips">' + modulos.map(function (m) {
          if (m.k === 'usuarios' && u.cod !== admin) return '';
          var fijo = m.k === 'usuarios';
          return '<span class="chip' + (tiene(u.cod, m.k) ? ' on' : '') + (fijo ? ' fijo' : '') + '" data-k="' + m.k + '" title="' + esc(m.d) + (fijo ? ' (siempre habilitado para ' + esc(admin) + ')' : '') + '">' + esc(m.t) + '</span>';
        }).join('') + '</div></div>';
    }).join('');
    estado();
  }

  function aplicar(j) {
    usuarios = j.usuarios || [];
    modulos = j.modulos || [];
    admin = j.admin;
    orig = j.permisos || {};
    perm = copia(orig);
    document.getElementById('mod').textContent = j.modificado ? 'Última modificación: ' + j.modificado : 'Todavía sin cambios desde esta pantalla';
    pintar();
  }

  function cargar() {
    fetch('usuarios_menu.php?format=json', { credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) { return r.json(); })
      .then(function (j) { if (!j || !j.ok) throw new Error(j && j.error ? j.error : 'sin respuesta'); aplicar(j); })
      .catch(function (e) { document.getElementById('err').textContent = String(e.message || e); board.innerHTML = ''; });
  }

  board.addEventListener('click', function (e) {
    var card = e.target.closest('.user');
    if (!card) return;
    var cod = card.dataset.cod;
    var chip = e.target.closest('.chip');
    var acc = e.target.closest('[data-acc]');
    if (chip) {
      if (chip.classList.contains('fijo')) return;
      var k = chip.dataset.k, l = (perm[cod] || []).slice();
      var i = l.indexOf(k);
      if (i >= 0) l.splice(i, 1); else l.push(k);
      perm[cod] = l;
    } else if (acc) {
      perm[cod] = acc.dataset.acc === 'todos'
        ? modulos.filter(function (m) { return m.k !== 'usuarios' || cod === admin; }).map(function (m) { return m.k; })
        : (cod === admin ? ['usuarios'] : []);
    } else {
      return;
    }
    document.getElementById('err').textContent = '';
    pintar();
  });
  document.getElementById('q').addEventListener('input', pintar);
  document.getElementById('soloCon').addEventListener('change', pintar);
  document.getElementById('btnDeshacer').onclick = function () { perm = copia(orig); pintar(); };
  document.getElementById('btnGuardar').onclick = function () {
    var b = this, c = cambiados();
    if (!c.length) return;
    b.disabled = true; b.textContent = 'Guardando…';
    var envio = {};
    usuarios.forEach(function (u) { if ((perm[u.cod] || []).length) envio[u.cod] = perm[u.cod]; });
    fetch('usuarios_menu.php', { method: 'POST', credentials: 'same-origin', cache: 'no-store', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ token: TOKEN, permisos: envio }) })
      .then(function (r) { return r.json(); })
      .then(function (j) {
        b.textContent = 'Guardar';
        if (!j || !j.ok) throw new Error(j && j.error ? j.error : 'sin respuesta');
        aplicar(j);
        document.getElementById('estado').innerHTML = '<span class="okmsg">Guardado (' + esc(c.join(', ')) + '). Los usuarios lo ven al recargar el menú.</span>';
      })
      .catch(function (e) { b.textContent = 'Guardar'; estado(); document.getElementById('err').textContent = String(e.message || e); });
  };
  window.addEventListener('beforeunload', function (e) { if (cambiados().length) { e.preventDefault(); e.returnValue = ''; } });
  cargar();
})();
</script>
</body>
</html>
