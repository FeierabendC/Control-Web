<?php
/**
 * Control Facturas del día (FC / FC1).
 * Completeness + dupes + totales (>0,01) + fecha corrida / saltos de numeración (violeta). No stock. ARCA online = botón "Consultar ARCA" (?format=json&arca=NroId).
 * Motor: control_facturas_motor.php
 */
date_default_timezone_set('America/Argentina/Buenos_Aires');
@set_time_limit(180);

require_once __DIR__ . '/menu_sistema_auth.inc.php';
require_once __DIR__ . '/control_facturas_motor.php';

$esJson = isset($_GET['format']) && strtolower((string)$_GET['format']) === 'json';
menu_sistema_require('control_fc', $esJson);
$puedeAjustar = strtoupper(trim((string)($_SESSION['menu_sistema_user'] ?? ''))) === 'CESAR';

if (isset($_GET['pdf'])) {
    $q = control_facturas_pdo()->prepare("SELECT RTRIM(Tipo) t, RTRIM(ISNULL(Letra,'')) l, RTRIM(Pto) p, RTRIM(Num) n FROM AACabFac WHERE NroId = ?");
    $q->execute([(int)$_GET['pdf']]);
    $f = $q->fetch(PDO::FETCH_ASSOC);
    $nombre = $f ? $f['t'] . $f['l'] . str_pad($f['p'], 4, '0', STR_PAD_LEFT) . str_pad($f['n'], 8, '0', STR_PAD_LEFT) . '.PDF' : '';
    $ruta = null;
    if ($nombre !== '' && preg_match('/^[A-Z0-9]+\.PDF$/', $nombre)) {
        foreach (['D:\\DATOSSQL\\Reportes\\BSRL\\Facturas', 'D:\\DatosSQL111\\Reportes\\BSRL\\Facturas'] as $dir) {
            if (is_file($dir . '\\' . $nombre)) {
                $ruta = $dir . '\\' . $nombre;
                break;
            }
        }
    }
    if ($ruta === null) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo $nombre !== '' ? "No está el PDF $nombre en la carpeta de facturas" : 'Factura inexistente';
        exit;
    }
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . $nombre . '"');
    header('Content-Length: ' . filesize($ruta));
    header('X-Content-Type-Options: nosniff');
    readfile($ruta);
    exit;
}

if ($esJson) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if (isset($_GET['ajustar'])) {
        if (!$puedeAjustar || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'Solo CESAR puede ajustar'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        try {
            $payload = control_facturas_ajustar((int)$_GET['ajustar'], 'CESAR', empty($_GET['ver']));
        } catch (Throwable $e) {
            $payload = ['ok' => false, 'error' => $e->getMessage()];
        }
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }
    if (isset($_GET['arca'])) {
        try {
            $payload = control_facturas_arca((int)$_GET['arca']);
        } catch (Throwable $e) {
            $payload = ['ok' => false, 'error' => $e->getMessage()];
        }
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }
    try {
        $payload = control_facturas_payload();
    } catch (Throwable $e) {
        $payload = [
            'ok' => false,
            'error' => $e->getMessage(),
            'generated_at' => date('Y-m-d H:i:s'),
            'fecha' => date('Y-m-d'),
            'counts' => ['todos' => 0, 'completos' => 0, 'desfase' => 0, 'fecha' => 0, 'incompletos' => 0],
            'items' => [],
        ];
    }
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

header('Content-Type: text/html; charset=utf-8');

function cf_h($s)
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$fechaTxt = control_facturas_fecha_larga(new DateTimeImmutable('now'));
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Control facturas del día</title>
<style>
  :root{
    --bg:#111827; --panel:#0f172a; --card:#1f2937; --card2:#273347;
    --txt:#ffffff; --txt2:#e5e7eb; --txt3:#9ca3af; --txt4:#6b7280;
    --ok:#34d399; --okbar:#059669; --warn:#fbbf24; --warnbar:#d97706;
    --bad:#f87171; --badbar:#dc2626; --fec:#c4b5fd; --fecbar:#7c3aed;
    --chip:#1e293b; --chipon:#334155;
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
  .chips{display:flex;gap:10px;flex-wrap:wrap;margin-top:10px}
  .chip{background:var(--chip);color:#94a3b8;border:0;border-radius:8px;padding:8px 14px;
        font-weight:700;font-size:12.5px;cursor:pointer;min-width:120px;text-align:center}
  .chip .n{font-weight:800;margin-left:6px}
  .chip.on{background:var(--chipon)}
  .chip[data-f="todos"].on{color:#e5e7eb}
  .chip[data-f="completos"].on{color:var(--ok)}
  .chip[data-f="desfase"].on{color:var(--warn)}
  .chip[data-f="incompletos"].on{color:var(--bad)}
  .chip[data-f="fecha"].on{color:var(--fec)}
  .sub{color:#d1d5db;font-size:12px;margin-top:8px}
  main{padding:16px;display:grid;gap:14px;
       grid-template-columns:repeat(auto-fill,minmax(300px,1fr))}
  .card{background:var(--card);border-radius:14px;padding:12px 14px 12px 18px;position:relative;
        overflow:hidden;cursor:pointer;border:1px solid rgba(255,255,255,.04)}
  .card:hover{background:var(--card2)}
  .card .bar{position:absolute;left:0;top:0;bottom:0;width:6px}
  .card.ok .bar{background:var(--okbar)}
  .card.desfase .bar{background:var(--warnbar)}
  .card.incompleto .bar{background:var(--badbar)}
  .card.fecha .bar{background:var(--fecbar)}
  .card.fecha .estado{color:var(--fec)}
  .card .row1{display:flex;gap:8px;align-items:center}
  .card .tipo{font-size:11px;font-weight:700;color:var(--txt3);text-transform:uppercase;
              letter-spacing:.3px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
  .card .estado{margin-left:auto;font-size:11.5px;font-weight:800;white-space:nowrap}
  .card.ok .estado{color:var(--ok)}
  .card.desfase .estado{color:var(--warn)}
  .card.incompleto .estado{color:var(--bad)}
  .card.anulada .bar{background:#64748b}
  .card.anulada .estado{color:#cbd5e1}
  .card.anulada .comp{text-decoration:line-through;text-decoration-color:#64748b}
  .card .comp{font-size:16px;font-weight:700;margin-top:3px}
  .card .art{font-size:12.5px;color:var(--txt2);margin-top:3px;overflow:hidden;
             text-overflow:ellipsis;white-space:nowrap}
  .card .serie{font-size:11.5px;color:#d1d5db;margin-top:3px}
  .card .meta{font-size:11.5px;color:var(--txt3);margin-top:3px}
  .card .am{margin-top:6px;display:inline-block;font-size:11.5px;font-weight:800;border-radius:6px;padding:3px 8px;letter-spacing:.2px}
  .am.ok{background:#064e3b;color:#a7f3d0} .am.alerta{background:#991b1b;color:#fff} .am.espera{background:#78350f;color:#fde68a}
  .card.am-alerta{outline:2px solid #dc2626;outline-offset:-2px}
  .chip[data-f="am"].on{color:#fcd34d}
  .amdet .amtit{font-size:12px;font-weight:800;letter-spacing:.4px}
  .amdet.ok .amtit{color:var(--ok)} .amdet.alerta .amtit{color:#fca5a5} .amdet.espera .amtit{color:var(--warn)}
  .amdet .amav{color:#fecaca;font-size:12.5px;font-weight:700;margin-top:6px}
  .amdet .amnota{color:#fde68a;font-size:12px;margin-top:6px}
  .amdet td small{color:var(--txt4);display:block;font-size:11px}
  .amdet .tg{display:inline-block;background:#991b1b;color:#fff;border-radius:5px;padding:0 5px;font-size:10px;font-weight:800;margin-left:4px}
  .vacio{grid-column:1/-1;color:var(--txt3);padding:30px 6px;text-align:center}
  dialog#det{border:0;border-radius:14px;background:var(--panel);color:var(--txt);
             width:min(560px,94vw);padding:0}
  dialog#det::backdrop{background:rgba(0,0,0,.6)}
  .dwrap{padding:18px 20px 16px}
  .dtit{font-size:12.5px;font-weight:800;letter-spacing:.4px}
  .dtit.ok{color:var(--ok)} .dtit.desfase{color:var(--warn)} .dtit.incompleto{color:var(--bad)} .dtit.fecha{color:var(--fec)}
  .dcomp{font-size:20px;font-weight:700;margin-top:4px}
  .dart{color:var(--txt2);font-size:13px;margin-top:6px;white-space:pre-line}
  table.dt{width:100%;border-collapse:collapse;margin-top:14px;font-size:12.5px}
  table.dt td{padding:5px 6px;vertical-align:top;border-top:1px solid rgba(255,255,255,.06)}
  table.dt td.lv{width:74px;font-weight:800;white-space:nowrap}
  td.lv.n0{color:var(--ok)} td.lv.n1{color:var(--warn)} td.lv.n2{color:var(--bad)} td.lv.n3{color:var(--fec)}
  table.dt td.tb{color:var(--txt2)}
  table.dt td.tb b{color:#fff;font-weight:700}
  .arca{margin-top:14px;border-top:1px solid rgba(255,255,255,.08);padding-top:12px}
  .arca .atit{font-size:12px;font-weight:800;letter-spacing:.4px;color:#93c5fd}
  .arca .atit.ok{color:var(--ok)} .arca .atit.bad{color:var(--bad)}
  .arca table{width:100%;border-collapse:collapse;margin-top:8px;font-size:12.5px}
  .arca th{text-align:left;color:var(--txt4);font-size:10.5px;text-transform:uppercase;padding:4px 6px}
  .arca td{padding:5px 6px;border-top:1px solid rgba(255,255,255,.06)}
  .arca td.m{text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap}
  .arca tr.dif td{color:#fca5a5;font-weight:700}
  .arca .aerr{color:#fca5a5;font-size:12px;margin-top:6px}
  .arca .ameta{color:var(--txt4);font-size:11px;margin-top:6px}
  .dclose{margin-top:14px;text-align:right;display:flex;justify-content:flex-end;gap:8px}
  .dclose button.prim{background:#0a5aa8;color:#fff}
  .dclose button.warn{background:var(--warnbar);color:#fff}
  .dclose button:disabled{opacity:.6;cursor:wait}
  .dclose button{background:var(--chipon);color:var(--txt2);border:0;border-radius:8px;
                 padding:8px 16px;font-weight:700;cursor:pointer}
  @media (max-width:520px){
    main{grid-template-columns:1fr;padding:12px}
    .chip{flex:1 1 44%;min-width:0}
    .tick{margin-left:0;width:100%}
  }
</style>
<?php menu_sistema_tab_script(true); ?>
</head>
<body>
<header class="top">
  <div class="titlerow">
    <h1>Control facturas</h1>
    <span class="fecha" id="fecha"><?= cf_h($fechaTxt) ?></span>
    <a class="back" href="menu_sistema.php">← Menú</a>
    <span class="tick" id="tick">leyendo…</span>
  </div>
  <div class="err" id="err"></div>
  <div class="chips">
    <button class="chip on" data-f="todos">Todos<span class="n" id="c-todos">0</span></button>
    <button class="chip" data-f="completos">Completos<span class="n" id="c-completos">0</span></button>
    <button class="chip" data-f="desfase">Ajustar<span class="n" id="c-desfase">0</span></button>
    <button class="chip" data-f="fecha">Fecha / salto<span class="n" id="c-fecha">0</span></button>
    <button class="chip" data-f="incompletos">Incompletos<span class="n" id="c-incompletos">0</span></button>
    <button class="chip" data-f="am">Ahora Misiones<span class="n" id="c-am">0</span></button>
  </div>
  <div class="sub" id="sub">FC / FC1 del día (+ grabadas con fecha corrida, últimos 15 días) · sin stock · CAE offline</div>
</header>

<main id="board"></main>
<dialog id="det"><div class="dwrap" id="detBody"></div></dialog>

<script>
(function () {
  var filtro = 'todos';
  var items = [];
  var leyendo = false;
  var board = document.getElementById('board');
  var dlg = document.getElementById('det');
  var puedeAjustar = <?= $puedeAjustar ? 'true' : 'false' ?>;
  var abiertoId = null;
  var resultados = {};

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];
    });
  }
  function money(v) {
    var n = Number(v || 0);
    return n.toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  }
  function estadoTxt(e) {
    return e === 'ok' ? 'OK' : e === 'desfase' ? 'AJUSTAR' : e === 'fecha' ? 'REVISAR FECHA' : 'INCOMPLETO';
  }
  function visible(it) {
    if (filtro === 'todos') return true;
    if (filtro === 'am') return !!it.am;
    if (filtro === 'completos') return it.estado === 'ok';
    if (filtro === 'desfase') return it.estado === 'desfase';
    if (filtro === 'fecha') return it.estado === 'fecha';
    return it.estado === 'incompleto';
  }
  function tieneNivel(it, n) {
    var t = it.tablas || [];
    for (var j = 0; j < t.length; j++) if (t[j].nivel === n) return true;
    return false;
  }

  function amHtml(it) {
    var a = it.am;
    if (!a) return '';
    var avisos = (a.avisos || []).map(function (x) { return '<div class="amav">⚠ ' + esc(x) + '</div>'; }).join('');
    var notas = (a.notas || []).map(function (x) { return '<div class="amnota">ℹ ' + esc(x) + '</div>'; }).join('');
    var filas = '';
    (a.ncs || []).forEach(function (n) {
      var tags = (n.obs || []).map(function (o) { return '<span class="tg">' + esc(o) + '</span>'; }).join('');
      filas += '<tr class="' + ((n.obs || []).length ? 'dif' : '') + '"><td>' + esc(n.nombre) + tags +
               '<small>' + esc(n.fecha || '') + (n.cve_id ? ' · cve_ID ' + n.cve_id : '') + '</small></td>' +
               '<td>' + (n.cae ? esc(n.cae) : '<b>SIN CAE</b>') + '</td>' +
               '<td class="m">$ ' + money(n.imp) + '</td>' +
               '<td class="m">' + String(n.pct).replace('.', ',') + '%</td></tr>';
    });
    var tabla = filas
      ? '<table><thead><tr><th>NC asociada</th><th>CAE</th><th style="text-align:right">Importe</th><th style="text-align:right">% FC</th></tr></thead><tbody>' + filas + '</tbody></table>'
      : '';
    return '<div class="arca amdet ' + esc(a.nivel) + '">' +
      '<div class="amtit">AHORA MISIONES · ' + esc(a.titulo) + '</div>' + avisos + notas + tabla +
      '<div class="ameta">FC: ' + (a.fc_cae ? 'CAE ' + esc(a.fc_cae) : 'SIN CAE') +
      (a.ncs && a.ncs.length ? ' · NC total $ ' + money(a.total_nc) : '') + '</div></div>';
  }

  function pintar() {
    var html = '';
    var vistos = 0;
    var amTot = 0, amAlerta = 0;
    for (var q = 0; q < items.length; q++) {
      if (items[q].am) { amTot++; if (items[q].am.nivel === 'alerta') amAlerta++; }
    }
    document.getElementById('c-am').textContent = ' ' + amTot + (amAlerta ? ' (⚠ ' + amAlerta + ')' : '');
    for (var i = 0; i < items.length; i++) {
      var it = items[i];
      if (!visible(it)) continue;
      vistos++;
      var cli = (it.cliente || '') + (it.razon ? (' · ' + it.razon) : '');
      var extra = (it.origen ? ('origen ' + it.origen + ' · ') : '') +
                  (it.cae ? ('CAE ' + it.cae + ' · ') : '') +
                  (it.hora || '');
      html += '<div class="card ' + it.estado + (it.anulada ? ' anulada' : '') + (it.am && it.am.nivel === 'alerta' ? ' am-alerta' : '') + '" data-i="' + i + '">' +
              '<div class="bar"></div>' +
              '<div class="row1"><div class="tipo">' + esc(it.tipo_nombre || it.tipo) + '</div>' +
              '<div class="estado">' + (it.anulada && it.estado === 'ok' ? 'ANULADA' : estadoTxt(it.estado)) + '</div></div>' +
              '<div class="comp">' + esc(it.comprobante) + '</div>' +
              (it.am ? '<div class="am ' + esc(it.am.nivel) + '">AHORA MISIONES · ' + esc(it.am.titulo) + '</div>' : '') +
              '<div class="art">' + esc(cli) + '</div>' +
              '<div class="serie">$ ' + money(it.total) + '</div>' +
              '<div class="meta">' + esc(extra) + '</div></div>';
    }
    if (!vistos) html = '<div class="vacio">Sin facturas del día para mostrar.</div>';
    board.innerHTML = html;
    var nombre = filtro === 'completos' ? 'completos'
               : filtro === 'desfase' ? 'ajustar'
               : filtro === 'fecha' ? 'fecha / salto'
               : filtro === 'incompletos' ? 'incompletos'
               : filtro === 'am' ? 'Ahora Misiones' : 'todos';
    document.getElementById('sub').textContent =
      'Mostrando ' + nombre + '  ·  ' + vistos + ' factura(s)';
  }

  function contar(c) {
    document.getElementById('c-todos').textContent = ' ' + (c.todos || 0);
    document.getElementById('c-completos').textContent = ' ' + (c.completos || 0);
    document.getElementById('c-desfase').textContent = ' ' + (c.desfase || 0);
    document.getElementById('c-fecha').textContent = ' ' + (c.fecha || 0);
    document.getElementById('c-incompletos').textContent = ' ' + (c.incompletos || 0);
  }

  function abrir(it) {
    var tit = it.anulada ? (it.estado === 'ok' ? 'FACTURA ANULADA' : 'ANULADA · REVISAR CabVenta')
            : it.estado === 'ok' ? 'FACTURA OK'
            : it.estado === 'desfase' ? 'AJUSTAR · CabVenta / DetIvaVta'
            : it.estado === 'fecha' ? 'REVISAR FECHA / NUMERACIÓN · comparar con ARCA'
            : 'INCOMPLETO';
    var filas = '';
    var tablas = it.tablas || [];
    for (var j = 0; j < tablas.length; j++) {
      var t = tablas[j];
      var et = t.et || (t.nivel === 0 ? 'OK' : t.nivel === 1 ? 'AJUSTAR' : t.nivel === 3 ? 'FECHA' : 'FALTA');
      var det = String(t.detalle || '');
      if (t.nivel === 0 && det.indexOf('Descuento ') === 0) {
        et = 'DESCUENTO';
      }
      filas += '<tr><td class="lv n' + t.nivel + '">' + et + '</td>' +
               '<td class="tb"><b>' + esc(t.tabla) + '</b>  ·  ' + esc(t.detalle) + '</td></tr>';
    }
    var head = esc(it.cliente || '') + (it.razon ? ('\n' + esc(it.razon)) : '') +
               '\n$ ' + money(it.total) +
               (it.cae ? ('\nCAE ' + esc(it.cae)) : '') +
               (it.origen ? ('\nOrigen ' + esc(it.origen)) : '');
    document.getElementById('detBody').innerHTML =
      '<div class="dtit ' + it.estado + '">' + tit + '</div>' +
      '<div class="dcomp">' + esc(it.comprobante) + '</div>' +
      '<div class="dart">' + head + '</div>' +
      amHtml(it) +
      '<table class="dt">' + filas + '</table>' +
      '<div class="meta" style="color:#9ca3af;font-size:11.5px;margin-top:10px">' +
        esc(it.fecha || '') + (it.cve_id ? (' · cve_ID ' + it.cve_id) : '') +
        (it.nro_id ? (' · NroId ' + it.nro_id) : '') +
      '</div>' +
      (resultados[it.nro_id] ? '<div class="arca" id="ajusteBox">' + resultados[it.nro_id] + '</div>' : '') +
      '<div class="arca" id="arcaBox" style="display:none"></div>' +
      '<div class="dclose">' +
        (puedeAjustar && tieneNivel(it, 1) && !tieneNivel(it, 2) && !it.anulada ? '<button type="button" class="warn" id="detAjustar">Ver ajuste</button>' : '') +
        (it.tipo !== 'FC1' && it.nro_id ? '<button type="button" id="detPdf">Ver factura</button>' : '') +
        (esElectronica(it) ? '<button type="button" class="prim" id="detArca">Consultar ARCA</button>' : '') +
        '<button type="button" id="detCerrar">Cerrar</button></div>';
    document.getElementById('detCerrar').onclick = function () { dlg.close(); };
    var bA = document.getElementById('detArca');
    if (bA) bA.onclick = function () { consultarArca(it, bA); };
    var bP = document.getElementById('detPdf');
    if (bP) bP.onclick = function () { window.open('control_facturas.php?pdf=' + encodeURIComponent(it.nro_id), '_blank'); };
    var bJ = document.getElementById('detAjustar');
    if (bJ) bJ.onclick = function () { verAjuste(it, bJ); };
    abiertoId = it.nro_id;
    if (!dlg.open) {
      if (typeof dlg.showModal === 'function') dlg.showModal();
      else dlg.setAttribute('open', 'open');
    }
  }

  function reabrir() {
    if (!dlg.open || !abiertoId) return;
    for (var i = 0; i < items.length; i++) {
      if (items[i].nro_id === abiertoId) { abrir(items[i]); return; }
    }
  }

  function esElectronica(it) {
    return it.tipo === 'FC' && parseInt(it.pto, 10) === 3;
  }

  function verAjuste(it, btn) {
    var origen = esElectronica(it) ? 'ARCA' : 'la cabecera';
    var box = document.getElementById('arcaBox');
    box.style.display = '';
    box.innerHTML = '<div class="atit">AJUSTE · revisando…</div>' +
      '<div class="ameta" style="color:#e5e7eb;font-size:12.5px">⏳ Consultando ' + esc(origen) + ' (no se graba nada)</div>';
    btn.disabled = true;
    fetch('control_facturas.php?format=json&ver=1&ajustar=' + encodeURIComponent(it.nro_id),
          { method: 'POST', cache: 'no-store', credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        btn.disabled = false;
        var ref = d && d.referencia;
        var refHtml = ref
          ? '<table><thead><tr><th>Referencia (' + esc(ref.fuente) + ')</th><th style="text-align:right">Importe</th></tr></thead><tbody>' +
            '<tr><td>Neto</td><td class="m">$ ' + money(ref.neto) + '</td></tr>' +
            '<tr><td>IVA</td><td class="m">$ ' + money(ref.iva) + '</td></tr>' +
            ((ref.alicuotas || []).length > 1 ? ref.alicuotas.map(function (al) {
              return '<tr><td>&nbsp;&nbsp;' + String(al.tasa).replace('.', ',') + '% · base / IVA</td><td class="m">$ ' +
                money(al.neto) + ' / $ ' + money(al.iva) + '</td></tr>';
            }).join('') : '') +
            (ref.dgr ? '<tr><td>DGR</td><td class="m">$ ' + money(ref.dgr) + '</td></tr>' : '') +
            '<tr><td>Total</td><td class="m">$ ' + money(ref.total) + '</td></tr></tbody></table>' +
            '<div class="ameta">' + esc(ref.nota) + '</div>'
          : '';
        if (!d || !d.ok) {
          box.innerHTML = '<div class="atit bad">AJUSTE · NO SE PUEDE</div><div class="aerr">' +
            esc(d && d.error ? d.error : 'sin respuesta') + '</div>' + refHtml;
          return;
        }
        var plan = d.plan || [];
        if (!plan.length) {
          box.innerHTML = '<div class="atit ok">AJUSTE · NO HAY NADA PARA CAMBIAR</div>' + refHtml;
          return;
        }
        var filas = '';
        plan.forEach(function (p) {
          var nom = p.tabla + ' ' + String(p.tasa).replace('.', ',') + '%' + (p.reng ? ' reng. ' + p.reng : '');
          filas += '<tr><td>' + esc(nom) + ' · neto</td><td class="m">$ ' + money(p.neto_antes) + '</td><td class="m">$ ' + money(p.neto_despues) + '</td></tr>' +
                   '<tr><td>' + esc(nom) + ' · IVA</td><td class="m">$ ' + money(p.iva_antes) + '</td><td class="m">$ ' + money(p.iva_despues) + '</td></tr>';
        });
        box.innerHTML = '<div class="atit">AJUSTE · VISTA PREVIA (todavía no se grabó)</div>' + refHtml +
          '<table><thead><tr><th>Cambio</th><th style="text-align:right">Hoy</th><th style="text-align:right">Queda</th></tr></thead><tbody>' +
          filas + '</tbody></table>' +
          '<div class="dclose" style="margin-top:10px"><button type="button" class="warn" id="detConfirmar">Confirmar ajuste</button></div>';
        btn.style.display = 'none';
        var bc = document.getElementById('detConfirmar');
        bc.onclick = function () { ajustar(it, bc); };
      })
      .catch(function (e) {
        btn.disabled = false;
        box.innerHTML = '<div class="atit bad">AJUSTE · ERROR</div><div class="aerr">' + esc(String(e)) + '</div>';
      });
  }

  function ajustar(it, btn) {
    var origen = esElectronica(it) ? 'ARCA' : 'la cabecera';
    var box = document.getElementById('arcaBox');
    box.style.display = '';
    box.innerHTML = '<div class="atit">AJUSTE · en curso…</div>' +
      '<div class="ameta" style="color:#e5e7eb;font-size:12.5px">⏳ Consultando ' + esc(origen) + ' y grabando ItemVta / DetIvaVta</div>';
    btn.disabled = true;
    fetch('control_facturas.php?format=json&ajustar=' + encodeURIComponent(it.nro_id),
          { method: 'POST', cache: 'no-store', credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d || !d.ok) {
          btn.disabled = false;
          box.innerHTML = '<div class="atit bad">AJUSTE · NO SE HIZO</div><div class="aerr">' + esc(d && d.error ? d.error : 'sin respuesta') + '</div>';
          return;
        }
        var lis = (d.cambios || []).map(function (c) { return '<div>✓ ' + esc(c) + '</div>'; }).join('');
        resultados[it.nro_id] = '<div class="atit ok">AJUSTE · ' + esc(d.mensaje || 'listo') + '</div>' +
          '<div class="ameta" style="color:#e5e7eb;font-size:12.5px">' + lis + '</div>';
        box.innerHTML = resultados[it.nro_id] +
          '<div class="ameta" style="color:#e5e7eb;font-size:12.5px">⏳ Actualizando el tablero…</div>';
        btn.remove();
        refrescar(true);
      })
      .catch(function (e) {
        btn.disabled = false;
        box.innerHTML = '<div class="atit bad">AJUSTE · ERROR</div><div class="aerr">' + esc(String(e)) + '</div>';
      });
  }

  function consultarArca(it, btn) {
    var box = document.getElementById('arcaBox');
    box.style.display = '';
    box.innerHTML = '<div class="atit">ARCA · consultando…</div>';
    btn.disabled = true;
    fetch('control_facturas.php?format=json&arca=' + encodeURIComponent(it.nro_id), { cache: 'no-store', credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        btn.disabled = false;
        if (!d || !d.ok) {
          box.innerHTML = '<div class="atit bad">ARCA · ERROR</div><div class="aerr">' + esc(d && d.error ? d.error : 'sin respuesta') + '</div>';
          return;
        }
        if (!d.encontrado) {
          box.innerHTML = '<div class="atit bad">ARCA · NO ENCONTRADA</div><div class="aerr">' + esc(d.error || 'ARCA no tiene este comprobante') + '</div>';
          return;
        }
        var filas = '';
        (d.filas || []).forEach(function (f) {
          var n = f.tipo === 'importe' ? (f.nuestro === null ? '—' : '$ ' + money(f.nuestro)) : esc(f.nuestro || '—');
          var a = f.tipo === 'importe' ? '$ ' + money(f.arca) : esc(f.arca || '—');
          filas += '<tr class="' + (f.ok ? '' : 'dif') + '"><td>' + (f.ok ? '✓ ' : '✗ ') + esc(f.campo) +
            '</td><td class="m">' + n + '</td><td class="m">' + a + '</td></tr>';
        });
        box.innerHTML =
          '<div class="atit ' + (d.coincide ? 'ok' : 'bad') + '">ARCA · ' + (d.coincide ? 'COINCIDE' : 'HAY DIFERENCIAS') + '</div>' +
          '<table><thead><tr><th>Dato</th><th style="text-align:right">Nuestro</th><th style="text-align:right">ARCA</th></tr></thead><tbody>' +
          filas + '</tbody></table>' +
          '<div class="ameta">Resultado ARCA ' + esc(d.resultado || '') + (d.cae_vto ? ' · vto CAE ' + esc(d.cae_vto) : '') +
          ' · consultado ' + esc(d.consultado || '') + '</div>';
      })
      .catch(function (e) {
        btn.disabled = false;
        box.innerHTML = '<div class="atit bad">ARCA · ERROR</div><div class="aerr">' + esc(String(e)) + '</div>';
      });
  }

  board.addEventListener('click', function (ev) {
    var c = ev.target.closest ? ev.target.closest('.card') : null;
    if (!c) return;
    var it = items[Number(c.getAttribute('data-i'))];
    if (it) abrir(it);
  });
  dlg.addEventListener('click', function (ev) { if (ev.target === dlg) dlg.close(); });
  dlg.addEventListener('close', function () { abiertoId = null; });

  var chips = document.querySelectorAll('.chip');
  for (var k = 0; k < chips.length; k++) {
    chips[k].addEventListener('click', function () {
      filtro = this.getAttribute('data-f');
      for (var x = 0; x < chips.length; x++) chips[x].classList.remove('on');
      this.classList.add('on');
      pintar();
    });
  }

  function hhmmss() {
    var d = new Date();
    function p(n) { return (n < 10 ? '0' : '') + n; }
    return p(d.getHours()) + ':' + p(d.getMinutes()) + ':' + p(d.getSeconds());
  }

  function refrescar(forzar) {
    if (leyendo && !forzar) return;
    leyendo = true;
    document.getElementById('tick').textContent = 'leyendo…';
    fetch('control_facturas.php?format=json', { cache: 'no-store', credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        leyendo = false;
        if (!d || !d.ok) {
          document.getElementById('err').textContent = (d && d.error) ? d.error : 'error leyendo la base';
          document.getElementById('tick').textContent = 'error  ' + hhmmss();
          return;
        }
        document.getElementById('err').textContent = '';
        items = d.items || [];
        contar(d.counts || {});
        if (d.fecha_txt) document.getElementById('fecha').textContent = d.fecha_txt;
        pintar();
        if (forzar) reabrir();
        document.getElementById('tick').textContent = 'última lectura  ' + hhmmss();
      })
      .catch(function (e) {
        leyendo = false;
        document.getElementById('err').textContent = String(e);
        document.getElementById('tick').textContent = 'error  ' + hhmmss();
      });
  }

  refrescar();
  setInterval(refrescar, 15000);
})();
</script>
</body>
</html>
