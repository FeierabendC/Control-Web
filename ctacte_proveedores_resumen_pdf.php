<?php
/**
 * Resumen de Cuentas Corrientes Acreedoras — preliminar PDF (HTML).
 * Respeta emisión Desde/Hasta.
 * “Solo con saldo” no oculta proveedores con Importes Originales en el período
 * (aunque vencido/a vencer den 0), igual que Bejerman.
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
    // El resumen no usa tipo estado/composición; solo fechas + solo_saldo + pro.
    $data = ctcp_resumen(ctcp_pdo(), $f);
} catch (Throwable $e) {
    $error = $e->getMessage();
}

$embed = isset($_GET['embed']);
$titulo = 'Resumen de Cuentas Corrientes Acreedoras';
$periodo = $data['periodo'] ?? '';

$fmt = static function ($n, bool $blankZero = false): string {
    $n = (float)$n;
    if ($blankZero && abs($n) < 0.005) {
        return '';
    }
    return number_format($n, 2, ',', '.');
};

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
  .sheet { padding: 6px 10px 16px; }
  .toprow {
    display: flex; justify-content: space-between; align-items: flex-start;
    margin-bottom: 2px; font-size: 9pt;
  }
  .empresa { font-weight: 700; }
  .fecha { text-align: right; }
  h1 {
    margin: 4px 0 2px; text-align: center; font-size: 12pt; font-weight: 700;
  }
  .periodo { text-align: left; font-size: 9pt; margin: 2px 0 8px; }
  table {
    width: 100%;
    border-collapse: collapse;
    font-variant-numeric: tabular-nums;
  }
  thead th {
    font-size: 8pt;
    font-weight: 700;
    white-space: nowrap;
    color: #000;
    background: #fff;
    border: 0;
  }
  thead th.prov {
    text-align: left;
    vertical-align: middle;
    padding: 8px 8px;
    border-top: 1px solid #000;
    border-left: 1px solid #000;
    border-bottom: 3px solid #000;
  }
  thead th.ttl {
    text-align: center;
    vertical-align: bottom;
    height: 16px;
    padding: 6px 6px 1px;
    line-height: 1.15;
    border-top: 1px solid #000;
  }
  thead th.gap {
    border-top: 1px solid #000;
    padding: 0;
    height: 16px;
  }
  thead th.sub {
    text-align: right;
    vertical-align: top;
    height: 16px;
    padding: 3px 8px 7px;
    line-height: 1.15;
    border-bottom: 3px solid #000;
  }
  thead th.split { border-left: 1px solid #000; }
  thead th.last { border-right: 3px solid #000; }
  td {
    padding: 2px 3px;
    vertical-align: top;
    white-space: nowrap;
    font-size: 7.5pt;
  }
  td.prov { white-space: normal; max-width: 160px; }
  .r { text-align: right; }
  .c { text-align: center; }
  .ast { display: inline-block; width: 10px; text-align: center; }
  tr.tot td {
    border-top: 1.5px solid #000;
    font-weight: 700;
    padding-top: 5px;
  }
  .sep-col { border-left: 1.5px solid #000; }
  @media print {
    .toolbar { display: none !important; }
    body { background: #fff !important; }
    .sheet-wrap, .a4-page { width: auto !important; min-height: 0 !important; box-shadow: none !important; padding: 0 !important; }
    .sheet { padding: 0; }
  }
  <?php if ($embed): ?>
  .toolbar { display: none !important; }
  body { background: #cfd8e3; }
  .sheet-wrap { padding: 12px; display: flex; justify-content: center; }
  .a4-page {
    width: 210mm;
    min-height: 297mm;
    background: #fff;
    box-shadow: 0 8px 24px rgba(0,0,0,.15);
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
    var w = window.open('about:blank', '_blank');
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

<?php if ($error): ?>
  <div class="err"><?= ctcp_h($error) ?></div>
<?php else: ?>
<?php if ($embed): ?><div class="sheet-wrap"><div class="a4-page"><?php endif; ?>
<div class="sheet">
  <div class="toprow">
    <div class="empresa">BSRL - BARRIOS COMPUTACION S.R.L.</div>
    <div class="fecha"><?= ctcp_h(ctcp_fecha_larga()) ?></div>
  </div>
  <h1><?= ctcp_h($titulo) ?></h1>
  <div class="periodo">Período de emisión: <?= ctcp_h($periodo) ?></div>

  <table>
    <thead>
      <tr class="grp">
        <th rowspan="2" class="prov">Proveedor</th>
        <th colspan="2" class="ttl">Importes Originales</th>
        <th class="gap"></th>
        <th colspan="2" class="ttl split">Saldos de Comprobantes</th>
        <th class="gap last"></th>
      </tr>
      <tr class="sub">
        <th class="sub">Debe</th>
        <th class="sub">Haber</th>
        <th class="sub">Total</th>
        <th class="sub split">Vencido</th>
        <th class="sub">a Vencer</th>
        <th class="sub last">Total</th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($data['proveedores'] as $p): ?>
      <tr>
        <td class="prov"><?= ctcp_h($p['pro'] . '  ' . $p['raz']) ?></td>
        <td class="r"><?= ctcp_h($fmt($p['debe'])) ?></td>
        <td class="r"><?= ctcp_h($fmt($p['haber'])) ?></td>
        <td class="r"><?= ctcp_h($fmt($p['total_imp'])) ?><span class="ast"><?= !empty($p['asterisco']) ? '*' : '' ?></span></td>
        <td class="r sep-col"><?= ctcp_h($fmt(-$p['vencido'], true)) ?></td>
        <td class="r"><?= ctcp_h($fmt(-$p['a_vencer'], true)) ?></td>
        <td class="r"><?= ctcp_h($fmt(-$p['total_saldo'], true)) ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$data['proveedores']): ?>
      <tr><td colspan="7">Sin proveedores para esos filtros.</td></tr>
    <?php else: ?>
      <?php $t = $data['totales']; ?>
      <tr class="tot">
        <td>TOTAL</td>
        <td class="r"><?= ctcp_h($fmt($t['debe'])) ?></td>
        <td class="r"><?= ctcp_h($fmt($t['haber'])) ?></td>
        <td class="r"><?= ctcp_h($fmt($t['total_imp'])) ?></td>
        <td class="r sep-col"><?= ctcp_h($fmt(-$t['vencido'], true)) ?></td>
        <td class="r"><?= ctcp_h($fmt(-$t['a_vencer'], true)) ?></td>
        <td class="r"><?= ctcp_h($fmt(-$t['total_saldo'], true)) ?></td>
      </tr>
    <?php endif; ?>
    </tbody>
  </table>
</div>
<?php if ($embed): ?></div></div><?php endif; ?>
<?php endif; ?>
</body>
</html>
