<?php
/**
 * Aviso preventivo — equipos con último cambio de batería UPS hace más de 2 años.
 */
date_default_timezone_set('America/Argentina/Buenos_Aires');
@set_time_limit(120);

require_once __DIR__ . '/menu_sistema_auth.inc.php';
require_once __DIR__ . '/aviso_preventivo_motor.php';

$esJson = isset($_GET['format']) && strtolower((string)$_GET['format']) === 'json';
menu_sistema_require('aviso_preventivo', $esJson);
$usuarioAvp = menu_alias_codigo((string)($_SESSION['menu_sistema_user'] ?? ''));

if ($esJson && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    try {
        $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
        $accion = strtolower(trim((string)($in['accion'] ?? '')));
        $id = trim((string)($in['id'] ?? ''));
        if ($accion === 'avisado') {
            avp_avisados_marcar($id, true, $usuarioAvp, [
                'cli' => (string)($in['cli'] ?? ''),
                'nro' => (int)($in['nro'] ?? 0),
                'razon' => (string)($in['razon'] ?? ''),
            ]);
        } elseif ($accion === 'pendiente') {
            avp_avisados_marcar($id, false, $usuarioAvp);
        } else {
            throw new InvalidArgumentException('Acción desconocida.');
        }
        echo json_encode(['ok' => true] + avp_payload(), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    } catch (Throwable $e) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

if ($esJson) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    try {
        $payload = avp_payload();
    } catch (Throwable $e) {
        $payload = [
            'ok' => false,
            'error' => $e->getMessage(),
            'hoy' => date('Y-m-d'),
            'hoy_txt' => '',
            'total' => 0,
            'pendientes' => 0,
            'avisados' => 0,
            'items' => [],
        ];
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
<title>Aviso preventivo</title>
<style>
  :root{
    --bg:#111827; --panel:#0f172a; --card:#1f2937; --card2:#273347;
    --txt:#ffffff; --txt2:#e5e7eb; --txt3:#9ca3af; --txt4:#6b7280;
    --accent:#38bdf8; --warn:#fbbf24; --ok:#34d399; --okbar:#059669;
    --chip:#1e293b; --chipon:#334155; --naranja:#fb923c; --naranjabar:#ea580c;
    --rojo:#f87171; --rojobar:#dc2626;
  }
  *{box-sizing:border-box}
  body{margin:0;background:var(--bg);color:var(--txt);
       font-family:"Segoe UI",system-ui,-apple-system,Roboto,Arial,sans-serif;font-size:14px}
  a{color:inherit;text-decoration:none}
  header.top{background:var(--panel);padding:14px 20px 12px;position:sticky;top:0;z-index:5;
             box-shadow:0 2px 10px rgba(0,0,0,.35)}
  .titlerow{display:flex;align-items:baseline;gap:14px;flex-wrap:wrap}
  h1{margin:0;font-size:20px;letter-spacing:.5px;text-transform:uppercase}
  .fecha{color:var(--warn);font-size:15px;font-weight:700}
  .tick{margin-left:auto;color:var(--txt4);font-size:12px}
  .back{display:inline-block;color:#e5e7eb;font-size:.9rem;font-weight:700;
        text-decoration:none;border:1px solid #64748b;border-radius:999px;
        padding:.4rem .9rem;background:#1e293b;line-height:1.2}
  .back:hover{color:#fff;border-color:#94a3b8;background:#334155}
  .sub{display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin-top:12px}
  .chip{background:var(--chip);color:#94a3b8;border:0;border-radius:8px;padding:8px 14px;
        font-weight:700;font-size:12.5px;cursor:pointer}
  .chip.on{background:var(--chipon);color:#e5e7eb}
  .chip[data-e="pendientes"].on{color:var(--warn)}
  .chip[data-e="avisados"].on{color:var(--ok)}
  .chip[data-c="naranja"].on{color:var(--naranja)}
  .chip[data-c="rojo"].on{color:var(--rojo)}
  .chip .n{font-weight:800;margin-left:6px;color:#fff}
  select#ord{background:#0b1220;color:#fff;border:1px solid #334155;border-radius:8px;
             padding:8px 28px 8px 12px;font-size:13px;font-family:inherit;cursor:pointer;
             appearance:none;-webkit-appearance:none;
             background-image:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='10' height='6' viewBox='0 0 10 6'%3E%3Cpath d='M1 1l4 4 4-4' fill='none' stroke='%239ca3af' stroke-width='1.6' stroke-linecap='round' stroke-linejoin='round'/%3E%3C/svg%3E");
             background-repeat:no-repeat;background-position:right 10px center}
  input#q{background:#0b1220;color:#fff;border:1px solid #334155;border-radius:8px;
          padding:8px 12px;font-size:14px;min-width:220px;font-family:inherit}
  input#q:focus, select#ord:focus{outline:none;border-color:var(--accent)}
  .err{color:#fca5a5;font-size:12px;margin-top:6px;min-height:14px}
  main{padding:16px;display:grid;gap:14px;
       grid-template-columns:repeat(auto-fill,minmax(300px,1fr))}
  .card{background:var(--card);border-radius:14px;padding:12px 14px 14px 18px;position:relative;
        overflow:hidden;cursor:pointer;border:1px solid rgba(255,255,255,.04)}
  .card:hover{background:var(--card2)}
  .card .bar{position:absolute;left:0;top:0;bottom:0;width:6px;background:var(--naranjabar)}
  .card.naranja .bar{background:var(--naranjabar)}
  .card.rojo .bar{background:var(--rojobar)}
  .card.ok .bar{background:var(--okbar)}
  .card .row1{display:flex;align-items:center;gap:8px}
  .card .tipo{font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.3px;
              overflow:hidden;text-overflow:ellipsis;white-space:nowrap;min-width:0}
  .card .nro{margin-left:auto;font-size:15px;font-weight:800;color:#fff;white-space:nowrap}
  .card.naranja .tipo,.card.naranja .hace{color:var(--naranja)}
  .card.rojo .tipo,.card.rojo .hace{color:var(--rojo)}
  .card.ok .tipo,.card.ok .hace{color:var(--ok)}
  .card .cli{font-size:16px;font-weight:700;margin-top:6px;line-height:1.25}
  .card .cod{font-size:12px;color:var(--txt3);margin-top:2px}
  .card .eq{font-size:12.5px;color:var(--txt2);margin-top:8px}
  .card .serie{font-size:12px;color:#d1d5db;margin-top:3px}
  .card .serie.sin{color:var(--txt4)}
  .card .ord{font-size:12.5px;color:var(--txt2);margin-top:8px}
  .card .hace{font-size:12px;font-weight:800;margin-top:4px}
  .vacio{grid-column:1/-1;color:var(--txt3);padding:30px 6px;text-align:center}
  dialog#det{border:0;border-radius:14px;background:var(--panel);color:var(--txt);
             width:min(640px,96vw);padding:0;max-height:92vh}
  dialog#det::backdrop{background:rgba(0,0,0,.6)}
  .dwrap{padding:18px 20px 16px}
  .dtipo{font-size:11px;font-weight:800;letter-spacing:.4px;color:#fcd34d;text-transform:uppercase}
  .dcli{font-size:20px;font-weight:700;margin-top:6px}
  .dmeta{color:var(--txt3);font-size:13px;margin-top:4px}
  .dtel{margin-top:10px;font-size:14px}
  .dtel b{color:#fff}
  .dtel.sin{color:#fca5a5}
  .dmsg{margin-top:12px}
  .dmsg label{display:block;font-size:11px;font-weight:700;color:var(--txt3);
              text-transform:uppercase;margin-bottom:6px}
  .dmsg textarea{width:100%;min-height:260px;height:260px;resize:vertical;background:#0b1220;color:#e5e7eb;
                 border:1px solid #334155;border-radius:10px;padding:12px 14px;font:inherit;line-height:1.5;
                 overflow:auto}
  .dmsg textarea:focus{outline:none;border-color:var(--accent)}
  .dacc{margin-top:14px;display:flex;gap:8px;flex-wrap:wrap;justify-content:flex-end}
  .dacc button{border:0;border-radius:8px;padding:9px 16px;font-weight:700;cursor:pointer;font-size:13px}
  .dacc .copiar{background:#0a5aa8;color:#fff}
  .dacc .copiar:hover{background:#0b6bc7}
  .dacc .avisado{background:var(--okbar);color:#fff}
  .dacc .avisado:hover{background:#047857}
  .dacc .pend{background:#7c2d12;color:#fed7aa}
  .dacc .cerrar{background:var(--chipon);color:var(--txt2)}
  .okcopy{color:var(--ok);font-size:12px;margin-top:8px;min-height:16px}
</style>
</head>
<body>
<header class="top">
  <div class="titlerow">
    <a class="back" href="menu_sistema.php">← Menú</a>
    <h1>Aviso preventivo</h1>
    <span class="fecha" id="hoy">—</span>
    <span class="tick" id="tick"></span>
  </div>
  <div class="sub">
    <button type="button" class="chip on" data-c="todos">Todos <span class="n" id="nTot">0</span></button>
    <button type="button" class="chip" data-c="naranja">1 a 2 años <span class="n" id="nNar">0</span></button>
    <button type="button" class="chip" data-c="rojo">2 a 3 años <span class="n" id="nRoj">0</span></button>
    <button type="button" class="chip on" data-e="pendientes">Pendientes <span class="n" id="nPend">0</span></button>
    <button type="button" class="chip" data-e="avisados">Avisados <span class="n" id="nAvi">0</span></button>
    <select id="ord">
      <option value="antiguos">Más antiguos</option>
      <option value="recientes">Más recientes</option>
      <option value="rojo">Rojo primero</option>
      <option value="cliente">Cliente A-Z</option>
    </select>
    <input id="q" type="search" placeholder="Buscar cliente, serie u orden" autocomplete="off">
  </div>
  <div class="err" id="err"></div>
</header>
<main id="grid"></main>
<dialog id="det">
  <div class="dwrap">
    <div class="dtipo" id="dTipo"></div>
    <div class="dcli" id="dCli"></div>
    <div class="dmeta" id="dMeta"></div>
    <div class="dtel" id="dTel"></div>
    <div class="dmsg">
      <label for="dTxt">Texto para WhatsApp</label>
      <textarea id="dTxt" readonly></textarea>
    </div>
    <div class="okcopy" id="dCopy"></div>
    <div class="dacc">
      <button type="button" class="cerrar" id="dCerrar">Cerrar</button>
      <button type="button" class="copiar" id="dCopiar">Copiar</button>
      <button type="button" class="avisado" id="dAvi">Avisado</button>
    </div>
  </div>
</dialog>
<script>
(function () {
  var ITEMS = [];
  var COLOR = 'todos';
  var ESTADO = 'pendientes';
  var ORDEN = 'antiguos';
  var ABIERTO = null;
  function $(id) { return document.getElementById(id); }
  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c];
    });
  }
  function counts() {
    var p = 0, a = 0, nar = 0, roj = 0;
    ITEMS.forEach(function (it) {
      if (it.avisado) a++; else p++;
      if (it.nivel === 'rojo') roj++; else nar++;
    });
    $('nPend').textContent = p;
    $('nAvi').textContent = a;
    $('nNar').textContent = nar;
    $('nRoj').textContent = roj;
    $('nTot').textContent = ITEMS.length;
  }
  function listaFiltrada() {
    var q = ($('q').value || '').toLowerCase().trim();
    var out = ITEMS.filter(function (it) {
      if (COLOR !== 'todos' && it.nivel !== COLOR) return false;
      if (ESTADO === 'pendientes' && it.avisado) return false;
      if (ESTADO === 'avisados' && !it.avisado) return false;
      if (!q) return true;
      var blob = [it.razon, it.cli, it.serie, it.nro, it.equipo, it.fecha_txt, it.telefono].join(' ').toLowerCase();
      return blob.indexOf(q) >= 0;
    });
    out.sort(function (a, b) {
      if (ORDEN === 'cliente') {
        return (a.razon || a.cli).localeCompare(b.razon || b.cli, 'es');
      }
      if (ORDEN === 'recientes') {
        return (b.fecha || '').localeCompare(a.fecha || '');
      }
      if (ORDEN === 'rojo') {
        if (a.nivel !== b.nivel) return a.nivel === 'rojo' ? -1 : 1;
        return (a.fecha || '').localeCompare(b.fecha || '');
      }
      return (a.fecha || '').localeCompare(b.fecha || '');
    });
    return out;
  }
  function pintar() {
    var html = '';
    listaFiltrada().forEach(function (it) {
      var cls = 'card ' + (it.nivel || 'naranja') + (it.avisado ? ' ok' : '');
      var serie = it.serie
        ? '<div class="serie">Serie ' + esc(it.serie) + '</div>'
        : '<div class="serie sin">Sin serie</div>';
      var eq = it.equipo ? '<div class="eq">' + esc(it.equipo) + '</div>' : '';
      var hace = it.avisado
        ? 'Avisado' + (it.avisado_el ? ' · ' + esc(it.avisado_el.slice(0, 16)) : '')
        : esc(it.hace);
      html += '<article class="' + cls + '" data-id="' + esc(it.id) + '">'
        + '<div class="bar"></div>'
        + '<div class="row1"><div class="tipo">' + esc(it.tipo) + '</div><div class="nro">' + esc(it.nro) + '</div></div>'
        + '<div class="cli">' + esc(it.razon || ('Cliente ' + it.cli)) + '</div>'
        + eq + serie
        + '<div class="ord">Última orden ' + esc(it.fecha_txt) + '</div>'
        + '<div class="hace">' + hace + '</div>'
        + '</article>';
    });
    $('grid').innerHTML = html || '<div class="vacio">No hay equipos en este filtro.</div>';
    counts();
  }
  function abrir(it) {
    ABIERTO = it;
    $('dTipo').textContent = it.tipo || '';
    $('dTipo').style.color = it.nivel === 'rojo' ? '#f87171' : '#fb923c';
    $('dCli').textContent = it.razon || ('Cliente ' + it.cli);
    var meta = ['Orden ' + it.nro + ' · ' + it.fecha_txt];
    if (it.contacto) meta.push(it.contacto);
    if (it.equipo) meta.push(it.equipo);
    if (it.serie) meta.push('serie ' + it.serie);
    $('dMeta').textContent = meta.join(' · ');
    var tel = (it.telefono || '').trim();
    var dTel = $('dTel');
    if (tel) {
      dTel.className = 'dtel';
      dTel.innerHTML = 'Teléfono <b>' + esc(tel) + '</b>';
    } else {
      dTel.className = 'dtel sin';
      dTel.textContent = 'Sin teléfono en ficha ni en la orden';
    }
    $('dTxt').value = it.mensaje || '';
    $('dCopy').textContent = '';
    $('dAvi').textContent = it.avisado ? 'Desmarcar' : 'Avisado';
    $('dAvi').className = it.avisado ? 'pend' : 'avisado';
    $('det').showModal();
    $('dTxt').focus();
    $('dTxt').select();
  }
  function copiar() {
    var t = $('dTxt').value;
    var ok = function () { $('dCopy').textContent = 'Copiado. Pegalo en el WhatsApp del cliente.'; };
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(t).then(ok).catch(function () {
        $('dTxt').select();
        document.execCommand('copy');
        ok();
      });
    } else {
      $('dTxt').select();
      document.execCommand('copy');
      ok();
    }
  }
  function marcar() {
    if (!ABIERTO) return;
    var avisar = !ABIERTO.avisado;
    $('dAvi').disabled = true;
    fetch('aviso_preventivo.php?format=json', {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        accion: avisar ? 'avisado' : 'pendiente',
        id: ABIERTO.id,
        cli: ABIERTO.cli,
        nro: ABIERTO.nro,
        razon: ABIERTO.razon
      })
    }).then(function (r) { return r.json(); }).then(function (d) {
      $('dAvi').disabled = false;
      if (!d.ok) {
        $('dCopy').textContent = d.error || 'No se pudo grabar';
        return;
      }
      ITEMS = d.items || [];
      $('det').close();
      ABIERTO = null;
      pintar();
    }).catch(function (e) {
      $('dAvi').disabled = false;
      $('dCopy').textContent = e.message || 'Error de red';
    });
  }
  $('grid').addEventListener('click', function (e) {
    var c = e.target.closest('.card');
    if (!c) return;
    var it = ITEMS.filter(function (x) { return x.id === c.getAttribute('data-id'); })[0];
    if (it) abrir(it);
  });
  document.querySelectorAll('.chip[data-c]').forEach(function (b) {
    b.addEventListener('click', function () {
      COLOR = b.getAttribute('data-c');
      document.querySelectorAll('.chip[data-c]').forEach(function (x) { x.classList.toggle('on', x === b); });
      pintar();
    });
  });
  document.querySelectorAll('.chip[data-e]').forEach(function (b) {
    b.addEventListener('click', function () {
      ESTADO = b.getAttribute('data-e');
      document.querySelectorAll('.chip[data-e]').forEach(function (x) { x.classList.toggle('on', x === b); });
      pintar();
    });
  });
  $('ord').addEventListener('change', function () { ORDEN = this.value; pintar(); });
  $('q').addEventListener('input', pintar);
  $('dCerrar').addEventListener('click', function () { $('det').close(); });
  $('dCopiar').addEventListener('click', copiar);
  $('dAvi').addEventListener('click', marcar);
  fetch('aviso_preventivo.php?format=json', { credentials: 'same-origin' })
    .then(function (r) { return r.json(); })
    .then(function (d) {
      if (!d.ok) {
        $('err').textContent = d.error || 'No se pudo cargar.';
        return;
      }
      ITEMS = d.items || [];
      $('hoy').textContent = d.hoy_txt || '';
      $('tick').textContent = d.generated_at || '';
      pintar();
    })
    .catch(function (e) {
      $('err').textContent = e.message || 'Error de red';
    });
})();
</script>
</body>
</html>
