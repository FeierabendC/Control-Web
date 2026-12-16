<?php
/**
 * Prueba de impresión de etiquetas de serie → Zebra local (sin Crystal).
 */
date_default_timezone_set('America/Argentina/Buenos_Aires');
require_once __DIR__ . '/menu_sistema_auth.inc.php';
require_once __DIR__ . '/etiquetas_print.inc.php';
require_once __DIR__ . '/portal_litoral_nav.inc.php';

menu_sistema_require('etiquetas');

function h($s)
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$msg = null;
$err = null;
$texto = '';
$modo = 'barcode';
$estado = etiquetas_printer_status();
$printerOk = !empty($estado['ok']);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $texto = trim((string)($_POST['serie'] ?? ''));
    $modo = strtolower(trim((string)($_POST['modo'] ?? 'barcode')));
    if ($modo !== 'qr') {
        $modo = 'barcode';
    }
    $estado = etiquetas_printer_status();
    $printerOk = !empty($estado['ok']);
    if (!$printerOk) {
        $err = 'La impresora no está conectada o no está disponible. No se puede imprimir.';
    } elseif ($texto === '') {
        $err = 'Completá el texto / serie a imprimir.';
    } else {
        $texto = etiquetas_normalizar_serie($texto);
        $payload = etiquetas_build_payload($texto, $modo);
        $res = etiquetas_print_raw($payload);
        if (!empty($res['ok'])) {
            $tipoTxt = $modo === 'qr' ? 'QR' : 'Codebar';
            $msg = 'Enviado (' . $tipoTxt . ') a: ' . ($res['printer'] ?? etiquetas_printer_name());
        } else {
            $err = $res['error'] ?? 'No se pudo imprimir.';
        }
    }
}

$printer = $estado['printer'] ?? etiquetas_printer_name();
header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>Etiquetas — prueba Zebra</title>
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
  main { width: min(520px, 100%); margin: 0 auto; padding: 1rem .85rem 2.5rem; }
  .card {
    background: var(--card); border: 1px solid var(--line); border-radius: 16px;
    padding: 1.15rem 1.2rem 1.3rem; box-shadow: 0 10px 28px rgba(10, 50, 90, .06);
  }
  h1 { margin: 0 0 .25rem; font-size: 1.2rem; }
  .meta { color: var(--muted); font-size: .9rem; margin: 0 0 1rem; line-height: 1.45; }
  label { display: block; font-size: .85rem; color: var(--muted); font-weight: 600; margin: .5rem 0 .3rem; }
  input[type=text] {
    width: 100%; padding: .8rem .85rem; border: 1px solid var(--line);
    border-radius: 10px; font-size: 1.15rem; letter-spacing: .02em;
  }
  input[type=text]:disabled { background: #f3f4f6; color: #9ca3af; }
  .modo-row {
    display: flex; gap: .55rem; margin: 0 0 .35rem;
  }
  .modo-btn {
    flex: 1;
    display: inline-flex; align-items: center; justify-content: center; gap: .45rem;
    padding: .7rem .75rem;
    border-radius: 12px;
    border: 1px solid var(--line);
    background: #f7fafc;
    color: var(--muted);
    font-weight: 700;
    font-size: .9rem;
    cursor: pointer;
    user-select: none;
  }
  .modo-btn svg {
    width: 1.35rem; height: 1.35rem;
    fill: none; stroke: currentColor; stroke-width: 1.8;
    stroke-linecap: round; stroke-linejoin: round;
  }
  .modo-btn.on {
    background: #e6f6ef;
    border-color: #b7e0cc;
    color: var(--ok);
    box-shadow: 0 0 0 2px rgba(15, 107, 76, .12);
  }
  .modo-btn:focus { outline: none; }
  .hint { color: var(--muted); font-size: .8rem; margin: 0 0 .75rem; }
  .actions { display: flex; gap: .55rem; flex-wrap: wrap; margin-top: 1rem; align-items: center; }
  button[type=submit], .btn {
    border: 0; background: var(--accent); color: #fff; padding: .75rem 1.15rem;
    border-radius: 10px; font-weight: 700; cursor: pointer; text-decoration: none;
    display: inline-flex; align-items: center;
  }
  button[type=submit]:disabled {
    background: #c5ced6; color: #fff; cursor: not-allowed;
  }
  .btn-sec { background: transparent; color: var(--muted); border: 1px solid var(--line); }
  .ok { background: #e6f6ef; color: var(--ok); border: 1px solid #b7e0cc; padding: .7rem .9rem; border-radius: 10px; margin-bottom: .9rem; }
  .err { background: #f8e8e4; color: var(--due); border: 1px solid #e5c3bb; padding: .7rem .9rem; border-radius: 10px; margin-bottom: .9rem; }
  .status {
    display: flex; flex-wrap: wrap; gap: .45rem .65rem; align-items: center;
    margin: .75rem 0 1rem; padding: .7rem .85rem; border-radius: 12px; border: 1px solid;
  }
  .status.ok { background: #e6f6ef; border-color: #b7e0cc; color: var(--ok); }
  .status.bad { background: #f8e8e4; border-color: #e5c3bb; color: var(--due); }
  .status .dot { width: .65rem; height: .65rem; border-radius: 999px; background: currentColor; flex-shrink: 0; }
  .status strong { font-size: .95rem; }
  .status .name {
    font-family: Consolas, monospace; font-size: .82rem;
    background: rgba(255,255,255,.55); padding: .2rem .45rem; border-radius: 6px;
  }
  .status .detail { width: 100%; font-size: .82rem; opacity: .9; }
  .top-tools {
    display: flex; align-items: center; gap: .65rem; flex-wrap: wrap;
    margin: 0 0 .75rem;
  }
  .btn-menu {
    display: inline-block; text-decoration: none; font-weight: 700; font-size: .9rem;
    color: #0a4f96; background: #fff; border: 1px solid #9eb0c4;
    border-radius: 999px; padding: .4rem .9rem;
  }
  .btn-menu:hover { background: #eef5fc; border-color: #0a4f96; }
  .tabs { display: flex; gap: .5rem; margin: 0 0 1rem; }
  .tabs a { flex: 1; text-align: center; text-decoration: none; padding: .7rem; border-radius: 12px; font-weight: 700;
            border: 1px solid var(--line); background: #f7fafc; color: var(--muted); }
  .tabs a.on { background: #e8f1fb; border-color: #9cc3ea; color: #0a4f96; box-shadow: 0 0 0 2px rgba(13,116,209,.12); }
</style>
</head>
<body>
<?php portal_litoral_nav('Etiquetas'); ?>
<main>
  <div class="top-tools">
    <a class="btn-menu" href="menu_sistema.php">← Menú</a>
  </div>
  <nav class="tabs">
    <a href="etiquetas.php" class="on">Impresión</a>
    <a href="etiquetas_series.php">Actualizar Series</a>
  </nav>
  <div class="card">
    <h1>Etiquetas de serie</h1>
    <p class="meta">Prueba de impresión directa a la Zebra (sin Crystal). Máximo 14 caracteres.</p>

    <div class="status <?= $printerOk ? 'ok' : 'bad' ?>">
      <span class="dot"></span>
      <strong><?= $printerOk ? 'Impresora conectada' : 'Impresora no disponible' ?></strong>
      <span class="name"><?= h($printer) ?></span>
      <?php if (!empty($estado['detail'])): ?>
        <div class="detail"><?= h($estado['detail']) ?></div>
      <?php endif; ?>
    </div>

    <?php if ($msg): ?><div class="ok"><?= h($msg) ?></div><?php endif; ?>
    <?php if ($err): ?><div class="err"><?= h($err) ?></div><?php endif; ?>

    <form method="post" action="etiquetas.php" autocomplete="off" id="frmEtiqueta">
      <input type="hidden" name="modo" id="modo" value="<?= h($modo) ?>">

      <div class="modo-row" role="group" aria-label="Tipo de código">
        <button type="button" class="modo-btn <?= $modo === 'barcode' ? 'on' : '' ?>" data-modo="barcode" id="btnBarcode">
          <svg viewBox="0 0 24 24" aria-hidden="true">
            <path d="M3 5v14M6 5v14M9 5v14M11 5v14M15 5v14M18 5v14M21 5v14"/>
          </svg>
          Codebar
        </button>
        <button type="button" class="modo-btn <?= $modo === 'qr' ? 'on' : '' ?>" data-modo="qr" id="btnQr">
          <svg viewBox="0 0 24 24" aria-hidden="true">
            <path d="M4 4h7v7H4zM13 4h7v7h-7zM4 13h7v7H4z"/>
            <path d="M14 14h2v2h-2zM18 14h2v2h-2zM14 18h2v2h-2zM18 18h2v2h-2z"/>
          </svg>
          QR
        </button>
      </div>
      <p class="hint" id="modoHint">
        <?= $modo === 'qr'
          ? 'QR: texto a la izquierda · código a la derecha.'
          : 'Codebar: título arriba · barras · serie debajo.' ?>
      </p>

      <label for="serie">Texto / serie (máx. 14)</label>
      <input id="serie" name="serie" type="text" maxlength="14" <?= $printerOk ? 'required autofocus' : 'disabled' ?>
             value="<?= h($texto) ?>" placeholder="Ej. 12345678901234"
             oninput="if(this.value.length>14)this.value=this.value.slice(-14)">
      <div class="actions">
        <button type="submit" <?= $printerOk ? '' : 'disabled' ?>>Imprimir</button>
        <a class="btn btn-sec" href="etiquetas.php">Actualizar estado</a>
      </div>
    </form>
  </div>
</main>
<script>
(function () {
  var modo = document.getElementById('modo');
  var hint = document.getElementById('modoHint');
  var hints = {
    barcode: 'Codebar: título arriba · barras · serie debajo.',
    qr: 'QR: texto a la izquierda · código a la derecha.'
  };
  document.querySelectorAll('.modo-btn').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var m = btn.getAttribute('data-modo') || 'barcode';
      modo.value = m;
      document.querySelectorAll('.modo-btn').forEach(function (b) { b.classList.remove('on'); });
      btn.classList.add('on');
      hint.textContent = hints[m] || '';
    });
  });
})();
</script>
</body>
</html>
