<?php
/**
 * Control OR y RT — comprobantes pendientes (AACabFac Pendiente='S') por rango de fechas,
 * OR y/o RT, agrupables en pantalla. Misma consulta que ReportesLitoral\ComprobantesPendientes_Excel.ps1.
 * ?format=json → comprobantes · ?format=json&det=NroId → renglones · ?csv=xlsx → Excel (resumen, por comprobante y detalle).
 */
date_default_timezone_set('America/Argentina/Buenos_Aires');
@set_time_limit(180);

require_once __DIR__ . '/menu_sistema_auth.inc.php';

$esJson = isset($_GET['format']) && strtolower((string)$_GET['format']) === 'json';
$esCsv = isset($_GET['csv']);
menu_sistema_require('control_or_rt', $esJson);

const ORRT_LOCAL = '012442';

function orrt_pdo(): PDO
{
    $pdo = new PDO('sqlsrv:Server=serversql;Database=SBDABSRL;TrustServerCertificate=yes;LoginTimeout=12', 'sa', '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->setAttribute(PDO::SQLSRV_ATTR_QUERY_TIMEOUT, 120);
    return $pdo;
}

function orrt_fecha(?string $s, string $def, string $campo): string
{
    if ($s === null) {
        return $def;
    }
    $s = trim($s);
    $d = DateTime::createFromFormat('!Y-m-d', $s);
    if (!$d || $d->format('Y-m-d') !== $s) {
        throw new InvalidArgumentException("La fecha $campo no es válida");
    }
    return $s;
}

/** Filtros normalizados desde $_GET. */
function orrt_filtros(): array
{
    $tipos = array_values(array_intersect(['OR', 'RT'], array_map('strtoupper', explode(',', (string)($_GET['tipos'] ?? 'OR,RT')))));
    $desde = orrt_fecha($_GET['desde'] ?? null, date('Y-m-01'), 'Desde');
    $hasta = orrt_fecha($_GET['hasta'] ?? null, date('Y-m-d'), 'Hasta');
    if ($hasta < $desde) {
        [$desde, $hasta] = [$hasta, $desde];
    }
    return [
        'tipos' => $tipos ?: ['OR', 'RT'],
        'desde' => $desde,
        'hasta' => $hasta,
        'ambito' => ($_GET['ambito'] ?? 'todos') === 'clientes' ? 'clientes' : 'todos',
        'estado' => ($_GET['estado'] ?? 'pendientes') === 'todos' ? 'todos' : 'pendientes',
    ];
}

function orrt_comprobantes(PDO $pdo, array $f): array
{
    $where = "RTRIM(c.Tipo) IN ('" . implode("','", $f['tipos']) . "') AND c.Fecha >= ? AND c.Fecha < DATEADD(day, 1, ?)";
    $p = [$f['desde'], $f['hasta']];
    if ($f['estado'] === 'pendientes') {
        $where .= " AND RTRIM(ISNULL(c.Pendiente,'')) = 'S'";
    }
    if ($f['ambito'] === 'clientes') {
        $where .= ' AND RTRIM(c.Cod_Cli) <> ?';
        $p[] = ORRT_LOCAL;
    }
    $st = $pdo->prepare("
        SELECT c.NroId nro_id, CONVERT(varchar(19), c.Fecha, 120) fecha, RTRIM(c.Cod_Cli) cli,
               RTRIM(ISNULL(cl.cli_RazSoc,'')) razon, RTRIM(c.Tipo) tipo, RTRIM(c.Pto) pto, RTRIM(c.Num) num,
               RTRIM(ISNULL(NULLIF(RTRIM(c.Usuario),''),'(sin usuario)')) usuario,
               RTRIM(ISNULL(c.Pendiente,'')) pendiente,
               CAST(ISNULL(c.Neto,0) AS float) neto, CAST(ISNULL(c.Total,0) AS float) total
        FROM AACabFac c
        LEFT JOIN Clientes cl ON cl.cli_Cod = c.Cod_Cli
        WHERE $where
        ORDER BY c.Fecha, c.Cod_Cli, c.Num
    ");
    $st->execute($p);
    $rows = $st->fetchAll();

    // Técnico: OR → Orden.NroOrden = Num; RT → Orden.NroRemito 'RT-pto-num' (si la orden se entregó con remito).
    $porOrden = [];
    $porRemito = [];
    foreach ($rows as $r) {
        if ($r['tipo'] === 'OR') {
            $porOrden[(int)$r['num']] = true;
        } else {
            $porRemito['RT-' . $r['pto'] . '-' . $r['num']] = true;
        }
    }
    $tec = [];
    $tecRem = [];
    $q = static fn($sql) => $pdo->query($sql)->fetchAll();
    foreach (array_chunk(array_keys($porOrden), 500) as $lote) {
        foreach ($q("SELECT o.NroOrden n, RTRIM(ISNULL(t.tec_Nombre,'')) t FROM SERVICIOTECNICO.dbo.Orden o LEFT JOIN SERVICIOTECNICO.dbo.Tecnico t ON t.tec_Cod = o.tec_Cod WHERE o.NroOrden IN (" . implode(',', array_map('intval', $lote)) . ")") as $r) {
            $tec[(int)$r['n']] = $r['t'];
        }
    }
    foreach (array_chunk(array_keys($porRemito), 500) as $lote) {
        $in = implode(',', array_map(static fn($s) => "'" . str_replace("'", "''", $s) . "'", $lote));
        foreach ($q("SELECT RTRIM(o.NroRemito) r, RTRIM(ISNULL(t.tec_Nombre,'')) t FROM SERVICIOTECNICO.dbo.Orden o LEFT JOIN SERVICIOTECNICO.dbo.Tecnico t ON t.tec_Cod = o.tec_Cod WHERE o.NroRemito IN ($in)") as $r) {
            $tecRem[$r['r']] = $r['t'];
        }
    }
    foreach ($rows as &$r) {
        $r['nro_id'] = (int)$r['nro_id'];
        $r['neto'] = round((float)$r['neto'], 2);
        $r['total'] = round((float)$r['total'], 2);
        $r['comprobante'] = $r['pto'] . '-' . $r['num'];
        $t = $r['tipo'] === 'OR' ? ($tec[(int)$r['num']] ?? '') : ($tecRem['RT-' . $r['pto'] . '-' . $r['num']] ?? '');
        $r['tecnico'] = $t !== '' ? $t : '(sin técnico)';
    }
    unset($r);
    return $rows;
}

function orrt_detalle(PDO $pdo, array $ids): array
{
    $out = [];
    foreach (array_chunk(array_map('intval', $ids), 800) as $lote) {
        foreach ($pdo->query("SELECT Id, Renglon, CAST(ISNULL(Cant,0) AS float) cant, RTRIM(CodArt) cod, RTRIM(ISNULL(Detalle,'')) det,
                                     CAST(ISNULL(PreUni,0) AS float) pu, CAST(ISNULL(Total,0) AS float) total
                              FROM AADetFac WHERE Id IN (" . implode(',', $lote) . ") ORDER BY Id, Renglon") as $d) {
            $out[(int)$d['Id']][] = $d;
        }
    }
    return $out;
}

if ($esCsv) {
    try {
        $f = orrt_filtros();
    } catch (InvalidArgumentException $e) {
        http_response_code(400);
        header('Content-Type: text/plain; charset=utf-8');
        echo $e->getMessage();
        exit;
    }
    require_once __DIR__ . '/xlsx_simple.inc.php';
    $pdo = orrt_pdo();
    $rows = orrt_comprobantes($pdo, $f);
    $det = orrt_detalle($pdo, array_column($rows, 'nro_id'));

    $fAr = static fn($s) => substr($s, 8, 2) . '/' . substr($s, 5, 2) . '/' . substr($s, 0, 4);
    $titulo = 'Comprobantes ' . ($f['estado'] === 'pendientes' ? 'pendientes ' : '') . implode(' y ', $f['tipos']) .
        ' del ' . $fAr($f['desde']) . ' al ' . $fAr($f['hasta']) . ($f['ambito'] === 'clientes' ? ' (sin local)' : '');

    $agrupar = in_array($_GET['agrupar'] ?? '', ['usuario', 'tecnico', 'cliente', 'tipo', 'mes'], true) ? $_GET['agrupar'] : 'usuario';
    $nomGrupo = ['usuario' => 'Usuario', 'tecnico' => 'Técnico', 'cliente' => 'Cliente', 'tipo' => 'OR / RT', 'mes' => 'Mes'][$agrupar];
    $meses = ['', 'Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'];
    $grupos = [];
    foreach ($rows as $r) {
        $k = match ($agrupar) {
            'tecnico' => $r['tecnico'],
            'cliente' => $r['cli'] . ' · ' . $r['razon'],
            'tipo' => $r['tipo'],
            'mes' => substr($r['fecha'], 0, 7),
            default => $r['usuario'],
        };
        $g = &$grupos[$k];
        $g ??= ['or' => 0, 'rt' => 0, 'neto' => 0.0, 'total' => 0.0];
        $g[$r['tipo'] === 'OR' ? 'or' : 'rt']++;
        $g['neto'] += $r['neto'];
        $g['total'] += $r['total'];
        unset($g);
    }
    if ($agrupar === 'mes') {
        ksort($grupos);
    } else {
        uasort($grupos, static fn($a, $b) => $b['total'] <=> $a['total']);
    }
    $resumen = [];
    foreach ($grupos as $k => $g) {
        $nom = $agrupar === 'mes' ? $meses[(int)substr($k, 5, 2)] . ' ' . substr($k, 0, 4) : $k;
        $resumen[] = [$nom, $g['or'], $g['rt'], $g['or'] + $g['rt'], $g['neto'], $g['total']];
    }

    $porComp = [];
    $detalle = [];
    foreach ($rows as $r) {
        $porComp[] = [$r['fecha'], $r['cli'], $r['razon'], $r['tipo'], $r['comprobante'], $r['usuario'], $r['tecnico'], $r['neto'], $r['total']];
        foreach ($det[$r['nro_id']] ?? [] as $d) {
            $detalle[] = [$r['fecha'], $r['cli'], $r['razon'], $r['tipo'], $r['comprobante'], $r['usuario'], $r['tecnico'],
                          (int)$d['Renglon'], (float)$d['cant'], $d['cod'], $d['det'], (float)$d['pu'], (float)$d['total']];
        }
    }

    $bin = xlsx_generar([
        [
            'nombre' => 'Resumen por ' . $nomGrupo, 'titulo' => $titulo . ' — agrupado por ' . mb_strtolower($nomGrupo), 'activa' => true,
            'cols' => [[$nomGrupo, 'texto', 42], ['OR', 'entero', 8], ['RT', 'entero', 8], ['Comprobantes', 'entero', 14], ['Neto', 'money', 18], ['Total', 'money', 18]],
            'filas' => $resumen, 'totales' => [1 => true, 2 => true, 3 => true, 4 => true, 5 => true],
        ],
        [
            'nombre' => 'Por comprobante', 'titulo' => $titulo,
            'cols' => [['Fecha', 'fecha', 11], ['Cód. cliente', 'texto', 11], ['Cliente', 'texto', 38], ['Tipo', 'texto', 6], ['Comprobante', 'texto', 15],
                       ['Usuario', 'texto', 18], ['Técnico', 'texto', 22], ['Neto', 'money', 16], ['Total', 'money', 16]],
            'filas' => $porComp, 'totales' => [7 => true, 8 => true],
        ],
        [
            'nombre' => 'Detalle', 'titulo' => $titulo . ' — renglones',
            'cols' => [['Fecha', 'fecha', 11], ['Cód. cliente', 'texto', 11], ['Cliente', 'texto', 32], ['Tipo', 'texto', 6], ['Comprobante', 'texto', 15],
                       ['Usuario', 'texto', 16], ['Técnico', 'texto', 20], ['Reng.', 'entero', 6], ['Cant.', 'num', 7], ['Código', 'texto', 16],
                       ['Detalle', 'texto', 55], ['Precio unit.', 'money', 15], ['Total', 'money', 15]],
            'filas' => $detalle, 'totales' => [12 => true],
        ],
    ]);
    $nombre = 'Pendientes_' . implode('-', $f['tipos']) . '_' . str_replace('-', '', $f['desde']) . '_' . str_replace('-', '', $f['hasta']) . '.xlsx';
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
        $pdo = orrt_pdo();
        if (isset($_GET['det'])) {
            $id = (int)$_GET['det'];
            $payload = ['ok' => true, 'renglones' => orrt_detalle($pdo, [$id])[$id] ?? []];
        } else {
            $f = orrt_filtros();
            $payload = ['ok' => true, 'filtros' => $f, 'comprobantes' => orrt_comprobantes($pdo, $f), 'generado' => date('H:i:s')];
        }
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
<title>Control OR y RT</title>
<style>
  :root{
    --bg:#111827; --panel:#0f172a; --card:#1f2937; --card2:#273347;
    --txt:#ffffff; --txt2:#e5e7eb; --txt3:#9ca3af; --txt4:#6b7280;
    --ok:#34d399; --bad:#f87171; --badbar:#dc2626; --chip:#1e293b; --chipon:#334155; --accent:#38bdf8;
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
  .fechabox input.ftxt{background:#0b1220;color:#e5e7eb;border:1px solid #334155;border-radius:8px;padding:7px 34px 7px 9px;font:inherit;width:9.2rem}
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
  main{padding:16px;display:grid;gap:14px;grid-template-columns:repeat(auto-fill,minmax(280px,1fr))}
  .card{background:var(--card);border-radius:14px;padding:14px 16px 14px 18px;position:relative;overflow:hidden;cursor:pointer;border:1px solid rgba(255,255,255,.04)}
  .card:hover{background:var(--card2)}
  .card .bar{position:absolute;left:0;top:0;bottom:0;width:6px;background:var(--badbar)}
  .card .nom{font-size:16px;font-weight:800;letter-spacing:.3px}
  .card .meta{margin-top:6px;color:var(--txt3);font-size:12.5px}
  .card .num{margin-top:10px;font-size:26px;font-weight:800;color:var(--bad);line-height:1}
  .card .num small{font-size:12px;font-weight:700;color:var(--txt3);margin-left:6px}
  .card .imp{margin-top:6px;font-size:14px;font-weight:700;color:var(--txt2)}
  .card.todos{border-color:rgba(34,197,94,.28)} .card.todos .bar{background:#16a34a} .card.todos .num{color:#4ade80} .card.todos .nom{color:#86efac}
  .vacio{grid-column:1/-1;text-align:center;color:var(--txt3);padding:40px 12px}
  dialog{border:0;border-radius:16px;padding:0;background:var(--card);color:var(--txt);width:min(1200px,98vw);max-height:90vh;box-shadow:0 20px 60px rgba(0,0,0,.55)}
  dialog::backdrop{background:rgba(0,0,0,.55)}
  .dlg{padding:18px 18px 14px;overflow:auto;max-height:90vh}
  .dtit{font-size:13px;font-weight:800;color:var(--bad);letter-spacing:.4px}
  .dnom{font-size:22px;font-weight:800;margin-top:4px}
  .dsum{color:var(--txt3);font-size:13px;margin-top:4px;margin-bottom:12px}
  .dt{width:100%;border-collapse:collapse;font-size:13px}
  .dt th{text-align:left;color:var(--txt4);font-size:11px;font-weight:700;padding:6px 8px;border-bottom:1px solid #334155;text-transform:uppercase;white-space:nowrap}
  .dt td{padding:7px 8px;border-bottom:1px solid rgba(51,65,85,.6);vertical-align:top}
  .dt tr.c{cursor:pointer} .dt tr.c:hover td{background:rgba(255,255,255,.03)}
  .dt .mon{text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap}
  .dt tfoot td{font-weight:800;border-top:2px solid #334155;border-bottom:0}
  .dt tr.det td{background:#0b1220;color:#cbd5e1;font-size:12.5px}
  .dt table.ren{width:100%;border-collapse:collapse}
  .dt table.ren td{border:0;padding:3px 6px;background:transparent}
  .tag{display:inline-block;padding:1px 6px;border-radius:6px;font-size:11px;font-weight:800}
  .tag.OR{background:#3b0764;color:#e9d5ff} .tag.RT{background:#083344;color:#a5f3fc}
  .tec{color:#93c5fd}
  .dclose{display:flex;justify-content:flex-end;gap:8px;margin-top:12px;flex-wrap:wrap}
</style>
</head>
<body>
<header class="top">
  <div class="titlerow">
    <a class="back" href="menu_sistema.php">← Menú</a>
    <h1>Control OR y RT</h1>
    <span class="fecha" id="rango">—</span>
    <span class="tick" id="tick"></span>
  </div>
  <div class="filtros">
    <div class="grp"><span>Desde</span><div class="fechabox"><input class="ftxt" id="desde" placeholder="dd/mm/aaaa" maxlength="10" inputmode="numeric" autocomplete="off"><button type="button" data-cal="desde" title="Calendario">📅</button><input type="date" class="fcal" id="desdeCal" tabindex="-1"></div></div>
    <div class="grp"><span>Hasta</span><div class="fechabox"><input class="ftxt" id="hasta" placeholder="dd/mm/aaaa" maxlength="10" inputmode="numeric" autocomplete="off"><button type="button" data-cal="hasta" title="Calendario">📅</button><input type="date" class="fcal" id="hastaCal" tabindex="-1"></div></div>
    <div class="grp"><span>Comprobantes</span><div class="fila" id="tipos">
      <button class="pill on" data-t="OR">OR</button><button class="pill on" data-t="RT">RT</button>
    </div></div>
    <div class="grp"><span>Estado</span><div class="fila" id="estado">
      <button class="pill on" data-v="pendientes">Pendientes</button><button class="pill" data-v="todos">Todos</button>
    </div></div>
    <div class="grp"><span>Clientes</span><div class="fila" id="ambito">
      <button class="pill on" data-v="todos">Todos</button><button class="pill" data-v="clientes">Sin local</button>
    </div></div>
    <div class="grp"><span>Agrupar por</span><div class="fila" id="agrupar">
      <button class="pill on" data-g="usuario">Usuario</button>
      <button class="pill" data-g="tecnico">Técnico</button>
      <button class="pill" data-g="cliente">Cliente</button>
      <button class="pill" data-g="tipo">OR / RT</button>
      <button class="pill" data-g="mes">Mes</button>
    </div></div>
    <div class="grp"><span>&nbsp;</span><div class="fila">
      <button class="btn" id="btnBuscar">Buscar</button>
      <a class="btn gris" id="btnExcel" href="#">Descargar Excel</a>
    </div></div>
  </div>
  <div class="kpis">
    <div class="kpi"><span>Comprobantes</span><b id="kN">0</b></div>
    <div class="kpi"><span>OR</span><b id="kOr">0</b></div>
    <div class="kpi"><span>RT</span><b id="kRt">0</b></div>
    <div class="kpi"><span>Neto</span><b id="kNeto">$ 0</b></div>
    <div class="kpi"><span>Total</span><b id="kTot">$ 0</b></div>
  </div>
  <div class="err" id="err"></div>
</header>
<main id="board"></main>
<dialog id="dlg"><div class="dlg" id="detBody"></div></dialog>

<script>
(function () {
  var board = document.getElementById('board');
  var dlg = document.getElementById('dlg');
  var comps = [];
  var grupos = [];
  var agrupar = 'usuario';
  var MESES = ['enero','febrero','marzo','abril','mayo','junio','julio','agosto','septiembre','octubre','noviembre','diciembre'];

  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
  function money(v) { return Number(v || 0).toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function fAr(s) { return s ? s.slice(8, 10) + '/' + s.slice(5, 7) + '/' + s.slice(0, 4) : '—'; }
  function iso(d) { return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); }
  function isoAAr(s) { return /^\d{4}-\d{2}-\d{2}$/.test(s || '') ? s.slice(8, 10) + '/' + s.slice(5, 7) + '/' + s.slice(0, 4) : ''; }

  // Lee dd/mm/aaaa (también d/m/aa, con - o .) y si el día se pasa del mes lo baja al último (31/09 → 30/09).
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
  function fechaIso(id) { return normalizarFecha(id); }

  function sel(id) { var b = document.querySelector('#' + id + ' .pill.on'); return b ? (b.dataset.v || b.dataset.g) : ''; }
  function tipos() { return Array.prototype.map.call(document.querySelectorAll('#tipos .pill.on'), function (b) { return b.dataset.t; }); }

  function qs() {
    return 'desde=' + encodeURIComponent(fechaIso('desde')) +
      '&hasta=' + encodeURIComponent(fechaIso('hasta')) +
      '&tipos=' + encodeURIComponent(tipos().join(',')) +
      '&estado=' + encodeURIComponent(sel('estado')) + '&ambito=' + encodeURIComponent(sel('ambito'));
  }

  function claveGrupo(c) {
    if (agrupar === 'tecnico') return c.tecnico;
    if (agrupar === 'cliente') return c.cli + ' · ' + (c.razon || '');
    if (agrupar === 'tipo') return c.tipo;
    if (agrupar === 'mes') return c.fecha.slice(0, 7);
    return c.usuario;
  }
  function nombreGrupo(k) {
    if (agrupar === 'mes') { var p = k.split('-'); return MESES[parseInt(p[1], 10) - 1] + ' ' + p[0]; }
    return k;
  }

  function agrupa() {
    var m = {};
    comps.forEach(function (c) {
      var k = claveGrupo(c);
      if (!m[k]) m[k] = { clave: k, nombre: nombreGrupo(k), items: [], neto: 0, total: 0, or: 0, rt: 0 };
      var g = m[k];
      g.items.push(c); g.neto += c.neto; g.total += c.total;
      if (c.tipo === 'OR') g.or++; else g.rt++;
    });
    grupos = Object.keys(m).map(function (k) { return m[k]; });
    grupos.sort(agrupar === 'mes' ? function (a, b) { return a.clave < b.clave ? -1 : 1; } : function (a, b) { return b.total - a.total; });
  }

  function pintar() {
    agrupa();
    var n = comps.length, nOr = 0, neto = 0, tot = 0;
    comps.forEach(function (c) { if (c.tipo === 'OR') nOr++; neto += c.neto; tot += c.total; });
    document.getElementById('kN').textContent = n;
    document.getElementById('kOr').textContent = nOr;
    document.getElementById('kRt').textContent = n - nOr;
    document.getElementById('kNeto').textContent = '$ ' + money(neto);
    document.getElementById('kTot').textContent = '$ ' + money(tot);
    if (!n) { board.innerHTML = '<div class="vacio">Sin comprobantes para estos filtros.</div>'; return; }
    var html = '<div class="card todos" data-i="-1"><div class="bar"></div><div class="nom">TODOS</div>' +
      '<div class="meta">tocá para ver el listado completo</div>' +
      '<div class="num">' + n + '<small>comprobantes</small></div><div class="imp">$ ' + money(tot) + '</div></div>';
    grupos.forEach(function (g, i) {
      html += '<div class="card" data-i="' + i + '"><div class="bar"></div><div class="nom">' + esc(g.nombre) + '</div>' +
        '<div class="meta">' + (g.or ? g.or + ' OR' : '') + (g.or && g.rt ? ' · ' : '') + (g.rt ? g.rt + ' RT' : '') + '</div>' +
        '<div class="num">' + g.items.length + '<small>comprobantes</small></div><div class="imp">$ ' + money(g.total) + '</div></div>';
    });
    board.innerHTML = html;
  }

  function tabla(items) {
    var neto = 0, tot = 0, filas = '';
    items.forEach(function (c) {
      neto += c.neto; tot += c.total;
      filas += '<tr class="c" data-id="' + c.nro_id + '"><td>' + fAr(c.fecha) + '</td><td><span class="tag ' + c.tipo + '">' + c.tipo + '</span> ' + esc(c.comprobante) + '</td>' +
        '<td>' + esc(c.cli) + ' · ' + esc(c.razon) + '</td><td>' + esc(c.usuario) + '</td><td class="tec">' + esc(c.tecnico) + '</td>' +
        '<td class="mon">$ ' + money(c.neto) + '</td><td class="mon">$ ' + money(c.total) + '</td></tr>';
    });
    return '<table class="dt"><thead><tr><th>Fecha</th><th>Comprobante</th><th>Cliente</th><th>Usuario</th><th>Técnico</th>' +
      '<th style="text-align:right">Neto</th><th style="text-align:right">Total</th></tr></thead><tbody>' + filas + '</tbody>' +
      '<tfoot><tr><td colspan="5">Total · ' + items.length + ' comprobantes</td><td class="mon">$ ' + money(neto) + '</td><td class="mon">$ ' + money(tot) + '</td></tr></tfoot></table>';
  }

  function abrir(i) {
    var g = i < 0 ? { nombre: 'TODOS', items: comps, total: comps.reduce(function (s, c) { return s + c.total; }, 0) } : grupos[i];
    document.getElementById('detBody').innerHTML =
      '<div class="dtit">' + esc(tipos().join(' + ')) + ' · ' + (sel('estado') === 'pendientes' ? 'PENDIENTES' : 'TODOS') + '</div>' +
      '<div class="dnom">' + esc(g.nombre) + '</div>' +
      '<div class="dsum">' + g.items.length + ' comprobantes · $ ' + money(g.total) + ' · ' + esc(document.getElementById('rango').textContent) +
      ' · tocá un comprobante para ver sus renglones</div>' + tabla(g.items) +
      '<div class="dclose"><button type="button" class="btn gris" id="detCerrar">Cerrar</button></div>';
    document.getElementById('detCerrar').onclick = function () { dlg.close(); };
    if (!dlg.open) dlg.showModal();
  }

  document.getElementById('detBody').addEventListener('click', function (e) {
    var tr = e.target.closest('tr.c');
    if (!tr) return;
    var sig = tr.nextElementSibling;
    if (sig && sig.classList.contains('det')) { sig.remove(); return; }
    var det = document.createElement('tr');
    det.className = 'det';
    det.innerHTML = '<td colspan="7">cargando renglones…</td>';
    tr.after(det);
    fetch('control_or_rt.php?format=json&det=' + encodeURIComponent(tr.dataset.id), { credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) { return r.json(); })
      .then(function (j) {
        if (!j || !j.ok) { det.innerHTML = '<td colspan="7">' + esc(j && j.error ? j.error : 'error') + '</td>'; return; }
        det.innerHTML = '<td colspan="7"><table class="ren">' + j.renglones.map(function (d) {
          return '<tr><td>' + d.Renglon + '</td><td>' + esc(d.cod) + '</td><td>' + esc(d.det) + '</td><td class="mon">' +
            Number(d.cant).toLocaleString('es-AR') + ' × $ ' + money(d.pu) + '</td><td class="mon">$ ' + money(d.total) + '</td></tr>';
        }).join('') + '</table></td>';
      });
  });

  function cargar() {
    if (!tipos().length) { document.getElementById('err').textContent = 'Elegí OR, RT o ambos'; return; }
    var malas = ['desde', 'hasta'].filter(function (id) { return !normalizarFecha(id); });
    if (malas.length) {
      document.getElementById('err').textContent = 'La fecha ' + malas.map(function (id) { return id === 'desde' ? 'Desde' : 'Hasta'; }).join(' y ') +
        ' no es válida: escribila como dd/mm/aaaa';
      comps = []; pintar();
      document.getElementById('rango').textContent = '—';
      return;
    }
    document.getElementById('err').textContent = '';
    document.getElementById('tick').textContent = 'cargando…';
    var q = qs();
    try { history.replaceState(null, '', 'control_or_rt.php?' + q + '&agrupar=' + agrupar); } catch (e) {}
    fetch('control_or_rt.php?format=json&' + q, { credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) { return r.json(); })
      .then(function (j) {
        if (!j || !j.ok) throw new Error(j && j.error ? j.error : 'sin respuesta');
        comps = (j.comprobantes || []).map(function (c) { c.neto = Number(c.neto) || 0; c.total = Number(c.total) || 0; return c; });
        document.getElementById('rango').textContent = fAr(j.filtros.desde) + ' al ' + fAr(j.filtros.hasta);
        document.getElementById('tick').textContent = 'act. ' + j.generado;
        pintar();
      })
      .catch(function (err) {
        document.getElementById('err').textContent = String(err.message || err);
        document.getElementById('tick').textContent = '';
      });
  }

  function pills(id, multi, alCambiar) {
    document.getElementById(id).addEventListener('click', function (e) {
      var b = e.target.closest('.pill');
      if (!b) return;
      if (multi) b.classList.toggle('on');
      else document.querySelectorAll('#' + id + ' .pill').forEach(function (x) { x.classList.toggle('on', x === b); });
      alCambiar(b);
    });
  }
  pills('tipos', true, cargar);
  pills('estado', false, cargar);
  pills('ambito', false, cargar);
  pills('agrupar', false, function (b) { agrupar = b.dataset.g; pintar(); try { history.replaceState(null, '', 'control_or_rt.php?' + qs() + '&agrupar=' + agrupar); } catch (e) {} });
  document.getElementById('btnBuscar').onclick = cargar;
  document.getElementById('btnExcel').onclick = function (e) {
    e.preventDefault();
    if (!normalizarFecha('desde') || !normalizarFecha('hasta')) { document.getElementById('err').textContent = 'Revisá las fechas Desde / Hasta'; return; }
    location.href = 'control_or_rt.php?csv=xlsx&' + qs() + '&agrupar=' + encodeURIComponent(agrupar);
  };
  board.addEventListener('click', function (e) { var c = e.target.closest('.card'); if (c) abrir(parseInt(c.dataset.i, 10)); });

  var p = new URLSearchParams(location.search);
  var hoy = new Date();
  document.getElementById('desde').value = isoAAr(p.get('desde') || iso(new Date(hoy.getFullYear(), hoy.getMonth(), 1)));
  document.getElementById('hasta').value = isoAAr(p.get('hasta') || iso(hoy));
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
      cal.value = fechaIso(id) || '';
      if (typeof cal.showPicker === 'function') { try { cal.showPicker(); return; } catch (e) {} }
      cal.focus(); cal.click();
    };
  });
  if (p.get('tipos')) document.querySelectorAll('#tipos .pill').forEach(function (b) { b.classList.toggle('on', p.get('tipos').split(',').indexOf(b.dataset.t) >= 0); });
  ['estado', 'ambito'].forEach(function (id) { if (p.get(id)) document.querySelectorAll('#' + id + ' .pill').forEach(function (b) { b.classList.toggle('on', b.dataset.v === p.get(id)); }); });
  if (p.get('agrupar')) { agrupar = p.get('agrupar'); document.querySelectorAll('#agrupar .pill').forEach(function (b) { b.classList.toggle('on', b.dataset.g === agrupar); }); }
  cargar();
})();
</script>
</body>
</html>
