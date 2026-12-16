<?php
/**
 * PDF imprimible del Análisis de operaciones de ventas (formato Bejerman).
 * vista=general|articulos|servicios|todos
 */
date_default_timezone_set('America/Argentina/Buenos_Aires');
@set_time_limit(120);

require_once __DIR__ . '/menu_sistema_auth.inc.php';
require_once __DIR__ . '/libro_iva_bejerman_vista.inc.php';

menu_sistema_require('libro_iva', false);

$vistasOk = ['general', 'articulos', 'servicios', 'todos'];
$vista = (string)($_GET['vista'] ?? 'todos');
if (!in_array($vista, $vistasOk, true)) {
    $vista = 'todos';
}
$mes = (int)($_GET['mes'] ?? 0);
$anio = (int)($_GET['anio'] ?? 0);

$error = null;
$data = null;
try {
    $data = libiva_consultar(libiva_pdo(), $mes, $anio);
} catch (Throwable $e) {
    $error = $e->getMessage();
}

$keys = $vista === 'todos' ? ['general', 'articulos', 'servicios'] : [$vista];
$titulo = 'Análisis de Operaciones de Ventas';
if ($data && $vista !== 'todos') {
    $titulo .= ' — ' . $data['vistas'][$vista]['titulo'];
}
$fechaLarga = libiva_fecha_larga();

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<title><?= libiva_h($titulo) ?></title>
<style>
  @page { size: A4 portrait; margin: 12mm 10mm; }
  * { box-sizing: border-box; }
  body { margin: 0; background: #fff; }
  .toolbar { display: flex; gap: 8px; align-items: center; padding: 8px 12px; background: #f4f7fb; border-bottom: 1px solid #cfd8e3; position: sticky; top: 0; }
  .toolbar button, .toolbar a { font-family: "Segoe UI", Arial, sans-serif; font-weight: 700; font-size: 12px; border: 1px solid #9eb0c4; background: #fff; color: #16324a; border-radius: 8px; padding: 7px 12px; cursor: pointer; text-decoration: none; }
  .toolbar button.primary { background: #0a4f96; color: #fff; border-color: #0a4f96; }
  .err { margin: 16px; padding: 12px; background: #fde8e4; color: #8a2b1a; border-radius: 8px; font-family: "Segoe UI", Arial, sans-serif; }
  .corte { page-break-after: always; }
  .corte:last-child { page-break-after: auto; }
  <?= libiva_css_informe() ?>
  @media print { .toolbar { display: none !important; } .papel { padding: 0; } }
</style>
</head>
<body>
<div class="toolbar">
  <button type="button" class="primary" onclick="window.print()">Imprimir / Guardar PDF</button>
  <a href="libro_iva_bejerman.php?mes=<?= (int)$mes ?>&amp;anio=<?= (int)$anio ?>">Volver</a>
</div>
<?php if ($error): ?>
  <div class="err"><?= libiva_h($error) ?></div>
<?php else: ?>
  <?php foreach ($keys as $k): ?>
    <div class="corte"><?= libiva_html_informe($data['vistas'][$k], $data['periodo']['periodo'], $fechaLarga) ?></div>
  <?php endforeach; ?>
<?php endif; ?>
</body>
</html>
