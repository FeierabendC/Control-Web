<?php
/**
 * Preliminar PDF (HTML imprimible) — formato tipo Bejerman.
 * Estado de Cuentas Corrientes / Composición de Saldos acreedoras.
 */
date_default_timezone_set('America/Argentina/Buenos_Aires');
@set_time_limit(180);

require_once __DIR__ . '/menu_sistema_auth.inc.php';
require_once __DIR__ . '/ctacte_proveedores_motor.php';

menu_sistema_require('ctacte_prov', false);

$error = null;
$f = null;
$data = null;
try {
    $f = ctcp_filtros($_GET);
    $data = ctcp_consultar(ctcp_pdo(), $f);
} catch (Throwable $e) {
    $error = $e->getMessage();
}

$autoPrint = isset($_GET['print']);
$embed = isset($_GET['embed']);
$esComp = $f && $f['tipo'] === 'composicion';
$titulo = $esComp
    ? 'Composición de Saldos de Cuentas Corrientes Acreedoras'
    : 'Estado de Cuentas Corrientes Acreedoras';

$provTxt = 'Proveedores: Todos';
if ($f && !$f['todos']) {
    $raz = '';
    if (!empty($data['proveedores'][0]['raz'])) {
        $raz = ' ' . $data['proveedores'][0]['raz'];
    }
    $provTxt = 'Proveedores: ' . $f['pro'] . ' - ' . $f['pro'] . $raz;
}
$rangoTxt = '';
if ($f && ($f['desde'] || $f['hasta'])) {
    $rangoTxt = 'Emisión: '
        . ($f['desde'] ? ctcp_f_ar($f['desde'], false) : '…')
        . ' a '
        . ($f['hasta'] ? ctcp_f_ar($f['hasta'], false) : '…');
    if ($esComp && $f['hasta']) {
        $rangoTxt .= ' · Saldo al cierre ' . ctcp_f_ar($f['hasta'], false);
    }
} elseif ($esComp) {
    $rangoTxt = 'Saldo actual (hoy)';
}

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= ctcp_h($titulo) ?></title>
<style>
  @page { size: A4 portrait; margin: 10mm 8mm 12mm 8mm; }
  * { box-sizing: border-box; }
  body {
    margin: 0;
    font-family: Arial, Helvetica, sans-serif;
    font-size: 8pt;
    color: #000;
    background: #fff;
  }
  .pager {
    display: none;
    align-items: center;
    justify-content: center;
    gap: 10px;
    padding: 8px 12px;
    background: #e8eef5;
    border-bottom: 1px solid #c5d3e0;
    position: sticky;
    top: 0;
    z-index: 5;
    font-family: "Segoe UI", Arial, sans-serif;
    font-size: 13px;
  }
  .pager button {
    border: 1px solid #9eb0c4;
    background: #fff;
    border-radius: 8px;
    padding: 6px 12px;
    font-weight: 700;
    cursor: pointer;
    color: #16324a;
  }
  .pager button:disabled { opacity: .4; cursor: default; }
  .pager .info { font-weight: 700; color: #16324a; min-width: 110px; text-align: center; }
  .a4-page {
    background: #fff;
  }
  .toolbar {
    display: flex; gap: 8px; flex-wrap: wrap; align-items: center;
    padding: 8px 12px; background: #f4f7fb; border-bottom: 1px solid #cfd8e3;
    position: sticky; top: 0; z-index: 2;
  }
  .toolbar button, .toolbar a {
    font-family: inherit; font-weight: 700; font-size: 12px;
    border: 1px solid #9eb0c4; background: #fff; color: #16324a;
    border-radius: 8px; padding: 7px 12px; cursor: pointer; text-decoration: none;
  }
  .toolbar button.primary { background: #0a4f96; color: #fff; border-color: #0a4f96; }
  .err { margin: 16px; padding: 12px; background: #fde8e4; color: #8a2b1a; border-radius: 8px; }
  .sheet { padding: 8px 12px 20px; }
  .toprow {
    display: flex; justify-content: space-between; align-items: flex-start;
    margin-bottom: 4px; font-size: 9pt;
  }
  .empresa { font-weight: 700; }
  .fecha { text-align: right; }
  h1 {
    margin: 6px 0 4px; text-align: center; font-size: 11.5pt; font-weight: 700;
  }
  .filtros {
    text-align: center; font-size: 9pt; margin-bottom: 8px;
  }
  .prov-tit {
    font-weight: 700; font-style: italic; margin: 10px 0 4px; font-size: 9.5pt;
  }
  table {
    width: 100%;
    border-collapse: collapse;
    font-variant-numeric: tabular-nums;
  }
  thead {
    background: #fff;
  }
  thead th {
    border: 0;
    padding: 5px 5px 5px;
    font-size: 8pt;
    font-weight: 700;
    text-align: left;
    white-space: nowrap;
    color: #000;
    background: #fff;
    border-top: 1px solid #000;
    border-bottom: 2px solid #000;
  }
  thead th:first-child { border-left: 1px solid #000; }
  thead th:last-child { border-right: 3px solid #000; }
  td {
    padding: 2px 4px;
    vertical-align: top;
    white-space: nowrap;
  }
  .r { text-align: right; }
  .c { text-align: center; }
  tr.tot td {
    border-top: 1px solid #000;
    font-weight: 700;
    padding-top: 4px;
  }
  tr.totgen td {
    border-top: 1px solid #000;
    border-bottom: 1px solid #000;
    font-weight: 700;
    padding-top: 4px;
    padding-bottom: 4px;
  }
  .muted { color: #444; }
  @media print {
    .toolbar, .pager { display: none !important; }
    .sheet { padding: 0; }
    .a4-page { display: block !important; page-break-after: always; box-shadow: none; margin: 0; height: auto !important; overflow: visible !important; }
    .a4-page:last-child { page-break-after: auto; }
  }
  <?php if ($embed): ?>
  .toolbar { display: none !important; }
  .pager { display: flex; }
  body { background: #cfd8e3; }
  .sheet-wrap {
    padding: 12px;
    display: flex;
    justify-content: center;
  }
  .a4-page {
    width: 210mm;
    height: 297mm;
    overflow: hidden;
    box-shadow: 0 8px 24px rgba(0,0,0,.15);
    margin: 0 auto;
    padding: 10mm 8mm;
  }
  .a4-page .sheet { padding: 0; }
  <?php endif; ?>
</style>
</head>
<body>
<?php if (!$embed): ?>
<div class="toolbar">
  <button type="button" class="primary" id="btnPrintPdf">Imprimir / Guardar PDF</button>
  <a href="ctacte_proveedores.php">Volver</a>
</div>
<script>
(function () {
  function imprimirLimpio() {
    var sheet = document.querySelector('.sheet');
    if (!sheet) { window.print(); return; }
    var w = window.open('about:blank', '_blank', 'noopener,noreferrer');
    if (!w) { window.print(); return; }
    var html = '<!DOCTYPE html><html><head><meta charset="utf-8"><title>'
      + document.title.replace(/</g, '') + '</title><style>'
      + Array.prototype.map.call(document.querySelectorAll('style'), function (s) { return s.innerHTML; }).join('\n')
      + '</style></head><body>' + sheet.outerHTML
      + '<script>window.onload=function(){window.focus();window.print();};<\/script></body></html>';
    w.document.open();
    w.document.write(html);
    w.document.close();
  }
  var b = document.getElementById('btnPrintPdf');
  if (b) b.addEventListener('click', imprimirLimpio);
})();
</script>
<?php endif; ?>
<?php if ($embed && !$error): ?>
<div class="pager" id="pager">
  <button type="button" id="btnPrev" disabled>« Anterior</button>
  <span class="info" id="pagerInfo">Hoja 1 de 1</span>
  <button type="button" id="btnNext" disabled>Siguiente »</button>
</div>
<?php endif; ?>
<?php if ($error): ?>
  <div class="err"><?= ctcp_h($error) ?></div>
<?php else: ?>
<div class="sheet-wrap" id="sheetWrap">
<div class="sheet" id="sheetSrc">
  <div class="toprow">
    <div class="empresa">BSRL - BARRIOS COMPUTACION S.R.L.</div>
    <div class="fecha"><?= ctcp_h(ctcp_fecha_larga()) ?></div>
  </div>
  <h1><?= ctcp_h($titulo) ?></h1>
  <div class="filtros">
    <?= ctcp_h($provTxt) ?>
    <?php if ($rangoTxt): ?><br><span class="muted"><?= ctcp_h($rangoTxt) ?></span><?php endif; ?>
    <?php if ($f && $f['solo_saldo']): ?><br><span class="muted">Solo comprobantes con saldo</span><?php endif; ?>
  </div>

<?php if ($esComp): ?>
  <table id="tblInf">
    <thead>
      <tr>
        <th>Fecha</th>
        <th>Comprobante</th>
        <th>Cuota</th>
        <th>Vto.</th>
        <th>Contab.</th>
        <th>Condición de Pago</th>
        <th>Rec/Nro Int</th>
        <th class="r">Importe Orig.</th>
        <th class="r">Importe</th>
        <th class="r">Mora</th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($data['proveedores'] as $p): ?>
      <tr><td colspan="10" class="prov-tit">Proveedor: <?= ctcp_h($p['pro'] . ' ' . $p['raz']) ?></td></tr>
      <?php foreach ($p['filas'] as $r): ?>
      <tr>
        <td><?= ctcp_h(ctcp_f_ar($r['fecha'])) ?></td>
        <td><?= ctcp_h($r['comp']) ?></td>
        <td></td>
        <td><?= ctcp_h(ctcp_f_ar($r['vto'] ?? '')) ?></td>
        <td><?= ctcp_h(ctcp_f_ar($r['contab'] ?? '')) ?></td>
        <td><?= ctcp_h($r['cond'] ?? '') ?></td>
        <td></td>
        <td class="r"><?= ctcp_h(ctcp_money_pdf($r['orig'])) ?></td>
        <td class="r"><?= ctcp_h(ctcp_money_pdf($r['saldo'])) ?></td>
        <td class="r"><?= $r['mora'] ? ctcp_h(number_format((int)$r['mora'], 0, ',', '.')) : '' ?></td>
      </tr>
      <?php endforeach; ?>
      <tr class="tot">
        <td colspan="7"></td>
        <td class="r">Total:</td>
        <td class="r"><?= ctcp_h(ctcp_money_pdf($p['total'])) ?></td>
        <td></td>
      </tr>
    <?php endforeach; ?>
      <tr class="totgen">
        <td colspan="7"></td>
        <td class="r">Total General:</td>
        <td class="r"><?= ctcp_h(ctcp_money_pdf($data['total'])) ?></td>
        <td></td>
      </tr>
    </tbody>
  </table>

<?php else: ?>
  <?php
    $totDebe = 0.0;
    $totHaber = 0.0;
    foreach ($data['proveedores'] as $p) {
        $totDebe = round($totDebe + (float)$p['tot_debe'], 2);
        $totHaber = round($totHaber + (float)$p['tot_haber'], 2);
    }
  ?>
  <table id="tblInf">
    <thead>
      <tr>
        <th>Fecha</th>
        <th>Comprobante</th>
        <th>Cuota</th>
        <th>Vto.</th>
        <th>Contab.</th>
        <th>C. Pago</th>
        <th>Rec/Nro Int</th>
        <th class="r">Debe</th>
        <th class="r">Haber</th>
        <th class="r">Saldo</th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($data['proveedores'] as $p): ?>
      <tr><td colspan="10" class="prov-tit">Proveedor: <?= ctcp_h($p['pro'] . ' ' . $p['raz']) ?></td></tr>
      <?php if (abs((float)$p['saldo_ant']) > 0.01 || !empty($p['filas'])): ?>
      <tr>
        <td colspan="7" class="muted">Saldo anterior</td>
        <td></td><td></td>
        <td class="r"><?= ctcp_h(ctcp_money_pdf($p['saldo_ant'])) ?></td>
      </tr>
      <?php endif; ?>
      <?php foreach ($p['filas'] as $r): ?>
      <tr>
        <td><?= ctcp_h(ctcp_f_ar($r['fecha'])) ?></td>
        <td><?= ctcp_h($r['comp']) ?></td>
        <td></td>
        <td><?= ctcp_h(ctcp_f_ar($r['vto'] ?? '')) ?></td>
        <td><?= ctcp_h(ctcp_f_ar($r['contab'] ?? '')) ?></td>
        <td><?= ctcp_h($r['cpg'] ?? '') ?></td>
        <td></td>
        <td class="r"><?= $r['debe'] ? ctcp_h(ctcp_money_pdf($r['debe'])) : '' ?></td>
        <td class="r"><?= $r['haber'] ? ctcp_h(ctcp_money_pdf($r['haber'])) : '' ?></td>
        <td class="r"><?= ctcp_h(ctcp_money_pdf($r['saldo'])) ?></td>
      </tr>
      <?php endforeach; ?>
      <tr class="tot">
        <td colspan="7"></td>
        <td class="r"><?= ctcp_h(ctcp_money_pdf($p['tot_debe'])) ?></td>
        <td class="r"><?= ctcp_h(ctcp_money_pdf($p['tot_haber'])) ?></td>
        <td class="r"><?= ctcp_h(ctcp_money_pdf($p['saldo'])) ?></td>
      </tr>
    <?php endforeach; ?>
      <tr class="totgen">
        <td colspan="6"></td>
        <td class="r">Total General:</td>
        <td class="r"><?= ctcp_h(ctcp_money_pdf($totDebe)) ?></td>
        <td class="r"><?= ctcp_h(ctcp_money_pdf($totHaber)) ?></td>
        <td class="r"><?= ctcp_h(ctcp_money_pdf($data['total'])) ?></td>
      </tr>
    </tbody>
  </table>
<?php endif; ?>

<?php if (!$data['proveedores']): ?>
  <p class="muted" style="text-align:center;margin-top:24px">Sin comprobantes para los filtros indicados.</p>
<?php endif; ?>
</div>
</div>
<?php if ($embed): ?>
<script>
(function () {
  var embed = true;
  var src = document.getElementById('sheetSrc');
  var wrap = document.getElementById('sheetWrap');
  var pagerInfo = document.getElementById('pagerInfo');
  var btnPrev = document.getElementById('btnPrev');
  var btnNext = document.getElementById('btnNext');
  if (!src || !wrap) return;

  var tbl = document.getElementById('tblInf');
  if (!tbl) {
    src.className = 'a4-page sheet';
    return;
  }

  var thead = tbl.querySelector('thead');
  var rows = Array.prototype.slice.call(tbl.querySelector('tbody').rows);
  var headHtml = src.querySelector('.toprow').outerHTML
    + src.querySelector('h1').outerHTML
    + src.querySelector('.filtros').outerHTML;

  var pagesRows = [];
  var cur = [];
  var probe = document.createElement('div');
  probe.className = 'a4-page';
  probe.style.position = 'absolute';
  probe.style.left = '-9999px';
  probe.style.visibility = 'hidden';
  probe.innerHTML = headHtml + '<table><thead>' + thead.innerHTML + '</thead><tbody></tbody></table>';
  document.body.appendChild(probe);
  var maxH = probe.clientHeight;
  var probeBody = probe.querySelector('tbody');

  function fits(extraRow) {
    probeBody.innerHTML = '';
    cur.forEach(function (r) { probeBody.appendChild(r.cloneNode(true)); });
    if (extraRow) probeBody.appendChild(extraRow.cloneNode(true));
    return probe.scrollHeight <= maxH + 1;
  }

  rows.forEach(function (r) {
    if (cur.length && !fits(r)) {
      pagesRows.push(cur);
      cur = [];
    }
    cur.push(r);
  });
  if (cur.length) pagesRows.push(cur);
  document.body.removeChild(probe);

  if (!pagesRows.length) pagesRows = [[]];

  wrap.innerHTML = '';
  var pages = pagesRows.map(function (rs, idx) {
    var page = document.createElement('div');
    page.className = 'a4-page';
    page.dataset.page = String(idx + 1);
    var sheet = document.createElement('div');
    sheet.className = 'sheet';
    sheet.innerHTML = headHtml
      + '<div class="muted" style="text-align:right;margin-bottom:4px">Hoja ' + (idx + 1) + ' de ' + pagesRows.length + '</div>'
      + '<table><thead>' + thead.innerHTML + '</thead><tbody></tbody></table>';
    var tb = sheet.querySelector('tbody');
    rs.forEach(function (r) { tb.appendChild(r.cloneNode(true)); });
    page.appendChild(sheet);
    wrap.appendChild(page);
    return page;
  });

  var pageIdx = 0;
  function show(i) {
    pageIdx = Math.max(0, Math.min(pages.length - 1, i));
    pages.forEach(function (p, n) { p.style.display = n === pageIdx ? 'block' : 'none'; });
    if (pagerInfo) pagerInfo.textContent = 'Hoja ' + (pageIdx + 1) + ' de ' + pages.length;
    if (btnPrev) btnPrev.disabled = pageIdx <= 0;
    if (btnNext) btnNext.disabled = pageIdx >= pages.length - 1;
  }
  if (btnPrev) btnPrev.addEventListener('click', function () { show(pageIdx - 1); });
  if (btnNext) btnNext.addEventListener('click', function () { show(pageIdx + 1); });
  show(0);
})();
</script>
<?php endif; ?>
<?php endif; ?>
<?php if ($autoPrint && !$error): ?>
<script>window.addEventListener('load', function () { window.print(); });</script>
<?php endif; ?>
</body>
</html>
