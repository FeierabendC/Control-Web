<?php
/**
 * Estado de Cuentas Corrientes / Composición de Saldos (acreedoras — proveedores).
 * Bejerman SBDABSRL · CabCompra + RelCompCpr. Solo lectura.
 *
 * ?format=json → datos
 * ?csv=1 → Excel
 */
date_default_timezone_set('America/Argentina/Buenos_Aires');
@set_time_limit(180);

require_once __DIR__ . '/menu_sistema_auth.inc.php';
require_once __DIR__ . '/ctacte_proveedores_motor.php';

$esJson = isset($_GET['format']) && strtolower((string)$_GET['format']) === 'json';
$esCsv = isset($_GET['csv']);
$esSuggest = isset($_GET['suggest']);
$esResolve = isset($_GET['resolve']);
menu_sistema_require('ctacte_prov', $esJson || $esCsv || $esSuggest || $esResolve);

if ($esSuggest) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    try {
        $items = ctcp_buscar_prov(ctcp_pdo(), (string)($_GET['q'] ?? ''));
        echo json_encode(['ok' => true, 'items' => $items], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'items' => [], 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

if ($esResolve) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    try {
        $item = ctcp_prov_por_cod(ctcp_pdo(), (string)($_GET['cod'] ?? $_GET['q'] ?? ''));
        echo json_encode(['ok' => (bool)$item, 'item' => $item], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'item' => null, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

if ($esCsv) {
    try {
        $f = ctcp_filtros($_GET);
        $data = ctcp_consultar(ctcp_pdo(), $f);
    } catch (Throwable $e) {
        http_response_code(400);
        header('Content-Type: text/plain; charset=utf-8');
        echo $e->getMessage();
        exit;
    }
    require_once __DIR__ . '/xlsx_simple.inc.php';
    $fAr = static function ($s) {
        if (!$s) {
            return '';
        }
        return substr($s, 8, 2) . '/' . substr($s, 5, 2) . '/' . substr($s, 0, 4);
    };
    $titulo = ($f['tipo'] === 'estado' ? 'Estado de cuenta acreedora' : 'Composición de saldos acreedora')
        . ($f['tipo'] === 'composicion' ? ' — ' . ($f['modo'] === 'cierre' ? 'Saldo al cierre' : 'Saldo actual') : '')
        . ($f['todos'] ? ' — Todos' : (' — Prov ' . $f['pro']))
        . ($f['desde'] || $f['hasta']
            ? ' · emisión ' . ($f['desde'] ? $fAr($f['desde']) : '…') . ' a ' . ($f['hasta'] ? $fAr($f['hasta']) : '…')
            : ' · todas las fechas');

    if ($f['tipo'] === 'estado') {
        $filas = [];
        foreach ($data['proveedores'] as $p) {
            if ($p['filas'] || abs((float)$p['saldo_ant']) > 0.01) {
                $filas[] = [$p['pro'], $p['raz'], '', 'Saldo anterior', '', '', '', (float)$p['saldo_ant']];
            }
            foreach ($p['filas'] as $r) {
                $filas[] = [
                    $p['pro'], $p['raz'], $r['fecha'], $r['comp'], $r['vto'],
                    $r['debe'] ?: null, $r['haber'] ?: null, $r['saldo'],
                ];
            }
            $filas[] = [$p['pro'], $p['raz'], '', 'Total proveedor', '', $p['tot_debe'], $p['tot_haber'], $p['saldo']];
        }
        $bin = xlsx_generar([[
            'nombre' => 'Estado',
            'titulo' => $titulo,
            'activa' => true,
            'cols' => [
                ['Código', 'texto', 10], ['Proveedor', 'texto', 36], ['Fecha', 'fecha', 12],
                ['Comprobante', 'texto', 22], ['Vto', 'fecha', 12],
                ['Debe', 'money', 14], ['Haber', 'money', 14], ['Saldo', 'money', 14],
            ],
            'filas' => $filas,
            'totales' => [5 => true, 6 => true],
        ]]);
        $nom = 'EstadoCtaProv_' . ($f['pro'] ?: 'TODOS') . '_' . date('Ymd') . '.xlsx';
    } else {
        $filas = [];
        foreach ($data['proveedores'] as $p) {
            foreach ($p['filas'] as $r) {
                $filas[] = [
                    $p['pro'], $p['raz'], $r['fecha'], $r['comp'], $r['vto'],
                    $r['contab'] ?? null, $r['cond'] ?? '', $r['orig'], $r['saldo'], $r['mora'],
                ];
            }
            $filas[] = [$p['pro'], $p['raz'], '', 'Total proveedor', '', '', '', null, $p['total'], null];
        }
        $bin = xlsx_generar([[
            'nombre' => 'Composicion',
            'titulo' => $titulo . ' · corte ' . $fAr($data['corte']),
            'activa' => true,
            'cols' => [
                ['Código', 'texto', 10], ['Proveedor', 'texto', 36], ['Fecha', 'fecha', 12],
                ['Comprobante', 'texto', 22], ['Vto', 'fecha', 12], ['Contab.', 'fecha', 12],
                ['Condición', 'texto', 28], ['Importe orig.', 'money', 14], ['Saldo', 'money', 14], ['Mora', 'entero', 8],
            ],
            'filas' => $filas,
            'totales' => [8 => true],
        ]]);
        $nom = 'ComposicionProv_' . ($f['modo'] === 'cierre' ? 'cierre' : 'actual') . '_'
            . ($f['pro'] ?: 'TODOS') . '_' . date('Ymd') . '.xlsx';
    }
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $nom . '"');
    header('Content-Length: ' . strlen($bin));
    echo $bin;
    exit;
}

if ($esJson) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    try {
        $f = ctcp_filtros($_GET);
        if (isset($_GET['lista'])) {
            $payload = ctcp_lista_revisar(ctcp_pdo(), $f) + ['generado' => date('H:i:s')];
        } else {
            $payload = ['ok' => true] + ctcp_consultar(ctcp_pdo(), $f) + ['generado' => date('H:i:s')];
        }
    } catch (Throwable $e) {
        $payload = ['ok' => false, 'error' => $e->getMessage()];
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
<title>CtaCte proveedores — Estado / Composición</title>
<style>
  :root{
    --bg:#e8eef5; --ink:#16324a; --muted:#5b6f82; --card:#ffffff; --line:#d7e2ec;
    --accent:#0d74d1; --accent2:#0a5aa8; --chip:#e8f1fa; --chipon:#0d74d1;
  }
  *{box-sizing:border-box}
  body{margin:0;background:var(--bg);color:var(--ink);font-family:"Segoe UI",system-ui,sans-serif;font-size:14px;min-height:100vh}
  header.top{background:linear-gradient(135deg,#0a5aa8,#0d74d1);color:#fff;padding:14px 20px;box-shadow:0 4px 16px rgba(5,40,90,.16)}
  .titlerow{display:flex;align-items:baseline;gap:14px;flex-wrap:wrap}
  h1{margin:0;font-size:1.15rem}
  .fecha{color:rgba(255,255,255,.85);font-size:13px}
  .back{margin-left:auto;color:#0a4f96;font-size:.9rem;font-weight:700;text-decoration:none;border:1px solid #fff;
        border-radius:999px;padding:.4rem .9rem;background:#fff}
  .back:hover{background:#eef6ff}
  main{max-width:1280px;margin:0 auto;padding:16px 16px 40px}
  .card{background:var(--card);border:1px solid var(--line);border-radius:14px;padding:16px 18px;margin-bottom:14px;
        box-shadow:0 6px 18px rgba(22,50,74,.05)}
  .ayuda{font-size:12.5px;color:var(--muted);line-height:1.45;margin:0}
  .ayuda strong{color:var(--ink)}
  .filtros{display:flex;flex-direction:column;gap:14px}
  .bar-fields{display:flex;flex-wrap:wrap;align-items:flex-end;gap:12px 24px}
  .col{display:flex;flex-direction:column;gap:6px;min-width:0}
  .col-pro{width:280px;max-width:100%}
  .col-emi{width:auto}
  .col-saldo{flex:0 0 auto;padding-bottom:2px}
  .lbl-line{display:flex;align-items:center;gap:14px;height:18px}
  .ctrl-line{display:flex;align-items:center;gap:12px;flex-wrap:nowrap;height:38px}
  .lbl{font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.04em;color:var(--muted);white-space:nowrap;line-height:1}
  label.chk{
    display:inline-flex;align-items:center;gap:6px;margin:0;font-size:13px;font-weight:600;
    color:var(--ink);cursor:pointer;white-space:nowrap;line-height:1;flex:0 0 auto}
  label.chk input{margin:0;flex:0 0 auto}
  label.chk.is-off{opacity:.45;cursor:default}
  .lbl-line label.chk{font-size:12px}
  .date-fld{display:flex;align-items:center;gap:6px}
  .date-fld .mini{font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.03em;color:var(--muted);white-space:nowrap}
  input[type=text],input[type=search]{
    padding:.45rem .6rem;border:1px solid #c5d3e0;border-radius:8px;font:inherit;background:#fff;
    font-size:14px;height:38px;width:auto}
  input[type=date]{
    padding:.35rem .5rem;border:1px solid #c5d3e0;border-radius:8px;font:inherit;background:#fff;
    font-size:13px;height:38px;width:172px;min-width:172px;max-width:172px;
    overflow:hidden}
  #proTxt{width:100%;min-width:0}
  #proTxt:disabled,#proTxt[readonly]{background:#eef2f6;color:#6b7c8d;cursor:not-allowed}
  input:focus{outline:2px solid #9cc7f0;border-color:var(--accent)}
  .pro-wrap{position:relative;flex:1 1 auto;min-width:0;height:38px}
  .suggest{position:absolute;left:0;right:0;top:100%;z-index:8;background:#fff;border:1px solid var(--line);
           border-radius:10px;max-height:240px;overflow:auto;box-shadow:0 10px 24px rgba(0,0,0,.08);display:none}
  .suggest button{display:block;width:100%;text-align:left;border:0;background:transparent;padding:.55rem .75rem;
                  font:inherit;cursor:pointer;border-bottom:1px solid #eef3f8}
  .suggest button:hover{background:#f0f7ff}
  .suggest small{color:var(--muted)}
  .acciones{display:flex;flex-wrap:nowrap;gap:8px;align-items:center;margin-left:auto}
  button.btn{appearance:none;border:0;border-radius:8px;padding:0 1rem;font:inherit;font-weight:700;cursor:pointer;height:38px;white-space:nowrap}
  .btn-pri{background:var(--accent);color:#fff}
  .btn-pri:hover{background:var(--accent2)}
  .btn-sec{background:#fff;color:var(--accent2);border:1px solid #9cc7f0}
  .btn-sec:hover{background:#eef6ff}
  .btn:disabled{opacity:.55;cursor:wait}
  .err{background:#fde8e4;color:#8a2b1a;border:1px solid #f0c2b8;border-radius:10px;padding:.7rem 1rem;margin-bottom:12px}
  .meta{color:var(--muted);font-size:13px;margin:0 0 10px}
  .tabs{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:10px;align-items:center}
  .tab{border:1px solid #c5d3e0;background:#fff;color:var(--muted);border-radius:999px;padding:.45rem 1rem;
       font-weight:700;cursor:pointer}
  .tab.on{background:var(--chipon);color:#fff;border-color:var(--chipon)}
  .btn-back{margin-left:auto;border:1px solid #c5d3e0;background:#fff;color:var(--accent2);border-radius:999px;
            padding:.45rem 1rem;font-weight:700;cursor:pointer;display:none}
  .preview-wrap{background:#cfd8e3;border-radius:14px;padding:14px;min-height:420px}
  .preview-frame{
    display:block;width:100%;max-width:920px;margin:0 auto;
    height:calc(297mm + 52px);min-height:640px;border:0;border-radius:8px;background:#cfd8e3;
    box-shadow:0 8px 24px rgba(0,0,0,.12);
  }
  .preview-empty{display:flex;align-items:center;justify-content:center;min-height:420px;color:#5b6f82;text-align:center;padding:24px}
  .preview-empty[hidden],.preview-frame[hidden],#gridWrap[hidden],.btn-back[hidden]{display:none !important}
  #gridWrap{background:#fff;border-radius:10px;overflow:auto;max-height:calc(100vh - 300px);min-height:320px}
  #gridWrap table{width:100%;border-collapse:collapse;font-variant-numeric:tabular-nums}
  #gridWrap th,#gridWrap td{padding:.55rem .7rem;border-bottom:1px solid #e8eef5;text-align:left}
  #gridWrap th{background:#f3f7fb;font-size:11px;text-transform:uppercase;color:var(--muted);position:sticky;top:0}
  #gridWrap td.r,#gridWrap th.r{text-align:right}
  #gridWrap tr.revisar{cursor:pointer}
  #gridWrap tr.revisar:hover{background:#eef6ff}
  #gridWrap .pill{display:inline-block;padding:.15rem .55rem;border-radius:999px;font-size:11px;font-weight:700;background:#fff4d6;color:#9a6b00}
  #gridWrap .pill.ok{background:#e7f7ee;color:#0f7a3d}
  #gridWrap .pill.warn{background:#fff4d6;color:#9a6b00}
  #gridWrap td.desfase{font-size:12px;color:#9a6b00}
  #tick{color:var(--muted);font-size:12px}
</style>
</head>
<body>
<header class="top">
  <div class="titlerow">
    <h1>CtaCte proveedores</h1>
    <span class="fecha">Estado de cuenta / Composición de saldos · Bejerman</span>
    <a class="back" href="menu_sistema.php">← Menú</a>
  </div>
</header>
<main>
  <div class="card">
    <form id="frm" autocomplete="off">
      <div class="filtros">
        <input type="hidden" name="tipo" id="tipoHid" value="composicion">
        <div class="bar-fields">
          <div class="col col-pro">
            <div class="lbl-line">
              <label class="lbl" for="proTxt">Proveedor</label>
              <label class="chk"><input type="checkbox" id="todos" name="todos" value="1"> Todos</label>
            </div>
            <div class="ctrl-line">
              <div class="pro-wrap">
                <input type="search" id="proTxt" placeholder="Código o razón (16 + Enter)">
                <input type="hidden" name="pro" id="pro" value="">
                <div class="suggest" id="suggest"></div>
              </div>
            </div>
          </div>
          <div class="col col-emi">
            <div class="lbl-line">
              <span class="lbl">Emisión</span>
              <label class="chk"><input type="checkbox" id="fechasTodas" checked> Todas</label>
            </div>
            <div class="ctrl-line">
              <div class="date-fld">
                <span class="mini">Desde</span>
                <input type="date" name="desde" id="desde" disabled>
              </div>
              <div class="date-fld">
                <span class="mini">Hasta</span>
                <input type="date" name="hasta" id="hasta" disabled>
              </div>
              <label class="chk"><input type="checkbox" name="solo_saldo" id="solo_saldo" value="1" checked> Solo con saldo</label>
            </div>
          </div>
          <div class="acciones">
            <button type="submit" class="btn btn-pri" id="btnGen">Generar</button>
            <button type="button" class="btn btn-sec" id="btnPrint">Imprimir / PDF</button>
            <button type="button" class="btn btn-sec" id="btnXls">Excel</button>
          </div>
        </div>
      </div>
      <p class="ayuda" style="margin-top:12px">
        <strong>Estado</strong> = suma de movimientos · <strong>Composición</strong> = comprobantes con saldo a la fecha.
        <strong>Resumen</strong> = importes del período de emisión + saldos abiertos de esos comprobantes (vencido / a vencer).
        <strong>Solo con saldo</strong> en grilla Estado/Composición filtra por saldo; en Resumen no oculta proveedores con movimiento en el período (aunque el saldo abierto sea 0).
      </p>
      <p class="meta" id="resumen" style="margin-top:4px"></p>
      <span id="tick"></span>
    </form>
  </div>

  <div id="err" class="err" hidden></div>

  <div class="tabs" id="tabs">
    <button type="button" class="tab" data-tipo="estado">Estado de cuenta</button>
    <button type="button" class="tab on" data-tipo="composicion">Composición de saldos</button>
    <button type="button" class="tab" id="btnResumen">Resumen de Ctas Ctes</button>
    <button type="button" class="btn-back" id="btnVolverLista" hidden>← Volver a la grilla</button>
  </div>

  <div class="preview-wrap" id="previewWrap">
    <div class="preview-empty" id="previewEmpty">Completá los filtros y tocá <strong>Generar</strong> para ver el preliminar acá.</div>
    <div id="gridWrap" hidden></div>
    <iframe id="preview" class="preview-frame" title="Preliminar PDF" hidden></iframe>
  </div>
</main>
<script>
(function () {
  var frm = document.getElementById('frm');
  var err = document.getElementById('err');
  var tick = document.getElementById('tick');
  var resumen = document.getElementById('resumen');
  var todos = document.getElementById('todos');
  var fechasTodas = document.getElementById('fechasTodas');
  var desde = document.getElementById('desde');
  var hasta = document.getElementById('hasta');
  var soloSaldo = document.getElementById('solo_saldo');
  var btnGen = document.getElementById('btnGen');
  var proTxt = document.getElementById('proTxt');
  var pro = document.getElementById('pro');
  var suggest = document.getElementById('suggest');
  var preview = document.getElementById('preview');
  var previewEmpty = document.getElementById('previewEmpty');
  var gridWrap = document.getElementById('gridWrap');
  var btnVolverLista = document.getElementById('btnVolverLista');
  var sugTimer = null;
  var generado = false;
  var modoVista = 'vacio'; // vacio | grilla | pdf
  var vistaResumen = false;
  var listaCache = null;

  var tipoHid = document.getElementById('tipoHid');
  function tipo() {
    return tipoHid && tipoHid.value === 'estado' ? 'estado' : 'composicion';
  }
  function setTipo(t) {
    if (!t) return;
    if (tipoHid) tipoHid.value = t;
    document.querySelectorAll('#tabs .tab[data-tipo]').forEach(function (b) {
      b.classList.toggle('on', b.getAttribute('data-tipo') === t);
    });
    var br = document.getElementById('btnResumen');
    if (br) br.classList.remove('on');
    vistaResumen = false;
  }
  function lockProveedor() {
    var lock = todos.checked;
    proTxt.disabled = lock;
    proTxt.readOnly = lock;
    if (lock) {
      proTxt.blur();
      suggest.style.display = 'none';
    }
  }
  function syncUi() {
    lockProveedor();
    var usaTodos = todos.checked;
    soloSaldo.disabled = !usaTodos;
    soloSaldo.closest('label.chk').classList.toggle('is-off', !usaTodos);
    var usaFechas = !fechasTodas.checked;
    desde.disabled = !usaFechas;
    hasta.disabled = !usaFechas;
    if (!usaFechas) {
      desde.value = '';
      hasta.value = '';
    }
  }
  function padCod(s) {
    var d = String(s || '').replace(/\D+/g, '');
    if (!d) return '';
    return ('000000' + d).slice(-6);
  }
  function focusNextFecha() {
    if (fechasTodas.checked) {
      fechasTodas.focus();
      return;
    }
    desde.focus();
  }
  function qs(extraPro) {
    var p = new URLSearchParams();
    p.set('tipo', tipo());
    if (extraPro) {
      p.set('pro', extraPro);
    } else if (todos.checked && modoVista !== 'pdf') {
      p.set('todos', '1');
    } else if (pro.value) {
      p.set('pro', pro.value);
    } else if (todos.checked) {
      p.set('todos', '1');
    }
    if (!fechasTodas.checked) {
      if (desde.value) p.set('desde', desde.value);
      if (hasta.value) p.set('hasta', hasta.value);
    }
    p.set('solo_saldo', (todos.checked && soloSaldo.checked) ? '1' : '0');
    return p;
  }
  function fechaOk(el) {
    if (!el || el.disabled || !el.value) return true;
    // type=date → YYYY-MM-DD; rechazar años de 5 dígitos u fuera de rango
    var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(el.value);
    if (!m) return false;
    var y = parseInt(m[1], 10);
    var mo = parseInt(m[2], 10);
    var d = parseInt(m[3], 10);
    if (y < 1990 || y > 2100) return false;
    var dt = new Date(y, mo - 1, d);
    return dt.getFullYear() === y && dt.getMonth() === mo - 1 && dt.getDate() === d;
  }
  function validar() {
    if (!todos.checked && !pro.value) {
      err.textContent = 'Elegí un proveedor (código + Enter) o tildá Todos.';
      err.hidden = false;
      return false;
    }
    if (!fechasTodas.checked) {
      if ((desde.value && !fechaOk(desde)) || (hasta.value && !fechaOk(hasta))) {
        err.textContent = 'Fecha inválida. Usá día/mes/año entre 1990 y 2100.';
        err.hidden = false;
        return false;
      }
      if (desde.value && hasta.value && desde.value > hasta.value) {
        err.textContent = '“Desde” no puede ser posterior a “Hasta”.';
        err.hidden = false;
        return false;
      }
    }
    err.hidden = true;
    return true;
  }
  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c];
    });
  }
  function money(n) {
    return Number(n || 0).toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  }
  function fAr(s) {
    if (!s) return '…';
    return s.slice(8, 10) + '/' + s.slice(5, 7) + '/' + s.slice(0, 4);
  }
  function actualizarResumen() {
    var partes = [];
    partes.push(tipo() === 'composicion' ? 'Composición' : 'Estado de cuenta');
    if (modoVista === 'pdf' && pro.value) partes.push('Prov ' + pro.value);
    else partes.push(todos.checked ? 'Todos los proveedores' : ('Prov ' + (pro.value || '—')));
    if (!fechasTodas.checked && (desde.value || hasta.value)) {
      partes.push('emisión ' + (desde.value ? fAr(desde.value) : '…') + ' a ' + (hasta.value ? fAr(hasta.value) : '…'));
      if (tipo() === 'composicion' && hasta.value) partes.push('saldo al cierre');
    } else if (tipo() === 'composicion') {
      partes.push('todas las fechas · saldo actual');
    } else {
      partes.push('todas las fechas');
    }
    if (todos.checked && soloSaldo.checked) partes.push('solo con saldo');
    resumen.textContent = partes.join(' · ');
  }
  function mostrar(vista) {
    modoVista = vista;
    previewEmpty.hidden = vista !== 'vacio';
    gridWrap.hidden = vista !== 'grilla';
    preview.hidden = vista !== 'pdf';
    btnVolverLista.hidden = !(vista === 'pdf' && listaCache && todos.checked);
  }

  function pillEstado(r) {
    if (r.revisar) {
      return '<span class="pill warn" title="Estado $ ' + money(r.saldo_estado || 0)
        + ' · Composición $ ' + money(r.saldo_comp || 0)
        + ' · desfase $ ' + money(r.desfase || 0) + '">Revisar</span>';
    }
    return '<span class="pill ok">Ok</span>';
  }
  function renderGrilla(d) {
    var rows = d.proveedores || [];
    var esEst = (d.tipo || tipo()) === 'estado';
    var nRev = rows.filter(function (r) { return r.revisar; }).length;
    var html = '<table><thead><tr>'
      + '<th>Código</th><th>Proveedor</th>'
      + (esEst
        ? '<th class="r">Movs.</th><th class="r">Saldo ant.</th><th class="r">Saldo estado</th><th class="r">Saldo comp.</th>'
        : '<th class="r">Comprob. abiertos</th><th class="r">Saldo comp.</th><th class="r">Saldo estado</th>')
      + '<th></th></tr></thead><tbody>';
    if (!rows.length) {
      html += '<tr><td colspan="6">No hay proveedores con esos filtros.</td></tr>';
    }
    rows.forEach(function (r) {
      html += '<tr class="revisar" data-cod="' + esc(r.pro) + '" data-raz="' + esc(r.raz) + '">'
        + '<td><strong>' + esc(r.pro) + '</strong></td>'
        + '<td>' + esc(r.raz) + (r.sin_abiertos ? ' <small style="color:#9a6b00">(sin abiertos)</small>' : '') + '</td>';
      if (esEst) {
        html += '<td class="r">' + r.cant + '</td>'
          + '<td class="r">$ ' + money(r.saldo_ant || 0) + '</td>'
          + '<td class="r">$ ' + money(r.saldo_estado != null ? r.saldo_estado : r.saldo) + '</td>'
          + '<td class="r">$ ' + money(r.saldo_comp || 0) + '</td>';
      } else {
        html += '<td class="r">' + r.cant + '</td>'
          + '<td class="r">$ ' + money(r.saldo_comp != null ? r.saldo_comp : r.saldo) + '</td>'
          + '<td class="r">$ ' + money(r.saldo_estado || 0) + '</td>';
      }
      html += '<td>' + pillEstado(r) + '</td></tr>';
    });
    html += '</tbody></table>';
    gridWrap.innerHTML = html;
    mostrar('grilla');
    var marca = esEst
      ? ('Estado · saldo al cierre' + (d.corte ? ' ' + fAr(d.corte) : ''))
      : ('Composición' + (d.modo === 'cierre' && d.corte ? (' · cierre ' + fAr(d.corte)) : ' · saldo actual'));
    resumen.textContent = marca
      + ' · ' + (d.cantidad || 0) + ' proveedores'
      + ' · total vista $ ' + money(d.total)
      + (nRev ? (' · ' + nRev + ' a revisar') : ' · todos Ok');
  }

  function cargarPdf(codForzado) {
    var p = qs(codForzado || null);
    if (!codForzado && todos.checked && !pro.value) {
      // no debería llegar acá
    }
    if (codForzado) {
      p.set('pro', codForzado);
      p.delete('todos');
    }
    var url = 'ctacte_proveedores_pdf.php?embed=1&' + p.toString();
    mostrar('pdf');
    tick.textContent = 'Generando…';
    preview.onload = function () { tick.textContent = 'Actualizado ' + new Date().toLocaleTimeString('es-AR'); };
    preview.src = url;
    generado = true;
    actualizarResumen();
  }

  function cargarLista() {
    if (!validar()) return;
    tick.textContent = 'Buscando proveedores…';
    fetch('ctacte_proveedores.php?format=json&lista=1&' + qs().toString(), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d.ok) {
          err.textContent = d.error || 'No se pudo armar la lista.';
          err.hidden = false;
          tick.textContent = '';
          return;
        }
        listaCache = d;
        renderGrilla(d);
        generado = true;
        tick.textContent = 'Actualizado ' + (d.generado || '');
      })
      .catch(function () {
        err.textContent = 'Error de red al listar proveedores.';
        err.hidden = false;
        tick.textContent = '';
      });
  }

  function generar() {
    if (!validar()) return;
    if (todos.checked) {
      listaCache = null;
      pro.value = '';
      cargarLista();
    } else {
      listaCache = null;
      cargarPdf();
    }
  }

  function resolverCod(cod, luegoFocoFecha) {
    cod = padCod(cod);
    if (!cod) return;
    todos.checked = false;
    syncUi();
    fetch('ctacte_proveedores.php?resolve=1&cod=' + encodeURIComponent(cod), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (d.ok && d.item) {
          pro.value = d.item.cod;
          proTxt.value = d.item.cod + ' — ' + d.item.raz;
          suggest.style.display = 'none';
          actualizarResumen();
          if (luegoFocoFecha) focusNextFecha();
        } else {
          pro.value = cod;
          proTxt.value = cod;
          err.textContent = 'No encontramos el proveedor ' + cod + '.';
          err.hidden = false;
        }
      })
      .catch(function () {
        pro.value = cod;
        proTxt.value = cod;
        if (luegoFocoFecha) focusNextFecha();
      });
  }

  document.querySelectorAll('#tabs .tab[data-tipo]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      setTipo(btn.getAttribute('data-tipo'));
      if (generado) generar();
      else actualizarResumen();
    });
  });
  todos.addEventListener('change', function () {
    if (todos.checked) {
      pro.value = '';
      proTxt.value = '';
    }
    syncUi();
    actualizarResumen();
  });
  fechasTodas.addEventListener('change', function () {
    syncUi();
    actualizarResumen();
    if (!fechasTodas.checked) desde.focus();
  });
  soloSaldo.addEventListener('change', actualizarResumen);
  desde.addEventListener('change', actualizarResumen);
  hasta.addEventListener('change', actualizarResumen);

  function enterAvanza(e, siguiente) {
    if (e.key !== 'Enter') return;
    e.preventDefault();
    if (typeof siguiente === 'function') siguiente();
    else if (siguiente) siguiente.focus();
  }
  desde.addEventListener('keydown', function (e) { enterAvanza(e, hasta); });
  hasta.addEventListener('keydown', function (e) { enterAvanza(e, btnGen); });
  fechasTodas.addEventListener('keydown', function (e) {
    if (e.key !== 'Enter') return;
    e.preventDefault();
    if (fechasTodas.checked) btnGen.focus();
    else desde.focus();
  });
  soloSaldo.addEventListener('keydown', function (e) { enterAvanza(e, btnGen); });

  frm.addEventListener('submit', function (e) {
    e.preventDefault();
    // Si el Enter vino del proveedor / fechas, no generar todavía (lo manejan sus keydown).
    var ae = document.activeElement;
    if (ae === proTxt || ae === desde || ae === hasta || ae === fechasTodas) {
      return;
    }
    generar();
  });

  gridWrap.addEventListener('click', function (e) {
    var tr = e.target.closest('tr.revisar');
    if (!tr) return;
    var cod = tr.getAttribute('data-cod');
    var raz = tr.getAttribute('data-raz') || '';
    todos.checked = true;
    pro.value = cod;
    proTxt.value = cod + (raz ? ' — ' + raz : '');
    lockProveedor();
    cargarPdf(cod);
  });
  btnVolverLista.addEventListener('click', function () {
    todos.checked = true;
    pro.value = '';
    proTxt.value = '';
    syncUi();
    if (listaCache) {
      renderGrilla(listaCache);
      tick.textContent = '';
    } else {
      cargarLista();
    }
  });

  function paramsInforme() {
    var p = qs();
    if (todos.checked) {
      p.set('todos', '1');
      p.delete('pro');
    }
    return p;
  }
  function imprimirLimpioDesdeIframe() {
    try {
      var doc = preview.contentDocument;
      var sheet = doc && doc.querySelector('.sheet');
      if (!sheet) throw new Error('sin sheet');
      var w = window.open('about:blank', '_blank');
      if (!w) throw new Error('popup');
      var estilos = Array.prototype.map.call(doc.querySelectorAll('style'), function (s) { return s.innerHTML; }).join('\n');
      estilos += '@media print{body{background:#fff!important} .toolbar,.pager{display:none!important}'
        + '.sheet-wrap,.a4-page{width:auto!important;height:auto!important;min-height:0!important;box-shadow:none!important;padding:0!important;overflow:visible!important}}';
      w.document.open();
      w.document.write('<!DOCTYPE html><html><head><meta charset="utf-8"><title>'
        + (doc.title || 'Informe').replace(/</g, '') + '</title><style>' + estilos + '</style></head><body>'
        + sheet.outerHTML
        + '<script>window.onload=function(){window.focus();window.print();};<\/script></body></html>');
      w.document.close();
      return true;
    } catch (e) {
      return false;
    }
  }
  function cargarResumen() {
    if (!validar()) return;
    err.hidden = true;
    vistaResumen = true;
    var url = 'ctacte_proveedores_resumen_pdf.php?embed=1&' + paramsInforme().toString();
    mostrar('pdf');
    btnVolverLista.hidden = true;
    tick.textContent = 'Generando resumen…';
    preview.onload = function () { tick.textContent = 'Actualizado ' + new Date().toLocaleTimeString('es-AR'); };
    preview.src = url;
    generado = true;
    document.querySelectorAll('#tabs .tab[data-tipo]').forEach(function (b) { b.classList.remove('on'); });
    document.getElementById('btnResumen').classList.add('on');
    resumen.textContent = 'Resumen de Ctas Ctes · emisión '
      + (fechasTodas.checked ? 'todas' : ((desde.value ? fAr(desde.value) : '…') + '-' + (hasta.value ? fAr(hasta.value) : '…')))
      + ((todos.checked && soloSaldo.checked) ? ' · solo con saldo' : '')
      + (todos.checked ? ' · Todos' : (' · Prov ' + (pro.value || '—')));
  }
  document.getElementById('btnResumen').addEventListener('click', cargarResumen);
  document.getElementById('btnPrint').addEventListener('click', function () {
    if (!validar()) return;
    if (vistaResumen || (preview.src && preview.src.indexOf('ctacte_proveedores_resumen_pdf.php') !== -1)) {
      window.open('ctacte_proveedores_resumen_pdf.php?' + paramsInforme().toString(), '_blank');
      return;
    }
    if (modoVista === 'pdf' && preview.src) {
      if (imprimirLimpioDesdeIframe()) return;
    }
    if (todos.checked && modoVista !== 'pdf') {
      err.textContent = 'Elegí un proveedor de la grilla para imprimir su preliminar.';
      err.hidden = false;
      return;
    }
    window.open('ctacte_proveedores_pdf.php?' + paramsInforme().toString(), '_blank');
  });
  document.getElementById('btnXls').addEventListener('click', function () {
    if (!validar()) return;
    window.location = 'ctacte_proveedores.php?csv=1&' + qs().toString();
  });

  function showSug(items) {
    if (!items || !items.length) {
      suggest.style.display = 'none';
      suggest.innerHTML = '';
      return;
    }
    suggest.innerHTML = items.map(function (it) {
      return '<button type="button" data-cod="' + esc(it.cod) + '" data-raz="' + esc(it.raz) + '">'
        + '<strong>' + esc(it.cod) + '</strong> ' + esc(it.raz)
        + (it.cuit ? ' <small>' + esc(it.cuit) + '</small>' : '') + '</button>';
    }).join('');
    suggest.style.display = 'block';
  }
  suggest.addEventListener('click', function (e) {
    var b = e.target.closest('button');
    if (!b) return;
    todos.checked = false;
    syncUi();
    pro.value = b.getAttribute('data-cod') || '';
    proTxt.value = pro.value + ' — ' + (b.getAttribute('data-raz') || '');
    suggest.style.display = 'none';
    actualizarResumen();
    focusNextFecha();
  });
  proTxt.addEventListener('focus', function () {
    if (todos.checked) proTxt.blur();
  });
  proTxt.addEventListener('input', function () {
    if (todos.checked) {
      proTxt.value = '';
      return;
    }
    var q = proTxt.value.trim();
    pro.value = '';
    clearTimeout(sugTimer);
    if (q.length < 1) {
      suggest.style.display = 'none';
      return;
    }
    sugTimer = setTimeout(function () {
      fetch('ctacte_proveedores.php?suggest=1&q=' + encodeURIComponent(q), { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (d) { showSug(d.items || []); })
        .catch(function () { suggest.style.display = 'none'; });
    }, 220);
  });
  proTxt.addEventListener('keydown', function (e) {
    if (e.key !== 'Enter') return;
    e.preventDefault();
    var first = suggest.querySelector('button');
    if (first && suggest.style.display !== 'none') {
      first.click(); // ya hace focusNextFecha
      return;
    }
    if (pro.value) {
      focusNextFecha();
      return;
    }
    var raw = proTxt.value.trim();
    var m = raw.match(/^(\d{1,8})\b/) || raw.match(/(\d{1,8})/);
    if (m) resolverCod(m[1], true);
  });
  document.addEventListener('click', function (e) {
    if (!suggest.contains(e.target) && e.target !== proTxt) suggest.style.display = 'none';
  });

  syncUi();
  actualizarResumen();
  mostrar('vacio');
})();
</script>
</body>
</html>
