<?php
/**
 * Movimientos Mercado Pago — cobros de la cuenta real de Barrios (GET /v1/payments/search, solo donde Barrios es el collector) entre dos fechas. Solo lectura.
 * El token es el mismo del portal de pagos (se lee de webhookPruebaPR.php, no se copia).
 * ?format=json → listado · ?csv=xlsx → Excel.
 */
date_default_timezone_set('America/Argentina/Buenos_Aires');
@set_time_limit(180);

require_once __DIR__ . '/menu_sistema_auth.inc.php';

$esJson = isset($_GET['format']) && strtolower((string)$_GET['format']) === 'json';
$esCsv = isset($_GET['csv']);
menu_sistema_require('movimientos_mp', $esJson || $esCsv);

const MMP_MAX_DIAS = 62;
const MMP_ESTADOS = ['approved' => 'Aprobado', 'pending' => 'Pendiente', 'in_process' => 'En proceso', 'rejected' => 'Rechazado',
    'cancelled' => 'Cancelado', 'refunded' => 'Devuelto', 'charged_back' => 'Contracargo', 'authorized' => 'Autorizado', 'in_mediation' => 'En mediación'];
const MMP_TARJETAS = ['visa' => 'Visa', 'master' => 'Mastercard', 'amex' => 'Amex', 'naranja' => 'Naranja', 'cabal' => 'Cabal', 'maestro' => 'Maestro',
    'debvisa' => 'Visa débito', 'debmaster' => 'Mastercard débito', 'debcabal' => 'Cabal débito', 'argencard' => 'Argencard', 'tarshop' => 'Tarjeta Shopping',
    'cencosud' => 'Cencosud', 'diners' => 'Diners', 'cordobesa' => 'Cordobesa', 'cmr' => 'CMR'];

function mmp_token(): string
{
    $src = (string)@file_get_contents(__DIR__ . '/webhookPruebaPR.php');
    if (preg_match('/\$accessToken\s*=\s*"(APP_USR-[^"]+)"/', $src, $m)) {
        return $m[1];
    }
    throw new RuntimeException('No se encontró el token de Mercado Pago del portal.');
}

function mmp_get(string $path, array $q = []): array
{
    $ch = curl_init('https://api.mercadopago.com' . $path . ($q ? '?' . http_build_query($q) : ''));
    curl_setopt_array($ch, [CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . mmp_token(), 'Accept: application/json'],
        CURLOPT_RETURNTRANSFER => true, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => 40]);
    $resp = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($resp === false) {
        throw new RuntimeException('Sin conexión con Mercado Pago: ' . $err);
    }
    $j = json_decode((string)$resp, true);
    if ($code === 401) {
        throw new RuntimeException('Mercado Pago rechazó el token del portal (venció o se regeneró).');
    }
    if ($code >= 400) {
        throw new RuntimeException('Mercado Pago respondió ' . $code . (is_array($j) && !empty($j['message']) ? ': ' . $j['message'] : '.'));
    }
    return is_array($j) ? $j : [];
}

function mmp_fecha(?string $s, string $def, string $campo): string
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

function mmp_filtros(): array
{
    $desde = mmp_fecha($_GET['desde'] ?? null, date('Y-m-d'), 'Desde');
    $hasta = mmp_fecha($_GET['hasta'] ?? null, date('Y-m-d'), 'Hasta');
    if ($hasta < $desde) {
        [$desde, $hasta] = [$hasta, $desde];
    }
    if ((new DateTime($desde))->diff(new DateTime($hasta))->days > MMP_MAX_DIAS) {
        throw new InvalidArgumentException('El rango puede ser de hasta ' . MMP_MAX_DIAS . ' días.');
    }
    return ['desde' => $desde, 'hasta' => $hasta, 'estado' => ($_GET['estado'] ?? 'aprobados') === 'todos' ? 'todos' : 'aprobados'];
}

function mmp_local(?string $iso): string
{
    if (!$iso) {
        return '';
    }
    try {
        $d = new DateTime($iso);
        $d->setTimezone(new DateTimeZone(date_default_timezone_get()));
        return $d->format('Y-m-d H:i:s');
    } catch (Throwable $e) {
        return '';
    }
}

/** Nombre de cada caja QR / Point de la cuenta (pos_id → nombre). */
function mmp_cajas(): array
{
    $out = [];
    try {
        foreach ((array)(mmp_get('/pos', ['limit' => 100])['results'] ?? []) as $p) {
            $out[(string)($p['id'] ?? '')] = trim((string)($p['name'] ?? ''));
        }
    } catch (Throwable $e) {
    }
    return $out;
}

function mmp_medio(array $p): string
{
    $tipo = (string)($p['payment_type_id'] ?? '');
    $met = (string)($p['payment_method_id'] ?? '');
    $op = (string)($p['operation_type'] ?? '');
    $poi = (string)($p['point_of_interaction']['type'] ?? '');
    $banco = trim((string)($p['point_of_interaction']['transaction_data']['bank_info']['payer']['long_name'] ?? ''));
    $tarj = MMP_TARJETAS[$met] ?? ucfirst($met);
    $cuotas = (int)($p['installments'] ?? 1);
    $canal = $op === 'pos_payment' ? 'Point · ' : ($poi === 'INSTORE' ? 'QR · ' : 'Online · ');
    if ($tipo === 'bank_transfer' && $op === 'account_fund') {
        return 'Ingreso de dinero (CVU)';
    }
    if ($tipo === 'bank_transfer') {
        return 'Transferencia' . ($banco !== '' ? ' desde ' . $banco : '');
    }
    if ($op === 'money_transfer') {
        return 'Transferencia de cuenta Mercado Pago';
    }
    if ($tipo === 'credit_card') {
        return $canal . $tarj . ' crédito' . ($cuotas > 1 ? ' · ' . $cuotas . ' cuotas' : '');
    }
    if ($tipo === 'debit_card' || $tipo === 'prepaid_card') {
        return $canal . $tarj;
    }
    if ($tipo === 'digital_currency') {
        return ($poi === 'INSTORE' ? 'QR · ' : '') . 'Mercado Crédito' . ($cuotas > 1 ? ' · ' . $cuotas . ' cuotas' : '');
    }
    if ($tipo === 'account_money') {
        return $poi === 'CHECKOUT' ? 'Pago online (dinero en cuenta)' : 'QR · dinero en cuenta';
    }
    if ($tipo === 'ticket') {
        return 'Efectivo (' . $met . ')';
    }
    return trim($tipo . ' ' . $met);
}

/** Agrupación para el filtro por tipo: qr | point | transferencia | online | credito | otro. */
function mmp_tipo(array $p): string
{
    $tipo = (string)($p['payment_type_id'] ?? '');
    $op = (string)($p['operation_type'] ?? '');
    $poi = (string)($p['point_of_interaction']['type'] ?? '');
    if ($tipo === 'bank_transfer' || $op === 'money_transfer') {
        return 'transferencia';
    }
    if ($tipo === 'digital_currency') {
        return 'credito';
    }
    if (in_array($tipo, ['credit_card', 'debit_card', 'prepaid_card'], true)) {
        return $op === 'pos_payment' ? 'point' : ($poi === 'INSTORE' ? 'qr' : 'online');
    }
    if ($tipo === 'account_money') {
        return $poi === 'CHECKOUT' ? 'online' : 'qr';
    }
    return 'otro';
}

function mmp_row(array $p, array $cajas): array
{
    $fee = 0.0;
    foreach ((array)($p['fee_details'] ?? []) as $f) {
        $fee += (float)($f['amount'] ?? 0);
    }
    $payer = (array)($p['payer'] ?? []);
    $add = (array)($p['additional_info']['payer'] ?? []);
    $nom = trim((string)($payer['first_name'] ?? '') . ' ' . (string)($payer['last_name'] ?? ''));
    if ($nom === '') {
        $nom = trim((string)($add['first_name'] ?? '') . ' ' . (string)($add['last_name'] ?? ''));
    }
    $doc = (array)($payer['identification'] ?? []);
    $docTxt = trim((string)($doc['type'] ?? '') . ' ' . (string)($doc['number'] ?? ''));
    $pos = (string)($p['pos_id'] ?? '');
    $st = (string)($p['status'] ?? '');
    $imp = round((float)($p['transaction_amount'] ?? 0), 2);
    return [
        'id' => (string)($p['id'] ?? ''),
        'fecha' => mmp_local($p['date_created'] ?? null),
        'aprobado' => mmp_local($p['date_approved'] ?? null),
        'libera' => mmp_local($p['money_release_date'] ?? null),
        'estado' => $st,
        'estadoTxt' => MMP_ESTADOS[$st] ?? $st,
        'medio' => mmp_medio($p),
        'tipo' => mmp_tipo($p),
        'importe' => $imp,
        'comision' => round($fee, 2),
        'neto' => round((float)($p['transaction_details']['net_received_amount'] ?? 0), 2),
        'devuelto' => round((float)($p['transaction_amount_refunded'] ?? 0), 2),
        'pagador' => $nom,
        'email' => trim((string)($payer['email'] ?? '')),
        'doc' => $docTxt,
        'desc' => trim((string)($p['description'] ?? '')),
        'ref' => trim((string)($p['external_reference'] ?? '')),
        'caja' => $pos !== '' ? ($cajas[$pos] ?? 'Caja ' . $pos) : '',
    ];
}

/**
 * El buscador de Mercado Pago no es estable: la misma consulta a veces omite cobros (vimos ventas con débito en el Point que aparecen y desaparecen).
 * Se repite la búsqueda alternando el orden y se juntan los resultados por id hasta que dos pasadas seguidas no traen nada nuevo (máx. 5).
 */
function mmp_cobros(array $f): array
{
    $q = ['range' => 'date_created', 'begin_date' => $f['desde'] . 'T00:00:00.000-03:00', 'end_date' => $f['hasta'] . 'T23:59:59.999-03:00',
        'sort' => 'date_created', 'limit' => 100];
    if ($f['estado'] === 'aprobados') {
        $q['status'] = 'approved';
    }
    $cajas = mmp_cajas();
    // payments/search también trae los pagos que hace Barrios (obras sociales, transferencias salientes): solo cuentan los que cobra esta cuenta.
    $miCuenta = (string)(mmp_get('/users/me')['id'] ?? '');
    if ($miCuenta === '') {
        throw new RuntimeException('No se pudo identificar la cuenta de Mercado Pago del token.');
    }
    $porId = [];
    $sinNovedad = 0;
    for ($pasada = 0; $pasada < 5 && $sinNovedad < 2; $pasada++) {
        $antes = count($porId);
        $total = null;
        for ($off = 0; $total === null || $off < $total; $off += 100) {
            $r = mmp_get('/v1/payments/search', $q + ['criteria' => $pasada % 2 ? 'asc' : 'desc', 'offset' => $off]);
            $total = min((int)($r['paging']['total'] ?? 0), 5000);
            $res = (array)($r['results'] ?? []);
            foreach ($res as $p) {
                if ((string)($p['collector_id'] ?? '') === $miCuenta) {
                    $porId[(string)($p['id'] ?? '')] ??= mmp_row($p, $cajas);
                }
            }
            if (!$res) {
                break;
            }
        }
        $sinNovedad = count($porId) > $antes ? 0 : $sinNovedad + 1;
    }
    $rows = array_values($porId);
    usort($rows, static fn($a, $b) => strcmp($b['fecha'], $a['fecha']));
    return $rows;
}

if ($esCsv) {
    try {
        $f = mmp_filtros();
        $rows = mmp_cobros($f);
    } catch (Throwable $e) {
        http_response_code(400);
        header('Content-Type: text/plain; charset=utf-8');
        echo $e->getMessage();
        exit;
    }
    require_once __DIR__ . '/xlsx_simple.inc.php';
    $tipos = array_filter(explode(',', (string)($_GET['tipo'] ?? '')));
    if ($tipos) {
        $rows = array_values(array_filter($rows, static fn($r) => in_array($r['tipo'], $tipos, true)));
    }
    $q = mb_strtolower(trim((string)($_GET['q'] ?? '')));
    if ($q !== '') {
        $rows = array_values(array_filter($rows, static fn($r) => str_contains(mb_strtolower(implode(' ', [$r['id'], $r['medio'], $r['pagador'], $r['email'], $r['doc'], $r['desc'], $r['ref'], $r['caja'], $r['importe']])), $q)));
    }
    $fAr = static fn($s) => substr($s, 8, 2) . '/' . substr($s, 5, 2) . '/' . substr($s, 0, 4);
    $fH = static fn($s) => $s === '' ? '' : $fAr($s) . ' ' . substr($s, 11, 5);
    $filas = array_map(static fn($r) => [$fH($r['fecha']), $r['id'], $r['estadoTxt'], $r['medio'], $r['caja'], $r['pagador'], $r['doc'], $r['email'],
        $r['desc'], $r['ref'], $r['importe'], $r['comision'], $r['neto'], $r['devuelto'], $fH($r['libera'])], $rows);
    $bin = xlsx_generar([[
        'nombre' => 'Cobros', 'titulo' => 'Cobros Mercado Pago del ' . $fAr($f['desde']) . ' al ' . $fAr($f['hasta']) . ($f['estado'] === 'aprobados' ? ' (aprobados)' : ''),
        'activa' => true,
        'cols' => [['Fecha', 'texto', 17], ['Nº operación', 'texto', 16], ['Estado', 'texto', 11], ['Medio', 'texto', 34], ['Caja', 'texto', 18],
                   ['Pagador', 'texto', 26], ['CUIT/DNI', 'texto', 18], ['Email', 'texto', 28], ['Descripción', 'texto', 30], ['Referencia', 'texto', 16],
                   ['Importe', 'money', 14], ['Comisión', 'money', 12], ['Neto', 'money', 14], ['Devuelto', 'money', 12], ['Libera', 'texto', 17]],
        'filas' => $filas, 'totales' => [10 => true, 11 => true, 12 => true, 13 => true],
    ]]);
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="CobrosMP_' . str_replace('-', '', $f['desde']) . '_' . str_replace('-', '', $f['hasta']) . '.xlsx"');
    header('Content-Length: ' . strlen($bin));
    echo $bin;
    exit;
}

if ($esJson) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    try {
        $f = mmp_filtros();
        $payload = ['ok' => true, 'filtros' => $f, 'cobros' => mmp_cobros($f), 'generado' => date('H:i:s')];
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
<title>Movimientos Mercado Pago</title>
<style>
  :root{
    --bg:#e8eef5; --ink:#16324a; --muted:#5b6f82; --card:#ffffff; --line:#d7e2ec;
    --accent:#0d74d1; --accent2:#0a5aa8; --ok:#0f7a3d; --due:#8a2b1a;
  }
  *{box-sizing:border-box}
  body{margin:0;background:var(--bg);color:var(--ink);font-family:"Segoe UI",system-ui,sans-serif;font-size:14px;min-height:100vh}
  .stick{position:sticky;top:0;z-index:5;box-shadow:0 4px 16px rgba(5,40,90,.16)}
  header.top{background:linear-gradient(135deg,#0a5aa8,#0d74d1);color:#fff;padding:14px 20px 14px}
  .titlerow{display:flex;align-items:baseline;gap:14px;flex-wrap:wrap}
  h1{margin:0;font-size:20px;letter-spacing:.3px}
  .fecha{color:rgba(255,255,255,.85);font-size:13px}
  .tick{margin-left:auto;color:rgba(255,255,255,.8);font-size:12px}
  .back{display:inline-block;color:#0a4f96;font-size:.9rem;font-weight:700;text-decoration:none;border:1px solid #fff;
        border-radius:999px;padding:.4rem .9rem;background:#fff;line-height:1.2}
  .back:hover{background:#eef5fc}
  .barra{background:var(--card);border-bottom:1px solid var(--line);padding:12px 20px 12px}
  .filtros{display:flex;gap:14px;flex-wrap:wrap;align-items:flex-end}
  .filtros + .filtros{margin-top:10px}
  .grp{display:flex;flex-direction:column;gap:4px}
  .grp > span{color:var(--muted);font-size:11px;font-weight:700;text-transform:uppercase}
  .grp .fila{display:flex;gap:6px;flex-wrap:wrap}
  .fechabox{position:relative;display:flex;align-items:center}
  .fechabox input.ftxt,.buscar{background:#fff;color:var(--ink);border:1px solid var(--line);border-radius:10px;padding:8px 34px 8px 10px;font:inherit;width:9.4rem}
  .fechabox input.ftxt:focus,.buscar:focus{outline:0;border-color:var(--accent);box-shadow:0 0 0 3px rgba(13,116,209,.14)}
  .buscar{padding-right:10px;width:18rem}
  .fechabox input.ftxt.mal{border-color:#b42318}
  .fechabox button{position:absolute;right:4px;background:transparent;border:0;color:var(--muted);cursor:pointer;font-size:15px;padding:4px}
  .fechabox input.fcal{position:absolute;right:0;bottom:0;width:1px;height:1px;opacity:0;border:0;padding:0}
  .pill{background:#fff;color:var(--accent2);border:1px solid #9eb0c4;border-radius:999px;padding:6px 13px;font-weight:600;font-size:12.5px;cursor:pointer}
  .pill:hover{background:#eef6ff}
  .pill.on{background:var(--accent2);color:#fff;border-color:var(--accent2)}
  .pill small{opacity:.75;font-weight:700;margin-left:3px}
  .btn{background:var(--accent);color:#fff;border:0;border-radius:10px;padding:8px 16px;font-weight:600;cursor:pointer;font-size:13px;text-decoration:none;display:inline-block}
  .btn:hover{filter:brightness(1.06)}
  .btn:disabled{opacity:.55;cursor:wait}
  .btn.gris{background:#fff;color:#0a4f96;border:1px solid #9eb0c4}
  .btn.gris:hover{background:#eef5fc}
  .kpis{display:flex;gap:10px;flex-wrap:wrap;margin-top:12px}
  .kpi{background:#f3f8fd;border:1px solid var(--line);border-radius:12px;padding:8px 14px;min-width:130px}
  .kpi span{display:block;font-size:11px;color:var(--muted);font-weight:600;text-transform:uppercase}
  .kpi b{font-size:18px;font-weight:800;color:var(--ink)}
  .kpi.saldo{background:linear-gradient(135deg,#0a5aa8,#0d74d1);border-color:transparent}
  .kpi.saldo span{color:rgba(255,255,255,.85)}
  .kpi.saldo b{color:#fff}
  .err{background:#f8e8e4;color:var(--due);border:1px solid #e5c3bb;padding:.6rem .9rem;border-radius:10px;margin-top:10px;font-size:13px}
  .err:empty{display:none}
  main{padding:16px;max-width:1000px;margin:0 auto}
  .dia{margin:18px 2px 6px;display:flex;justify-content:space-between;align-items:baseline;color:var(--muted);font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.4px}
  .dia b{color:var(--ink);font-size:13px}
  .lista{background:var(--card);border:1px solid var(--line);border-radius:14px;overflow:hidden}
  .mov{display:grid;grid-template-columns:44px 1fr auto;gap:12px;align-items:center;padding:10px 14px;border-bottom:1px solid var(--line);cursor:pointer}
  .mov:last-child{border-bottom:0}
  .mov:hover{background:#f3f8fd}
  .ico{width:40px;height:40px;border-radius:50%;background:#d9ecfb;color:#0a5aa8;display:flex;align-items:center;justify-content:center;font-size:18px}
  .ico.bad{background:#f4ddd7;color:var(--due)}
  .tit{font-weight:700;color:var(--ink)}
  .sub{color:var(--muted);font-size:12.5px;margin-top:2px}
  .imp{text-align:right;font-weight:800;font-size:15px;white-space:nowrap;font-variant-numeric:tabular-nums}
  .imp.in{color:var(--ok)}
  .imp.bad{color:#b42318;text-decoration:line-through}
  .imp small{display:block;color:var(--muted);font-weight:600;font-size:11.5px;text-decoration:none}
  .det{display:none;grid-column:1/-1;background:#f3f8fd;border:1px solid var(--line);border-radius:10px;padding:10px 14px;margin-top:6px;font-size:12.5px;color:var(--ink)}
  .mov.abierto .det{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:6px 18px}
  .det span{color:var(--muted)}
  .vacio{text-align:center;color:var(--muted);padding:40px 12px;background:var(--card);border:1px solid var(--line);border-radius:14px}
  .cargando{display:flex;align-items:center;justify-content:center;gap:12px;color:var(--accent2);font-weight:600}
  .spin{width:22px;height:22px;border:3px solid #d9ecfb;border-top-color:var(--accent);border-radius:50%;animation:gira .8s linear infinite}
  @keyframes gira{to{transform:rotate(360deg)}}
</style>
</head>
<body>
<div class="stick">
<header class="top">
  <div class="titlerow">
    <a class="back" href="menu_sistema.php">← Menú</a>
    <h1>Movimientos Mercado Pago</h1>
    <span class="fecha" id="rango">—</span>
    <span class="tick" id="tick"></span>
  </div>
</header>
<div class="barra">
  <div class="filtros">
    <div class="grp"><span>Desde</span><div class="fechabox"><input class="ftxt" id="desde" placeholder="dd/mm/aaaa" maxlength="10" inputmode="numeric" autocomplete="off"><button type="button" data-cal="desde" title="Calendario">📅</button><input type="date" class="fcal" id="desdeCal" tabindex="-1"></div></div>
    <div class="grp"><span>Hasta</span><div class="fechabox"><input class="ftxt" id="hasta" placeholder="dd/mm/aaaa" maxlength="10" inputmode="numeric" autocomplete="off"><button type="button" data-cal="hasta" title="Calendario">📅</button><input type="date" class="fcal" id="hastaCal" tabindex="-1"></div></div>
    <div class="grp"><span>Estado</span><div class="fila" id="estado">
      <button class="pill on" data-v="aprobados">Aprobados</button><button class="pill" data-v="todos">Todos</button>
    </div></div>
    <div class="grp"><span>Buscar</span><input class="buscar" id="q" placeholder="Nº operación, importe, pagador, CUIT, medio…" autocomplete="off"></div>
    <div class="grp"><span>&nbsp;</span><div class="fila">
      <button class="btn" id="btnBuscar">Buscar</button>
      <a class="btn gris" id="btnExcel" href="#">Descargar Excel</a>
    </div></div>
  </div>
  <div class="filtros">
    <div class="grp"><span>Tipo</span><div class="fila" id="tipos"></div></div>
  </div>
  <div class="kpis">
    <div class="kpi"><span>Cobros</span><b id="kN">0</b></div>
    <div class="kpi saldo"><span>Total cobrado</span><b id="kImp">$ 0</b></div>
    <div class="kpi"><span>Comisiones</span><b id="kCom">$ 0</b></div>
    <div class="kpi"><span>Neto</span><b id="kNeto">$ 0</b></div>
  </div>
  <div class="err" id="err"></div>
</div>
</div>
<main id="board"></main>

<script>
(function () {
  var board = document.getElementById('board');
  var cobros = [];
  var cargando = false, pedido = 0;
  var tiposSel = {};
  var DIAS = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];
  var TIPOS = [['qr', 'QR'], ['point', 'Point'], ['transferencia', 'Transferencias'], ['online', 'Online'], ['credito', 'Mercado Crédito'], ['otro', 'Otros']];

  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
  function fAr(s) { return s ? s.slice(8, 10) + '/' + s.slice(5, 7) + '/' + s.slice(0, 4) : '—'; }
  function fH(s) { return s ? fAr(s) + ' ' + s.slice(11, 16) : '—'; }
  function iso(d) { return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); }
  function isoAAr(s) { return /^\d{4}-\d{2}-\d{2}$/.test(s || '') ? s.slice(8, 10) + '/' + s.slice(5, 7) + '/' + s.slice(0, 4) : ''; }
  function plata(v) { return '$ ' + Number(v || 0).toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }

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
    return 'desde=' + encodeURIComponent(normalizarFecha('desde')) + '&hasta=' + encodeURIComponent(normalizarFecha('hasta')) + '&estado=' + encodeURIComponent(sel('estado'));
  }

  function tiposActivos() { return Object.keys(tiposSel).filter(function (k) { return tiposSel[k]; }); }

  function porTexto(lista) {
    var t = document.getElementById('q').value.trim().toLowerCase().replace(/\$/g, '').trim();
    if (!t) return lista;
    var tNum = t.replace(/\./g, '').replace(',', '.');
    return lista.filter(function (c) {
      var txt = [c.id, c.medio, c.pagador, c.email, c.doc, c.desc, c.ref, c.caja, c.estadoTxt].join(' ').toLowerCase();
      return txt.indexOf(t) >= 0 || (/^\d+(\.\d+)?$/.test(tNum) && Math.abs(c.importe - +tNum) < 0.01);
    });
  }

  function filtrados() {
    var act = tiposActivos();
    var lista = porTexto(cobros);
    return act.length ? lista.filter(function (c) { return act.indexOf(c.tipo) >= 0; }) : lista;
  }

  function pintarTipos() {
    var base = porTexto(cobros), cuenta = {};
    base.forEach(function (c) { cuenta[c.tipo] = (cuenta[c.tipo] || 0) + 1; });
    var act = tiposActivos();
    var html = '<button class="pill' + (act.length ? '' : ' on') + '" data-t="">Todos' + (cargando ? '' : '<small>' + base.length + '</small>') + '</button>';
    TIPOS.forEach(function (t) {
      if (t[0] === 'otro' && !cuenta.otro) return;
      html += '<button class="pill' + (tiposSel[t[0]] ? ' on' : '') + '" data-t="' + t[0] + '">' + t[1] + (cargando ? '' : '<small>' + (cuenta[t[0]] || 0) + '</small>') + '</button>';
    });
    document.getElementById('tipos').innerHTML = html;
  }

  function icono(c) {
    return { transferencia: '⇄', point: '💳', qr: '▦', online: '🛒', credito: '★' }[c.tipo] || '$';
  }

  function mostrarCargando() {
    ['kN', 'kImp', 'kCom', 'kNeto'].forEach(function (id) { document.getElementById(id).textContent = '…'; });
    board.innerHTML = '<div class="vacio cargando"><div class="spin"></div>Cargando cobros de Mercado Pago… puede tardar unos segundos</div>';
    var b = document.getElementById('btnBuscar');
    b.disabled = true; b.textContent = 'Cargando…';
    pintarTipos();
  }

  function finCarga() {
    cargando = false;
    var b = document.getElementById('btnBuscar');
    b.disabled = false; b.textContent = 'Buscar';
  }

  function pintar() {
    if (cargando) return;
    pintarTipos();
    var lista = filtrados();
    var imp = 0, com = 0, neto = 0;
    lista.forEach(function (c) { if (c.estado === 'approved') { imp += c.importe; com += c.comision; neto += c.neto; } });
    document.getElementById('kN').textContent = lista.length.toLocaleString('es-AR');
    document.getElementById('kImp').textContent = plata(imp);
    document.getElementById('kCom').textContent = plata(com);
    document.getElementById('kNeto').textContent = plata(neto);
    if (!lista.length) { board.innerHTML = '<div class="vacio">Sin cobros para estos filtros.</div>'; return; }
    var porDia = {}, orden = [];
    lista.forEach(function (c) { var d = c.fecha.slice(0, 10); if (!porDia[d]) { porDia[d] = []; orden.push(d); } porDia[d].push(c); });
    var html = '';
    orden.forEach(function (d) {
      var tot = 0;
      porDia[d].forEach(function (c) { if (c.estado === 'approved') tot += c.importe; });
      var dt = new Date(d + 'T12:00:00');
      html += '<div class="dia"><span>' + DIAS[dt.getDay()] + ' ' + fAr(d) + ' · ' + porDia[d].length + ' cobros</span><b>' + plata(tot) + '</b></div><div class="lista">';
      porDia[d].forEach(function (c) {
        var ok = c.estado === 'approved';
        var quien = c.pagador || c.email || c.doc || c.desc || '';
        html += '<div class="mov" data-id="' + esc(c.id) + '"><div class="ico' + (ok ? '' : ' bad') + '">' + icono(c) + '</div>' +
          '<div><div class="tit">' + esc(c.medio) + '</div><div class="sub">' + c.fecha.slice(11, 16) + ' · Nº ' + esc(c.id) +
          (quien ? ' · ' + esc(quien) : '') + (c.caja ? ' · ' + esc(c.caja) : '') + (ok ? '' : ' · <b style="color:#b42318">' + esc(c.estadoTxt) + '</b>') + '</div></div>' +
          '<div class="imp ' + (ok ? 'in' : 'bad') + '">' + plata(c.importe) + (c.devuelto > 0 ? '<small>devuelto ' + plata(c.devuelto) + '</small>' : '') + '</div>' +
          '<div class="det">' +
            '<div><span>Nº operación:</span> ' + esc(c.id) + '</div>' +
            '<div><span>Estado:</span> ' + esc(c.estadoTxt) + '</div>' +
            '<div><span>Creado:</span> ' + fH(c.fecha) + '</div>' +
            '<div><span>Aprobado:</span> ' + fH(c.aprobado) + '</div>' +
            '<div><span>Importe:</span> ' + plata(c.importe) + '</div>' +
            '<div><span>Comisión:</span> ' + plata(c.comision) + '</div>' +
            '<div><span>Neto recibido:</span> ' + plata(c.neto) + '</div>' +
            '<div><span>Libera el dinero:</span> ' + fH(c.libera) + '</div>' +
            '<div><span>Pagador:</span> ' + esc(c.pagador || '—') + '</div>' +
            '<div><span>CUIT/DNI:</span> ' + esc(c.doc || '—') + '</div>' +
            '<div><span>Email:</span> ' + esc(c.email || '—') + '</div>' +
            '<div><span>Caja:</span> ' + esc(c.caja || '—') + '</div>' +
            '<div><span>Descripción:</span> ' + esc(c.desc || '—') + '</div>' +
            '<div><span>Referencia:</span> ' + esc(c.ref || '—') + '</div>' +
          '</div></div>';
      });
      html += '</div>';
    });
    board.innerHTML = html;
  }

  function cargar() {
    var malas = ['desde', 'hasta'].filter(function (id) { return !normalizarFecha(id); });
    if (malas.length) { document.getElementById('err').textContent = 'Revisá las fechas: escribilas como dd/mm/aaaa'; return; }
    document.getElementById('err').textContent = '';
    document.getElementById('tick').textContent = 'consultando Mercado Pago…';
    var q = qs();
    try { history.replaceState(null, '', 'movimientos_mp.php?' + q); } catch (e) {}
    var mio = ++pedido;
    cargando = true;
    mostrarCargando();
    fetch('movimientos_mp.php?format=json&' + q, { credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) { return r.json(); })
      .then(function (j) {
        if (mio !== pedido) return;
        if (!j || !j.ok) throw new Error(j && j.error ? j.error : 'sin respuesta');
        cobros = j.cobros || [];
        document.getElementById('rango').textContent = fAr(j.filtros.desde) + ' al ' + fAr(j.filtros.hasta);
        document.getElementById('tick').textContent = 'act. ' + j.generado;
        finCarga();
        pintar();
      })
      .catch(function (err) {
        if (mio !== pedido) return;
        finCarga();
        cobros = [];
        pintar();
        document.getElementById('err').textContent = String(err.message || err);
        document.getElementById('tick').textContent = '';
      });
  }

  board.addEventListener('click', function (e) {
    var m = e.target.closest('.mov');
    if (m && !e.target.closest('.det')) m.classList.toggle('abierto');
  });
  document.getElementById('estado').addEventListener('click', function (e) {
    var b = e.target.closest('.pill');
    if (!b) return;
    document.querySelectorAll('#estado .pill').forEach(function (x) { x.classList.toggle('on', x === b); });
    cargar();
  });
  document.getElementById('tipos').addEventListener('click', function (e) {
    var b = e.target.closest('.pill');
    if (!b) return;
    if (!b.dataset.t) tiposSel = {};
    else tiposSel[b.dataset.t] = !tiposSel[b.dataset.t];
    if (cargando) pintarTipos(); else pintar();
  });
  document.getElementById('q').addEventListener('input', pintar);
  document.getElementById('btnBuscar').onclick = cargar;
  document.getElementById('btnExcel').onclick = function (e) {
    e.preventDefault();
    if (!normalizarFecha('desde') || !normalizarFecha('hasta')) { document.getElementById('err').textContent = 'Revisá las fechas Desde / Hasta'; return; }
    location.href = 'movimientos_mp.php?csv=xlsx&' + qs() + '&tipo=' + encodeURIComponent(tiposActivos().join(',')) +
      '&q=' + encodeURIComponent(document.getElementById('q').value.trim());
  };

  var p = new URLSearchParams(location.search);
  var hoy = new Date();
  document.getElementById('desde').value = isoAAr(p.get('desde') || iso(hoy));
  document.getElementById('hasta').value = isoAAr(p.get('hasta') || iso(hoy));
  if (p.get('estado')) document.querySelectorAll('#estado .pill').forEach(function (b) { b.classList.toggle('on', b.dataset.v === p.get('estado')); });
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
