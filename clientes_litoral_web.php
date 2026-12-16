<?php
/**
 * Clientes Litoral Web — menú sistema.
 * Listado web_empresa + conexión SQL + certificado (disco/SQL) + estado ARCA.
 */
date_default_timezone_set('America/Argentina/Buenos_Aires');
@set_time_limit(120);

require_once __DIR__ . '/menu_sistema_auth.inc.php';
require_once __DIR__ . '/litoral_db.php';
require_once __DIR__ . '/litoral_web.php';
require_once __DIR__ . '/litoral_arca.php';
require_once __DIR__ . '/litoral_grabar.php';
require_once __DIR__ . '/litoral_abm_sim.php';
require_once __DIR__ . '/litoral_abm_cert.php';
require_once __DIR__ . '/litoral_abm_clientes_web.php';

$esAjax = (string)($_GET['ajax'] ?? '') !== '';
menu_sistema_require('clientes_litoral_web', $esAjax);

// Para empresa_arca.usuario al grabar cert desde este menú.
if (empty($_SESSION['coscal_user']) && !empty($_SESSION['menu_sistema_user'])) {
    $_SESSION['coscal_user'] = (string)$_SESSION['menu_sistema_user'];
}

if ($esAjax) {
    lcw_ajax();
    exit;
}

$selId = preg_replace('/\D+/', '', (string)($_GET['id'] ?? ''));
$usuario = (string)($_SESSION['menu_sistema_nombre'] ?? $_SESSION['menu_sistema_user'] ?? '');

header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>Clientes Litoral Web — Barrios</title>
<link rel="icon" href="favicon.ico" sizes="any">
<link rel="stylesheet" href="assets/portal_litoral_nav.css?v=5">
<style>
  :root {
    --bg: #f3f7fb; --ink: #16324a; --muted: #5b6f82; --card: #fff;
    --line: #d7e2ec; --accent: #0d74d1; --accent2: #0a5aa8; --due: #8a2b1a;
  }
  * { box-sizing: border-box; }
  body { margin: 0; font-family: "Segoe UI", system-ui, sans-serif; background: var(--bg); color: var(--ink); min-height: 100vh; }
  header.top {
    background: linear-gradient(135deg, #0a5aa8, #0d74d1); color: #fff;
    padding: 14px 20px; box-shadow: 0 4px 16px rgba(5,40,90,.16);
  }
  .titlerow { display: flex; flex-wrap: wrap; gap: 10px 16px; align-items: baseline; }
  .titlerow h1 { margin: 0; font-size: 1.25rem; font-weight: 800; }
  .titlerow .fecha { opacity: .9; font-size: .92rem; flex: 1; }
  .titlerow .back {
    color: #fff; text-decoration: none; font-weight: 700; font-size: .9rem;
    border: 1px solid rgba(255,255,255,.45); border-radius: 999px; padding: .35rem .9rem;
  }
  .titlerow .back:hover { background: rgba(255,255,255,.12); }
  main { width: min(1100px, 100%); margin: 0 auto; padding: 1rem .85rem 2.5rem; }
  .card {
    background: var(--card); border: 1px solid var(--line); border-radius: 16px;
    padding: 1.1rem 1.15rem 1.25rem; box-shadow: 0 10px 28px rgba(10,50,90,.06);
  }
  .hint { color: var(--muted); font-size: .9rem; line-height: 1.45; margin: 0 0 12px; }
  .bar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin-bottom: 12px; }
  .res { font-weight: 700; font-size: .92rem; color: var(--muted); }
  .res.is-ok { color: #12703a; }
  .res.is-warn { color: #9a6b00; }
  .res.is-err { color: var(--due); }
  button, .btn {
    appearance: none; border: 0; border-radius: 8px; padding: .55rem 1rem;
    font: inherit; font-weight: 700; cursor: pointer; background: var(--accent); color: #fff;
  }
  button.ghost, .btn.ghost { background: #fff; color: var(--accent2); border: 1px solid #9cc7f0; }
  button.sec, .btn.sec { background: #fff; color: var(--accent2); border: 1px solid #9cc7f0; }
  button:disabled { opacity: .55; cursor: wait; }
  table.lcw { width: 100%; border-collapse: collapse; font-size: 13px; }
  table.lcw th {
    text-align: left; font-size: 11px; text-transform: uppercase; color: var(--muted);
    padding: 8px 10px; border-bottom: 1px solid var(--line); background: #f7fafc;
  }
  table.lcw td { padding: 10px; border-bottom: 1px solid #edf1f6; vertical-align: top; }
  table.lcw tr.row { cursor: pointer; }
  table.lcw tr.row:hover td { background: #f0f7ff; }
  table.lcw tr.off td { opacity: .55; }
  .meta { color: var(--muted); font-size: 12px; }
  .chips { display: flex; flex-wrap: wrap; gap: 6px; }
  .chip {
    display: inline-flex; align-items: center; font-size: 11px; font-weight: 700;
    padding: 2px 8px; border-radius: 999px; background: #eef2f7; color: #334155;
  }
  .chip.ok { background: #e6f6ec; color: #12703a; }
  .chip.warn { background: #fff6e0; color: #9a6b00; }
  .chip.err { background: #fdecec; color: #b42318; }
  .secbox {
    border: 1px solid var(--line); border-radius: 14px; padding: 12px 14px 14px; margin: 0 0 12px; background: #fff;
  }
  .secbox h3 {
    margin: 0 0 10px; font-size: .78rem; text-transform: uppercase; letter-spacing: .04em; color: var(--accent2);
  }
  .grid { display: grid; grid-template-columns: repeat(12, 1fr); gap: 10px 12px; }
  .w2 { grid-column: span 2; } .w3 { grid-column: span 3; } .w4 { grid-column: span 4; }
  .w6 { grid-column: span 6; } .w12 { grid-column: span 12; }
  @media (max-width: 800px) {
    .w2, .w3, .w4, .w6, .w12 { grid-column: span 12; }
  }
  label { display: block; font-size: .78rem; font-weight: 600; color: var(--muted); margin: 0 0 4px; }
  input, select {
    width: 100%; padding: .55rem .65rem; border: 1px solid var(--line); border-radius: 8px; font: inherit; background: #fff;
  }
  input:disabled, select:disabled { background: #f4f7fa; color: #4a5d70; }
  .lbl { display: block; font-size: .75rem; color: var(--muted); margin-bottom: 2px; }
  .val { font-weight: 700; }
  .modo { font-weight: 700; color: var(--muted); margin: 0 0 10px; }
  .actions { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 8px; }
  .ok { color: #12703a; font-weight: 700; }
  .bad { color: #b42318; font-weight: 700; }
  .toast {
    position: fixed; bottom: 18px; left: 50%; transform: translateX(-50%);
    background: #16324a; color: #fff; padding: .65rem 1.1rem; border-radius: 999px;
    opacity: 0; pointer-events: none; transition: opacity .2s; z-index: 50; font-weight: 600;
  }
  .toast.show { opacity: 1; }
  .empty { text-align: center; padding: 2rem 1rem; color: var(--muted); }
  code { font-size: .85em; background: #eef3f8; padding: .1em .35em; border-radius: 4px; }
  .cert-now {
    grid-column: span 12;
    display: flex; flex-wrap: wrap; gap: 10px 24px; align-items: flex-start;
    background: #f0f7ff; border: 1px solid #c5dff8; border-radius: 12px; padding: 12px 14px;
  }
  .cert-now .cn { flex: 1 1 220px; min-width: 0; }
  .cert-now .cn strong { display: block; font-size: 1.05rem; margin-top: 2px; }
  .cert-now .vence {
    margin-left: auto; text-align: right; white-space: nowrap;
    font-weight: 800; font-size: 1.05rem; color: var(--accent2);
  }
  .cert-now .vence span { display: block; font-size: .72rem; font-weight: 600; color: var(--muted); text-transform: uppercase; letter-spacing: .04em; }
  .cert-now .meta-line { color: var(--muted); font-size: 12.5px; margin-top: 4px; }
  .pair { display: flex; justify-content: space-between; gap: 12px; align-items: baseline; }
  .pair .val { text-align: left; }
  .pair .vence-side { margin-left: auto; font-weight: 800; color: var(--accent2); white-space: nowrap; }
</style>
</head>
<body>
<header class="top">
  <div class="titlerow">
    <h1>Clientes Litoral Web</h1>
    <span class="fecha">Central · conexión · certificado · ARCA<?= $usuario !== '' ? ' · ' . htmlspecialchars($usuario, ENT_QUOTES, 'UTF-8') : '' ?></span>
    <a class="back" href="menu_sistema.php">← Menú</a>
  </div>
</header>
<main>
  <div class="card">
    <p class="hint">Empresas de <code>LitoralCentral.web_empresa</code>. Certificados canónicos en
      <code>Desktop\Cursor\LitoralWeb\certificados\&lt;CUIT&gt;</code>; al grabar también se sincroniza
      <code>empresa_arca</code> de la base del cliente.</p>
    <div class="bar">
      <span class="res" id="lcwRes">Cargando…</span>
      <button type="button" class="ghost" id="lcwRefresh" disabled>Actualizar estados ARCA</button>
      <button type="button" class="ghost" id="lcwVolver" hidden>← Volver al listado</button>
    </div>
    <div id="lcwList"></div>
    <div id="lcwDet" hidden></div>
  </div>
</main>
<div class="toast" id="toast"></div>
<script>window.LIT_LCW_SEL = <?= json_encode($selId, JSON_UNESCAPED_UNICODE) ?>;</script>
<script>
(function () {
  var toast = document.getElementById('toast'), timer, rows = [], sel = window.LIT_LCW_SEL || '', editando = false, arcaPend = { accion: 'keep' };
  var servicios = { estado: 'warn', txt: 'Servicios ARCA: …' };
  function $(id) { return document.getElementById(id); }
  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c];
    });
  }
  function say(t) {
    toast.textContent = t; toast.classList.add('show');
    clearTimeout(timer); timer = setTimeout(function () { toast.classList.remove('show'); }, 2600);
  }
  function chip(c) {
    if (!c) return '';
    return '<span class="chip ' + esc(c.estado || 'warn') + '">' + esc(c.txt || '') + '</span>';
  }
  function url(ajax, extra) {
    var u = 'clientes_litoral_web.php?ajax=' + encodeURIComponent(ajax);
    if (extra) u += '&' + extra;
    return u;
  }
  function rolesTxt(roles) {
    if (!roles || !roles.length) return '—';
    return roles.filter(function (r) { return r.activo; }).map(function (r) { return r.label || r.usu_nombre; }).join(' · ') || '—';
  }
  function certResumen(d, tenant) {
    var parts = [];
    if (d && d.tiene) {
      parts.push(d.pfx ? 'pfx ' + d.pfx : (d.crt + ' + ' + d.key));
      if (d.pfx_fecha) parts.push(d.pfx_fecha);
      else if (d.crt_fecha) parts.push(d.crt_fecha);
    } else parts.push('sin carpeta');
    var a = tenant && tenant.arca;
    if (a && a.tieneCert) parts.push('base OK');
    else if (d && d.tiene) parts.push('no en base');
    return parts.join(' · ');
  }
  function pintarServicios() {
    var res = $('lcwRes');
    var st = (servicios && servicios.estado) || 'warn';
    res.className = 'res ' + (st === 'ok' ? 'is-ok' : (st === 'err' ? 'is-err' : 'is-warn'));
    res.textContent = (servicios && servicios.txt) ? servicios.txt : 'Servicios ARCA: …';
    res.title = rows.length ? (rows.length + ' cliente' + (rows.length === 1 ? '' : 's') + ' en el listado') : '';
  }
  function pintarListado() {
    $('lcwDet').hidden = true; $('lcwList').hidden = false; $('lcwVolver').hidden = true;
    pintarServicios();
    var html = '<table class="lcw"><thead><tr><th>Cliente</th><th>Conexión</th><th>Certificado</th><th>ARCA</th><th>Roles / ingreso</th></tr></thead><tbody>';
    rows.forEach(function (r) {
      html += '<tr class="row' + (r.activa ? '' : ' off') + '" data-id="' + r.id + '">'
        + '<td><strong>' + esc(r.nombre) + '</strong><div class="meta">CUIT ' + esc(r.cuit || '—') + (r.activa ? '' : ' · inactiva') + '</div></td>'
        + '<td><div>' + esc(r.servidor) + ' / ' + esc(r.base) + '</div><div class="meta">'
        + (r.sql_ok ? 'SQL OK' : '<span class="bad">' + esc(r.sql_err || 'Sin SQL') + '</span>') + '</div></td>'
        + '<td><div class="meta">' + esc(certResumen(r.disk, r.tenant)) + '</div>' + chip(r.arca && r.arca.cert) + '</td>'
        + '<td><div class="chips">' + chip(r.arca && r.arca.wsfe) + chip(r.arca && r.arca.cert)
        + '<span class="chip">Modo ' + esc((r.arca && r.arca.modo) === 'P' ? 'Prod' : 'Homo') + '</span></div>'
        + (r.arca && r.arca.msg ? '<div class="meta" title="' + esc(r.arca.msg) + '">' + esc(r.arca.msg) + '</div>' : '')
        + '</td>'
        + '<td><div>' + esc(rolesTxt(r.roles)) + '</div><div class="meta">Último ingreso: ' + esc(r.ultimo_ingreso || '—') + '</div></td></tr>';
    });
    html += '</tbody></table>';
    if (!rows.length) html = '<div class="empty"><strong>Sin clientes</strong><br>No hay filas en web_empresa.</div>';
    $('lcwList').innerHTML = html;
    Array.prototype.forEach.call(document.querySelectorAll('tr.row'), function (tr) {
      tr.addEventListener('click', function () { abrir(+tr.getAttribute('data-id')); });
    });
  }
  function abrir(id) {
    var r = rows.filter(function (x) { return x.id === id; })[0];
    if (!r) {
      fetch(url('get', 'id=' + id), { credentials: 'same-origin' })
        .then(function (x) { return x.json(); })
        .then(function (d) {
          if (!d.ok) throw new Error(d.error || 'No se pudo abrir.');
          rows = rows.filter(function (x) { return x.id !== d.row.id; }).concat([d.row]);
          pintarDetalle(d.row);
        }).catch(function (e) { say(e.message); });
      return;
    }
    pintarDetalle(r);
  }
  function pintarDetalle(r) {
    sel = String(r.id); editando = false; arcaPend = { accion: 'keep' };
    $('lcwList').hidden = true; $('lcwDet').hidden = false; $('lcwVolver').hidden = false;
    $('lcwRes').className = 'res';
    $('lcwRes').textContent = r.nombre + (r.cuit ? ' · CUIT ' + r.cuit : '');
    var t = r.tenant || {}, a = t.arca || { modo: 'H', tieneCert: false }, d = r.disk || {}, empT = t.empresa || null;
    var html = '<p class="modo" id="lcwModo">Modo: Consulta</p>';
    html += '<div class="secbox"><h3>Cliente (central)</h3><div class="grid">';
    html += '<div class="w4"><label for="lcwNom">Razón social</label><input id="lcwNom" value="' + esc(r.nombre) + '" disabled></div>';
    html += '<div class="w3"><label for="lcwCuit">CUIT</label><input id="lcwCuit" value="' + esc(r.cuit) + '" disabled></div>';
    html += '<div class="w2"><label for="lcwAct">Activa</label><select id="lcwAct" disabled><option value="1">Sí</option><option value="0">No</option></select></div>';
    html += '<div class="w3"><label for="lcwSrv">Servidor SQL</label><input id="lcwSrv" value="' + esc(r.servidor) + '" disabled></div>';
    html += '<div class="w3"><label for="lcwBase">Base</label><input id="lcwBase" value="' + esc(r.base) + '" disabled></div>';
    html += '</div></div>';

    html += '<div class="secbox"><h3>En la base del cliente</h3><div class="grid">';
    if (!r.sql_ok) html += '<p class="bad w12">' + esc(r.sql_err || 'No conecta') + '</p>';
    else if (empT) {
      html += '<div class="w4"><span class="lbl">Empresa</span><span class="val">' + esc(empT.razon) + '</span></div>';
      html += '<div class="w3"><span class="lbl">CUIT Empresa</span><span class="val">' + esc(empT.cuit || '—') + '</span></div>';
      html += '<div class="w2"><span class="lbl">Código</span><span class="val">' + esc(empT.codigo) + '</span></div>';
      html += '<div class="w3"><span class="lbl">Modo ARCA</span><span class="val">' + esc(a.modo === 'P' ? 'Producción' : 'Homologación') + '</span></div>';
      html += '<div class="w4"><span class="lbl">Cert en SQL</span><div class="pair">'
        + (a.tieneCert
          ? '<span class="val">' + esc(a.cuit || '—') + '</span>'
            + (a.vence ? '<span class="vence-side">vence ' + esc(a.vence) + '</span>' : '')
          : '<span class="val">No</span>')
        + '</div></div>';
    } else html += '<p class="hint w12">Conecta, pero no hay fila en Empresa.</p>';
    html += '</div></div>';

    html += '<div class="secbox"><h3>Roles web</h3>';
    if (!r.roles || !r.roles.length) html += '<p class="hint">Sin usuarios web.</p>';
    else {
      html += '<table class="lcw"><thead><tr><th>Usuario</th><th>Rol</th><th>Último ingreso</th><th></th></tr></thead><tbody>';
      r.roles.forEach(function (rol) {
        html += '<tr><td>' + esc(rol.usuario) + '</td><td>' + esc(rol.label) + '</td><td>'
          + esc(rol.ultimo_ingreso || '—') + '</td><td>' + (rol.activo ? '<span class="ok">activo</span>' : '<span class="bad">baja</span>') + '</td></tr>';
      });
      html += '</tbody></table>';
    }
    html += '</div>';

    html += '<div class="secbox"><h3>Certificado</h3><div class="grid">';
    if (a.tieneCert) {
      html += '<div class="cert-now">'
        + '<div class="cn"><span class="lbl">Certificado cargado en la base</span><strong>'
        + esc(a.cn || 'Sin alias') + '</strong>'
        + '<div class="meta-line">CUIT ' + esc(a.cuit || '—')
        + ' · ' + esc(a.emisor || '—')
        + (/test/i.test(a.emisor || '') ? ' (homologación)' : '')
        + ' · modo ' + esc(a.modo === 'P' ? 'Producción' : 'Homologación') + '</div></div>'
        + (a.vence ? '<div class="vence"><span>Vence</span>' + esc(a.vence) + '</div>' : '')
        + '</div>';
    } else {
      html += '<div class="w12"><p class="hint">No hay certificado en la base de este cliente.</p></div>';
    }
    html += '<div class="w12"><p class="hint">Copia en disco: '
      + (d.tiene
        ? esc([d.pfx, d.crt, d.key].filter(Boolean).join(' · ')) + (d.pfx_fecha ? ' · ' + esc(d.pfx_fecha) : '')
        : 'sin archivos en <code>' + esc(d.dir || '(sin CUIT)') + '</code>')
      + '</p></div>';
    html += '<div class="w3"><label for="eArcaModo">Modo</label><select id="eArcaModo" disabled><option value="H">Homologación</option><option value="P">Producción</option></select></div>';
    html += '<div class="w3"><label for="eArcaClave">Clave del certificado</label><input id="eArcaClave" type="password" autocomplete="new-password" disabled placeholder="Solo al cargar uno nuevo"></div>';
    html += '<div class="w6"><p class="hint" id="eArcaEstado"></p>'
      + '<input id="eArcaFile" type="file" accept=".pfx,.p12" hidden>'
      + '<input id="eArcaCrtFile" type="file" accept=".crt,.cer,.pem" hidden>'
      + '<input id="eArcaKeyFile" type="file" accept=".key,.pem" hidden>'
      + '<div class="actions">'
      + '<button type="button" class="sec" id="btnArcaElegir" disabled>Elegir .pfx…</button>'
      + '<button type="button" class="sec" id="btnArcaCrt" disabled>Elegir .crt…</button>'
      + '<button type="button" class="sec" id="btnArcaKey" hidden disabled>Elegir .key…</button>'
      + '<button type="button" class="ghost" id="btnArcaQuitar" disabled>Quitar certificado</button></div></div>';
    html += '<div class="w12 actions">'
      + '<button type="button" class="sec" id="btnArcaProbar"' + (a.tieneCert ? '' : ' disabled') + '>Probar conexión</button>'
      + '<button type="button" class="ghost" id="btnArcaEstado">Rechequear ARCA</button>'
      + ((d.tiene && d.pfx && !a.tieneCert) ? '<button type="button" class="sec" id="btnSyncDisco">Cargar .pfx del disco → base</button>' : '')
      + '</div>';
    html += '<div class="w12" id="eArcaOut" hidden></div>';
    html += '<div class="w12 chips" id="lcwChips">' + chip(r.arca && r.arca.wsfe) + chip(r.arca && r.arca.cert) + '</div>';
    html += '</div></div>';
    html += '<div class="actions">'
      + '<button type="button" id="btnGrabar" disabled>Grabar</button>'
      + '<button type="button" class="sec" id="btnModificar">Modificar</button>'
      + '<button type="button" class="ghost" id="btnCancelar" disabled>Cancelar</button></div>';
    $('lcwDet').innerHTML = html;
    $('lcwAct').value = r.activa ? '1' : '0';
    $('eArcaModo').value = a.modo || 'H';

    function setEdit(on) {
      editando = on;
      ['lcwNom', 'lcwCuit', 'lcwAct', 'lcwSrv', 'lcwBase', 'eArcaModo'].forEach(function (id) {
        var el = $(id); if (el) el.disabled = !on;
      });
      $('btnArcaElegir').disabled = !on;
      $('btnArcaCrt').disabled = !on;
      $('btnArcaKey').disabled = !on;
      $('btnArcaQuitar').disabled = !on || (arcaPend.accion === 'keep' && !a.tieneCert && !(d && d.tiene));
      $('eArcaClave').disabled = !(on && arcaPend.accion === 'set');
      $('btnGrabar').disabled = !on;
      $('btnModificar').disabled = on;
      $('btnCancelar').disabled = !on;
      $('btnArcaProbar').disabled = on || !a.tieneCert;
      $('lcwModo').textContent = on ? 'Modo: Edición' : 'Modo: Consulta';
      pintarArcaEstado();
    }
    function pintarArcaEstado() {
      var est = $('eArcaEstado');
      var esCrt = arcaPend.accion === 'set' && arcaPend.tipo === 'crt';
      if (esCrt && !arcaPend.key) est.textContent = 'Certificado: ' + arcaPend.nombre + '. Ahora elegí su .key.';
      else if (esCrt) est.textContent = 'Certificado: ' + arcaPend.nombre + ' · key: ' + arcaPend.keyNom + '.';
      else if (arcaPend.accion === 'set') est.textContent = 'Certificado nuevo: ' + arcaPend.nombre + '. Escribí la clave.';
      else if (arcaPend.accion === 'quitar') est.textContent = 'Se quita del disco y de empresa_arca al Grabar.';
      else est.textContent = a.tieneCert
        ? 'Para reemplazar: elegí un .pfx o .crt+.key y Grabar.'
        : (d.tiene ? 'Hay archivos en disco; no están en la base.' : 'Sin certificado: cargá uno con Modificar.');
      $('btnArcaKey').hidden = !esCrt;
    }
    $('btnModificar').addEventListener('click', function () { setEdit(true); });
    $('btnCancelar').addEventListener('click', function () {
      arcaPend = { accion: 'keep' }; $('eArcaClave').value = '';
      $('lcwNom').value = r.nombre; $('lcwCuit').value = r.cuit;
      $('lcwAct').value = r.activa ? '1' : '0'; $('lcwSrv').value = r.servidor; $('lcwBase').value = r.base;
      $('eArcaModo').value = a.modo || 'H'; setEdit(false);
    });
    function leer(input, cb) {
      var f = input.files && input.files[0]; input.value = '';
      if (!f) return;
      if (f.size > 50000) { say('Archivo demasiado grande.'); return; }
      var rd = new FileReader();
      rd.onload = function () {
        var bytes = new Uint8Array(rd.result), bin = '';
        for (var i = 0; i < bytes.length; i++) bin += String.fromCharCode(bytes[i]);
        cb(btoa(bin), f.name);
      };
      rd.readAsArrayBuffer(f);
    }
    $('btnArcaElegir').addEventListener('click', function () { if (!this.disabled) $('eArcaFile').click(); });
    $('eArcaFile').addEventListener('change', function () {
      leer(this, function (b64, nom) {
        arcaPend = { accion: 'set', tipo: 'pfx', data: b64, nombre: nom };
        $('eArcaClave').value = ''; setEdit(true); $('eArcaClave').focus();
      });
    });
    $('btnArcaCrt').addEventListener('click', function () { if (!this.disabled) $('eArcaCrtFile').click(); });
    $('eArcaCrtFile').addEventListener('change', function () {
      leer(this, function (b64, nom) {
        arcaPend = { accion: 'set', tipo: 'crt', crt: b64, nombre: nom, key: '', keyNom: '' };
        $('eArcaClave').value = ''; setEdit(true);
      });
    });
    $('btnArcaKey').addEventListener('click', function () { if (!this.disabled) $('eArcaKeyFile').click(); });
    $('eArcaKeyFile').addEventListener('change', function () {
      leer(this, function (b64, nom) { arcaPend.key = b64; arcaPend.keyNom = nom; pintarArcaEstado(); });
    });
    $('btnArcaQuitar').addEventListener('click', function () {
      if (this.disabled) return;
      arcaPend = { accion: 'quitar' }; $('eArcaClave').value = ''; pintarArcaEstado();
    });
    $('btnGrabar').addEventListener('click', function () {
      if (this.disabled) return;
      if (arcaPend.accion === 'set' && arcaPend.tipo === 'crt' && !arcaPend.key) { say('Falta el .key'); return; }
      var btn = this; btn.disabled = true;
      var jobs = [];
      jobs.push(fetch(url('grabar_empresa'), {
        method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          id: r.id,
          values: {
            nombre: $('lcwNom').value, cuit: $('lcwCuit').value,
            servidor: $('lcwSrv').value, base: $('lcwBase').value, activa: $('lcwAct').value === '1'
          }
        })
      }).then(function (x) { return x.json(); }));
      if (arcaPend.accion !== 'keep') {
        var crt = arcaPend.tipo === 'crt';
        jobs.push(fetch(url('grabar_cert'), {
          method: 'POST', credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({
            id: r.id,
            values: {
              eArcaModo: $('eArcaModo').value, eArcaAccion: arcaPend.accion,
              eArcaPfx: crt ? '' : (arcaPend.data || ''),
              eArcaCrt: crt ? arcaPend.crt : '', eArcaKey: crt ? arcaPend.key : '',
              eArcaClave: $('eArcaClave').value
            }
          })
        }).then(function (x) { return x.json(); }));
      } else if ($('eArcaModo').value !== (a.modo || 'H')) {
        jobs.push(fetch(url('grabar_cert'), {
          method: 'POST', credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ id: r.id, values: { eArcaModo: $('eArcaModo').value, eArcaAccion: 'keep' } })
        }).then(function (x) { return x.json(); }));
      }
      Promise.all(jobs).then(function (ds) {
        for (var i = 0; i < ds.length; i++) if (!ds[i].ok) throw new Error(ds[i].error || 'Error al grabar');
        var row = ds[ds.length - 1].row || ds[0].row;
        rows = rows.map(function (x) { return x.id === row.id ? row : x; });
        say('Grabado.'); pintarDetalle(row);
      }).catch(function (e) { say(e.message || 'No se pudo grabar'); btn.disabled = false; });
    });
    function llamar(btn, ajax, txt, render) {
      var out = $('eArcaOut'), label = btn.textContent;
      btn.textContent = txt; out.hidden = false;
      out.innerHTML = '<p class="hint">Conectando con ARCA…</p>';
      fetch(url(ajax), {
        method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ id: r.id })
      }).then(function (x) { return x.json(); })
        .then(function (d) { out.innerHTML = d.ok ? render(d.r) : '<p class="bad">' + esc(d.error || 'Error') + '</p>'; })
        .catch(function () { out.innerHTML = '<p class="bad">No se pudo conectar.</p>'; })
        .then(function () { btn.textContent = label; });
    }
    function okS(v) { return '<span class="' + (v === 'OK' ? 'ok' : 'bad') + '">' + esc(v || '?') + '</span>'; }
    $('btnArcaProbar').addEventListener('click', function () {
      if (this.disabled) return;
      llamar(this, 'probar', 'Probando…', function (rr) {
        var s = rr.servidores || {};
        return '<p><strong>Conexión correcta</strong> · ' + (rr.modo === 'P' ? 'Producción' : 'Homologación')
          + ' · CUIT ' + esc(rr.cuit) + ' · hasta ' + esc(rr.accesoHasta) + '</p>'
          + '<p class="hint">App ' + okS(s.app) + ' · DB ' + okS(s.db) + ' · Auth ' + okS(s.auth) + '</p>';
      });
    });
    $('btnArcaEstado').addEventListener('click', function () {
      var btn = this; btn.disabled = true;
      fetch(url('arca_refresh'), {
        method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ id: r.id })
      }).then(function (x) { return x.json(); })
        .then(function (d) {
          if (!d.ok) throw new Error(d.error || 'Error');
          rows = rows.map(function (x) { return x.id === d.row.id ? d.row : x; });
          $('lcwChips').innerHTML = chip(d.arca.wsfe) + chip(d.arca.cert);
          say('Estados ARCA actualizados.');
        }).catch(function (e) { say(e.message); })
        .then(function () { btn.disabled = false; });
    });
    var btnSync = $('btnSyncDisco');
    if (btnSync) {
      btnSync.addEventListener('click', function () {
        var clave = window.prompt('Clave del .pfx en disco (' + (d.pfx || '') + '):', '');
        if (clave === null) return;
        var btn = this; btn.disabled = true;
        fetch(url('sync_disco'), {
          method: 'POST', credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ id: r.id, clave: clave })
        }).then(function (x) { return x.json(); })
          .then(function (d2) {
            if (!d2.ok) throw new Error(d2.error || 'Error');
            rows = rows.map(function (x) { return x.id === d2.row.id ? d2.row : x; });
            say(d2.msg || 'Sincronizado.'); pintarDetalle(d2.row);
          }).catch(function (e) { say(e.message); btn.disabled = false; });
      });
    }
    setEdit(false);
    history.replaceState(null, '', 'clientes_litoral_web.php?id=' + r.id);
  }
  function cargar(force) {
    $('lcwRefresh').disabled = true;
    $('lcwRes').className = 'res';
    $('lcwRes').textContent = force ? 'Consultando ARCA…' : 'Cargando clientes…';
    fetch(url('list', force ? 'force=1' : ''), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d.ok) throw new Error(d.error || 'Error');
        rows = d.rows || [];
        if (d.servicios) servicios = d.servicios;
        if (sel) {
          var r = rows.filter(function (x) { return String(x.id) === String(sel); })[0];
          if (r) pintarDetalle(r); else pintarListado();
        } else pintarListado();
      }).catch(function (e) {
        $('lcwRes').className = 'res is-err';
        $('lcwRes').textContent = e.message;
        $('lcwList').innerHTML = '<div class="empty"><strong>Error</strong><br>' + esc(e.message) + '</div>';
      }).then(function () { $('lcwRefresh').disabled = false; });
  }
  $('lcwRefresh').addEventListener('click', function () { cargar(true); });
  $('lcwVolver').addEventListener('click', function () {
    sel = ''; history.replaceState(null, '', 'clientes_litoral_web.php'); pintarListado();
  });
  cargar(false);
})();
</script>
<?php menu_sistema_tab_script(true); ?>
</body>
</html>
