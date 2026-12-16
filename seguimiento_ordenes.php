<?php
/**
 * Seguimiento de órdenes ST — resumen del mes, búsqueda por orden y por técnico.
 */
date_default_timezone_set('America/Argentina/Buenos_Aires');
@set_time_limit(120);

require_once __DIR__ . '/menu_sistema_auth.inc.php';
require_once __DIR__ . '/seguimiento_ordenes_motor.php';

$esJson = isset($_GET['format']) && strtolower((string)$_GET['format']) === 'json';
menu_sistema_require('seguimiento_st', $esJson);

if ($esJson) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $accion = strtolower(trim((string)($_GET['accion'] ?? 'resumen')));
    try {
        if ($accion === 'orden') {
            $nro = (int)preg_replace('/\D+/', '', (string)($_GET['nro'] ?? ''));
            if ($nro <= 0) {
                throw new RuntimeException('Ingresá un número de orden');
            }
            $payload = seg_orden_detalle($nro) ?? ['ok' => false, 'error' => 'No existe la orden ' . $nro];
        } elseif ($accion === 'estado') {
            $payload = seg_ordenes_mes_estado($_GET['anio'] ?? null, $_GET['mes'] ?? null, (int)($_GET['estado'] ?? 0));
        } elseif ($accion === 'tecnico') {
            $payload = seg_ordenes_tecnico(
                (int)($_GET['tec'] ?? 0),
                trim((string)($_GET['desde'] ?? '')),
                trim((string)($_GET['hasta'] ?? ''))
            );
        } else {
            $payload = seg_resumen_mes($_GET['anio'] ?? null, $_GET['mes'] ?? null);
        }
    } catch (Throwable $e) {
        $payload = ['ok' => false, 'error' => $e->getMessage()];
    }
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

$ordenGet = isset($_GET['orden']) ? preg_replace('/\D+/', '', (string)$_GET['orden']) : '';
header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Seguimiento de órdenes</title>
<style>
  :root{
    --bg:#111827; --panel:#0f172a; --card:#1f2937; --card2:#273347;
    --txt:#ffffff; --txt2:#e5e7eb; --txt3:#9ca3af; --txt4:#6b7280;
    --ok:#34d399; --warn:#fbbf24; --bad:#f87171; --accent:#38bdf8; --chip:#1e293b; --chipon:#334155;
  }
  *{box-sizing:border-box}
  body{margin:0;background:var(--bg);color:var(--txt);
       font-family:"Segoe UI",system-ui,-apple-system,Roboto,Arial,sans-serif;font-size:14px}
  header.top{background:var(--panel);padding:14px 20px 12px;position:sticky;top:0;z-index:5;
             box-shadow:0 2px 10px rgba(0,0,0,.35)}
  .titlerow{display:flex;align-items:center;gap:14px;flex-wrap:wrap}
  h1{margin:0;font-size:20px;letter-spacing:.5px;text-transform:uppercase}
  .tick{margin-left:auto;color:var(--txt4);font-size:12px}
  .back{display:inline-block;color:#e5e7eb;font-size:.9rem;font-weight:700;
        text-decoration:none;border:1px solid #64748b;border-radius:999px;
        padding:.4rem .9rem;background:#1e293b;line-height:1.2}
  .back:hover{color:#fff;border-color:#94a3b8;background:#334155}
  .buscar{display:flex;gap:8px;align-items:center}
  input, select{background:#0b1220;color:#fff;border:1px solid #334155;border-radius:8px;
                padding:8px 10px;font-size:14px;font-family:inherit}
  input:focus, select:focus{outline:none;border-color:var(--accent)}
  select{appearance:none;-webkit-appearance:none;padding-right:28px;cursor:pointer;
         background-image:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='10' height='6' viewBox='0 0 10 6'%3E%3Cpath d='M1 1l4 4 4-4' fill='none' stroke='%239ca3af' stroke-width='1.6' stroke-linecap='round' stroke-linejoin='round'/%3E%3C/svg%3E");
         background-repeat:no-repeat;background-position:right 10px center}
  select:disabled{opacity:.45;cursor:default}
  #enTaller tr.sel td{background:rgba(56,189,248,.12)}
  #enTaller tr.sel td:first-child{box-shadow:inset 3px 0 0 var(--accent)}
  #qOrden{width:11rem;font-size:15px;font-weight:700}
  .btn{background:#0a5aa8;color:#fff;border:0;border-radius:8px;padding:8px 16px;
       font-weight:700;cursor:pointer;font-size:13px}
  .btn:hover{background:#0b6bc7}
  .btn.sec{background:#334155}
  .tabs{display:flex;gap:8px;margin-top:12px}
  .tab{background:var(--chip);color:#94a3b8;border:0;border-radius:8px;padding:8px 14px;
       font-weight:700;font-size:13px;cursor:pointer}
  .tab.on{background:var(--chipon);color:#e5e7eb;box-shadow:inset 0 -2px 0 var(--accent)}
  .err{color:#fca5a5;font-size:12px;margin-top:6px;min-height:14px}
  main{padding:16px;max-width:1280px;margin:0 auto}
  .panel{display:none}
  .panel.on{display:block}
  .fila{display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin-bottom:14px}
  .fila label{color:var(--txt3);font-size:12px;font-weight:700;text-transform:uppercase}
  .kpis{display:grid;gap:12px;grid-template-columns:repeat(auto-fill,minmax(190px,1fr));margin-bottom:16px}
  .kpi{background:var(--card);border-radius:14px;padding:14px 16px;position:relative;overflow:hidden}
  .kpi .bar{position:absolute;left:0;top:0;bottom:0;width:6px}
  .kpi span{display:block;font-size:11px;color:var(--txt3);font-weight:700;text-transform:uppercase}
  .kpi b{display:block;font-size:30px;font-weight:800;margin-top:6px;line-height:1}
  .kpi small{color:var(--txt4);font-size:11.5px}
  .grid2{display:grid;gap:14px;grid-template-columns:1fr 1fr}
  @media (max-width:900px){.grid2{grid-template-columns:1fr}}
  .box{background:var(--card);border-radius:14px;padding:14px 16px}
  .box h3{margin:0 0 10px;font-size:12px;letter-spacing:.05em;text-transform:uppercase;color:#93c5fd}
  .dt{width:100%;border-collapse:collapse;font-size:13px}
  .dt th{text-align:left;color:var(--txt4);font-size:11px;font-weight:700;padding:6px 8px;
         border-bottom:1px solid #334155;text-transform:uppercase}
  .dt td{padding:7px 8px;border-bottom:1px solid rgba(51,65,85,.6);vertical-align:top}
  .dt tr.clic{cursor:pointer}
  .dt tr.clic:hover td{background:rgba(255,255,255,.04)}
  .num{text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap}
  .barra{height:8px;background:#0b1220;border-radius:999px;overflow:hidden;margin-top:4px}
  .barra i{display:block;height:100%;background:var(--accent)}
  .tag{display:inline-block;padding:2px 8px;border-radius:999px;font-size:10.5px;font-weight:800;
       letter-spacing:.03em;white-space:nowrap;border:1px solid}
  .tag.ok{background:#064e3b;color:#6ee7b7;border-color:#059669}
  .tag.no{background:#3f1d1d;color:#fca5a5;border-color:#b91c1c}
  .tag.warn{background:#422006;color:#fcd34d;border-color:#b45309}
  .tag.info{background:#0c4a6e;color:#bae6fd;border-color:#0284c7}
  .tag.gris{background:#1e293b;color:#cbd5e1;border-color:#475569}
  .vacio{text-align:center;color:var(--txt3);padding:30px 12px}
  .e1{color:#cbd5e1}.e2{color:#7dd3fc}.e3{color:#fcd34d}.e4{color:#c4b5fd}.e5{color:#6ee7b7}.e6,.e7{color:#86efac}

  /* Ficha */
  .ficha-top{display:flex;gap:14px;align-items:center;flex-wrap:wrap;margin-bottom:6px}
  .ficha-top .nro{font-size:26px;font-weight:800}
  .ficha-top .cli{color:var(--txt2);font-size:15px}
  .ficha-top .lado{margin-left:auto;display:flex;gap:8px;flex-wrap:wrap}
  .stepper{display:flex;align-items:flex-start;margin:18px 0 22px;padding:0 6px}
  .step{flex:1;text-align:center;position:relative}
  .step::before{content:"";position:absolute;top:17px;left:-50%;width:100%;height:4px;background:#334155;z-index:0}
  .step:first-child::before{display:none}
  .step.hecho::before, .step.actual::before{background:#22c55e}
  .step .dot{width:38px;height:38px;border-radius:50%;margin:0 auto;position:relative;z-index:1;
             display:flex;align-items:center;justify-content:center;font-weight:800;font-size:15px;
             background:#1e293b;color:#64748b;border:3px solid #334155}
  .step.hecho .dot{background:#15803d;color:#fff;border-color:#22c55e}
  .step.actual .dot{background:#0369a1;color:#fff;border-color:#38bdf8;box-shadow:0 0 0 5px rgba(56,189,248,.25)}
  .step .lb{margin-top:8px;font-size:11.5px;font-weight:700;color:#64748b;text-transform:uppercase;padding:0 4px}
  .step.hecho .lb{color:#86efac}
  .step.actual .lb{color:#7dd3fc}
  .step .fh{font-size:11px;color:var(--txt4);margin-top:2px}
  .kv{display:grid;grid-template-columns:auto 1fr;gap:5px 12px;font-size:13px}
  .kv dt{color:var(--txt3)}
  .kv dd{margin:0;color:var(--txt2);font-weight:600;word-break:break-word}
  .texto{white-space:pre-wrap;color:var(--txt2);font-size:13px;line-height:1.45}
  .serie{font-family:Consolas,monospace;font-size:12px;color:#fde68a}
  .ficha-sec{margin-top:14px}
</style>
</head>
<body>
<header class="top">
  <div class="titlerow">
    <a class="back" href="menu_sistema.php">← Menú</a>
    <h1>Seguimiento de órdenes</h1>
    <form class="buscar" id="fBuscar" autocomplete="off">
      <input id="qOrden" inputmode="numeric" placeholder="Nº de orden" value="<?= htmlspecialchars($ordenGet) ?>">
      <button class="btn" type="submit">Buscar</button>
    </form>
    <span class="tick" id="tick"></span>
  </div>
  <div class="tabs">
    <button type="button" class="tab on" data-tab="resumen">Resumen</button>
    <button type="button" class="tab" data-tab="tecnico">Por técnico</button>
    <button type="button" class="tab" data-tab="orden" id="tabOrden" style="display:none">Orden</button>
  </div>
  <div class="err" id="err"></div>
</header>

<main>
  <section class="panel on" id="p-resumen">
    <div class="fila">
      <label for="anio">Año</label>
      <select id="anio">
        <option value="todos">Todos (desde <?= SEG_ANIO_DESDE ?>)</option>
        <?php foreach (seg_anios_filtro() as $y): ?>
        <option value="<?= $y ?>"<?= $y === (int)date('Y') ? ' selected' : '' ?>><?= $y ?></option>
        <?php endforeach; ?>
      </select>
      <label for="mes">Mes</label>
      <select id="mes">
        <option value="">Todos</option>
        <?php foreach (control_ordenes_meses_nom() as $mi => $mn): ?>
        <option value="<?= (int)$mi ?>"<?= (int)$mi === (int)date('n') ? ' selected' : '' ?>><?= htmlspecialchars(ucfirst($mn)) ?></option>
        <?php endforeach; ?>
      </select>
      <span id="mesLabel" style="color:var(--txt3)"></span>
    </div>
    <div class="kpis" id="kpis"></div>
    <div class="grid2">
      <div class="box"><h3>Ingresadas / terminadas por técnico</h3><div id="porTec"></div></div>
      <div class="box"><h3>Ingresadas del período · estado actual</h3><div id="enTaller"></div></div>
    </div>
    <div id="listaEstado" class="ficha-sec"></div>
  </section>

  <section class="panel" id="p-tecnico">
    <form class="fila" id="fTec">
      <label for="tec">Técnico</label>
      <select id="tec"></select>
      <label for="desde">Desde</label>
      <input type="date" id="desde" value="<?= date('Y-m-01') ?>">
      <label for="hasta">Hasta</label>
      <input type="date" id="hasta" value="<?= date('Y-m-d') ?>">
      <button class="btn" type="submit">Ver órdenes</button>
    </form>
    <div id="tecRes"><div class="vacio">Elegí un técnico y el período (fecha de ingreso).</div></div>
  </section>

  <section class="panel" id="p-orden"><div id="ficha"></div></section>
</main>

<script>
(function () {
  var tecnicos = [];
  var ordenInicial = <?= json_encode($ordenGet) ?>;

  function $(id) { return document.getElementById(id); }
  function esc(s) {
    return String(s == null ? '' : s).replace(/&/g,'&amp;').replace(/</g,'&lt;')
      .replace(/>/g,'&gt;').replace(/"/g,'&quot;');
  }
  function money(v) {
    return Number(v || 0).toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  }
  function fAr(iso) {
    if (!iso || iso.length < 10) return '—';
    var p = iso.slice(0, 10).split('-');
    var h = iso.length >= 16 ? ' ' + iso.slice(11, 16) : '';
    if (h === ' 00:00') h = '';
    return p[2] + '/' + p[1] + '/' + p[0] + h;
  }
  function cant(n) { return Number(n || 0).toLocaleString('es-AR', { maximumFractionDigits: 2 }); }
  function err(t) { $('err').textContent = t || ''; }
  function tick(t) { $('tick').textContent = t || ''; }

  function api(qs) {
    err(''); tick('cargando…');
    return fetch('seguimiento_ordenes.php?format=json&' + qs, { credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) { return r.json(); })
      .then(function (j) {
        tick('');
        if (!j || !j.ok) throw new Error((j && j.error) || 'Error al cargar');
        return j;
      })
      .catch(function (e) { tick(''); err(e.message || String(e)); throw e; });
  }

  function tab(nombre) {
    document.querySelectorAll('.tab').forEach(function (b) { b.classList.toggle('on', b.getAttribute('data-tab') === nombre); });
    document.querySelectorAll('.panel').forEach(function (p) { p.classList.toggle('on', p.id === 'p-' + nombre); });
  }
  document.querySelector('.tabs').addEventListener('click', function (e) {
    var b = e.target.closest('.tab'); if (b) tab(b.getAttribute('data-tab'));
  });

  /* ---------- Resumen del mes ---------- */
  function kpi(lbl, n, color, sub) {
    return '<div class="kpi"><div class="bar" style="background:' + color + '"></div>' +
      '<span>' + esc(lbl) + '</span><b style="color:' + color + '">' + n + '</b>' +
      (sub ? '<small>' + esc(sub) + '</small>' : '') + '</div>';
  }
  var rango = { desde: '', hasta: '' };
  var estSel = null;
  var sinScroll = false;
  function periodoQs() {
    var anio = $('anio').value;
    $('mes').disabled = anio === 'todos';
    return 'anio=' + encodeURIComponent(anio) + '&mes=' + encodeURIComponent(anio === 'todos' ? '' : $('mes').value);
  }
  function cargarResumen() {
    api('accion=resumen&' + periodoQs()).then(function (j) {
      rango = { desde: j.desde, hasta: j.hasta };
      $('mesLabel').textContent = j.mes_label + ' · ' + fAr(j.desde) + ' al ' + fAr(j.hasta);
      $('kpis').innerHTML =
        kpi('Ingresadas', j.ingresadas, '#38bdf8', 'fecha de ingreso en el período') +
        kpi('Terminadas', j.terminadas, '#34d399', 'técnico cerró (reparado) en el período') +
        kpi('Facturadas', j.facturadas, '#a78bfa', 'orden con factura emitida en el período') +
        kpi('Siguen en taller', j.en_taller_total, '#fbbf24', 'ingresadas del período en estados 1 a 4');

      var max = 1;
      (j.por_tecnico || []).forEach(function (t) { max = Math.max(max, t.ingresadas, t.terminadas); });
      var h = '';
      (j.por_tecnico || []).forEach(function (t) {
        h += '<tr class="clic" data-tec="' + t.cod + '"><td><b>' + esc(t.nombre) + '</b></td>' +
          '<td class="num">' + t.ingresadas + '<div class="barra"><i style="width:' + (t.ingresadas / max * 100) + '%"></i></div></td>' +
          '<td class="num">' + t.terminadas + '<div class="barra"><i style="background:#34d399;width:' + (t.terminadas / max * 100) + '%"></i></div></td></tr>';
      });
      $('porTec').innerHTML = h
        ? '<table class="dt"><thead><tr><th>Técnico</th><th class="num">Ingresadas</th><th class="num">Terminadas</th></tr></thead><tbody>' + h + '</tbody></table>'
        : '<div class="vacio">Sin movimiento en el período.</div>';

      var totE = 0;
      (j.en_taller || []).forEach(function (e) { totE += e.n; });
      var t2 = totE ? '<tr class="clic" data-estado="0" title="Ver todas las órdenes del período">' +
        '<td><b>Todos</b></td><td class="num"><b>' + totE + '</b></td></tr>' : '';
      var maxE = 1;
      (j.en_taller || []).forEach(function (e) { maxE = Math.max(maxE, e.n); });
      (j.en_taller || []).forEach(function (e) {
        t2 += '<tr class="clic" data-estado="' + e.estado + '" title="Ver las órdenes en este estado">' +
          '<td class="e' + e.estado + '"><b>' + e.estado + ' · ' + esc(e.desc) + '</b></td>' +
          '<td class="num">' + e.n + '<div class="barra"><i style="background:#fbbf24;width:' + (e.n / maxE * 100) + '%"></i></div></td></tr>';
      });
      $('enTaller').innerHTML = t2
        ? '<table class="dt"><thead><tr><th>Estado</th><th class="num">Órdenes</th></tr></thead><tbody>' + t2 + '</tbody></table>'
        : '<div class="vacio">Sin órdenes ingresadas en el período.</div>';
      $('listaEstado').innerHTML = '';
      if (estSel !== null) {
        var trSel = document.querySelector('#enTaller tr[data-estado="' + estSel + '"]');
        if (trSel) { sinScroll = true; trSel.click(); } else estSel = null;
      }

      if (!tecnicos.length) {
        tecnicos = j.tecnicos || [];
        $('tec').innerHTML = '<option value="">— elegir —</option>' + tecnicos.map(function (t) {
          return '<option value="' + t.cod + '">' + esc(t.nombre) + '</option>';
        }).join('');
      }
      tick('act. ' + j.generated_at);
    }).catch(function () {});
  }
  $('anio').addEventListener('change', cargarResumen);
  $('mes').addEventListener('change', cargarResumen);
  $('enTaller').addEventListener('click', function (e) {
    var tr = e.target.closest('tr[data-estado]'); if (!tr) return;
    var est = tr.getAttribute('data-estado');
    document.querySelectorAll('#enTaller tr.sel').forEach(function (x) { x.classList.remove('sel'); });
    tr.classList.add('sel');
    estSel = est;
    var scroll = !sinScroll;
    sinScroll = false;
    var todos = est === '0';
    api('accion=estado&' + periodoQs() + '&estado=' + est).then(function (j) {
      var h = '';
      (j.ordenes || []).forEach(function (o) {
        h += '<tr class="clic" data-nro="' + o.nro + '">' +
          '<td><b>' + o.nro + '</b></td>' +
          '<td>' + esc(o.cli) + (o.razon ? ' · ' + esc(o.razon) : '') + '</td>' +
          '<td><span style="color:#93c5fd">' + esc(o.tecnico || '—') + '</span></td>' +
          '<td>' + esc(o.equipo) + (o.serie ? '<div class="serie">' + esc(o.serie) + '</div>' : '') + '</td>' +
          (todos ? '<td class="e' + o.estado + '"><b>' + esc(o.estado_desc) + '</b></td>' : '') +
          '<td>' + fAr(o.ingreso) + '</td><td>' + fAr(o.fin) + '</td>' +
          '<td>' + tagFact(o) + '</td></tr>';
      });
      $('listaEstado').innerHTML =
        '<div class="box"><div class="fila" style="margin-bottom:8px">' +
          '<b class="e' + j.estado + '" style="font-size:16px">' + (todos ? '' : j.estado + ' · ') + esc(j.estado_desc) + '</b>' +
          '<span style="color:var(--txt3)">' + j.total + ' órdenes ingresadas · ' + esc(j.mes_label) + '</span>' +
          '<button type="button" class="btn sec" id="cerrarLista" style="margin-left:auto">Cerrar</button></div>' +
          (h ? '<table class="dt"><thead><tr><th>Orden</th><th>Cliente</th><th>Técnico</th><th>Equipo</th>' +
               (todos ? '<th>Estado</th>' : '') +
               '<th>Ingreso</th><th>Terminada</th><th>Factura</th></tr></thead><tbody>' + h + '</tbody></table>'
             : '<div class="vacio">Sin órdenes.</div>') + '</div>';
      if (scroll) $('listaEstado').scrollIntoView({ behavior: 'smooth', block: 'start' });
    }).catch(function () {});
  });
  $('listaEstado').addEventListener('click', function (e) {
    if (e.target.id === 'cerrarLista') {
      $('listaEstado').innerHTML = '';
      estSel = null;
      document.querySelectorAll('#enTaller tr.sel').forEach(function (x) { x.classList.remove('sel'); });
      return;
    }
    var tr = e.target.closest('tr[data-nro]'); if (tr) buscarOrden(tr.getAttribute('data-nro'));
  });
  $('porTec').addEventListener('click', function (e) {
    var tr = e.target.closest('tr[data-tec]'); if (!tr) return;
    $('tec').value = tr.getAttribute('data-tec');
    if (rango.desde) { $('desde').value = rango.desde; $('hasta').value = rango.hasta; }
    tab('tecnico');
    cargarTecnico();
  });

  /* ---------- Por técnico ---------- */
  function tagFact(o) {
    return o.facturado ? '<span class="tag ok" title="' + esc(o.factura) + '">FACTURADA</span>'
                       : '<span class="tag gris">sin facturar</span>';
  }
  function cargarTecnico() {
    var tec = $('tec').value;
    if (!tec) { err('Elegí un técnico'); return; }
    api('accion=tecnico&tec=' + encodeURIComponent(tec) + '&desde=' + $('desde').value + '&hasta=' + $('hasta').value)
      .then(function (j) {
        var chips = (j.por_estado || []).map(function (e) {
          return '<span class="tag gris e' + e.estado + '">' + esc(e.desc) + ': ' + e.n + '</span>';
        }).join(' ');
        var h = '';
        (j.ordenes || []).forEach(function (o) {
          h += '<tr class="clic" data-nro="' + o.nro + '">' +
            '<td><b>' + o.nro + '</b></td>' +
            '<td>' + esc(o.cli) + (o.razon ? ' · ' + esc(o.razon) : '') + '</td>' +
            '<td>' + esc(o.equipo) + (o.serie ? '<div class="serie">' + esc(o.serie) + '</div>' : '') + '</td>' +
            '<td class="e' + o.estado + '"><b>' + esc(o.estado_desc) + '</b></td>' +
            '<td>' + fAr(o.ingreso) + '</td><td>' + fAr(o.fin) + '</td>' +
            '<td>' + tagFact(o) + '</td></tr>';
        });
        $('tecRes').innerHTML =
          '<div class="fila"><b style="font-size:16px">' + esc(j.tecnico.nombre) + '</b>' +
          '<span style="color:var(--txt3)">' + j.total + ' órdenes · ' + fAr(j.desde) + ' al ' + fAr(j.hasta) + '</span> ' + chips + '</div>' +
          (h ? '<div class="box"><table class="dt"><thead><tr><th>Orden</th><th>Cliente</th><th>Equipo</th><th>Estado</th>' +
               '<th>Ingreso</th><th>Terminada</th><th>Factura</th></tr></thead><tbody>' + h + '</tbody></table></div>'
             : '<div class="vacio">Sin órdenes en el período.</div>');
      }).catch(function () {});
  }
  $('fTec').addEventListener('submit', function (e) { e.preventDefault(); cargarTecnico(); });
  $('tecRes').addEventListener('click', function (e) {
    var tr = e.target.closest('tr[data-nro]'); if (tr) buscarOrden(tr.getAttribute('data-nro'));
  });

  /* ---------- Ficha de orden ---------- */
  function kv(pares) {
    var h = '<dl class="kv">';
    pares.forEach(function (p) { if (p[1] !== '' && p[1] != null) h += '<dt>' + esc(p[0]) + '</dt><dd>' + p[1] + '</dd>'; });
    return h + '</dl>';
  }
  function fechaEstado(o, e) {
    if (e === 1) return o.fechas.ingreso;
    if (e === 5 && o.fechas.fin) return o.fechas.fin;
    var f = '';
    (o.historial || []).forEach(function (h) { if (h.estado === e && !f) f = h.fecha; });
    return f;
  }
  function pintarFicha(o) {
    var fac = o.facturacion || {};
    var tagF = fac.facturado
      ? '<span class="tag ok">FACTURADA · ' + esc(fac.factura) + (fac.fecha ? ' · ' + fAr(fac.fecha) : '') + '</span>'
      : (fac.pendiente ? '<span class="tag warn">PENDIENTE DE FACTURAR</span>' : '<span class="tag gris">NO FACTURADA</span>');
    var tagE = o.entregado ? '<span class="tag ok">ENTREGADA</span>'
      : (o.estado === 5 ? '<span class="tag info">LISTA PARA RETIRAR</span>' : '');

    var steps = '';
    o.pasos.forEach(function (p) {
      var cls = p.actual ? 'actual' : (p.hecho ? 'hecho' : '');
      var f = (p.hecho || p.actual) ? fechaEstado(o, p.estado) : '';
      steps += '<div class="step ' + cls + '"><div class="dot">' + (p.hecho && !p.actual ? '✓' : p.estado) + '</div>' +
        '<div class="lb">' + esc(p.desc) + '</div><div class="fh">' + (f ? fAr(f) : '&nbsp;') + '</div></div>';
    });

    var eq = o.equipo || {};
    var equipoTxt = [eq.tipo, eq.marca, eq.modelo].filter(function (x) {
      return x && String(x).toUpperCase() !== 'NO DEFINIDO';
    }).map(esc).join(' · ');

    var reps = '';
    (o.repuestos || []).forEach(function (r) {
      reps += '<tr><td><b>' + esc(r.art) + '</b><div style="color:var(--txt3)">' + esc(r.desc) + '</div></td>' +
        '<td class="num">' + cant(r.cant) + '</td>' +
        '<td>' + (r.series.length ? r.series.map(function (s) { return '<div class="serie">' + esc(s) + '</div>'; }).join('') : '—') + '</td>' +
        '<td>' + fAr(r.fecha) + '</td><td>' + esc(r.usuario) + '</td>' +
        '<td>' + (r.devuelto ? '<span class="tag warn" title="' + esc(r.motivo_dev) + '">DEVUELTO</span>' : '') + '</td></tr>';
    });
    var mano = '';
    (o.mano_obra || []).forEach(function (m) {
      mano += '<tr><td><b>' + esc(m.operacion) + '</b>' +
        (m.desc ? '<div style="color:var(--txt3)">' + esc(m.desc) + '</div>' : '') + '</td><td>' + esc(m.tecnico) + '</td><td>' + fAr(m.fecha) + '</td>' +
        '<td>' + esc(m.tiempo) + '</td><td class="num">$ ' + money(m.precio) + '</td></tr>';
    });
    var hist = '';
    (o.historial || []).forEach(function (h) {
      hist += '<tr><td>' + fAr(h.fecha) + '</td><td class="e' + h.estado + '"><b>' + h.estado + ' · ' + esc(h.desc) + '</b></td><td>' + esc(h.usuario) + '</td></tr>';
    });
    if (o.fechas.fin) hist += '<tr><td>' + fAr(o.fechas.fin) + '</td><td class="e5"><b>Cierre del técnico</b></td><td>' + esc(o.fechas.fin_usuario) + '</td></tr>';
    if (o.entrega && o.entrega.marcada) hist += '<tr><td>' + fAr(o.entrega.fecha) + '</td><td class="e6"><b>Entrega marcada</b></td><td>' + esc(o.entrega.usuario) + '</td></tr>';

    $('ficha').innerHTML =
      '<div class="ficha-top"><span class="nro">Orden ' + o.nro + '</span>' +
        '<span class="cli">' + esc(o.cliente.cod) + (o.cliente.razon ? ' · ' + esc(o.cliente.razon) : '') + '</span>' +
        '<div class="lado"><span class="tag info e' + o.estado + '">' + o.estado + ' · ' + esc(o.estado_desc) + '</span>' + tagE + tagF + '</div></div>' +
      '<div class="stepper">' + steps + '</div>' +
      '<div class="grid2">' +
        '<div class="box"><h3>Equipo</h3>' + kv([
          ['Equipo', equipoTxt], ['Nº de serie', eq.serie ? '<span class="serie">' + esc(eq.serie) + '</span>' : ''],
          ['Motivo', esc(o.motivo)], ['Garantía', esc(o.garantia)], ['Prioridad', esc(o.prioridad)]
        ]) + '</div>' +
        '<div class="box"><h3>Orden</h3>' + kv([
          ['Técnico asociado', o.tecnico ? '<span style="color:#93c5fd">' + esc(o.tecnico) + '</span>' : '—'],
          ['Ingreso', fAr(o.fechas.ingreso)], ['Fecha prometida', o.fechas.prometida ? fAr(o.fechas.prometida) : ''],
          ['Terminada', o.fechas.fin ? fAr(o.fechas.fin) : ''], ['Recibió', esc(o.recibio)],
          ['Contacto', esc([o.cliente.contacto, o.cliente.telefono].filter(Boolean).join(' · '))],
          ['Cierre', esc(o.cierre)]
        ]) + '</div>' +
      '</div>' +
      '<div class="grid2 ficha-sec">' +
        '<div class="box"><h3>Falla informada por el cliente</h3><div class="texto">' + (esc(o.falla) || '—') + '</div>' +
          (o.comentario ? '<h3 style="margin-top:12px">Comentario mostrador</h3><div class="texto">' + esc(o.comentario) + '</div>' : '') + '</div>' +
        '<div class="box"><h3>Informe técnico</h3><div class="texto">' + (esc(o.informe) || '—') + '</div>' +
          (o.observaciones ? '<h3 style="margin-top:12px">Observaciones</h3><div class="texto">' + esc(o.observaciones) + '</div>' : '') + '</div>' +
      '</div>' +
      '<div class="box ficha-sec"><h3>Repuestos</h3>' + (reps
        ? '<table class="dt"><thead><tr><th>Artículo</th><th class="num">Cant.</th><th>Serie</th><th>Fecha</th><th>Usuario</th><th></th></tr></thead><tbody>' + reps + '</tbody></table>'
        : '<div class="vacio" style="padding:10px">Sin repuestos.</div>') + '</div>' +
      '<div class="grid2 ficha-sec">' +
        '<div class="box"><h3>Mano de obra</h3>' + (mano
          ? '<table class="dt"><thead><tr><th>Operación</th><th>Técnico</th><th>Inicio</th><th>Tiempo</th><th class="num">Precio</th></tr></thead><tbody>' + mano + '</tbody></table>'
          : '<div class="vacio" style="padding:10px">Sin mano de obra cargada.</div>') +
          kv([['Total mano de obra', '$ ' + money(o.totales.mano_obra)], ['Total repuestos', '$ ' + money(o.totales.repuestos)],
              ['Total cliente', '<b>$ ' + money(o.totales.cliente) + '</b>'],
              ['OR en Litoral', fac.or_generado ? '$ ' + money(fac.total_or) : 'todavía no generado']]) + '</div>' +
        '<div class="box"><h3>Historial de estados</h3>' + (hist
          ? '<table class="dt"><tbody>' + hist + '</tbody></table>'
          : '<div class="vacio" style="padding:10px">Sin historial.</div>') + '</div>' +
      '</div>';
  }
  function buscarOrden(nro) {
    nro = String(nro || '').replace(/\D+/g, '');
    if (!nro) { err('Ingresá un número de orden'); return; }
    $('qOrden').value = nro;
    api('accion=orden&nro=' + nro).then(function (o) {
      $('tabOrden').style.display = '';
      $('tabOrden').textContent = 'Orden ' + o.nro;
      pintarFicha(o);
      tab('orden');
      try { history.replaceState(null, '', 'seguimiento_ordenes.php?orden=' + o.nro); } catch (e) {}
    }).catch(function () {});
  }
  $('fBuscar').addEventListener('submit', function (e) { e.preventDefault(); buscarOrden($('qOrden').value); });

  cargarResumen();
  if (ordenInicial) buscarOrden(ordenInicial);
})();
</script>
</body>
</html>
