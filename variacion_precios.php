<?php
/**
 * Variación de Precios — artículos de SBDABSRL cuyo costo de proveedor (ArtProv.apr_FecMod, el más reciente) se modificó en un rango de fechas.
 * ?format=json → listado · ?csv=xlsx → Excel.
 */
date_default_timezone_set('America/Argentina/Buenos_Aires');
@set_time_limit(120);

require_once __DIR__ . '/menu_sistema_auth.inc.php';

$esJson = isset($_GET['format']) && strtolower((string)$_GET['format']) === 'json';
$esCsv = isset($_GET['csv']);
menu_sistema_require('variacion_precios', $esJson);

function vp_pdo(): PDO
{
    $pdo = new PDO('sqlsrv:Server=serversql;Database=SBDABSRL;TrustServerCertificate=yes;LoginTimeout=12', 'sa', '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->setAttribute(PDO::SQLSRV_ATTR_QUERY_TIMEOUT, 90);
    return $pdo;
}

function vp_fecha(?string $s, string $def, string $campo): string
{
    if ($s === null || trim($s) === '') {
        return $def;
    }
    $s = trim($s);
    $d = DateTime::createFromFormat('!Y-m-d', $s);
    if (!$d || $d->format('Y-m-d') !== $s) {
        throw new InvalidArgumentException("La fecha $campo no es válida");
    }
    return $s;
}

function vp_filtros(): array
{
    $desde = vp_fecha($_GET['desde'] ?? null, date('Y-01-01', strtotime('-1 year')), 'Desde');
    $hasta = vp_fecha($_GET['hasta'] ?? null, date('Y-m-d'), 'Hasta');
    if ($hasta < $desde) {
        [$desde, $hasta] = [$hasta, $desde];
    }
    return [
        'desde' => $desde,
        'hasta' => $hasta,
        'stock' => ($_GET['stock'] ?? 'con') === 'todos' ? 'todos' : 'con',
    ];
}

function vp_articulos(PDO $pdo, array $f): array
{
    $where = 'a.art_CircVta = 1 AND p.apr_FecMod >= ? AND p.apr_FecMod < DATEADD(day, 1, ?)';
    if ($f['stock'] === 'con') {
        $where .= ' AND ISNULL(s.stock, 0) > 0';
    }
    $st = $pdo->prepare("
        SELECT RTRIM(a.art_CodGen) cod,
               RTRIM(COALESCE(NULLIF(NULLIF(RTRIM(a.art_DescGen), '0'), ''), NULLIF(RTRIM(d.Dart_l1), ''), ISNULL(a.art_DescGen, ''))) descr,
               CONVERT(varchar(19), p.apr_FecMod, 120) fecha, RTRIM(ISNULL(p.aprusu_Codigo, '')) usuario,
               RTRIM(ISNULL(pr.pro_RazSoc, p.aprpro_Cod)) proveedor,
               CAST(ISNULL(p.apr_PrProv, 0) AS float) costo, RTRIM(ISNULL(p.aprmon_CodigoPrProv, '')) moneda,
               CAST(ISNULL(s.stock, 0) AS float) stock
        FROM Articulos a
        CROSS APPLY (SELECT TOP 1 * FROM ArtProv x WHERE x.aprart_CodGen = a.art_CodGen ORDER BY x.apr_FecMod DESC) p
        LEFT JOIN Proveed pr ON pr.pro_Cod = p.aprpro_Cod
        LEFT JOIN DtsArticulos d ON d.art_CodGen = a.art_CodGen
        LEFT JOIN (SELECT stkart_CodGen, SUM(stk_CantUM1) stock FROM Stock GROUP BY stkart_CodGen) s ON s.stkart_CodGen = a.art_CodGen
        WHERE $where
        ORDER BY p.apr_FecMod, a.art_CodGen
    ");
    $st->execute([$f['desde'], $f['hasta']]);
    $hoy = new DateTime('today');
    $rows = $st->fetchAll();
    foreach ($rows as &$r) {
        $r['stock'] = round((float)$r['stock'], 2);
        $r['costo'] = round((float)$r['costo'], 2);
        $r['moneda'] = $r['moneda'] === '2' ? 'U$S' : '$';
        $r['dias'] = (int)(new DateTime(substr($r['fecha'], 0, 10)))->diff($hoy)->days;
    }
    unset($r);
    return $rows;
}

if ($esCsv) {
    try {
        $f = vp_filtros();
    } catch (InvalidArgumentException $e) {
        http_response_code(400);
        header('Content-Type: text/plain; charset=utf-8');
        echo $e->getMessage();
        exit;
    }
    require_once __DIR__ . '/xlsx_simple.inc.php';
    $rows = vp_articulos(vp_pdo(), $f);
    $q = mb_strtolower(trim((string)($_GET['q'] ?? '')));
    if ($q !== '') {
        $rows = array_values(array_filter($rows, static fn($r) => str_contains(mb_strtolower($r['cod'] . ' ' . $r['descr'] . ' ' . $r['usuario'] . ' ' . $r['proveedor']), $q)));
    }
    $fAr = static fn($s) => substr($s, 8, 2) . '/' . substr($s, 5, 2) . '/' . substr($s, 0, 4);
    $titulo = 'Artículos modificados del ' . $fAr($f['desde']) . ' al ' . $fAr($f['hasta']) . ($f['stock'] === 'con' ? ' (con stock)' : '');
    $filas = array_map(static fn($r) => [$r['cod'], $r['descr'], $r['fecha'], $r['dias'], $r['proveedor'], $r['moneda'], $r['costo'], $r['usuario'], $r['stock']], $rows);
    $bin = xlsx_generar([[
        'nombre' => 'Artículos', 'titulo' => $titulo, 'activa' => true,
        'cols' => [['Cod artículo', 'texto', 18], ['Descripción artículo', 'texto', 58], ['Fecha modificación', 'fecha', 14],
                   ['Días sin modificar', 'entero', 12], ['Proveedor', 'texto', 30], ['Moneda', 'texto', 8], ['Costo proveedor', 'num', 14],
                   ['Usuario', 'texto', 12], ['Stock', 'entero', 10]],
        'filas' => $filas, 'totales' => [8 => true],
    ]]);
    $nombre = 'VariacionPrecios_' . str_replace('-', '', $f['desde']) . '_' . str_replace('-', '', $f['hasta']) . '.xlsx';
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $nombre . '"');
    header('Content-Length: ' . strlen($bin));
    echo $bin;
    exit;
}

if ($esJson) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    try {
        $f = vp_filtros();
        $payload = ['ok' => true, 'filtros' => $f, 'articulos' => vp_articulos(vp_pdo(), $f), 'generado' => date('H:i:s')];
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
<title>Variación de Precios</title>
<style>
  :root{
    --bg:#111827; --panel:#0f172a; --card:#1f2937; --card2:#273347;
    --txt:#ffffff; --txt2:#e5e7eb; --txt3:#9ca3af; --txt4:#6b7280;
    --ok:#34d399; --bad:#f87171; --chip:#1e293b;
  }
  *{box-sizing:border-box}
  body{margin:0;background:var(--bg);color:var(--txt);font-family:"Segoe UI",system-ui,-apple-system,Roboto,Arial,sans-serif;font-size:14px}
  header.top{background:var(--panel);padding:14px 20px 12px;position:sticky;top:0;z-index:5;box-shadow:0 2px 10px rgba(0,0,0,.35)}
  .titlerow{display:flex;align-items:baseline;gap:14px;flex-wrap:wrap}
  h1{margin:0;font-size:20px;letter-spacing:.5px;text-transform:uppercase}
  .fecha{color:var(--txt3);font-size:13px}
  .tick{margin-left:auto;color:var(--txt4);font-size:12px}
  .back{display:inline-block;color:#e5e7eb;font-size:.9rem;font-weight:700;text-decoration:none;border:1px solid #64748b;
        border-radius:999px;padding:.4rem .9rem;background:#1e293b;line-height:1.2}
  .back:hover{color:#fff;border-color:#94a3b8;background:#334155}
  .filtros{display:flex;gap:14px;flex-wrap:wrap;align-items:flex-end;margin-top:12px}
  .grp{display:flex;flex-direction:column;gap:4px}
  .grp > span{color:var(--txt4);font-size:11px;font-weight:700;text-transform:uppercase}
  .grp .fila{display:flex;gap:6px;flex-wrap:wrap}
  .fechabox{position:relative;display:flex;align-items:center}
  .fechabox input.ftxt,.buscar{background:#0b1220;color:#e5e7eb;border:1px solid #334155;border-radius:8px;padding:7px 34px 7px 9px;font:inherit;width:9.2rem}
  .buscar{padding-right:9px;width:16rem}
  .fechabox input.ftxt.mal{border-color:var(--bad)}
  .fechabox button{position:absolute;right:4px;background:transparent;border:0;color:#94a3b8;cursor:pointer;font-size:15px;padding:4px}
  .fechabox input.fcal{position:absolute;right:0;bottom:0;width:1px;height:1px;opacity:0;border:0;padding:0;color-scheme:dark}
  .pill{background:var(--chip);color:#94a3b8;border:1px solid transparent;border-radius:8px;padding:7px 12px;font-weight:700;font-size:12.5px;cursor:pointer}
  .pill.on{background:#0c4a6e;color:#e0f2fe;border-color:#38bdf8}
  .btn{background:#0a5aa8;color:#fff;border:0;border-radius:8px;padding:8px 16px;font-weight:700;cursor:pointer;font-size:13px;text-decoration:none;display:inline-block}
  .btn.gris{background:#334155}
  .kpis{display:flex;gap:10px;flex-wrap:wrap;margin-top:12px}
  .kpi{background:var(--chip);border-radius:10px;padding:8px 14px;min-width:110px}
  .kpi span{display:block;font-size:11px;color:var(--txt3);font-weight:600;text-transform:uppercase}
  .kpi b{font-size:18px;font-weight:800}
  .err{color:#fca5a5;font-size:12px;margin-top:6px;min-height:14px}
  main{padding:16px}
  .wrap{background:var(--card);border-radius:14px;padding:6px 10px;overflow:auto}
  .dt{width:100%;border-collapse:collapse;font-size:13px}
  .dt th{text-align:left;color:var(--txt4);font-size:11px;font-weight:700;padding:8px;border-bottom:1px solid #334155;text-transform:uppercase;white-space:nowrap;cursor:pointer;user-select:none}
  .dt th.n,.dt td.n{text-align:right;font-variant-numeric:tabular-nums}
  .dt td{padding:7px 8px;border-bottom:1px solid rgba(51,65,85,.6)}
  .dt tr:hover td{background:rgba(255,255,255,.03)}
  .dt td.cod{font-family:Consolas,monospace;color:#93c5fd;white-space:nowrap}
  .viejo{color:#fca5a5;font-weight:700}
  .vacio{text-align:center;color:var(--txt3);padding:40px 12px}
</style>
</head>
<body>
<header class="top">
  <div class="titlerow">
    <a class="back" href="menu_sistema.php">← Menú</a>
    <h1>Variación de Precios</h1>
    <span class="fecha" id="rango">—</span>
    <span class="tick" id="tick"></span>
  </div>
  <div class="filtros">
    <div class="grp"><span>Modificados desde</span><div class="fechabox"><input class="ftxt" id="desde" placeholder="dd/mm/aaaa" maxlength="10" inputmode="numeric" autocomplete="off"><button type="button" data-cal="desde" title="Calendario">📅</button><input type="date" class="fcal" id="desdeCal" tabindex="-1"></div></div>
    <div class="grp"><span>Hasta</span><div class="fechabox"><input class="ftxt" id="hasta" placeholder="dd/mm/aaaa" maxlength="10" inputmode="numeric" autocomplete="off"><button type="button" data-cal="hasta" title="Calendario">📅</button><input type="date" class="fcal" id="hastaCal" tabindex="-1"></div></div>
    <div class="grp"><span>Stock</span><div class="fila" id="stock">
      <button class="pill on" data-v="con">Con stock</button><button class="pill" data-v="todos">Todos</button>
    </div></div>
    <div class="grp"><span>Buscar</span><input class="buscar" id="q" placeholder="Código, descripción, proveedor o usuario" autocomplete="off"></div>
    <div class="grp"><span>&nbsp;</span><div class="fila">
      <button class="btn" id="btnBuscar">Buscar</button>
      <a class="btn gris" id="btnExcel" href="#">Descargar Excel</a>
    </div></div>
  </div>
  <div class="kpis">
    <div class="kpi"><span>Artículos</span><b id="kN">0</b></div>
    <div class="kpi"><span>Unidades en stock</span><b id="kStk">0</b></div>
    <div class="kpi"><span>Más antiguo</span><b id="kViejo">—</b></div>
  </div>
  <div class="err" id="err"></div>
</header>
<main><div class="wrap" id="board"></div></main>

<script>
(function () {
  var board = document.getElementById('board');
  var arts = [];
  var orden = { k: 'fecha', asc: true };

  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
  function fAr(s) { return s ? s.slice(8, 10) + '/' + s.slice(5, 7) + '/' + s.slice(0, 4) : '—'; }
  function iso(d) { return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); }
  function isoAAr(s) { return /^\d{4}-\d{2}-\d{2}$/.test(s || '') ? s.slice(8, 10) + '/' + s.slice(5, 7) + '/' + s.slice(0, 4) : ''; }
  function num(v) { return Number(v || 0).toLocaleString('es-AR', { maximumFractionDigits: 2 }); }

  function normalizarFecha(id) {
    var el = document.getElementById(id);
    var v = el.value.trim();
    var m = v.match(/^(\d{1,2})[\/\-.](\d{1,2})[\/\-.](\d{2}|\d{4})$/) || v.match(/^(\d{2})(\d{2})(\d{4}|\d{2})$/);
    if (!m) { el.classList.add('mal'); return ''; }
    var d = +m[1], mes = +m[2], a = +m[3];
    if (a < 100) a += 2000;
    if (mes < 1 || mes > 12 || d < 1 || a < 2000 || a > 2100) { el.classList.add('mal'); return ''; }
    var ult = new Date(a, mes, 0).getDate();
    if (d > ult) d = ult;
    var s = a + '-' + String(mes).padStart(2, '0') + '-' + String(d).padStart(2, '0');
    el.value = isoAAr(s);
    el.classList.remove('mal');
    return s;
  }
  function sel(id) { var b = document.querySelector('#' + id + ' .pill.on'); return b ? b.dataset.v : ''; }
  function qs() {
    return 'desde=' + encodeURIComponent(normalizarFecha('desde')) + '&hasta=' + encodeURIComponent(normalizarFecha('hasta')) +
      '&stock=' + encodeURIComponent(sel('stock'));
  }

  function filtrados() {
    var t = document.getElementById('q').value.trim().toLowerCase();
    var lista = !t ? arts.slice() : arts.filter(function (a) { return (a.cod + ' ' + a.descr + ' ' + a.usuario + ' ' + a.proveedor).toLowerCase().indexOf(t) >= 0; });
    var k = orden.k, s = orden.asc ? 1 : -1;
    lista.sort(function (a, b) { var x = a[k], y = b[k]; return (x < y ? -1 : x > y ? 1 : 0) * s; });
    return lista;
  }

  function pintar() {
    var lista = filtrados();
    var stk = 0, viejo = '';
    lista.forEach(function (a) { stk += a.stock; if (!viejo || a.fecha < viejo) viejo = a.fecha; });
    document.getElementById('kN').textContent = lista.length.toLocaleString('es-AR');
    document.getElementById('kStk').textContent = num(stk);
    document.getElementById('kViejo').textContent = viejo ? fAr(viejo) : '—';
    if (!lista.length) { board.innerHTML = '<div class="vacio">Sin artículos para estos filtros.</div>'; return; }
    var cols = [['cod', 'Código', ''], ['descr', 'Descripción', ''], ['fecha', 'Fecha modificación', ''], ['dias', 'Días', 'n'],
      ['proveedor', 'Proveedor', ''], ['costo', 'Costo', 'n'], ['usuario', 'Usuario', ''], ['stock', 'Stock', 'n']];
    var html = '<table class="dt"><thead><tr>' + cols.map(function (c) {
      return '<th class="' + c[2] + '" data-k="' + c[0] + '">' + c[1] + (orden.k === c[0] ? (orden.asc ? ' ▲' : ' ▼') : '') + '</th>';
    }).join('') + '</tr></thead><tbody>';
    lista.forEach(function (a) {
      html += '<tr><td class="cod">' + esc(a.cod) + '</td><td>' + esc(a.descr) + '</td><td>' + fAr(a.fecha) + '</td>' +
        '<td class="n' + (a.dias > 180 ? ' viejo' : '') + '">' + a.dias + '</td><td>' + esc(a.proveedor) + '</td>' +
        '<td class="n">' + esc(a.moneda) + ' ' + Number(a.costo).toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + '</td>' +
        '<td>' + esc(a.usuario) + '</td><td class="n">' + num(a.stock) + '</td></tr>';
    });
    board.innerHTML = html + '</tbody></table>';
  }

  function cargar() {
    var malas = ['desde', 'hasta'].filter(function (id) { return !normalizarFecha(id); });
    if (malas.length) {
      document.getElementById('err').textContent = 'Revisá las fechas: escribilas como dd/mm/aaaa';
      return;
    }
    document.getElementById('err').textContent = '';
    document.getElementById('tick').textContent = 'cargando…';
    var q = qs();
    try { history.replaceState(null, '', 'variacion_precios.php?' + q); } catch (e) {}
    fetch('variacion_precios.php?format=json&' + q, { credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) { return r.json(); })
      .then(function (j) {
        if (!j || !j.ok) throw new Error(j && j.error ? j.error : 'sin respuesta');
        arts = j.articulos || [];
        document.getElementById('rango').textContent = fAr(j.filtros.desde) + ' al ' + fAr(j.filtros.hasta);
        document.getElementById('tick').textContent = 'act. ' + j.generado;
        pintar();
      })
      .catch(function (err) {
        document.getElementById('err').textContent = String(err.message || err);
        document.getElementById('tick').textContent = '';
      });
  }

  document.getElementById('stock').addEventListener('click', function (e) {
    var b = e.target.closest('.pill');
    if (!b) return;
    document.querySelectorAll('#stock .pill').forEach(function (x) { x.classList.toggle('on', x === b); });
    cargar();
  });
  board.addEventListener('click', function (e) {
    var th = e.target.closest('th[data-k]');
    if (!th) return;
    orden = { k: th.dataset.k, asc: orden.k === th.dataset.k ? !orden.asc : true };
    pintar();
  });
  document.getElementById('q').addEventListener('input', pintar);
  document.getElementById('btnBuscar').onclick = cargar;
  document.getElementById('btnExcel').onclick = function (e) {
    e.preventDefault();
    if (!normalizarFecha('desde') || !normalizarFecha('hasta')) { document.getElementById('err').textContent = 'Revisá las fechas Desde / Hasta'; return; }
    location.href = 'variacion_precios.php?csv=xlsx&' + qs() + '&q=' + encodeURIComponent(document.getElementById('q').value.trim());
  };

  var p = new URLSearchParams(location.search);
  var hoy = new Date();
  document.getElementById('desde').value = isoAAr(p.get('desde') || iso(new Date(hoy.getFullYear() - 1, 0, 1)));
  document.getElementById('hasta').value = isoAAr(p.get('hasta') || iso(hoy));
  if (p.get('stock')) document.querySelectorAll('#stock .pill').forEach(function (b) { b.classList.toggle('on', b.dataset.v === p.get('stock')); });
  ['desde', 'hasta'].forEach(function (id) {
    var el = document.getElementById(id);
    var cal = document.getElementById(id + 'Cal');
    el.addEventListener('blur', function () { normalizarFecha(id); });
    el.addEventListener('keydown', function (e) { if (e.key === 'Enter') { normalizarFecha(id); cargar(); } });
    el.addEventListener('input', function (e) {
      if (!/^\d$/.test(e.data || '')) return;
      if (/^\d{2}$/.test(el.value) || /^\d{1,2}\/\d{2}$/.test(el.value)) el.value += '/';
    });
    cal.addEventListener('change', function () { if (cal.value) { el.value = isoAAr(cal.value); normalizarFecha(id); } });
  });
  document.querySelectorAll('[data-cal]').forEach(function (b) {
    b.onclick = function () {
      var id = b.dataset.cal, cal = document.getElementById(id + 'Cal');
      cal.value = normalizarFecha(id) || '';
      if (typeof cal.showPicker === 'function') { try { cal.showPicker(); return; } catch (e) {} }
      cal.focus(); cal.click();
    };
  });
  cargar();
})();
</script>
</body>
</html>
