<?php
/**
 * Tareas pendientes: tablero de tarjetas por persona (Beto / Pao / Cesar) con estado y orden.
 * Por defecto muestra las tareas del día. Datos: tareas_pendientes.inc.php (SQLite fuera de www).
 */
date_default_timezone_set('America/Argentina/Buenos_Aires');

require_once __DIR__ . '/menu_sistema_auth.inc.php';
require_once __DIR__ . '/tareas_pendientes.inc.php';

$esPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
$esJson = $esPost || (isset($_GET['format']) && strtolower((string)$_GET['format']) === 'json');
menu_sistema_require('tareas', $esJson);

$usuario = strtoupper(trim((string)($_SESSION['menu_sistema_user'] ?? '')));
$esAdmin = $usuario === 'CESAR';

if (empty($_SESSION['tp_token'])) {
    $_SESSION['tp_token'] = bin2hex(random_bytes(16));
}

function tp_json(array $p, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($p, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if ($esPost) {
    if (!hash_equals((string)$_SESSION['tp_token'], (string)($_POST['token'] ?? ''))) {
        tp_json(['ok' => false, 'error' => 'La sesión venció. Recargá la página.'], 403);
    }
    try {
        $accion = (string)($_POST['accion'] ?? '');
        $id = (int)($_POST['id'] ?? 0);
        if ($accion === 'crear') {
            $id = tp_crear($_POST, $usuario);
            tp_json(['ok' => true, 'id' => $id]);
        }
        if ($accion === 'guardar') {
            tp_actualizar($id, $_POST, $usuario);
            tp_json(['ok' => true, 'id' => $id]);
        }
        if ($accion === 'estado') {
            tp_cambiar_estado($id, (string)($_POST['estado'] ?? ''), $usuario);
            tp_json(['ok' => true, 'id' => $id]);
        }
        if ($accion === 'borrar') {
            $t = tp_obtener($id);
            if ($t && !$esAdmin && strtoupper((string)$t['creado_por']) !== $usuario) {
                tp_json(['ok' => false, 'error' => 'Solo la puede eliminar quien la creó o Cesar.'], 403);
            }
            tp_borrar($id, $usuario);
            tp_json(['ok' => true]);
        }
        tp_json(['ok' => false, 'error' => 'Acción desconocida.'], 400);
    } catch (InvalidArgumentException $e) {
        tp_json(['ok' => false, 'error' => $e->getMessage()], 422);
    } catch (Throwable $e) {
        @file_put_contents(__DIR__ . '/log_portal_litoral', '[' . date('Y-m-d H:i:s') . '] tareas_pendientes: ' . $e->getMessage() . PHP_EOL, FILE_APPEND);
        tp_json(['ok' => false, 'error' => 'No se pudo grabar. Probá de nuevo.'], 500);
    }
}

if ($esJson) {
    try {
        if (isset($_GET['hist'])) {
            tp_json(['ok' => true, 'historial' => tp_historial((int)$_GET['hist'])]);
        }
        $fecha = (string)($_GET['fecha'] ?? '');
        if (!tp_fecha_valida($fecha)) {
            $fecha = date('Y-m-d');
        }
        tp_json([
            'ok' => true,
            'hoy' => date('Y-m-d'),
            'fecha' => $fecha,
            'leido' => date('H:i:s'),
            'items' => tp_listar($fecha, !empty($_GET['arrastre'])),
        ]);
    } catch (Throwable $e) {
        tp_json(['ok' => false, 'error' => 'No se pudo leer las tareas: ' . $e->getMessage()], 500);
    }
}

header('Content-Type: text/html; charset=utf-8');
$personasJs = json_encode(tp_personas(), JSON_UNESCAPED_UNICODE);
$estadosJs = json_encode(tp_estados(), JSON_UNESCAPED_UNICODE);
// Beto y Pao abren el tablero filtrado en sus propias tareas; Cesar (quien asigna) ve todo.
$miPersona = (!$esAdmin && isset(tp_personas()[$usuario])) ? $usuario : '';
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Tareas pendientes</title>
<style>
  :root{
    --bg:#eef3f8; --panel:#ffffff; --card:#ffffff; --line:#d7e2ec; --line2:#c3d2e0;
    --txt:#16324a; --txt2:#2c4a63; --txt3:#5b6f82; --txt4:#8a9bab;
    --ok:#0f8a5f; --okbar:#16a974; --warn:#b36b00; --warnbar:#f0a020;
    --bad:#c0392b; --run:#0b61b8; --runbar:#2b86e6;
    --chip:#e4ecf4; --chipon:#0d74d1; --accent:#0d74d1;
  }
  *{box-sizing:border-box}
  body{margin:0;background:var(--bg);color:var(--txt);
       font-family:"Segoe UI",system-ui,-apple-system,Roboto,Arial,sans-serif;font-size:15px}
  header.top{background:var(--panel);padding:16px 24px 14px;position:sticky;top:0;z-index:5;
             border-bottom:1px solid var(--line);box-shadow:0 2px 10px rgba(10,50,90,.08)}
  .titlerow{display:flex;align-items:center;gap:14px;flex-wrap:wrap}
  h1{margin:0;font-size:22px;letter-spacing:.4px;text-transform:uppercase;color:var(--txt)}
  .back{color:var(--txt2);font-size:.9rem;font-weight:700;text-decoration:none;
        border:1px solid var(--line2);border-radius:8px;padding:5px 12px;background:#fff}
  .back:hover{background:var(--chip)}
  .tick{margin-left:auto;color:var(--txt4);font-size:12px}
  .err{color:var(--bad);font-size:13px;margin-top:6px;font-weight:600}
  .err:empty{display:none}
  .bar2{display:flex;gap:12px;align-items:center;flex-wrap:wrap;margin-top:12px}
  .bar2[hidden]{display:none}
  .diaNav{display:flex;align-items:center;gap:6px}
  .btn,.diaNav button{background:var(--chip);color:var(--txt2);border:0;border-radius:9px;
        padding:9px 15px;font-weight:700;cursor:pointer;font-size:14px}
  .btn:hover,.diaNav button:hover{filter:brightness(.95)}
  .diaNav input[type=date]{background:#fff;color:var(--txt);border:1px solid var(--line2);
        border-radius:8px;padding:7px 9px;font-size:14px}
  .btn.prim{background:var(--accent);color:#fff}
  .btn.nueva{margin-left:auto;background:var(--okbar);color:#fff;padding:11px 20px;font-size:15px}
  .btn:disabled{opacity:.6;cursor:wait}
  .filtros{gap:16px}
  .filtros .sep{width:1px;align-self:stretch;min-height:28px;background:var(--line2)}
  .chips{display:flex;gap:8px;flex-wrap:wrap;align-items:center}
  .chips .lbl{color:var(--txt4);font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.07em;margin-right:2px}
  .chip{background:var(--chip);color:var(--txt2);border:0;border-radius:999px;padding:8px 15px;
        font-size:14px;font-weight:600;cursor:pointer}
  .chip:hover{filter:brightness(.95)}
  .chip.on{background:var(--chipon);color:#fff}
  .chip .n{color:var(--txt3);margin-left:6px;font-weight:700}
  .chip.on .n{color:#cfe6fb}
  .chk{display:flex;align-items:center;gap:6px;color:var(--txt3);font-size:13px;cursor:pointer}
  main{padding:22px 24px 48px;max-width:1500px;margin:0 auto}
  /* Tres columnas fijas (Beto / Pao / Cesar); cada una crece hacia abajo con sus tarjetas. */
  main.tablero{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:20px;align-items:start}
  main.tablero.solo{grid-template-columns:minmax(0,640px)}
  .col{--pc:#0d74d1;--pc-bg:#e6f1fc;--pc-line:#bcd8f3;
       background:var(--pc-bg);border:1px solid var(--pc-line);border-radius:16px;overflow:hidden}
  .col.BETO{--pc:#0d74d1;--pc-bg:#e6f1fc;--pc-line:#bcd8f3}
  .col.PAO{--pc:#d6317f;--pc-bg:#fdeaf3;--pc-line:#f3bad5}
  .col.CESAR{--pc:#16a974;--pc-bg:#e4f6ec;--pc-line:#b5e2cb}
  .col h2{margin:0;padding:14px 18px;background:var(--pc);color:#fff;font-size:19px;letter-spacing:.05em;
        text-transform:uppercase;display:flex;align-items:baseline;gap:12px}
  .col h2 .cnt{margin-left:auto;font-size:13px;font-weight:600;text-transform:none;letter-spacing:0;opacity:.92}
  .col .cuerpo{display:flex;flex-direction:column;gap:14px;padding:16px 14px 16px;min-height:120px}
  .col .vacio{padding:26px 6px;font-size:15px;color:var(--txt3)}
  .card{background:var(--card);border:1px solid var(--line);border-radius:14px;padding:18px 20px 16px 24px;
        position:relative;cursor:pointer;overflow:hidden;box-shadow:0 3px 10px rgba(10,50,90,.07);
        display:flex;flex-direction:column;gap:10px;min-height:160px;
        transition:box-shadow .15s ease,transform .12s ease,border-color .15s ease}
  .card:hover{box-shadow:0 10px 24px rgba(10,50,90,.16);transform:translateY(-2px);border-color:var(--pc)}
  .card .bar{position:absolute;left:0;top:0;bottom:0;width:7px;background:var(--pc)}
  .card.hecha{opacity:.72}
  .card.hecha .tit{text-decoration:line-through;color:var(--txt3)}
  .top1{display:flex;align-items:center;gap:10px;font-size:12px;color:var(--txt3)}
  .ord{background:var(--chip);color:var(--txt);border-radius:7px;padding:2px 9px;font-weight:800;font-size:13px}
  .est{margin-left:auto;font-weight:800;text-transform:uppercase;letter-spacing:.06em;font-size:11.5px;
       border-radius:999px;padding:3px 11px;background:#fff1d6;color:#9a5a00}
  .card.en_curso .est{background:#dcecff;color:var(--run)}
  .card.hecha .est{background:#d8f3e6;color:var(--ok)}
  .tit{font-size:19px;font-weight:700;line-height:1.3;word-break:break-word;color:var(--txt)}
  .det{color:var(--txt2);font-size:15px;line-height:1.5;white-space:pre-wrap;word-break:break-word;flex:1;
       display:-webkit-box;-webkit-line-clamp:5;-webkit-box-orient:vertical;overflow:hidden}
  .meta{color:var(--txt4);font-size:12.5px}
  .meta .arr{color:var(--warn);font-weight:700}
  .acts{display:flex;gap:8px;flex-wrap:wrap;margin-top:4px}
  .acts button{background:var(--chip);color:var(--txt2);border:0;border-radius:9px;padding:8px 14px;
        font-size:14px;font-weight:700;cursor:pointer}
  .acts button:hover{filter:brightness(.95)}
  .acts button.go{background:var(--runbar);color:#fff}
  .acts button.fin{background:var(--okbar);color:#fff}
  .vacio{color:var(--txt3);padding:50px 10px;text-align:center;font-size:16px}
  dialog{background:#fff;color:var(--txt);border:1px solid var(--line2);border-radius:16px;
         padding:0;width:min(620px,94vw);max-height:92vh;overflow:auto;box-shadow:0 20px 50px rgba(10,50,90,.3)}
  dialog::backdrop{background:rgba(22,50,74,.45)}
  .dwrap{padding:22px 24px 18px}
  .dwrap h3{margin:0 0 12px;font-size:19px}
  .dwrap label{display:block;color:var(--txt3);font-size:12px;font-weight:700;margin:13px 0 5px;
        text-transform:uppercase;letter-spacing:.06em}
  .dwrap input[type=text],.dwrap input[type=number],.dwrap input[type=date],.dwrap input[type=time],.dwrap select,.dwrap textarea{
        width:100%;background:#fff;color:var(--txt);border:1px solid var(--line2);border-radius:9px;
        padding:10px 12px;font-size:15px;font-family:inherit}
  .dwrap input:focus,.dwrap select:focus,.dwrap textarea:focus{outline:2px solid #9cc7ef;border-color:var(--accent)}
  .dwrap textarea{min-height:150px;resize:vertical;line-height:1.5}
  .fila2{display:grid;grid-template-columns:1fr 1fr;gap:0 12px}
  .hora{font-weight:700;color:var(--txt2);background:#fff4dc;border-radius:7px;padding:2px 9px;font-size:13px}
  .pers{display:flex;gap:10px}
  .pers button{flex:1;background:#fff;color:var(--txt2);border:2px solid var(--line2);border-radius:10px;
        padding:12px;font-size:16px;font-weight:700;cursor:pointer}
  .pers button:hover{border-color:var(--accent)}
  .pers button.on{border-color:var(--okbar);background:#e6f6ef;color:var(--ok)}
  .dmsg{color:var(--bad);font-size:14px;font-weight:600;margin-top:10px}
  .dmsg:empty{display:none}
  .dclose{margin-top:16px;display:flex;justify-content:flex-end;gap:10px;flex-wrap:wrap}
  .dclose .del{margin-right:auto;background:#fde8e5;color:var(--bad)}
  .hist{margin-top:16px;border-top:1px solid var(--line);padding-top:10px}
  .hist .ht{color:var(--txt4);font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.07em;margin-bottom:4px}
  .hist div.h{font-size:13px;color:var(--txt3);padding:2px 0}
  .hist b{color:var(--txt2)}
  @media (max-width:900px){
    main.tablero,main.tablero.solo{grid-template-columns:minmax(0,1fr)}
  }
  @media (max-width:760px){
    header.top{padding:12px}
    main{padding:14px 12px 40px}
    .filtros .sep{display:none}
    .btn.nueva{margin-left:0;width:100%}
    .tick{margin-left:0;width:100%}
  }
</style>
<?php menu_sistema_tab_script(true); ?>
</head>
<body>
<header class="top">
  <div class="titlerow">
    <h1>Tareas pendientes</h1>
    <a class="back" href="menu_sistema.php">← Menú</a>
    <span class="tick" id="tick">leyendo…</span>
  </div>
  <div class="err" id="err"></div>
  <!-- Filtros de fecha ocultos por ahora: quitar el atributo hidden para volver a mostrarlos. -->
  <div class="bar2 fechas" hidden>
    <div class="diaNav">
      <button type="button" id="diaAnt" title="Día anterior">◀</button>
      <input type="date" id="dia">
      <button type="button" id="diaSig" title="Día siguiente">▶</button>
      <button type="button" id="diaHoy">Hoy</button>
    </div>
    <label class="chk"><input type="checkbox" id="arrastre"> Incluir pendientes de días anteriores</label>
  </div>
  <div class="bar2 filtros">
    <div class="chips" id="chipsPers"></div>
    <span class="sep" aria-hidden="true"></span>
    <div class="chips" id="chipsEst"></div>
    <button type="button" class="btn" id="actualizar">Actualizar</button>
    <button type="button" class="btn nueva" id="nueva">+ Nueva tarea</button>
  </div>
</header>

<main id="board" class="tablero"></main>

<dialog id="dlg"><form class="dwrap" id="frm" autocomplete="off">
  <h3 id="dTit">Nueva tarea</h3>
  <label>Asignar a</label>
  <div class="pers" id="dPers"></div>
  <label for="dTitulo">Título</label>
  <input type="text" id="dTitulo" maxlength="120" placeholder="Qué hay que hacer">
  <label for="dDetalle">Detalle</label>
  <textarea id="dDetalle" maxlength="4000" placeholder="Explicá la tarea con todo lo que haga falta"></textarea>
  <div class="fila2">
    <div><label for="dFecha">Día</label><input type="date" id="dFecha"></div>
    <div><label for="dHora">Horario (opcional)</label><input type="time" id="dHora"></div>
    <div><label for="dOrden">Orden</label><input type="number" id="dOrden" min="1" max="9999" placeholder="Auto"></div>
    <div><label for="dEstado">Estado</label><select id="dEstado"></select></div>
  </div>
  <div class="dmsg" id="dMsg"></div>
  <div class="dclose">
    <button type="button" class="btn del" id="dBorrar" style="display:none">Eliminar</button>
    <button type="button" class="btn" id="dCerrar">Cancelar</button>
    <button type="submit" class="btn prim" id="dGuardar">Guardar</button>
  </div>
  <div class="hist" id="dHist" style="display:none"></div>
</form></dialog>

<script>
(function () {
  var PERSONAS = <?= $personasJs ?>;
  var ESTADOS = <?= $estadosJs ?>;
  var TOKEN = <?= json_encode((string)$_SESSION['tp_token']) ?>;
  var MI = <?= json_encode($miPersona) ?>;
  var items = [];
  var hoy = '';
  var fechaSel = '';
  var fPers = MI || 'todos';
  var fEst = 'todos';
  var leyendo = false;
  var editId = 0;
  var persSel = '';

  var $ = function (id) { return document.getElementById(id); };
  var board = $('board'), dlg = $('dlg');

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];
    });
  }
  function p2(n) { return (n < 10 ? '0' : '') + n; }
  function hhmmss() { var d = new Date(); return p2(d.getHours()) + ':' + p2(d.getMinutes()) + ':' + p2(d.getSeconds()); }
  function hoyLocal() { var d = new Date(); return d.getFullYear() + '-' + p2(d.getMonth() + 1) + '-' + p2(d.getDate()); }
  function sumaDias(f, n) {
    var a = f.split('-');
    var d = new Date(Number(a[0]), Number(a[1]) - 1, Number(a[2]) + n);
    return d.getFullYear() + '-' + p2(d.getMonth() + 1) + '-' + p2(d.getDate());
  }
  function fmtDia(f) {
    var a = f.split('-');
    return a[2] + '/' + a[1] + '/' + a[0];
  }
  function fmtFechaHora(s) {
    if (!s) return '';
    var m = /^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2})/.exec(s);
    return m ? (m[3] + '/' + m[2] + ' ' + m[4] + ':' + m[5]) : s;
  }

  function post(datos) {
    datos.token = TOKEN;
    var body = new URLSearchParams();
    Object.keys(datos).forEach(function (k) { body.append(k, datos[k]); });
    return fetch('tareas_pendientes.php', {
      method: 'POST', credentials: 'same-origin', cache: 'no-store',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: body.toString()
    }).then(function (r) { return r.json(); });
  }

  /* ---------- tablero ---------- */
  function visible(t) {
    return (fPers === 'todos' || t.asignado === fPers) && (fEst === 'todos' || t.estado === fEst);
  }

  function chips() {
    var cp = { todos: items.length }, ce = { todos: 0 };
    Object.keys(PERSONAS).forEach(function (k) { cp[k] = 0; });
    Object.keys(ESTADOS).forEach(function (k) { ce[k] = 0; });
    items.forEach(function (t) {
      cp[t.asignado] = (cp[t.asignado] || 0) + 1;
      if (fPers === 'todos' || t.asignado === fPers) { ce[t.estado]++; ce.todos++; }
    });
    var h = '<span class="lbl">Persona</span><button class="chip' + (fPers === 'todos' ? ' on' : '') + '" data-p="todos">Todos<span class="n">' + cp.todos + '</span></button>';
    Object.keys(PERSONAS).forEach(function (k) {
      h += '<button class="chip' + (fPers === k ? ' on' : '') + '" data-p="' + k + '">' + esc(PERSONAS[k]) + '<span class="n">' + (cp[k] || 0) + '</span></button>';
    });
    $('chipsPers').innerHTML = h;
    var e = '<span class="lbl">Estado</span><button class="chip' + (fEst === 'todos' ? ' on' : '') + '" data-e="todos">Todos<span class="n">' + ce.todos + '</span></button>';
    Object.keys(ESTADOS).forEach(function (k) {
      e += '<button class="chip' + (fEst === k ? ' on' : '') + '" data-e="' + k + '">' + esc(ESTADOS[k]) + '<span class="n">' + ce[k] + '</span></button>';
    });
    $('chipsEst').innerHTML = e;
  }

  function tarjeta(t) {
    var acts = '';
    if (t.estado === 'pendiente') acts = '<button class="go" data-a="en_curso">▶ En curso</button><button class="fin" data-a="hecha">✔ Listo</button>';
    else if (t.estado === 'en_curso') acts = '<button class="fin" data-a="hecha">✔ Listo</button><button data-a="pendiente">↩ Pendiente</button>';
    else acts = '<button data-a="pendiente">↩ Reabrir</button>';
    var meta = (t.arrastrada ? '<span class="arr">De ' + esc(t.fecha_txt.slice(0, 5)) + '</span> · ' : '') +
      'Creada por ' + esc(t.creado_por || '—') + ' · ' + esc(fmtFechaHora(t.creado_en)) +
      (t.hecha_en ? ' · Listo ' + esc(fmtFechaHora(t.hecha_en)) : '');
    return '<div class="card ' + esc(t.estado) + '" data-id="' + t.id + '"><span class="bar"></span>' +
      '<div class="top1"><span class="ord">#' + t.orden + '</span>' +
        (t.hora ? '<span class="hora">🕒 ' + esc(t.hora) + '</span>' : '') + '<span class="est">' + esc(t.estado_nombre) + '</span></div>' +
      '<div class="tit">' + esc(t.titulo) + '</div>' +
      (t.detalle ? '<div class="det">' + esc(t.detalle) + '</div>' : '') +
      '<div class="meta">' + meta + '</div>' +
      '<div class="acts">' + acts + '</div></div>';
  }

  function pintar() {
    chips();
    // Una columna por persona (Beto / Pao / Cesar), siempre visibles; con el filtro de persona queda solo esa.
    var cols = Object.keys(PERSONAS).filter(function (k) { return fPers === 'todos' || fPers === k; });
    board.className = 'tablero' + (cols.length === 1 ? ' solo' : '');
    board.innerHTML = cols.map(function (k) {
      var lista = items.filter(function (t) { return t.asignado === k && visible(t); });
      var pend = lista.filter(function (t) { return t.estado !== 'hecha'; }).length;
      return '<section class="col ' + esc(k) + '"><h2>' + esc(PERSONAS[k]) + '<span class="cnt">' + lista.length +
        ' tarea' + (lista.length === 1 ? '' : 's') + (lista.length ? ' · ' + pend + ' sin terminar' : '') + '</span></h2>' +
        '<div class="cuerpo">' + (lista.length ? lista.map(tarjeta).join('') : '<div class="vacio">Sin tareas</div>') + '</div></section>';
    }).join('');
  }

  function refrescar() {
    if (leyendo) return;
    leyendo = true;
    $('tick').textContent = 'leyendo…';
    var url = 'tareas_pendientes.php?format=json&fecha=' + encodeURIComponent(fechaSel) +
              ($('arrastre').checked ? '&arrastre=1' : '');
    return fetch(url, { cache: 'no-store', credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        leyendo = false;
        if (!d || !d.ok) {
          $('err').textContent = (d && d.error) || 'Error leyendo las tareas';
          $('tick').textContent = 'error  ' + hhmmss();
          return;
        }
        $('err').textContent = '';
        hoy = d.hoy;
        items = d.items || [];
        pintar();
        $('tick').textContent = 'última lectura  ' + hhmmss();
      })
      .catch(function (e) {
        leyendo = false;
        $('err').textContent = 'Sin conexión con el servidor (' + e + ')';
        $('tick').textContent = 'error  ' + hhmmss();
      });
  }

  function irA(f) {
    fechaSel = f;
    $('dia').value = f;
    refrescar();
  }

  /* ---------- diálogo ---------- */
  function pintarPers() {
    var h = '';
    Object.keys(PERSONAS).forEach(function (k) {
      h += '<button type="button" data-p="' + k + '" class="' + (persSel === k ? 'on' : '') + '">' + esc(PERSONAS[k]) + '</button>';
    });
    $('dPers').innerHTML = h;
  }

  function abrirDialogo(t) {
    editId = t ? t.id : 0;
    persSel = t ? t.asignado : (fPers !== 'todos' ? fPers : '');
    $('dTit').textContent = t ? 'Editar tarea' : 'Nueva tarea';
    $('dTitulo').value = t ? t.titulo : '';
    $('dDetalle').value = t ? t.detalle : '';
    $('dOrden').value = t ? t.orden : '';
    $('dFecha').value = t ? t.fecha : (fechaSel || hoy);
    $('dHora').value = t ? (t.hora || '') : '';
    var e = '';
    Object.keys(ESTADOS).forEach(function (k) { e += '<option value="' + k + '">' + esc(ESTADOS[k]) + '</option>'; });
    $('dEstado').innerHTML = e;
    $('dEstado').value = t ? t.estado : 'pendiente';
    $('dMsg').textContent = '';
    $('dBorrar').style.display = t ? '' : 'none';
    $('dGuardar').disabled = false;
    var hist = $('dHist');
    hist.style.display = 'none';
    hist.innerHTML = '';
    pintarPers();
    if (typeof dlg.showModal === 'function') dlg.showModal(); else dlg.setAttribute('open', 'open');
    if (t) cargarHistorial(t.id);
    else (persSel ? $('dTitulo') : $('dPers').firstChild).focus();
  }

  function cargarHistorial(id) {
    fetch('tareas_pendientes.php?format=json&hist=' + id, { cache: 'no-store', credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d || !d.ok || !d.historial.length || editId !== id) return;
        var h = '<div class="ht">Historial</div>' + d.historial.map(function (x) {
          return '<div class="h">' + esc(fmtFechaHora(x.cuando)) + ' · <b>' + esc(x.usuario) + '</b> · ' + esc(x.accion) +
                 (x.detalle ? ' — ' + esc(x.detalle) : '') + '</div>';
        }).join('');
        $('dHist').innerHTML = h;
        $('dHist').style.display = '';
      });
  }

  function datosForm() {
    return {
      asignado: persSel, titulo: $('dTitulo').value, detalle: $('dDetalle').value,
      orden: $('dOrden').value, fecha: $('dFecha').value, hora: $('dHora').value, estado: $('dEstado').value
    };
  }

  $('frm').addEventListener('submit', function (ev) {
    ev.preventDefault();
    var d = datosForm();
    d.accion = editId ? 'guardar' : 'crear';
    if (editId) d.id = editId;
    $('dGuardar').disabled = true;
    $('dMsg').textContent = '';
    post(d).then(function (r) {
      if (!r.ok) { $('dGuardar').disabled = false; $('dMsg').textContent = r.error || 'No se pudo guardar.'; return; }
      dlg.close();
      // Si la tarea quedó en otro día, el tablero salta a ese día para que se vea.
      if (d.fecha && d.fecha !== fechaSel && !(d.fecha < fechaSel && $('arrastre').checked && d.estado !== 'hecha')) {
        irA(d.fecha);
      } else {
        refrescar();
      }
    }).catch(function (e) { $('dGuardar').disabled = false; $('dMsg').textContent = 'Error de conexión: ' + e; });
  });

  $('dBorrar').addEventListener('click', function () {
    if (!editId || !confirm('¿Eliminar esta tarea? Deja de verse en el tablero.')) return;
    post({ accion: 'borrar', id: editId }).then(function (r) {
      if (!r.ok) { $('dMsg').textContent = r.error || 'No se pudo eliminar.'; return; }
      dlg.close();
      refrescar();
    });
  });

  $('dPers').addEventListener('click', function (ev) {
    var b = ev.target.closest('button');
    if (!b) return;
    persSel = b.getAttribute('data-p');
    pintarPers();
  });
  $('dCerrar').addEventListener('click', function () { dlg.close(); });
  dlg.addEventListener('click', function (ev) { if (ev.target === dlg) dlg.close(); });

  /* ---------- eventos del tablero ---------- */
  board.addEventListener('click', function (ev) {
    var card = ev.target.closest('.card');
    if (!card) return;
    var id = Number(card.getAttribute('data-id'));
    var b = ev.target.closest('button[data-a]');
    if (b) {
      b.disabled = true;
      post({ accion: 'estado', id: id, estado: b.getAttribute('data-a') }).then(function (r) {
        if (!r.ok) $('err').textContent = r.error || 'No se pudo cambiar el estado';
        refrescar();
      });
      return;
    }
    for (var i = 0; i < items.length; i++) {
      if (items[i].id === id) { abrirDialogo(items[i]); return; }
    }
  });

  $('chipsPers').addEventListener('click', function (ev) {
    var b = ev.target.closest('.chip'); if (!b) return;
    fPers = b.getAttribute('data-p'); pintar();
  });
  $('chipsEst').addEventListener('click', function (ev) {
    var b = ev.target.closest('.chip'); if (!b) return;
    fEst = b.getAttribute('data-e'); pintar();
  });
  $('nueva').addEventListener('click', function () { abrirDialogo(null); });
  $('actualizar').addEventListener('click', refrescar);
  $('arrastre').addEventListener('change', refrescar);
  $('dia').addEventListener('change', function () { if (this.value) irA(this.value); });
  $('diaAnt').addEventListener('click', function () { irA(sumaDias(fechaSel, -1)); });
  $('diaSig').addEventListener('click', function () { irA(sumaDias(fechaSel, 1)); });
  $('diaHoy').addEventListener('click', function () { irA(hoy || hoyLocal()); });

  fechaSel = hoyLocal();
  $('dia').value = fechaSel;
  refrescar();
  // Refresco automático, salvo que se esté escribiendo en el formulario.
  setInterval(function () { if (!dlg.open) refrescar(); }, 30000);
})();
</script>
</body>
</html>
