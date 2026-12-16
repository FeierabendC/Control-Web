<?php
/**
 * Generar factura: rehace en HTML (A4) las facturas de Barrios cuyo PDF no quedó en la carpeta de Facturas,
 * con el mismo diseño que imprime el Litoral. Solo lectura sobre SBDABSRL.
 * ?desde=&hasta=&letra=&todas=1  -> listado
 * ?ver=NroId                     -> factura lista para imprimir / guardar como PDF
 * ?pdf=NroId                     -> descarga el PDF (no graba nada en el servidor)
 * &estilo=nuevo                  -> en ver/pdf: diseño propio (mismos datos, otra tipografía); nunca se graba en Facturas
 * POST accion=guardar&id=&token= -> graba el PDF en la carpeta de Facturas si no existe (JSON)
 */
date_default_timezone_set('America/Argentina/Buenos_Aires');
@set_time_limit(120);

require_once __DIR__ . '/menu_sistema_auth.inc.php';
$esPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
menu_sistema_require('generar_factura', $esPost);

require_once __DIR__ . '/lib/factura_barrios/datos.inc.php';
require_once __DIR__ . '/lib/factura_barrios/render.inc.php';
require_once __DIR__ . '/lib/factura_barrios/pdf.inc.php';
require_once __DIR__ . '/lib/factura_barrios/elegante.inc.php';

$nuevo = ($_GET['estilo'] ?? '') === 'nuevo';
// Tipo del comprobante (FC, FC1 o NC): NroId no es único en AACabFac.
$tipoReq = strtoupper(trim((string)($_GET['t'] ?? ($_POST['t'] ?? ''))));
if (!in_array($tipoReq, ['FC', 'FC1', 'NC'], true)) {
    $tipoReq = '';
}

if (empty($_SESSION['fb_token'])) {
    $_SESSION['fb_token'] = bin2hex(random_bytes(16));
}

const FBP_DESDE = '2026-01-01';

/** Corta si la factura es anterior a FBP_DESDE. */
function fbp_exigir_periodo(array $fac): void
{
    if (substr((string)$fac['fecha'], 0, 10) < FBP_DESDE) {
        throw new RuntimeException('Solo se generan facturas desde el ' . date('d/m/Y', strtotime(FBP_DESDE)) . '.');
    }
}

/** Motivo por el que no se debe grabar el PDF, o '' si se puede. */
function fbp_no_guardar(array $fac): string
{
    if (trim((string)$fac['cab']['CAE']) === '') {
        return 'No tiene CAE.';
    }
    foreach ($fac['avisos'] as $a) {
        if (strpos($a, 'Estado') !== false) {
            return $a;
        }
    }
    return '';
}

if ($esPost && ($_POST['accion'] ?? '') === 'guardar') {
    header('Content-Type: application/json; charset=utf-8');
    try {
        if (!hash_equals($_SESSION['fb_token'], (string)($_POST['token'] ?? ''))) {
            throw new RuntimeException('La sesión cambió: recargá la página.');
        }
        $fac = fb_factura(fb_conexion(), (int)($_POST['id'] ?? 0), $tipoReq);
        fbp_exigir_periodo($fac);
        $motivo = fbp_no_guardar($fac);
        if ($motivo !== '') {
            throw new RuntimeException("No se graba: $motivo");
        }
        if (is_file(FB_CARPETA_PDF . '\\' . $fac['pdf'])) {
            throw new RuntimeException("Ya existe {$fac['pdf']} en la carpeta de Facturas: no se pisa.");
        }
        $ruta = fb_guardar_pdf($fac, fb_pdf($fac));
        echo json_encode(['ok' => true, 'msg' => "Grabado: $ruta"], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'msg' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

if (isset($_GET['pdf'])) {
    try {
        $fac = fb_factura(fb_conexion(), (int)$_GET['pdf'], $tipoReq);
        fbp_exigir_periodo($fac);
        $nuevo = $nuevo && $fac['tipo'] === 'FC'; // el diseño propio es solo para FC
        $bytes = $nuevo ? fb_pdf($fac, 60, fb_documento_elegante($fac)) : fb_pdf($fac);
    } catch (Throwable $e) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'No se pudo generar el PDF: ' . $e->getMessage();
        exit;
    }
    $archivo = $nuevo ? preg_replace('/\.PDF$/i', '_nuevo.pdf', $fac['pdf']) : $fac['pdf'];
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $archivo . '"');
    header('Content-Length: ' . strlen($bytes));
    echo $bytes;
    exit;
}

function fbp_h($s)
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function fbp_fecha_param($s, $def)
{
    $s = trim((string)$s);
    $d = DateTime::createFromFormat('Y-m-d', $s);
    return ($d && $d->format('Y-m-d') === $s) ? $s : $def;
}

if (isset($_GET['ver'])) {
    $id = (int)$_GET['ver'];
    try {
        $fac = fb_factura(fb_conexion(), $id, $tipoReq);
        fbp_exigir_periodo($fac);
        $doc = $nuevo ? fb_documento_elegante($fac) : fb_documento($fac);
    } catch (Throwable $e) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'No se pudo armar la factura: ' . $e->getMessage();
        exit;
    }
    $nombre = preg_replace('/\.PDF$/i', '', $fac['pdf']) . ($nuevo ? '_nuevo' : '');
    $doc = preg_replace('~<title>.*?</title>~', '<title>' . fbp_h($nombre) . '</title>', $doc, 1);
    $avisos = '';
    foreach ($fac['avisos'] as $a) {
        $avisos .= '<div class="av">' . fbp_h($a) . '</div>';
    }
    $existe = @is_file(FB_CARPETA_PDF . '\\' . $fac['pdf']);
    $motivo = fbp_no_guardar($fac);
    $botonGuardar = '';
    if (!$nuevo && !$existe && $motivo === '') {
        $botonGuardar = '<button type="button" class="gr" id="fbGuardar">Guardar en Facturas</button>';
    }
    $estado = $nuevo
        ? '<em>Diseño nuevo · no se graba en Facturas</em>'
        : '<code>' . fbp_h($fac['pdf']) . '</code>' . ($existe ? ' · <em>ya existe en Facturas</em>' : ' · <em>no está en Facturas</em>');
    $tq = '&t=' . urlencode($fac['tipo']);
    $sufijo = ($nuevo ? '&estilo=nuevo' : '') . $tq;
    $cambiar = $nuevo
        ? '<a class="bs" href="factura_barrios.php?ver=' . (int)$id . $tq . '">Ver original</a>'
        : '<a class="bs" href="factura_barrios.php?ver=' . (int)$id . $tq . '&estilo=nuevo">Diseño nuevo</a>';
    $barra = '<div class="fb-barra">'
        . '<b>' . fbp_h("{$fac['tipo']} {$fac['letra']} {$fac['pto']}-{$fac['num']}") . '</b>'
        . '<span id="fbEstado">' . $estado . '</span>'
        . '<span class="bt">' . $cambiar . '<a class="bs" href="factura_barrios.php?pdf=' . (int)$id . $sufijo . '">Descargar PDF</a>'
        . '<button type="button" class="bs" onclick="window.print()">Imprimir</button>' . $botonGuardar . '</span>'
        . $avisos . '</div>';
    if ($botonGuardar !== '') {
        $barra .= '<script>document.getElementById("fbGuardar").addEventListener("click", function () {'
            . 'var b = this, e = document.getElementById("fbEstado");'
            . 'if (!confirm(' . json_encode("Se va a grabar {$fac['pdf']} en\n" . FB_CARPETA_PDF . "\n\nNo pisa archivos existentes. ¿Continuar?", JSON_UNESCAPED_UNICODE) . ')) return;'
            . 'b.disabled = true; b.textContent = "Grabando…";'
            . 'var d = new FormData(); d.append("accion", "guardar"); d.append("id", ' . (int)$id . '); d.append("t", ' . json_encode($fac['tipo']) . '); d.append("token", ' . json_encode($_SESSION['fb_token']) . ');'
            . 'fetch("factura_barrios.php", {method: "POST", body: d, credentials: "same-origin"}).then(function (r) { return r.json(); })'
            . '.then(function (j) { if (j.ok) { b.remove(); e.innerHTML = "<em class=\"ok\">" + j.msg.replace(/[&<>]/g, "") + "</em>"; }'
            . ' else { b.disabled = false; b.textContent = "Guardar en Facturas"; alert(j.msg || j.error); } })'
            . '.catch(function () { b.disabled = false; b.textContent = "Guardar en Facturas"; alert("No se pudo grabar (error de red o sesión)."); });'
            . '});</script>';
    }
    $css = '<style>@media screen{.fb-barra{position:sticky;top:0;z-index:9;display:flex;flex-wrap:wrap;gap:6px 14px;align-items:center;'
        . 'background:#0f172a;color:#e5e7eb;font:14px "Segoe UI",Arial,sans-serif;padding:10px 18px;margin:-16px 0 16px;box-shadow:0 2px 10px rgba(0,0,0,.4)}'
        . '.fb-barra b{color:#fff;font-size:16px}.fb-barra code{color:#93c5fd}.fb-barra em{color:#fbbf24;font-style:normal}'
        . '.fb-barra .bt{margin-left:auto;display:flex;gap:8px}.fb-barra .ok{color:#34d399}'
        . '.fb-barra .bs,.fb-barra .gr{background:#334155;color:#fff;border:0;border-radius:8px;padding:8px 16px;font-weight:800;cursor:pointer;'
        . 'font:inherit;font-weight:800;text-decoration:none}.fb-barra .gr{background:#2563eb}.fb-barra .gr:disabled{opacity:.6;cursor:wait}'
        . '.fb-barra .av{flex-basis:100%;color:#fca5a5;font-size:13px}}@media print{.fb-barra{display:none}}</style>';
    header('Content-Type: text/html; charset=utf-8');
    echo str_replace(['</head>', '<body>'], [$css . '</head>', '<body>' . $barra], $doc);
    exit;
}

$hoy = date('Y-m-d');
$desde = fbp_fecha_param($_GET['desde'] ?? '', date('Y-m-d', strtotime('-7 days')));
$hasta = fbp_fecha_param($_GET['hasta'] ?? '', $hoy);
if ($hasta < $desde) {
    [$desde, $hasta] = [$hasta, $desde];
}
$maxDias = 62;
$aviso = '';
if ((strtotime($hasta) - strtotime($desde)) / 86400 > $maxDias) {
    $desde = date('Y-m-d', strtotime($hasta . " -$maxDias days"));
    $aviso = "Se limitó el período a $maxDias días.";
}
if ($desde < FBP_DESDE) {
    $desde = FBP_DESDE;
    $hasta = max($hasta, $desde);
    $aviso = 'Solo facturas desde el ' . date('d/m/Y', strtotime(FBP_DESDE)) . '.';
}
$letra = in_array($_GET['letra'] ?? '', ['A', 'B'], true) ? $_GET['letra'] : '';
$todas = !empty($_GET['todas']);

$filas = [];
$error = '';
$archivos = @scandir(FB_CARPETA_PDF);
$carpetaOk = is_array($archivos);
$hayPdf = $carpetaOk ? array_flip(array_map('strtoupper', $archivos)) : [];
try {
    $cn = fb_conexion();
    $sql = "SELECT f.NroId, RTRIM(f.Tipo) Tipo, RTRIM(f.Letra) Letra, f.Pto, f.Num, f.Fecha, f.Cod_Cli, RTRIM(c.cli_RazSoc) RazSoc, f.Total,
                   RTRIM(ISNULL(f.Estado, '')) Estado, RTRIM(ISNULL(cv.cve_NroCAITal, '')) CAE
            FROM AACabFac f WITH (NOLOCK)
            LEFT JOIN (SELECT cvetco_Cod, cve_Letra, cve_CodPvt, cve_Nro, cve_NroCAITal, cve_CodCli FROM CabVenta WITH (NOLOCK)
                       WHERE cvetco_Cod IN ('FC', 'NC') AND cve_FEmision >= DATEADD(day, -3, ?) AND cve_FEmision < DATEADD(day, 4, ?)) cv
                   ON cv.cvetco_Cod = f.Tipo AND cv.cve_Letra = f.Letra AND cv.cve_CodPvt = f.Pto AND cv.cve_Nro = f.Num
                      AND (f.Tipo <> 'NC' OR RTRIM(cv.cve_CodCli) = RTRIM(f.Cod_Cli))
            LEFT JOIN Clientes c WITH (NOLOCK) ON c.cli_Cod = f.Cod_Cli
            WHERE ((f.Tipo = 'FC' AND f.Letra IN ('A', 'B')) OR (f.Tipo = 'NC' AND f.Letra = 'B'))
              AND f.Fecha >= ? AND f.Fecha < DATEADD(day, 1, ?)"
        . ($letra !== '' ? ' AND f.Letra = ?' : '') . '
            ORDER BY f.Fecha DESC, f.NroId DESC';
    $params = [$desde, $hasta, $desde, $hasta];
    if ($letra !== '') {
        $params[] = $letra;
    }
    $st = $cn->prepare($sql);
    $st->execute($params);
    foreach ($st->fetchAll() as $r) {
        $pdf = fb_nombre_pdf($r['Tipo'], $r['Letra'], (string)$r['Pto'], (string)$r['Num']);
        $r['tienePdf'] = isset($hayPdf[strtoupper($pdf)]);
        if ($todas || !$r['tienePdf']) {
            $filas[] = $r;
        }
    }
} catch (Throwable $e) {
    $error = $e->getMessage();
}
$sinPdf = count(array_filter($filas, fn($r) => !$r['tienePdf']));
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Generar factura</title>
<style>
  :root{
    --bg:#111827; --panel:#0f172a; --card:#1f2937;
    --txt:#ffffff; --txt2:#e5e7eb; --txt3:#9ca3af;
    --ok:#34d399; --warn:#fbbf24; --bad:#f87171;
  }
  *{box-sizing:border-box}
  body{margin:0;background:var(--bg);color:var(--txt);
       font-family:"Segoe UI",system-ui,-apple-system,Roboto,Arial,sans-serif;font-size:14px}
  header.top{background:var(--panel);padding:14px 20px 12px;position:sticky;top:0;z-index:5;
             box-shadow:0 2px 10px rgba(0,0,0,.35)}
  .titlerow{display:flex;align-items:baseline;gap:14px;flex-wrap:wrap}
  h1{margin:0;font-size:20px;letter-spacing:.5px;text-transform:uppercase}
  .back{display:inline-block;color:#e5e7eb;font-size:.9rem;font-weight:700;
        text-decoration:none;border:1px solid #64748b;border-radius:999px;
        padding:.4rem .9rem;background:#1e293b;line-height:1.2}
  .back:hover{color:#fff;border-color:#94a3b8;background:#334155}
  form.filtros{display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end;margin-top:12px}
  form.filtros label{display:flex;flex-direction:column;gap:4px;color:var(--txt3);font-size:11.5px;font-weight:700}
  form.filtros label.chk{flex-direction:row;align-items:center;gap:6px;padding-bottom:9px;font-size:13px;color:var(--txt2)}
  form.filtros input,form.filtros select{background:#0b1220;color:#fff;border:1px solid #475569;border-radius:8px;
                     padding:8px 10px;font-size:14px;font-family:inherit}
  form.filtros input[type=date]{color-scheme:dark;cursor:pointer;min-width:150px}
  form.filtros button{background:#2563eb;color:#fff;border:0;border-radius:8px;padding:9px 18px;
                      font-weight:800;cursor:pointer;font-size:14px}
  .err{color:#fca5a5;font-size:12.5px;margin-top:8px}
  main{padding:16px 20px 40px;display:flex;flex-direction:column;gap:16px}
  .box{background:var(--card);border-radius:14px;padding:14px 16px;border:1px solid rgba(255,255,255,.04)}
  .box h2{margin:0 0 10px;font-size:13px;letter-spacing:.5px;text-transform:uppercase;color:var(--txt3)}
  .box h2 .n{color:#fff;margin-left:6px}
  .muted{color:var(--txt3);font-size:12.5px}
  .tw{overflow-x:auto}
  table.t{width:100%;border-collapse:collapse;font-size:13px}
  table.t th{text-align:left;color:var(--txt3);font-weight:700;font-size:11px;text-transform:uppercase;
             padding:6px 8px;border-bottom:1px solid #334155;white-space:nowrap}
  table.t td{padding:6px 8px;border-top:1px solid rgba(255,255,255,.06);vertical-align:top}
  table.t td.r, table.t th.r{text-align:right;white-space:nowrap}
  table.t tr:hover td{background:rgba(255,255,255,.03)}
  a.lk{color:#93c5fd;text-decoration:none;font-weight:700;white-space:nowrap}
  a.lk:hover{text-decoration:underline}
  .tag{display:inline-block;font-size:10.5px;font-weight:800;border-radius:6px;padding:1px 6px;margin-left:4px;
       background:#334155;color:var(--txt2);white-space:nowrap}
  .tag.bad{background:#7f1d1d;color:#fecaca} .tag.warn{background:#78350f;color:#fde68a} .tag.ok{background:#064e3b;color:#a7f3d0}
</style>
<?php menu_sistema_tab_script(true); ?>
</head>
<body>
<header class="top">
  <div class="titlerow">
    <h1>Generar factura</h1>
    <a class="back" href="menu_sistema.php">Menú</a>
  </div>
  <form class="filtros" method="get">
    <label>Desde<input type="date" name="desde" min="<?= FBP_DESDE ?>" value="<?= fbp_h($desde) ?>" required></label>
    <label>Hasta<input type="date" name="hasta" min="<?= FBP_DESDE ?>" value="<?= fbp_h($hasta) ?>" required></label>
    <label>Letra<select name="letra">
      <option value="">A y B</option>
      <option value="A"<?= $letra === 'A' ? ' selected' : '' ?>>FC A</option>
      <option value="B"<?= $letra === 'B' ? ' selected' : '' ?>>FC B</option>
    </select></label>
    <label class="chk"><input type="checkbox" name="todas" value="1"<?= $todas ? ' checked' : '' ?>> Mostrar también las que tienen PDF</label>
    <button type="submit">Buscar</button>
  </form>
  <?php if ($aviso !== ''): ?><div class="err"><?= fbp_h($aviso) ?></div><?php endif; ?>
  <?php if (!$carpetaOk): ?><div class="err">No se puede leer la carpeta <?= fbp_h(FB_CARPETA_PDF) ?>: no se sabe cuáles tienen PDF.</div><?php endif; ?>
  <?php if ($error !== ''): ?><div class="err"><?= fbp_h($error) ?></div><?php endif; ?>
</header>
<main>
  <div class="box">
    <h2>Facturas <?= $todas ? '' : 'sin PDF' ?><span class="n"><?= count($filas) ?></span></h2>
    <?php if (!$filas): ?>
      <div class="muted">No hay facturas <?= $todas ? '' : 'sin PDF ' ?>en el período.</div>
    <?php else: ?>
    <div class="tw"><table class="t">
      <thead><tr><th>Fecha</th><th>Comprobante</th><th>Cliente</th><th class="r">Total</th><th>Estado</th><th>PDF</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($filas as $r): ?>
        <tr>
          <td><?= fbp_h(fb_fecha($r['Fecha'])) ?></td>
          <td><b><?= fbp_h($r['Tipo'] . ' ' . $r['Letra']) ?></b> <?= fbp_h($r['Pto'] . '-' . $r['Num']) ?></td>
          <td><?= fbp_h($r['Cod_Cli'] . ' - ' . $r['RazSoc']) ?></td>
          <td class="r"><?= fbp_h(number_format((float)$r['Total'], 2, ',', '.')) ?></td>
          <td><?= $r['Estado'] === 'A' ? '' : '<span class="tag warn">Estado ' . fbp_h($r['Estado']) . '</span>' ?>
              <?= $r['CAE'] === '' ? '<span class="tag bad">sin CAE</span>' : '' ?></td>
          <td><?= $r['tienePdf'] ? '<span class="tag ok">tiene</span>' : '<span class="tag bad">falta</span>' ?></td>
          <td><a class="lk" href="factura_barrios.php?ver=<?= (int)$r['NroId'] ?>&amp;t=<?= urlencode($r['Tipo']) ?>" target="_blank" rel="noopener">Ver / Generar</a>
              <?php if ($r['Tipo'] === 'FC'): ?>· <a class="lk" href="factura_barrios.php?ver=<?= (int)$r['NroId'] ?>&amp;t=FC&amp;estilo=nuevo" target="_blank" rel="noopener">Diseño nuevo</a><?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php endif; ?>
  </div>
  <div class="box muted">Solo se listan FC A/B y NC B electrónicas (con CAE) desde el <?= date('d/m/Y', strtotime(FBP_DESDE)) ?>. Se arma con el mismo diseño del Litoral (plantillas FCEA / FCEA2 / FCEB / FCEB2) leyendo SBDABSRL; no graba nada.
    (pide confirmación y nunca pisa un PDF existente).</div>
</main>
</body>
</html>
