<?php
/**
 * Vista imprimible de FC1 (modelo Proforma Crystal).
 * Solo CESAR / ROMINA / ROCIO. Si hay PDF en disco lo sirve; si no, simula el comprobante.
 */
date_default_timezone_set('America/Argentina/Buenos_Aires');
require_once __DIR__ . '/menu_sistema_auth.inc.php';
require_once __DIR__ . '/portal_litoral_filtro.php';

menu_sistema_require('pagos', false);

function fail_fc1($code, $msg)
{
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    echo $msg;
    exit;
}

function h_fc1($s)
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function money_fc1($n)
{
    return number_format((float)$n, 2, ',', '.');
}

function cant_fc1($n)
{
    $n = (float)$n;
    if (abs($n - round($n)) < 0.0001) {
        return (string)(int)round($n);
    }
    return number_format($n, 2, ',', '.');
}

if (!portal_usuario_puede_pdf_fc1()) {
    fail_fc1(403, 'Tu usuario no puede ver PDF de FC1.');
}

$cli = isset($_GET['cli']) ? preg_replace('/\D+/', '', (string)$_GET['cli']) : '';
$tipo = isset($_GET['tipo']) ? strtoupper(trim((string)$_GET['tipo'])) : '';
$letra = isset($_GET['letra']) ? strtoupper(trim((string)$_GET['letra'])) : '';
$pto = isset($_GET['pto']) ? preg_replace('/\D+/', '', (string)$_GET['pto']) : '';
$num = isset($_GET['num']) ? preg_replace('/\D+/', '', (string)$_GET['num']) : '';

if ($cli === '' || $tipo !== 'FC1' || !preg_match('/^[A-Z]$/', $letra) || $pto === '' || $num === '') {
    fail_fc1(400, 'Parámetros inválidos');
}

$pto = str_pad($pto, 4, '0', STR_PAD_LEFT);
$num = str_pad($num, 8, '0', STR_PAD_LEFT);
$cliPad = str_pad(ltrim($cli, '0') ?: '0', 6, '0', STR_PAD_LEFT);

$path = portal_pdf_ruta($tipo, $letra, $pto, $num);
if ($path !== null) {
    $fileName = basename($path);
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . $fileName . '"');
    header('Content-Length: ' . filesize($path));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=300');
    readfile($path);
    exit;
}

try {
    /** @var PDO $conn */
    $conn = require __DIR__ . '/conexionQr.php';

    $st = $conn->prepare("
        SELECT TOP 1
            c.NroId,
            RTRIM(c.Tipo) AS Tipo,
            RTRIM(ISNULL(c.Letra,'')) AS Letra,
            RTRIM(c.Pto) AS Pto,
            RTRIM(c.Num) AS Num,
            RTRIM(c.Cod_Cli) AS Cli,
            RTRIM(ISNULL(cli.cli_RazSoc,'')) AS Razon,
            RTRIM(ISNULL(cli.cli_CUIT,'')) AS Doc,
            RTRIM(ISNULL(cli.cli_Tel,'')) AS Tel,
            RTRIM(ISNULL(cli.cli_Direc,'')) AS Direc,
            RTRIM(ISNULL(cli.cli_Calle,'')) AS Calle,
            RTRIM(ISNULL(cli.cli_Numero,'')) AS Numero,
            RTRIM(ISNULL(cli.cli_Loc,'')) AS Loc,
            CAST(c.Total AS decimal(18,2)) AS Total,
            c.Fecha AS FechaRaw,
            CONVERT(varchar(10), c.Fecha, 103) AS Fecha,
            CONVERT(varchar(5), c.Fecha, 108) AS Hora,
            RTRIM(ISNULL(c.Forma_Pago,'')) AS FormaPago,
            RTRIM(ISNULL(cvt.cvt_Desc,'')) AS FormaPagoNom,
            RTRIM(ISNULL(c.Usuario,'')) AS Usuario
        FROM AACabFac c
        LEFT JOIN Clientes cli ON " . portal_sql_mismo_cli('cli.cli_Cod', 'c.Cod_Cli') . "
        LEFT JOIN CondVta cvt ON RTRIM(cvt.cvt_Cod) = RTRIM(ISNULL(c.Forma_Pago,''))
        WHERE RTRIM(c.Tipo) = 'FC1'
          AND RTRIM(ISNULL(c.Letra,'')) = ?
          AND RTRIM(c.Pto) = ?
          AND RTRIM(c.Num) = ?
          AND " . portal_sql_mismo_cli('c.Cod_Cli', '?') . "
    ");
    $st->execute([$letra, $pto, $num, $cliPad]);
    $cab = $st->fetch(PDO::FETCH_ASSOC);
    if (!$cab) {
        fail_fc1(404, 'FC1 no encontrada para este cliente');
    }

    $stD = $conn->prepare("
        SELECT
            Renglon,
            RTRIM(ISNULL(CodArt,'')) AS Art,
            RTRIM(ISNULL(Detalle,'')) AS Det,
            CAST(ISNULL(Cant,0) AS decimal(18,4)) AS Cant,
            CAST(ISNULL(PreUni,0) AS decimal(18,2)) AS Pre,
            CAST(ISNULL(Total,0) AS decimal(18,2)) AS Tot
        FROM AADetFac
        WHERE Id = ?
        ORDER BY Renglon
    ");
    $stD->execute([(int)$cab['NroId']]);
    $dets = $stD->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    fail_fc1(500, 'Error al armar FC1');
}

$dirParts = [];
$calle = trim((string)$cab['Calle']);
$numero = trim((string)$cab['Numero']);
$direc = trim((string)$cab['Direc']);
$loc = trim((string)$cab['Loc']);
if ($calle !== '' || $numero !== '') {
    $dirParts[] = trim(($calle !== '' ? $calle : 'S/N') . ($numero !== '' ? (' ' . $numero) : ''));
} elseif ($direc !== '') {
    $dirParts[] = $direc;
} else {
    $dirParts[] = 'S/N';
}
if ($loc !== '') {
    $dirParts[] = $loc;
}
$direccion = implode(' - ', $dirParts);

$formaPago = trim((string)$cab['FormaPagoNom']);
if ($formaPago === '') {
    $formaPago = trim((string)$cab['FormaPago']);
}
if ($formaPago === '' || $formaPago === '001') {
    $formaPago = $formaPago === '001' || $formaPago === '' ? 'Contado' : $formaPago;
}

$nroMostrar = $cab['Pto'] . ' ' . $cab['Num'];
$fechaHora = $cab['Fecha'] . ' ' . $cab['Hora'];

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Proforma <?= h_fc1($nroMostrar) ?></title>
<style>
  @page { size: A4; margin: 10mm 12mm; }
  * { box-sizing: border-box; }
  body {
    margin: 0;
    background: #fff;
    color: #111;
    font-family: Arial, Helvetica, sans-serif;
    font-size: 11px;
  }
  .toolbar {
    display: flex; gap: 8px; padding: 8px 12px;
    background: #f4f7fb; border-bottom: 1px solid #cfd8e3;
    position: sticky; top: 0; z-index: 2;
  }
  .toolbar button {
    font-family: inherit; font-weight: 700; font-size: 12px; border: 0;
    background: #0a4f96; color: #fff; border-radius: 8px; padding: 7px 12px; cursor: pointer;
  }
  .sheet { max-width: 780px; margin: 0 auto; padding: 14px 16px 24px; }
  .titulo {
    text-align: center; font-size: 22px; font-weight: 700;
    letter-spacing: .02em; margin: 4px 0 2px;
  }
  .aviso {
    text-align: center; font-size: 11px; margin: 0 0 12px; color: #222;
  }
  .cab {
    border: 1px solid #222;
    display: grid;
    grid-template-columns: 1.35fr 0.9fr;
    margin-bottom: 10px;
  }
  .cab .izq, .cab .der { padding: 8px 10px; }
  .cab .der { border-left: 1px solid #222; }
  .cab .lbl { font-weight: 700; display: inline-block; min-width: 5.2rem; }
  .cab .fila { margin: 3px 0; line-height: 1.35; }
  .cab .der .fila { margin: 6px 0; }
  table.det {
    width: 100%; border-collapse: collapse; table-layout: fixed;
    border-top: 1px solid #222; border-bottom: 1px solid #222;
  }
  table.det th {
    text-align: left; font-size: 10px; font-weight: 700;
    padding: 5px 4px; border-bottom: 1px solid #222; vertical-align: bottom;
  }
  table.det td {
    padding: 3px 4px; vertical-align: top; font-size: 10.5px;
    border-bottom: 1px solid #e8e8e8;
  }
  table.det tr:last-child td { border-bottom: 0; }
  .c-reng { width: 3.2rem; }
  .c-cant { width: 2.4rem; text-align: center !important; }
  .c-cod { width: 8.2rem; word-break: break-all; }
  .c-desc { width: auto; }
  .c-pre, .c-tot { width: 6.2rem; text-align: right !important; white-space: nowrap; }
  th.c-cant, th.c-pre, th.c-tot { text-align: right; }
  th.c-cant { text-align: center; }
  .pie {
    margin-top: 14px; font-size: 11px; line-height: 1.45;
  }
  .pie .lbl { font-weight: 700; }
  .tot-line {
    margin-top: 10px; text-align: right; font-size: 12px; font-weight: 700;
  }
  @media print {
    .toolbar { display: none !important; }
    .sheet { padding: 0; max-width: none; }
  }
</style>
</head>
<body>
  <div class="toolbar">
    <button type="button" onclick="window.print()">Imprimir / PDF</button>
  </div>
  <div class="sheet">
    <div class="titulo">Proforma</div>
    <div class="aviso">Comprobante no válido como factura</div>

    <div class="cab">
      <div class="izq">
        <div class="fila"><span class="lbl">Nombre:</span> <?= h_fc1($cab['Cli']) ?> - <?= h_fc1($cab['Razon']) ?></div>
        <div class="fila"><span class="lbl">Dirección:</span> <?= h_fc1($direccion) ?></div>
        <div class="fila"><span class="lbl">D.N.I:</span> <?= h_fc1($cab['Doc'] !== '' ? $cab['Doc'] : '—') ?></div>
        <div class="fila"><span class="lbl">Teléfono:</span> <?= h_fc1($cab['Tel'] !== '' ? $cab['Tel'] : '—') ?></div>
      </div>
      <div class="der">
        <div class="fila"><span class="lbl">Número:</span> <?= h_fc1($nroMostrar) ?></div>
        <div class="fila"><span class="lbl">Fecha y Hora:</span> <?= h_fc1($fechaHora) ?></div>
      </div>
    </div>

    <table class="det">
      <thead>
        <tr>
          <th class="c-reng">Renglon</th>
          <th class="c-cant">Can.</th>
          <th class="c-cod">Código</th>
          <th class="c-desc">Descripción</th>
          <th class="c-pre">Precio Unitario</th>
          <th class="c-tot">Total</th>
        </tr>
      </thead>
      <tbody>
      <?php if (!$dets): ?>
        <tr><td colspan="6">Sin renglones</td></tr>
      <?php else: ?>
        <?php foreach ($dets as $i => $d): ?>
          <tr>
            <td class="c-reng"><?= (int)($d['Renglon'] ?? ($i + 1)) ?></td>
            <td class="c-cant"><?= h_fc1(cant_fc1($d['Cant'])) ?></td>
            <td class="c-cod"><?= h_fc1($d['Art']) ?></td>
            <td class="c-desc"><?= h_fc1($d['Det']) ?></td>
            <td class="c-pre"><?= h_fc1(money_fc1($d['Pre'])) ?></td>
            <td class="c-tot"><?= h_fc1(money_fc1($d['Tot'])) ?></td>
          </tr>
        <?php endforeach; ?>
      <?php endif; ?>
      </tbody>
    </table>

    <div class="pie">
      <div><span class="lbl">Forma de Pago:</span> <?= h_fc1($formaPago) ?></div>
      <?php if (trim((string)$cab['Usuario']) !== ''): ?>
        <div><span class="lbl">Usuario:</span> <?= h_fc1($cab['Usuario']) ?></div>
      <?php endif; ?>
    </div>
    <div class="tot-line">Total <?= h_fc1(money_fc1($cab['Total'])) ?></div>
  </div>
</body>
</html>
