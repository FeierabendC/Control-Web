<?php
/**
 * Libro IVA Bejerman — Análisis de operaciones de ventas por mes de DDJJ.
 * Tres cortes: General, Artículos y Servicio técnico.
 */
date_default_timezone_set('America/Argentina/Buenos_Aires');
@set_time_limit(120);

require_once __DIR__ . '/menu_sistema_auth.inc.php';
require_once __DIR__ . '/libro_iva_bejerman_vista.inc.php';

menu_sistema_require('libro_iva', false);

$ahora = new DateTimeImmutable('now');
$mes = isset($_GET['mes']) ? (int)$_GET['mes'] : (int)$ahora->format('n');
$anio = isset($_GET['anio']) ? (int)$_GET['anio'] : (int)$ahora->format('Y');
$pidio = isset($_GET['mes']) || isset($_GET['anio']);

$error = null;
$data = null;
if ($pidio) {
    try {
        $data = libiva_consultar(libiva_pdo(), $mes, $anio);
        $mes = $data['periodo']['mes'];
        $anio = $data['periodo']['anio'];
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

$anioMax = (int)$ahora->format('Y');
$fechaLarga = libiva_fecha_larga($ahora);
header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Libro IVA Bejerman</title>
<style>
  :root{--bg:#e8eef5;--ink:#16324a;--muted:#5b6f82;--line:#d7e2ec;--accent:#0d74d1}
  *{box-sizing:border-box}
  body{margin:0;background:var(--bg);color:var(--ink);font-family:"Segoe UI",system-ui,sans-serif;font-size:14px}
  header.top{background:linear-gradient(135deg,#0a5aa8,#0d74d1);color:#fff;padding:14px 20px;box-shadow:0 4px 16px rgba(5,40,90,.16)}
  .titlerow{display:flex;align-items:baseline;gap:14px;flex-wrap:wrap}
  h1{margin:0;font-size:1.15rem}
  .fecha{color:rgba(255,255,255,.85);font-size:13px}
  .back{margin-left:auto;color:#0a4f96;font-weight:700;text-decoration:none;border:1px solid #fff;border-radius:999px;padding:.4rem .9rem;background:#fff}
  main{max-width:1100px;margin:0 auto;padding:16px 16px 48px}
  .card{background:#fff;border:1px solid var(--line);border-radius:14px;padding:16px 18px;margin-bottom:14px;box-shadow:0 6px 18px rgba(22,50,74,.05)}
  .ayuda{margin:0 0 12px;color:var(--muted);font-size:13px;line-height:1.45}
  form.f{display:flex;flex-wrap:wrap;gap:12px;align-items:flex-end}
  label.fld{display:flex;flex-direction:column;gap:4px;font-size:11px;font-weight:700;letter-spacing:.04em;text-transform:uppercase;color:var(--muted)}
  select{height:38px;border:1px solid #c5d3e0;border-radius:8px;padding:0 8px;font:inherit;background:#fff;color:var(--ink)}
  button,.btn{height:38px;border:0;border-radius:8px;padding:0 14px;font-weight:700;cursor:pointer;text-decoration:none;display:inline-flex;align-items:center}
  button{background:#0a5aa8;color:#fff}
  .btn{background:#fff;color:#0a4f96;border:1px solid #9eb6cc;font-size:13px}
  .acts{display:flex;flex-wrap:wrap;gap:8px;margin-top:12px}
  .ok,.mal{border-radius:12px;padding:14px 16px}
  .ok{background:#e7f6ec;color:#146c36;border:1px solid #b7e0c4}
  .mal{background:#fde8e4;color:#8a2b1a;border:1px solid #f0c2b8}
  .sello{display:flex;align-items:center;gap:12px;margin-bottom:10px}
  .sello b{font-size:22px;letter-spacing:.04em}
  .sello span{font-size:14px}
  table.ctrl{width:100%;border-collapse:collapse;font-size:13px;font-variant-numeric:tabular-nums}
  table.ctrl th,table.ctrl td{padding:4px 8px;text-align:right}
  table.ctrl th:first-child,table.ctrl td:first-child{text-align:left}
  table.ctrl th{font-size:11px;text-transform:uppercase;letter-spacing:.03em;opacity:.8}
  table.ctrl td.suma{font-weight:700}
  .nota{margin:8px 0 0;font-size:13px}
  .hoja{border:1px solid #c5d0dc;border-radius:10px;overflow:auto;margin-top:14px;box-shadow:0 8px 20px rgba(22,50,74,.06)}
  table.fuera{width:100%;border-collapse:collapse;margin-top:8px;font-size:13px}
  table.fuera td{padding:3px 6px;border-bottom:1px solid var(--line)}
  table.fuera td.r{text-align:right;font-variant-numeric:tabular-nums}
  <?= libiva_css_informe() ?>
</style>
</head>
<body>
<header class="top">
  <div class="titlerow">
    <h1>Libro IVA Bejerman</h1>
    <span class="fecha"><?= libiva_h($fechaLarga) ?></span>
    <a class="back" href="menu_sistema.php">← Menú</a>
  </div>
</header>
<main>
  <section class="card">
    <p class="ayuda">Análisis de operaciones de ventas del mes de DDJJ. El General es el informe de Bejerman. Artículos y Servicio técnico son los dos cortes: juntos tienen que dar el mismo neto y el mismo IVA que el General.</p>
    <form class="f" method="get">
      <label class="fld">Mes
        <select name="mes">
          <?php for ($m = 1; $m <= 12; $m++): ?>
            <option value="<?= $m ?>"<?= $m === $mes ? ' selected' : '' ?>><?= libiva_h(ucfirst(libiva_mes_nombre($m))) ?></option>
          <?php endfor; ?>
        </select>
      </label>
      <label class="fld">Año
        <select name="anio">
          <?php for ($y = $anioMax; $y >= 2020; $y--): ?>
            <option value="<?= $y ?>"<?= $y === $anio ? ' selected' : '' ?>><?= $y ?></option>
          <?php endfor; ?>
        </select>
      </label>
      <button type="submit">Generar</button>
    </form>
  </section>

<?php if ($error): ?>
  <section class="card"><div class="mal"><?= libiva_h($error) ?></div></section>
<?php elseif ($data): ?>
  <section class="card">
    <?php
      $sin = $data['sin_corte'];
      $g = $data['vistas']['general'];
      $art = $data['vistas']['articulos'];
      $srv = $data['vistas']['servicios'];
      $netoSuma = $art['neto_cents'] + $srv['neto_cents'];
      $ivaSuma = $art['iva_cents'] + $srv['iva_cents'];
      $netoOk = abs($netoSuma - $g['neto_cents']) <= 1;
      $ivaOk = abs($ivaSuma - $g['iva_cents']) <= 1;
      $fuera = abs((float)$sin['neto']) >= 0.01 || abs((float)$sin['iva']) >= 0.01;
      $cierra = $netoOk && $ivaOk && !$fuera;
      $periodoTxt = ucfirst(libiva_mes_nombre($mes)) . ' ' . $anio;
    ?>
    <div class="<?= $cierra ? 'ok' : 'mal' ?>" id="control">
      <div class="sello">
        <b><?= $cierra ? 'OK' : 'Revisar' ?></b>
        <span><?= libiva_h($periodoTxt) ?><?= $cierra ? ' · Artículos + Servicio técnico = General' : '' ?></span>
      </div>
      <table class="ctrl">
        <tr>
          <th></th><th>Artículos</th><th>Servicio técnico</th><th>Suma</th><th>General</th>
        </tr>
        <tr>
          <td>Neto</td>
          <td><?= libiva_money($art['neto']) ?></td>
          <td><?= libiva_money($srv['neto']) ?></td>
          <td class="suma"><?= libiva_money($netoSuma / 100) ?></td>
          <td class="suma"><?= libiva_money($g['neto']) ?></td>
        </tr>
        <tr>
          <td>IVA</td>
          <td><?= libiva_money($art['iva']) ?></td>
          <td><?= libiva_money($srv['iva']) ?></td>
          <td class="suma"><?= libiva_money($ivaSuma / 100) ?></td>
          <td class="suma"><?= libiva_money($g['iva']) ?></td>
        </tr>
      </table>
      <p class="nota">
        <?php if ($cierra): ?>
          Las dos sumas cierran con el General. No hay artículos fuera de los cortes.
        <?php else: ?>
          <?php if (!$netoOk): ?>El neto no cierra: la suma difiere <?= libiva_money(abs($netoSuma - $g['neto_cents']) / 100) ?> del General. <?php endif; ?>
          <?php if (!$ivaOk): ?>El IVA no cierra: la suma difiere <?= libiva_money(abs($ivaSuma - $g['iva_cents']) / 100) ?> del General. <?php endif; ?>
          <?php if ($fuera): ?>Hay artículos fuera de los cortes: neto <?= libiva_money($sin['neto']) ?>, IVA <?= libiva_money($sin['iva']) ?>.<?php endif; ?>
        <?php endif; ?>
      </p>
    </div>
    <div class="acts">
      <?php
        $q = 'mes=' . $mes . '&anio=' . $anio;
        $botones = ['general' => 'PDF General', 'articulos' => 'PDF Artículos', 'servicios' => 'PDF Servicio técnico', 'todos' => 'PDF los 3'];
        foreach ($botones as $v => $txt):
      ?>
        <a class="btn" target="_blank" href="libro_iva_bejerman_pdf.php?<?= $q ?>&amp;vista=<?= $v ?>"><?= libiva_h($txt) ?></a>
      <?php endforeach; ?>
    </div>
    <?php if ($sin['articulos']): ?>
      <table class="fuera">
        <tr><td colspan="2"><strong>Artículos que no entran en ningún corte</strong></td></tr>
        <?php foreach ($sin['articulos'] as $a): ?>
          <tr><td><?= libiva_h($a['cod']) ?></td><td class="r"><?= libiva_money($a['neto']) ?></td></tr>
        <?php endforeach; ?>
      </table>
    <?php endif; ?>
    <?php foreach (['general', 'articulos', 'servicios'] as $k): ?>
      <div class="hoja"><?= libiva_html_informe($data['vistas'][$k], $data['periodo']['periodo'], $fechaLarga) ?></div>
    <?php endforeach; ?>
  </section>
<?php endif; ?>
</main>
</body>
</html>
