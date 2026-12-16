<?php
/**
 * Control Diario Pagos — comprobantes de AACabFac de un día.
 * Mismas columnas que el listado diario de e-Flexware (Ventas FC / RT diarias).
 */
date_default_timezone_set('America/Argentina/Buenos_Aires');
@set_time_limit(60);

require_once __DIR__ . '/menu_sistema_auth.inc.php';
menu_sistema_require('control_diario_pagos', false);

function cdp_h($s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function cdp_pdo(): PDO
{
    /** @var PDO $conn */
    $conn = require __DIR__ . '/conexionQr.php';
    return $conn;
}

$tipos = ['FC', 'FCA', 'FC1', 'NC', 'NCA', 'NC1', 'ND', 'NDA', 'RT', 'RT1', 'REN', 'OR'];

$ahora = new DateTimeImmutable('now');
$diaTxt = isset($_GET['dia']) ? trim((string)$_GET['dia']) : $ahora->format('Y-m-d');
$dia = DateTimeImmutable::createFromFormat('Y-m-d', $diaTxt) ?: null;
if (!$dia || $dia->format('Y-m-d') !== $diaTxt) {
    $dia = $ahora;
    $diaTxt = $dia->format('Y-m-d');
}
$tipo = strtoupper(trim((string)($_GET['tipo'] ?? '')));
if (!in_array($tipo, $tipos, true)) {
    $tipo = '';
}

$error = null;
$filas = [];
try {
    $desde = $dia->format('Y-m-d');
    $hasta = $dia->modify('+1 day')->format('Y-m-d');
    $sql = "SELECT a.NroId,
                RTRIM(a.Tipo) AS tipo,
                RTRIM(ISNULL(a.Letra, '')) AS letra,
                RTRIM(a.Pto) AS pto,
                RTRIM(a.Num) AS num,
                RTRIM(a.Cod_Cli) AS cod_cli,
                RTRIM(ISNULL(c.cli_RazSoc, '')) AS razon,
                RTRIM(ISNULL(a.Forma_Pago, '')) AS forma,
                RTRIM(ISNULL(a.Usuario, '')) AS usuario,
                CASE WHEN RTRIM(a.Tipo) IN ('RT', 'RT1') THEN ISNULL((
                    SELECT STUFF((
                        SELECT ' / ' + RTRIM(fc.Tipo) + ' ' + RTRIM(ISNULL(fc.Letra, ''))
                             + ' ' + RTRIM(fc.Pto) + '-' + RTRIM(fc.Num)
                        FROM AARelRemFc r
                        INNER JOIN AACabFac fc ON fc.NroId = r.IdFactura
                        WHERE r.IdRemito = a.NroId
                        ORDER BY fc.NroId
                        FOR XML PATH(''), TYPE
                    ).value('.', 'varchar(800)'), 1, 3, '')
                ), '') ELSE '' END AS asociado
         FROM AACabFac a
         LEFT JOIN Clientes c ON RTRIM(c.cli_Cod) = RTRIM(a.Cod_Cli)
         WHERE a.Fecha >= ? AND a.Fecha < ?";
    $params = [$desde, $hasta];
    if ($tipo !== '') {
        $sql .= " AND RTRIM(a.Tipo) = ?";
        $params[] = $tipo;
    }
    $sql .= " ORDER BY a.NroId";
    $st = cdp_pdo()->prepare($sql);
    $st->execute($params);
    $filas = $st->fetchAll();
} catch (Throwable $e) {
    $error = $e->getMessage();
}

$fechaLarga = $dia->format('d/m/Y');
header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Control Diario Pagos</title>
<style>
  :root{--bg:#e8eef5;--ink:#16324a;--muted:#5b6f82;--line:#d7e2ec;--accent:#0d74d1}
  *{box-sizing:border-box}
  body{margin:0;background:var(--bg);color:var(--ink);font-family:"Segoe UI",system-ui,sans-serif;font-size:14px}
  header.top{background:linear-gradient(135deg,#0a5aa8,#0d74d1);color:#fff;padding:14px 20px;box-shadow:0 4px 16px rgba(5,40,90,.16)}
  .titlerow{display:flex;align-items:baseline;gap:14px;flex-wrap:wrap}
  h1{margin:0;font-size:1.15rem}
  .fecha{color:rgba(255,255,255,.85);font-size:13px}
  .back{margin-left:auto;color:#0a4f96;font-weight:700;text-decoration:none;border:1px solid #fff;border-radius:999px;padding:.4rem .9rem;background:#fff}
  main{max-width:1360px;margin:0 auto;padding:16px 16px 48px}
  .card{background:#fff;border:1px solid var(--line);border-radius:14px;padding:16px 18px;margin-bottom:14px;box-shadow:0 6px 18px rgba(22,50,74,.05)}
  form.f{display:flex;flex-wrap:wrap;gap:12px;align-items:flex-end}
  label.fld{display:flex;flex-direction:column;gap:4px;font-size:11px;font-weight:700;letter-spacing:.04em;text-transform:uppercase;color:var(--muted)}
  input[type=date], select{height:38px;border:1px solid #c5d3e0;border-radius:8px;padding:0 8px;font:inherit;background:#fff;color:var(--ink)}
  button,.btn{height:38px;border:0;border-radius:8px;padding:0 14px;font-weight:700;cursor:pointer;text-decoration:none;display:inline-flex;align-items:center}
  button{background:#0a5aa8;color:#fff}
  .btn{background:#fff;color:#0a4f96;border:1px solid #9eb6cc;font-size:13px}
  .resumen{margin:0;color:var(--muted);font-size:13px}
  .mal{background:#fde8e4;color:#8a2b1a;border:1px solid #f0c2b8;border-radius:12px;padding:14px 16px}
  .hoja{border:1px solid #c5d0dc;border-radius:10px;overflow:auto;box-shadow:0 8px 20px rgba(22,50,74,.06)}
  table{width:100%;border-collapse:collapse;font-size:13px}
  th,td{padding:6px 8px;border-bottom:1px solid var(--line);text-align:left;white-space:nowrap}
  th{background:#f4f8fb;font-size:11px;text-transform:uppercase;letter-spacing:.03em;color:var(--muted);position:sticky;top:0}
  tr:hover td{background:#f7fbfe}
  .vacio{padding:18px;color:var(--muted)}
  .print-only{display:none}
  @media print{
    body{background:#fff}
    header.top,.card form,.no-print{display:none !important}
    main{max-width:none;padding:0}
    .card{border:0;box-shadow:none;padding:0}
    .print-only{display:block;margin:0 0 8px}
    .hoja{border:0;box-shadow:none;overflow:visible}
    th{position:static}
    tr:hover td{background:transparent}
  }
</style>
</head>
<body>
<header class="top">
  <div class="titlerow">
    <h1>Control Diario Pagos</h1>
    <span class="fecha"><?= cdp_h($fechaLarga) ?></span>
    <a class="back no-print" href="menu_sistema.php">← Menú</a>
  </div>
</header>
<main>
  <section class="card no-print">
    <form class="f" method="get">
      <label class="fld">Día
        <input type="date" name="dia" value="<?= cdp_h($diaTxt) ?>" required>
      </label>
      <label class="fld">Tipo
        <select name="tipo">
          <option value="">Todos</option>
          <?php foreach ($tipos as $t): ?>
            <option value="<?= cdp_h($t) ?>"<?= $tipo === $t ? ' selected' : '' ?>><?= cdp_h($t) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <button type="submit">Ver</button>
      <?php if (!$error): ?>
        <button type="button" class="btn" onclick="window.print()">Imprimir</button>
      <?php endif; ?>
    </form>
  </section>

<?php if ($error): ?>
  <section class="card"><div class="mal"><?= cdp_h($error) ?></div></section>
<?php else: ?>
  <section class="card">
    <p class="print-only"><strong>Control Diario Pagos</strong> — <?= cdp_h($fechaLarga) ?> — <?= count($filas) ?> comprobantes</p>
    <p class="resumen no-print"><?= count($filas) ?> comprobantes el <?= cdp_h($fechaLarga) ?>.</p>
    <?php if (!$filas): ?>
      <p class="vacio">No hay comprobantes en esa fecha.</p>
    <?php else: ?>
      <div class="hoja">
        <table>
          <thead>
            <tr>
              <th>Fecha</th>
              <th>Tipo</th>
              <th>Letra</th>
              <th>Pto</th>
              <th>Núm</th>
              <th>Cod. cli</th>
              <th>Razón social</th>
              <th>Forma pago</th>
              <th>Usuario</th>
              <th>Comprobante asociado</th>
            </tr>
          </thead>
          <tbody>
          <?php foreach ($filas as $f): ?>
            <tr>
              <td><?= cdp_h($fechaLarga) ?></td>
              <td><?= cdp_h($f['tipo']) ?></td>
              <td><?= cdp_h($f['letra']) ?></td>
              <td><?= cdp_h($f['pto']) ?></td>
              <td><?= cdp_h($f['num']) ?></td>
              <td><?= cdp_h($f['cod_cli']) ?></td>
              <td><?= cdp_h($f['razon']) ?></td>
              <td><?= cdp_h($f['forma']) ?></td>
              <td><?= cdp_h($f['usuario']) ?></td>
              <td><?= cdp_h($f['asociado']) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>
<?php endif; ?>
</main>
</body>
</html>
