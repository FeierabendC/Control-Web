<?php
/**
 * Control de órdenes — entregadas sin facturar (OR Pendiente=S), por usuario.
 * Períodos: Año 2025 o Año 2026 (no juntos) + meses del año activo.
 */
date_default_timezone_set('America/Argentina/Buenos_Aires');
@set_time_limit(120);

require_once __DIR__ . '/menu_sistema_auth.inc.php';
require_once __DIR__ . '/control_ordenes_motor.php';

$esJson = isset($_GET['format']) && strtolower((string)$_GET['format']) === 'json';
menu_sistema_require('ordenes_st', $esJson);

$mesGet = isset($_GET['mes']) ? trim((string)$_GET['mes']) : null;
$ambitoGet = isset($_GET['ambito']) ? trim((string)$_GET['ambito']) : null;

if ($esJson) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    try {
        $payload = control_ordenes_payload($mesGet, $ambitoGet);
    } catch (Throwable $e) {
        $payload = [
            'ok' => false,
            'error' => $e->getMessage(),
            'generated_at' => date('Y-m-d H:i:s'),
            'mes' => $mesGet ?: (string)CONTROL_ORDENES_ANIO,
            'meses' => [],
            'ambito' => control_ordenes_normalizar_ambito($ambitoGet),
            'ambitos' => control_ordenes_ambitos(),
            'resumen' => ['pendientes' => 0, 'importe' => 0, 'usuarios' => 0],
            'usuarios' => [],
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
<title>Control de órdenes</title>
<style>
  :root{
    --bg:#111827; --panel:#0f172a; --card:#1f2937; --card2:#273347;
    --txt:#ffffff; --txt2:#e5e7eb; --txt3:#9ca3af; --txt4:#6b7280;
    --ok:#34d399; --warn:#fbbf24; --bad:#f87171; --badbar:#dc2626;
    --chip:#1e293b; --chipon:#334155; --accent:#38bdf8;
  }
  *{box-sizing:border-box}
  body{margin:0;background:var(--bg);color:var(--txt);
       font-family:"Segoe UI",system-ui,-apple-system,Roboto,Arial,sans-serif;font-size:14px}
  a{color:inherit}
  header.top{background:var(--panel);padding:14px 20px 12px;position:sticky;top:0;z-index:5;
             box-shadow:0 2px 10px rgba(0,0,0,.35)}
  .titlerow{display:flex;align-items:baseline;gap:14px;flex-wrap:wrap}
  h1{margin:0;font-size:20px;letter-spacing:.5px;text-transform:uppercase}
  .fecha{color:var(--txt3);font-size:13px}
  .tick{margin-left:auto;color:var(--txt4);font-size:12px}
  .back{display:inline-block;color:#e5e7eb;font-size:.9rem;font-weight:700;
        text-decoration:none;border:1px solid #64748b;border-radius:999px;
        padding:.4rem .9rem;background:#1e293b;line-height:1.2}
  .back:hover{color:#fff;border-color:#94a3b8;background:#334155}
  .err{color:#fca5a5;font-size:12px;margin-top:6px;min-height:14px}
  .meses{display:flex;gap:8px;flex-wrap:wrap;max-height:90px;overflow:auto;flex:1 1 auto;min-width:0}
  .mes{background:var(--chip);color:#94a3b8;border:0;border-radius:8px;padding:7px 12px;
       font-weight:700;font-size:12px;cursor:pointer;text-transform:capitalize}
  .mes.on{background:var(--chipon);color:#e5e7eb}
  .mes.anio{border:1px solid #38bdf8;color:#7dd3fc}
  .mes.anio.on{background:#0c4a6e;color:#e0f2fe;border-color:#38bdf8}
  .filas-filtros{display:flex;gap:12px;flex-wrap:wrap;margin-top:12px;align-items:flex-start;
                 justify-content:space-between}
  .filtros{display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin-left:auto;
           flex:0 0 auto}
  .filtros .lbl{color:var(--txt4);font-size:11px;font-weight:700;text-transform:uppercase;margin-right:2px}
  .ambito{background:#1a2e24;color:#86efac;border:1px solid #166534;border-radius:10px;
          padding:10px 18px;font-weight:800;font-size:14px;cursor:pointer;letter-spacing:.02em;
          min-width:6.5rem}
  .ambito.on{background:#15803d;color:#ecfdf5;border-color:#22c55e;
             box-shadow:0 0 0 2px rgba(34,197,94,.35)}
  .kpis{display:flex;gap:10px;flex-wrap:wrap;margin-top:12px}
  .kpi{background:var(--chip);border-radius:10px;padding:8px 14px;min-width:110px}
  .kpi span{display:block;font-size:11px;color:var(--txt3);font-weight:600;text-transform:uppercase}
  .kpi b{font-size:18px;font-weight:800;color:var(--bad)}
  .kpi.neutro b{color:var(--txt)}
  .sub{color:#d1d5db;font-size:12px;margin-top:8px}
  main{padding:16px;display:grid;gap:14px;
       grid-template-columns:repeat(auto-fill,minmax(280px,1fr))}
  .card{background:var(--card);border-radius:14px;padding:14px 16px 14px 18px;position:relative;
        overflow:hidden;cursor:pointer;border:1px solid rgba(255,255,255,.04)}
  .card:hover{background:var(--card2)}
  .card .bar{position:absolute;left:0;top:0;bottom:0;width:6px;background:var(--badbar)}
  .card .usu{font-size:17px;font-weight:800;letter-spacing:.3px}
  .card .meta{margin-top:6px;color:var(--txt3);font-size:12.5px}
  .card .num{margin-top:10px;font-size:28px;font-weight:800;color:var(--bad);line-height:1}
  .card .num small{font-size:12px;font-weight:700;color:var(--txt3);margin-left:6px}
  .card .imp{margin-top:6px;font-size:14px;font-weight:700;color:var(--txt2)}
  .card.card-todos{border-color:rgba(34,197,94,.28)}
  .card.card-todos .bar{background:#16a34a}
  .card.card-todos .num{color:#4ade80}
  .card.card-todos .usu{color:#86efac}
  .sec-tec{margin:16px 0 8px;padding:6px 0 4px;border-bottom:1px solid #334155;
           font-size:13px;font-weight:800;color:#86efac;letter-spacing:.03em}
  .sec-tec:first-child{margin-top:4px}
  .vacio{grid-column:1/-1;text-align:center;color:var(--txt3);padding:40px 12px}
  dialog{border:0;border-radius:16px;padding:0;background:var(--card);color:var(--txt);
         width:min(1120px,98vw);max-height:88vh;box-shadow:0 20px 60px rgba(0,0,0,.55)}
  dialog::backdrop{background:rgba(0,0,0,.55)}
  .dlg{padding:18px 18px 14px;overflow:auto;max-height:88vh}
  .dtit{font-size:13px;font-weight:800;color:var(--bad);letter-spacing:.4px}
  .dusu{font-size:22px;font-weight:800;margin-top:4px}
  .dsum{color:var(--txt3);font-size:13px;margin-top:4px;margin-bottom:12px}
  .dt{width:100%;border-collapse:collapse;font-size:13px;table-layout:fixed}
  .dt th{text-align:left;color:var(--txt4);font-size:11px;font-weight:700;padding:6px 8px;
         border-bottom:1px solid #334155;text-transform:uppercase}
  .dt td{padding:8px;border-bottom:1px solid rgba(51,65,85,.6);vertical-align:top}
  .dt th.col-ord, .dt td.col-ord{width:13.5rem}
  .dt td.col-ord{white-space:normal}
  .dt th.col-cli, .dt td.col-cli{width:auto;overflow:hidden;text-overflow:ellipsis}
  .dt th.col-tec, .dt td.col-tec{width:12.5rem;white-space:normal;overflow-wrap:anywhere}
  .dt th.col-fec, .dt td.col-fec{width:6.4rem;white-space:nowrap;padding-left:12px}
  .dt th.col-tot, .dt td.col-tot{width:7.2rem}
  .dt tr:hover td{background:rgba(255,255,255,.03)}
  .dt .mon{text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap}
  .tec-nom{color:#93c5fd;font-weight:600}
  .tag-ent{display:inline-block;margin-left:6px;padding:1px 6px;border-radius:999px;
           font-size:10px;font-weight:800;letter-spacing:.03em;vertical-align:middle;
           background:#064e3b;color:#6ee7b7;border:1px solid #059669;white-space:nowrap}
  .dclose{display:flex;justify-content:flex-end;gap:8px;margin-top:12px;flex-wrap:wrap}
  .dclose button, .dclose a{
    background:#334155;color:#fff;border:0;border-radius:8px;padding:8px 16px;
    font-weight:700;cursor:pointer;text-decoration:none;font-size:13px;display:inline-block}
  .dclose a.prim, .dclose button.prim{background:#0a5aa8}
</style>
</head>
<body>
<header class="top">
  <div class="titlerow">
    <a class="back" href="menu_sistema.php">← Menú</a>
    <h1>Control de órdenes</h1>
    <span class="fecha" id="mesLabel">—</span>
    <span class="tick" id="tick">cargando…</span>
  </div>
  <div class="sub">Órdenes entregadas sin facturar (OR Pendiente = S) · año 2025 o 2026 (uno a la vez) · por usuario de Litoral.<br>
    <b>Clientes</b> = sin local (012442) · <b>Todos</b> = incluye el local.</div>
  <div class="filas-filtros">
    <div class="meses" id="meses"></div>
    <div class="filtros" id="ambitos"></div>
  </div>
  <div class="kpis">
    <div class="kpi"><span>Pendientes</span><b id="kPend">0</b></div>
    <div class="kpi"><span>Importe</span><b id="kImp">$ 0</b></div>
    <div class="kpi neutro"><span>Usuarios</span><b id="kUsu">0</b></div>
  </div>
  <div class="err" id="err"></div>
</header>
<main id="board"></main>
<dialog id="dlg"><div class="dlg" id="detBody"></div></dialog>

<script>
(function () {
  var board = document.getElementById('board');
  var dlg = document.getElementById('dlg');
  var data = { usuarios: [], resumen: {}, meses: [], mes: '', ambitos: [], ambito: 'clientes' };
  var mesActivo = <?= json_encode($mesGet ?: '', JSON_UNESCAPED_UNICODE) ?>;
  var ambitoActivo = <?= json_encode($ambitoGet ?: 'clientes', JSON_UNESCAPED_UNICODE) ?>;
  var abierto = null;

  function esc(s) {
    return String(s == null ? '' : s)
      .replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;')
      .replace(/"/g,'&quot;');
  }
  function money(v) {
    return Number(v || 0).toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  }
  function fechaAr(iso) {
    if (!iso || iso.length < 10) return '—';
    var p = iso.slice(0, 10).split('-');
    return p[2] + '/' + p[1] + '/' + p[0];
  }
  function qsState() {
    return 'mes=' + encodeURIComponent(data.mes || '') +
           '&ambito=' + encodeURIComponent(data.ambito || 'clientes');
  }
  function pdfUrl(u) {
    return 'control_ordenes_pdf.php?' + qsState() +
           '&usuario=' + encodeURIComponent(u.usuario || '') + '&print=1';
  }

  function pintarAmbitos() {
    var html = '<span class="lbl">Ver</span>';
    (data.ambitos || []).forEach(function (a) {
      var cls = 'ambito' + (a.id === data.ambito ? ' on' : '');
      html += '<button type="button" class="' + cls + '" data-ambito="' + esc(a.id) + '">' + esc(a.label) + '</button>';
    });
    document.getElementById('ambitos').innerHTML = html;
  }

  function anioDe(periodo) {
    var p = String(periodo || '');
    if (/^\d{4}$/.test(p)) return p;
    if (/^\d{4}-\d{2}$/.test(p)) return p.slice(0, 4);
    return String(<?= (int)CONTROL_ORDENES_ANIO ?>);
  }

  function pintarMeses() {
    var anio = anioDe(data.mes);
    var html = '';
    (data.meses || []).forEach(function (m) {
      var esAnio = /^\d{4}$/.test(m.id);
      var mesAnio = esAnio ? m.id : String(m.id || '').slice(0, 4);
      // Años siempre visibles; meses solo del año activo (no mezclar 2025+2026)
      if (!esAnio && mesAnio !== anio) return;
      var cls = 'mes' + (m.id === data.mes ? ' on' : '') + (esAnio ? ' anio' : '');
      html += '<button type="button" class="' + cls + '" data-mes="' + esc(m.id) + '">' + esc(m.label) + '</button>';
    });
    document.getElementById('meses').innerHTML = html;
  }

  function pintar() {
    document.getElementById('mesLabel').textContent =
      (data.mes_label || data.mes || '—') + ' · ' + (data.ambito_label || data.ambito || '');
    var r = data.resumen || {};
    document.getElementById('kPend').textContent = String(r.pendientes || 0);
    document.getElementById('kImp').textContent = '$ ' + money(r.importe || 0);
    document.getElementById('kUsu').textContent = String(r.usuarios || 0);

    var list = data.usuarios || [];
    if (!list.length) {
      board.innerHTML = '<div class="vacio">Sin órdenes pendientes de facturar en este período.</div>';
      return;
    }
    var html = '';
    html += '<div class="card card-todos" data-todos="1">' +
      '<div class="bar"></div>' +
      '<div class="usu">TODOS</div>' +
      '<div class="meta">tocá para ver el listado completo</div>' +
      '<div class="num">' + (r.pendientes || 0) + '<small>pendientes</small></div>' +
      '<div class="imp">$ ' + money(r.importe || 0) + '</div>' +
    '</div>';
    list.forEach(function (u, i) {
      html += '<div class="card" data-i="' + i + '">' +
        '<div class="bar"></div>' +
        '<div class="usu">' + esc(u.usuario) + '</div>' +
        '<div class="meta">tocá para ver el listado</div>' +
        '<div class="num">' + u.pendientes + '<small>pendientes</small></div>' +
        '<div class="imp">$ ' + money(u.importe) + '</div>' +
      '</div>';
    });
    board.innerHTML = html;
  }

  function filaOrden(o) {
    var badge = o.entregado ? ' <span class="tag-ent">ENTREGADO</span>' : '';
    var cli = esc(o.cli) + (o.razon ? (' · ' + esc(o.razon)) : '');
    var tec = o.tec_nombre ? ('<span class="tec-nom">' + esc(o.tec_nombre) + '</span>') : '—';
    return '<tr>' +
      '<td class="col-ord"><b>' + esc(o.comprobante || ('OR ' + o.nro)) + '</b>' + badge + '</td>' +
      '<td class="col-cli">' + cli + '</td>' +
      '<td class="col-tec">' + tec + '</td>' +
      '<td class="col-fec">' + esc(fechaAr(o.fecha)) + '</td>' +
      '<td class="col-tot mon">$ ' + money(o.total) + '</td>' +
    '</tr>';
  }

  function tablaOrdenes(filasHtml) {
    return '<table class="dt"><thead><tr>' +
      '<th class="col-ord">Orden</th><th class="col-cli">Cliente</th>' +
      '<th class="col-tec">Técnico asociado</th><th class="col-fec">Fecha</th>' +
      '<th class="col-tot" style="text-align:right">Total</th>' +
      '</tr></thead><tbody>' + filasHtml + '</tbody></table>';
  }

  function abrir(u) {
    abierto = u;
    var cuerpo = '';
    if (u.es_todos) {
      (u.grupos || data.usuarios || []).forEach(function (g) {
        var filas = '';
        (g.ordenes || []).forEach(function (o) { filas += filaOrden(o); });
        cuerpo += '<div class="sec-tec">Subtítulo — Técnico: ' + esc(g.usuario) +
          ' · ' + g.pendientes + ' · $ ' + money(g.importe) + '</div>' +
          tablaOrdenes(filas);
      });
    } else {
      var filas = '';
      (u.ordenes || []).forEach(function (o) { filas += filaOrden(o); });
      cuerpo = tablaOrdenes(filas);
    }
    document.getElementById('detBody').innerHTML =
      '<div class="dtit">ENTREGADAS SIN FACTURAR</div>' +
      '<div class="dusu">' + esc(u.usuario) + '</div>' +
      '<div class="dsum">' + u.pendientes + ' órdenes · $ ' + money(u.importe) +
        ' · ' + esc(data.mes_label || data.mes || '') +
        ' · ' + esc(data.ambito_label || data.ambito || '') + '</div>' +
      cuerpo +
      '<div class="dclose">' +
        '<a class="prim" href="' + esc(pdfUrl(u)) + '" target="_blank" rel="noopener">Imprimir / PDF</a>' +
        '<button type="button" id="detCerrar">Cerrar</button>' +
      '</div>';
    document.getElementById('detCerrar').onclick = function () { dlg.close(); };
    if (typeof dlg.showModal === 'function') dlg.showModal();
  }

  function abrirTodos() {
    var r = data.resumen || {};
    abrir({
      usuario: 'TODOS',
      es_todos: true,
      pendientes: r.pendientes || 0,
      importe: r.importe || 0,
      grupos: data.usuarios || [],
      ordenes: []
    });
  }

  board.addEventListener('click', function (e) {
    var card = e.target.closest('.card');
    if (!card) return;
    if (card.getAttribute('data-todos') === '1') {
      abrirTodos();
      return;
    }
    var i = parseInt(card.getAttribute('data-i'), 10);
    if (!isNaN(i) && data.usuarios[i]) abrir(data.usuarios[i]);
  });

  document.getElementById('meses').addEventListener('click', function (e) {
    var btn = e.target.closest('.mes');
    if (!btn) return;
    var m = btn.getAttribute('data-mes');
    if (m && m !== data.mes) cargar(m, data.ambito);
  });

  document.getElementById('ambitos').addEventListener('click', function (e) {
    var btn = e.target.closest('.ambito');
    if (!btn) return;
    var a = btn.getAttribute('data-ambito');
    if (a && a !== data.ambito) cargar(data.mes, a);
  });

  function cargar(mes, ambito) {
    document.getElementById('err').textContent = '';
    document.getElementById('tick').textContent = 'cargando…';
    var url = 'control_ordenes.php?format=json';
    if (mes) url += '&mes=' + encodeURIComponent(mes);
    var amb = ambito || ambitoActivo || 'clientes';
    url += '&ambito=' + encodeURIComponent(amb);
    fetch(url, { credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) { return r.json(); })
      .then(function (j) {
        if (!j || !j.ok) {
          document.getElementById('err').textContent = (j && j.error) ? j.error : 'Error al cargar';
          document.getElementById('tick').textContent = '';
          return;
        }
        data = j;
        mesActivo = j.mes;
        ambitoActivo = j.ambito || 'clientes';
        try {
          history.replaceState(null, '', 'control_ordenes.php?' + qsState());
        } catch (e) {}
        pintarAmbitos();
        pintarMeses();
        pintar();
        document.getElementById('tick').textContent = 'act. ' + (j.generated_at || '');
      })
      .catch(function (err) {
        document.getElementById('err').textContent = String(err && err.message ? err.message : err);
        document.getElementById('tick').textContent = '';
      });
  }

  cargar(mesActivo || undefined, ambitoActivo);
})();
</script>
</body>
</html>
