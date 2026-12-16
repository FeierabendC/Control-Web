<?php
/**
 * Etiquetas → Actualizar Series (réplica de ABMStockSeries.vb).
 * Lecturas por GET ?format=json&accion=...; grabaciones por POST JSON.
 */
date_default_timezone_set('America/Argentina/Buenos_Aires');
@set_time_limit(120);
require_once __DIR__ . '/menu_sistema_auth.inc.php';
require_once __DIR__ . '/etiquetas_series_motor.php';
require_once __DIR__ . '/portal_litoral_nav.inc.php';

$esJson = isset($_GET['format']) && strtolower((string)$_GET['format']) === 'json';
menu_sistema_require('etiquetas', $esJson);

if ($esJson) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $accion = strtolower(trim((string)($_GET['accion'] ?? '')));
    $body = [];
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        $body = json_decode((string)file_get_contents('php://input'), true) ?: [];
    }
    $usuarioWeb = menu_alias_codigo((string)($_SESSION['menu_sistema_user'] ?? ''));
    try {
        $pdo = series_pdo();
        switch ($accion) {
            case 'articulo':
                $art = series_articulo($pdo, (string)($_GET['cod'] ?? ''));
                $out = $art ? ['ok' => true, 'articulo' => $art] : ['ok' => false, 'error' => 'El código ingresado NO existe.'];
                break;
            case 'existe':
                $out = ['ok' => true, 'existe' => series_existe($pdo, (string)($_GET['cod'] ?? ''), (string)($_GET['serie'] ?? ''))];
                break;
            case 'proveedores':
                $out = ['ok' => true, 'proveedores' => series_proveedores($pdo, (string)($_GET['q'] ?? ''))];
                break;
            case 'activar':
                $art = series_articulo($pdo, (string)($body['cod'] ?? ''));
                if (!$art) {
                    throw new RuntimeException('El código ingresado NO existe.');
                }
                series_activar($pdo, $art['cod']);
                $out = ['ok' => true, 'articulo' => series_articulo($pdo, $art['cod'])];
                break;
            case 'grabar':
                $imprime = !empty($body['imprimir']);
                $res = series_grabar(
                    $pdo,
                    $usuarioWeb,
                    (string)($body['cod'] ?? ''),
                    (string)($body['proveedor'] ?? SERIES_PROV_DEFAULT),
                    (array)($body['series'] ?? []),
                    $imprime
                );
                $res['impresion'] = $imprime ? series_imprimir($res['series'], (string)($body['modo'] ?? 'barcode')) : null;
                $res['en_stock'] = series_en_stock($pdo, $res['articulo']);
                $out = ['ok' => true] + $res;
                break;
            case 'reimprimir':
                $art = series_articulo($pdo, (string)($body['cod'] ?? ''));
                if (!$art) {
                    throw new RuntimeException('El código ingresado NO existe.');
                }
                $prep = series_preparar_reimpresion($pdo, $art['cod'], (array)($body['series'] ?? []));
                $imp = series_imprimir(array_column($prep, 'serie'), (string)($body['modo'] ?? 'barcode'));
                $out = ['ok' => true, 'series' => $prep, 'impresion' => $imp, 'en_stock' => series_en_stock($pdo, $art['cod'])];
                break;
            default:
                $out = ['ok' => false, 'error' => 'Acción desconocida'];
        }
    } catch (Throwable $e) {
        $out = ['ok' => false, 'error' => $e->getMessage()];
    }
    echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if (!function_exists('h')) {
    function h($s)
    {
        return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

$estado = etiquetas_printer_status();
$printerOk = !empty($estado['ok']);
header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>Etiquetas — Actualizar Series</title>
<link rel="icon" href="favicon.ico" sizes="any">
<link rel="stylesheet" href="assets/portal_litoral_nav.css?v=5">
<?php menu_sistema_tab_script(true); ?>
<style>
  :root {
    --bg: #f3f7fb; --ink: #16324a; --muted: #5b6f82;
    --card: #fff; --line: #d7e2ec; --accent: #0d74d1; --due: #8a2b1a; --ok: #0f6b4c;
  }
  * { box-sizing: border-box; }
  body { margin: 0; font-family: "Segoe UI", system-ui, sans-serif; background: var(--bg); color: var(--ink); min-height: 100vh; }
  main { width: min(760px, 100%); margin: 0 auto; padding: 1rem .85rem 2.5rem; }
  .card { background: var(--card); border: 1px solid var(--line); border-radius: 16px;
          padding: 1.15rem 1.2rem 1.3rem; box-shadow: 0 10px 28px rgba(10, 50, 90, .06); margin-bottom: 1rem; }
  h1 { margin: 0 0 .25rem; font-size: 1.2rem; }
  h2 { margin: 0 0 .6rem; font-size: 1rem; }
  .meta { color: var(--muted); font-size: .9rem; margin: 0 0 1rem; line-height: 1.45; }
  label { display: block; font-size: .85rem; color: var(--muted); font-weight: 600; margin: .6rem 0 .3rem; }
  input[type=text] { width: 100%; padding: .7rem .8rem; border: 1px solid var(--line); border-radius: 10px; font-size: 1.05rem; }
  input[type=text]:disabled { background: #f3f4f6; color: #6b7280; }
  .row { display: flex; gap: .6rem; align-items: center; flex-wrap: wrap; }
  .row > input[type=text] { flex: 1; min-width: 12rem; }
  .chk { display: inline-flex; align-items: center; gap: .4rem; font-size: .88rem; color: var(--ink); font-weight: 600; margin: .4rem 0; cursor: pointer; }
  .art-nombre { margin-top: .45rem; font-weight: 700; min-height: 1.3em; }
  .art-nombre.vacio { color: var(--muted); font-weight: 400; }
  .btn { border: 0; background: var(--accent); color: #fff; padding: .7rem 1.1rem; border-radius: 10px;
         font-weight: 700; cursor: pointer; font-size: .92rem; }
  .btn:disabled { background: #c5ced6; cursor: not-allowed; }
  .btn-sec { background: transparent; color: var(--muted); border: 1px solid var(--line); }
  .btn-ok { background: var(--ok); }
  .lista { list-style: none; margin: .5rem 0 0; padding: 0; border: 1px solid var(--line); border-radius: 10px; max-height: 260px; overflow: auto; }
  .lista li { display: flex; align-items: center; gap: .6rem; padding: .45rem .7rem; border-top: 1px solid var(--line); font-family: Consolas, monospace; }
  .lista li:first-child { border-top: 0; }
  .lista li .s { flex: 1; }
  .lista li .x { border: 0; background: #f8e8e4; color: var(--due); border-radius: 6px; padding: .15rem .5rem; cursor: pointer; font-weight: 700; }
  .lista .vacia { color: var(--muted); font-family: inherit; font-size: .88rem; }
  .cnt { color: var(--muted); font-size: .85rem; }
  .msg { padding: .7rem .9rem; border-radius: 10px; margin: .8rem 0 0; font-size: .92rem; }
  .msg.ok { background: #e6f6ef; color: var(--ok); border: 1px solid #b7e0cc; }
  .msg.err { background: #f8e8e4; color: var(--due); border: 1px solid #e5c3bb; }
  .msg.warn { background: #fff7e6; color: #8a5a00; border: 1px solid #f1d39a; }
  .top-tools { display: flex; align-items: center; gap: .65rem; flex-wrap: wrap; margin: 0 0 .75rem; }
  .btn-menu { display: inline-block; text-decoration: none; font-weight: 700; font-size: .9rem; color: #0a4f96;
              background: #fff; border: 1px solid #9eb0c4; border-radius: 999px; padding: .4rem .9rem; }
  .btn-menu:hover { background: #eef5fc; border-color: #0a4f96; }
  .tabs { display: flex; gap: .5rem; margin: 0 0 1rem; }
  .tabs a { flex: 1; text-align: center; text-decoration: none; padding: .7rem; border-radius: 12px; font-weight: 700;
            border: 1px solid var(--line); background: #f7fafc; color: var(--muted); }
  .tabs a.on { background: #e8f1fb; border-color: #9cc3ea; color: #0a4f96; box-shadow: 0 0 0 2px rgba(13,116,209,.12); }
  .modo { display: inline-flex; gap: .35rem; margin-left: .4rem; }
  .modo button { border: 1px solid var(--line); background: #f7fafc; color: var(--muted); border-radius: 8px; padding: .3rem .7rem; font-weight: 700; cursor: pointer; }
  .modo button.on { background: var(--ok); border-color: var(--ok); color: #fff; }
  .prov-sug { list-style: none; margin: .3rem 0 0; padding: 0; border: 1px solid var(--line); border-radius: 10px; max-height: 180px; overflow: auto; display: none; }
  .prov-sug li { padding: .45rem .7rem; cursor: pointer; border-top: 1px solid var(--line); }
  .prov-sug li:first-child { border-top: 0; }
  .prov-sug li:hover { background: #eef5fc; }
  .status-imp { font-size: .82rem; margin-top: .4rem; }
  .status-imp.ok { color: var(--ok); } .status-imp.bad { color: var(--due); }
</style>
</head>
<body>
<?php portal_litoral_nav('Etiquetas'); ?>
<main>
  <div class="top-tools"><a class="btn-menu" href="menu_sistema.php">← Menú</a></div>
  <nav class="tabs">
    <a href="etiquetas.php">Impresión</a>
    <a href="etiquetas_series.php" class="on">Actualizar Series</a>
  </nav>

  <div class="card">
    <h1>Actualizar Series</h1>
    <p class="meta">Ingreso de series al stock (RTI). Escaneá el artículo, cargá las series y grabá.</p>

    <label for="cod">Artículo (código o código de barras)</label>
    <div class="row">
      <input type="text" id="cod" autocomplete="off" autofocus placeholder="Escaneá o escribí y Enter">
      <button type="button" class="btn btn-sec" id="btnLimpiar">Limpiar</button>
    </div>
    <div class="art-nombre vacio" id="artNombre">...</div>

    <label for="prov">Proveedor</label>
    <div class="row">
      <input type="text" id="prov" value="<?= htmlspecialchars(SERIES_PROV_DEFAULT) ?>" disabled autocomplete="off">
      <label class="chk" style="margin:0"><input type="checkbox" id="chkProv"> Otro proveedor</label>
    </div>
    <ul class="prov-sug" id="provSug"></ul>

    <label for="serie">Serie</label>
    <div class="row">
      <input type="text" id="serie" autocomplete="off" disabled placeholder="Escaneá la serie y Enter">
    </div>
    <div class="cnt" id="cnt">0 series cargadas</div>
    <ul class="lista" id="lista"><li class="vacia">Sin series cargadas.</li></ul>

    <div class="row" style="margin-top:.8rem">
      <label class="chk"><input type="checkbox" id="chkImprimir"> Imprimir etiqueta al grabar</label>
      <span class="modo" id="modoGrabar">
        <button type="button" class="on" data-modo="barcode">Codebar</button>
        <button type="button" data-modo="qr">QR</button>
      </span>
    </div>
    <div class="status-imp <?= $printerOk ? 'ok' : 'bad' ?>">
      <?= $printerOk ? 'Impresora conectada' : 'Impresora no disponible' ?> · <?= htmlspecialchars($estado['printer'] ?? '') ?>
    </div>
    <div class="row" style="margin-top:.8rem">
      <button type="button" class="btn btn-ok" id="btnGrabar" disabled>Grabar</button>
    </div>
    <div id="msg"></div>
  </div>

  <div class="card">
    <h2>Series en stock del artículo</h2>
    <p class="meta" style="margin-bottom:.4rem">Tildá las que quieras reimprimir. Al reimprimir, si la serie tiene comillas o más de 14 caracteres, se corrige también en la base.</p>
    <ul class="lista" id="stock"><li class="vacia">Elegí un artículo.</li></ul>
    <div class="row" style="margin-top:.8rem">
      <button type="button" class="btn" id="btnReimprimir" disabled>Reimprimir seleccionadas</button>
      <span class="modo" id="modoReimp">
        <button type="button" class="on" data-modo="barcode">Codebar</button>
        <button type="button" data-modo="qr">QR</button>
      </span>
    </div>
    <div id="msg2"></div>
  </div>
</main>

<script>
(function () {
  var $ = function (id) { return document.getElementById(id); };
  var articulo = null;
  var series = [];
  var avisoFormato = false;
  var modoGrabar = 'barcode', modoReimp = 'barcode';
  var PROV_DEFAULT = <?= json_encode(SERIES_PROV_DEFAULT) ?>;

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];
    });
  }
  function msg(id, tipo, texto) { $(id).innerHTML = texto ? '<div class="msg ' + tipo + '">' + texto + '</div>' : ''; }
  function api(accion, params, body) {
    var url = 'etiquetas_series.php?format=json&accion=' + accion + (params ? '&' + params : '');
    var opt = { credentials: 'same-origin', cache: 'no-store' };
    if (body) { opt.method = 'POST'; opt.headers = { 'Content-Type': 'application/json' }; opt.body = JSON.stringify(body); }
    return fetch(url, opt).then(function (r) { return r.json(); });
  }

  function pintarSeries() {
    $('cnt').textContent = series.length + (series.length === 1 ? ' serie cargada' : ' series cargadas');
    $('lista').innerHTML = series.length
      ? series.map(function (s, i) {
          return '<li><span class="s">' + esc(s) + '</span><button type="button" class="x" data-i="' + i + '" title="Quitar">✕</button></li>';
        }).join('')
      : '<li class="vacia">Sin series cargadas.</li>';
    $('btnGrabar').disabled = !(articulo && series.length);
  }
  function pintarStock(lista) {
    $('stock').innerHTML = (lista && lista.length)
      ? lista.map(function (s) {
          return '<li><label class="chk" style="margin:0;font-family:Consolas,monospace"><input type="checkbox" value="' + esc(s) + '"> ' + esc(s) + '</label></li>';
        }).join('')
      : '<li class="vacia">' + (articulo ? 'Sin series en stock.' : 'Elegí un artículo.') + '</li>';
    $('btnReimprimir').disabled = true;
  }

  function setArticulo(a) {
    articulo = a;
    $('cod').value = a.cod;
    $('artNombre').textContent = a.desc;
    $('artNombre').classList.remove('vacio');
    $('serie').disabled = false;
    pintarStock(a.series);
    pintarSeries();
    $('serie').focus();
  }

  function limpiar() {
    articulo = null; series = []; avisoFormato = false;
    $('cod').value = ''; $('serie').value = ''; $('serie').disabled = true;
    $('artNombre').textContent = '...'; $('artNombre').classList.add('vacio');
    $('chkProv').checked = false; $('prov').value = PROV_DEFAULT; $('prov').disabled = true; $('provSug').style.display = 'none';
    $('chkImprimir').checked = false;
    pintarSeries(); pintarStock([]);
    $('cod').focus();
  }

  $('cod').addEventListener('keydown', function (e) {
    if (e.key !== 'Enter') return;
    e.preventDefault();
    var cod = this.value.trim();
    if (!cod) return;
    msg('msg', '', '');
    api('articulo', 'cod=' + encodeURIComponent(cod)).then(function (d) {
      if (!d.ok) { msg('msg', 'err', esc(d.error)); $('cod').select(); return; }
      var a = d.articulo;
      if (!a.stock_part) {
        if (!confirm('El artículo ' + a.cod + ' no tiene activado el control de series. ¿Desea activarlo?')) { $('cod').select(); return; }
        api('activar', '', { cod: a.cod }).then(function (d2) {
          if (!d2.ok) { msg('msg', 'err', esc(d2.error)); return; }
          msg('msg', 'ok', 'Artículo activado correctamente.');
          setArticulo(d2.articulo);
        });
        return;
      }
      setArticulo(a);
    }).catch(function (err) { msg('msg', 'err', esc(err)); });
  });

  $('serie').addEventListener('keydown', function (e) {
    if (e.key !== 'Enter') return;
    e.preventDefault();
    var s = this.value.trim();
    if (!s || !articulo) return;
    if (s.indexOf("'") >= 0 && !avisoFormato) {
      avisoFormato = true;
      msg('msg', 'warn', 'Formato inválido (tiene comillas): ' + esc(s) + '. Se graba sin las comillas.');
    }
    if (series.indexOf(s) >= 0) {
      msg('msg', 'warn', 'La serie ' + esc(s) + ' ya fue cargada en la lista.');
      this.value = ''; return;
    }
    var input = this;
    api('existe', 'cod=' + encodeURIComponent(articulo.cod) + '&serie=' + encodeURIComponent(s)).then(function (d) {
      if (d.ok && d.existe) { msg('msg', 'warn', 'La serie ' + esc(s) + ' ya existe en la base de datos.'); input.value = ''; return; }
      series.push(s);
      input.value = '';
      pintarSeries();
      input.focus();
    });
  });

  $('lista').addEventListener('click', function (e) {
    var b = e.target.closest('.x'); if (!b) return;
    var i = +b.getAttribute('data-i');
    if (confirm('¿Eliminar la serie ' + series[i] + ' de la lista?')) { series.splice(i, 1); pintarSeries(); }
  });

  $('chkProv').addEventListener('change', function () {
    $('prov').disabled = !this.checked;
    $('prov').value = this.checked ? '' : PROV_DEFAULT;
    $('provSug').style.display = 'none';
    if (this.checked) $('prov').focus();
  });
  var tProv = null;
  $('prov').addEventListener('input', function () {
    var q = this.value.trim();
    clearTimeout(tProv);
    if (q.length < 2) { $('provSug').style.display = 'none'; return; }
    tProv = setTimeout(function () {
      api('proveedores', 'q=' + encodeURIComponent(q)).then(function (d) {
        var l = (d.proveedores || []);
        $('provSug').innerHTML = l.map(function (p) { return '<li data-r="' + esc(p.razon) + '">' + esc(p.razon) + ' <span style="color:#5b6f82">(' + esc(p.cod) + ')</span></li>'; }).join('');
        $('provSug').style.display = l.length ? 'block' : 'none';
      });
    }, 250);
  });
  $('provSug').addEventListener('click', function (e) {
    var li = e.target.closest('li'); if (!li) return;
    $('prov').value = li.getAttribute('data-r');
    $('provSug').style.display = 'none';
    (articulo ? $('serie') : $('cod')).focus();
  });

  function modoBtns(id, set) {
    $(id).addEventListener('click', function (e) {
      var b = e.target.closest('button'); if (!b) return;
      Array.prototype.forEach.call(this.querySelectorAll('button'), function (x) { x.classList.toggle('on', x === b); });
      set(b.getAttribute('data-modo'));
    });
  }
  modoBtns('modoGrabar', function (m) { modoGrabar = m; });
  modoBtns('modoReimp', function (m) { modoReimp = m; });

  $('btnGrabar').addEventListener('click', function () {
    if (!articulo || !series.length) return;
    var prov = $('prov').value.trim();
    if (!prov) { msg('msg', 'err', 'Elegí un proveedor.'); return; }
    if (!confirm('¿Grabar ' + series.length + ' serie(s) de ' + articulo.cod + ' (proveedor ' + prov + ')?')) return;
    var btn = this; btn.disabled = true;
    msg('msg', 'warn', 'Grabando…');
    api('grabar', '', { cod: articulo.cod, proveedor: prov, series: series, imprimir: $('chkImprimir').checked, modo: modoGrabar })
      .then(function (d) {
        if (!d.ok) { msg('msg', 'err', esc(d.error)); btn.disabled = false; return; }
        var t = 'Grabación realizada correctamente · RTI 00002-' + esc(d.nro) + ' · ' + d.series.length + ' serie(s).';
        if (d.impresion) {
          t += d.impresion.ok ? ' Etiquetas impresas: ' + d.impresion.impresas + '.'
                              : ' <b>Error al imprimir</b>: ' + esc(d.impresion.error) + ' (impresas ' + d.impresion.impresas + ').';
        }
        var codAnt = articulo.cod;
        limpiar();
        msg('msg', d.impresion && !d.impresion.ok ? 'warn' : 'ok', t);
        $('cod').value = codAnt;
      })
      .catch(function (err) { msg('msg', 'err', esc(err)); btn.disabled = false; });
  });

  $('stock').addEventListener('change', function () {
    $('btnReimprimir').disabled = !this.querySelector('input:checked');
  });
  $('btnReimprimir').addEventListener('click', function () {
    if (!articulo) return;
    var sel = Array.prototype.map.call($('stock').querySelectorAll('input:checked'), function (i) { return i.value; });
    if (!sel.length) return;
    var btn = this; btn.disabled = true;
    msg('msg2', 'warn', 'Imprimiendo…');
    api('reimprimir', '', { cod: articulo.cod, series: sel, modo: modoReimp }).then(function (d) {
      if (!d.ok) { msg('msg2', 'err', esc(d.error)); btn.disabled = false; return; }
      var ren = d.series.filter(function (s) { return s.renombrada; });
      var t = d.impresion.ok ? 'Etiquetas impresas: ' + d.impresion.impresas + '.' : '<b>Error al imprimir</b>: ' + esc(d.impresion.error);
      if (ren.length) t += ' Corregidas en la base: ' + ren.map(function (s) { return esc(s.original) + ' → ' + esc(s.serie); }).join(', ') + '.';
      msg('msg2', d.impresion.ok ? 'ok' : 'warn', t);
      articulo.series = d.en_stock;
      pintarStock(d.en_stock);
    }).catch(function (err) { msg('msg2', 'err', esc(err)); btn.disabled = false; });
  });

  $('btnLimpiar').addEventListener('click', function () { limpiar(); msg('msg', '', ''); msg('msg2', '', ''); });
})();
</script>
</body>
</html>
