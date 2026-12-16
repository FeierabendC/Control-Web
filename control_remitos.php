<?php
/**
 * Control remitos / stock del dia — version web del tablero de escritorio.
 * Logica de chequeo: control_remitos_motor.php (port de MotorChequeo.vb).
 * UI: ?format=json devuelve el payload; sin parametro devuelve el tablero.
 */
date_default_timezone_set('America/Argentina/Buenos_Aires');
@set_time_limit(180);

require_once __DIR__ . '/menu_sistema_auth.inc.php';
require_once __DIR__ . '/control_remitos_motor.php';
require_once __DIR__ . '/remitos_preparar.inc.php';

$esJson = isset($_GET['format']) && strtolower((string)$_GET['format']) === 'json';
menu_sistema_require('stock', $esJson);
$puedeArreglar = strtoupper(trim((string)($_SESSION['menu_sistema_user'] ?? ''))) === 'CESAR';
$usuarioCr = menu_alias_codigo((string)($_SESSION['menu_sistema_user'] ?? ''));
$puedePreparar = in_array($usuarioCr, ['CESAR', 'FACU'], true);
$puedeMarcarPreparado = in_array($usuarioCr, ['JUAN', 'FRANCO', 'CARLOS'], true);
$puedeQuitarPrep = $puedePreparar || $puedeMarcarPreparado;

/** Aplica $cambio sobre el mapa de marcas con el archivo bloqueado y devuelve el mapa nuevo. */
function cr_prep_modificar(callable $cambio): array
{
    if (!is_dir(dirname(CR_PREP_ARCH)) && !mkdir(dirname(CR_PREP_ARCH), 0775, true)) {
        throw new RuntimeException('No se pudo crear la carpeta de configuración.');
    }
    $fh = fopen(CR_PREP_ARCH, 'c+');
    if (!$fh || !flock($fh, LOCK_EX)) {
        throw new RuntimeException('No se pudo abrir el archivo de marcas.');
    }
    try {
        $j = json_decode((string)stream_get_contents($fh), true);
        $mapa = $cambio(is_array($j) ? $j : []);
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, json_encode($mapa, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        fflush($fh);
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
    return $mapa;
}

if ($esJson && isset($_GET['preparar'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $in = json_decode((string)file_get_contents('php://input'), true);
    $accion = (string)($in['accion'] ?? '');
    $permitido = $accion === 'agregar' ? $puedePreparar : ($accion === 'quitar' && $puedeQuitarPrep);
    if (!$permitido || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => $accion === 'quitar'
            ? 'Solo CESAR, FACUNDO, JUAN, FRANCO y CARLOS pueden sacar remitos de preparar'
            : 'Solo CESAR y FACUNDO pueden marcar para preparar'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    try {
        $lista = is_array($in['items'] ?? null) ? $in['items'] : [];
        if (!$lista) {
            throw new InvalidArgumentException('Pedido inválido.');
        }
        $txt = static fn($v, $n = 200) => mb_substr(trim((string)($v ?? '')), 0, $n);
        $historial = [];
        $preparados = [];
        $reabiertos = [];
        $mapa = cr_prep_modificar(function (array $m) use ($accion, $lista, $txt, $usuarioCr, $puedeMarcarPreparado, &$historial, &$preparados, &$reabiertos) {
            foreach ($lista as $it) {
                $key = $txt(is_array($it) ? ($it['key'] ?? '') : $it, 120);
                if ($key === '') {
                    continue;
                }
                if ($accion === 'quitar') {
                    if (isset($m[$key])) {
                        $historial[] = ['el' => date('Y-m-d H:i:s'), 'por' => $usuarioCr, 'accion' => $puedeMarcarPreparado ? 'preparado' : 'quitado',
                            'comprobante' => $m[$key]['comprobante'] ?? $key, 'marcado_por' => $m[$key]['marcado_por'] ?? '',
                            'marcado_el' => $m[$key]['marcado_el'] ?? ''];
                        if ($puedeMarcarPreparado) {
                            $preparados[$key] = $m[$key] + ['preparado_por' => $usuarioCr, 'preparado_el' => date('Y-m-d H:i:s')];
                        }
                    }
                    unset($m[$key]);
                } elseif (!isset($m[$key])) {
                    $reabiertos[] = $key;
                    $renglones = [];
                    foreach (array_slice(is_array($it['renglones'] ?? null) ? $it['renglones'] : [], 0, 200) as $r) {
                        $renglones[] = [
                            'cod_art' => $txt($r['cod_art'] ?? '', 40), 'desc_art' => $txt($r['desc_art'] ?? ''),
                            'cantidad' => (float)($r['cantidad'] ?? 0), 'partida' => $txt($r['partida'] ?? '', 80),
                            'deposito' => $txt($r['deposito'] ?? '', 20),
                        ];
                    }
                    $m[$key] = [
                        'comprobante' => $txt($it['comprobante'] ?? ''), 'tipo' => $txt($it['tipo_nombre'] ?? ($it['tipo'] ?? ''), 60),
                        'tipo_cod' => $txt($it['tipo'] ?? '', 10), 'pto' => $txt($it['pto'] ?? '', 10), 'nro' => $txt($it['nro'] ?? '', 20),
                        'usuario_mov' => $txt($it['usuario'] ?? '', 40), 'fecha_mov' => $txt($it['fecha'] ?? '', 19),
                        'renglones' => $renglones, 'marcado_por' => $usuarioCr, 'marcado_el' => date('Y-m-d H:i:s'),
                    ];
                }
            }
            return $m;
        });
        foreach ($historial as $h) {
            @file_put_contents(CR_PREP_HISTORIAL, json_encode($h, JSON_UNESCAPED_UNICODE) . PHP_EOL, FILE_APPEND | LOCK_EX);
        }
        if ($preparados || $reabiertos) {
            cr_prepados_modificar($preparados, $reabiertos);
        }
        echo json_encode(['ok' => true, 'preparar' => (object)$mapa, 'preparados' => (object)cr_prepados_leer()],
            JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

if ($esJson) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if (isset($_GET['series']) || isset($_GET['arreglar'])) {
        $esArreglo = isset($_GET['arreglar']);
        if (!$puedeArreglar || ($esArreglo && ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST')) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'Solo CESAR puede arreglar'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        try {
            /** @var PDO $conn */
            $conn = require __DIR__ . '/conexionQr.php';
            if ($esArreglo) {
                $connSt = control_remitos_conexion_st($dbHost ?? 'serversql', $dbUser ?? 'sa', $dbPass ?? '');
                $seriesIn = $_POST['series'] ?? null;
                if (!is_array($seriesIn)) {
                    $una = trim((string)($_POST['serie'] ?? ''));
                    $seriesIn = $una !== '' ? [$una] : [];
                }
                $payload = control_remitos_arreglar_serie($conn, $connSt, (int)$_GET['arreglar'],
                    $seriesIn, 'CESAR');
            } else {
                $payload = ['ok' => true, 'series' => control_remitos_series_disponibles($conn, (int)$_GET['series'])];
            }
        } catch (Throwable $e) {
            $payload = ['ok' => false, 'error' => $e->getMessage()];
        }
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }
    try {
        $payload = control_remitos_payload();
    } catch (Throwable $e) {
        $payload = [
            'ok'           => false,
            'error'        => $e->getMessage(),
            'generated_at' => date('Y-m-d H:i:s'),
            'fecha'        => date('Y-m-d'),
            'counts'       => ['todos' => 0, 'completos' => 0, 'desfase' => 0, 'incompletos' => 0],
            'items'        => [],
        ];
    }
    $payload['preparar'] = (object)cr_prep_leer();
    $payload['preparados'] = (object)cr_prepados_leer();
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

header('Content-Type: text/html; charset=utf-8');

function cr_h($s)
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$fechaTxt = control_remitos_fecha_larga(new DateTimeImmutable('now'));
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Control remitos / stock del día</title>
<style>
  :root{
    --bg:#111827; --panel:#0f172a; --card:#1f2937; --card2:#273347;
    --txt:#ffffff; --txt2:#e5e7eb; --txt3:#9ca3af; --txt4:#6b7280;
    --ok:#34d399; --okbar:#059669; --warn:#fbbf24; --warnbar:#d97706;
    --bad:#f87171; --badbar:#dc2626; --chip:#1e293b; --chipon:#334155;
    --prep:#fb923c; --prepbar:#ea580c; --lila:#c084fc; --lilabar:#9333ea;
  }
  *{box-sizing:border-box}
  body{margin:0;background:var(--bg);color:var(--txt);
       font-family:"Segoe UI",system-ui,-apple-system,Roboto,Arial,sans-serif;font-size:14px}
  a{color:inherit}
  header.top{background:var(--panel);padding:14px 20px 12px;position:sticky;top:0;z-index:5;
             box-shadow:0 2px 10px rgba(0,0,0,.35)}
  .titlerow{display:flex;align-items:baseline;gap:14px;flex-wrap:wrap}
  h1{margin:0;font-size:20px;letter-spacing:.5px;text-transform:uppercase}
  .fecha{color:var(--txt3);font-size:13px}
  .tick{margin-left:auto;color:var(--txt4);font-size:12px}
  .back{display:inline-block;color:#e5e7eb;font-size:.9rem;font-weight:700;
        text-decoration:none;border:1px solid #64748b;border-radius:999px;
        padding:.4rem .9rem;background:#1e293b;line-height:1.2}
  .back:hover{color:#fff;border-color:#94a3b8;background:#334155}
  .err{color:#fca5a5;font-size:12px;margin-top:6px;min-height:14px}
  .chips{display:flex;gap:10px;flex-wrap:wrap;margin-top:10px}
  .chip{background:var(--chip);color:#94a3b8;border:0;border-radius:8px;padding:8px 14px;
        font-weight:700;font-size:12.5px;cursor:pointer;min-width:120px;text-align:center}
  .chip .n{font-weight:800;margin-left:6px}
  .chip.on{background:var(--chipon)}
  .chip[data-f="todos"].on{color:#e5e7eb}
  .chip[data-f="completos"].on{color:var(--ok)}
  .chip[data-f="desfase"].on{color:var(--warn)}
  .chip[data-f="incompletos"].on{color:var(--bad)}
  .sub{color:#d1d5db;font-size:12px;margin-top:8px}
  main{padding:16px;display:grid;gap:14px;
       grid-template-columns:repeat(auto-fill,minmax(300px,1fr))}
  .card{background:var(--card);border-radius:14px;padding:12px 14px 12px 18px;position:relative;
        overflow:hidden;cursor:pointer;border:1px solid rgba(255,255,255,.04)}
  .card:hover{background:var(--card2)}
  .card .bar{position:absolute;left:0;top:0;bottom:0;width:6px}
  .card.ok .bar{background:var(--okbar)}
  .card.desfase .bar{background:var(--warnbar)}
  .card.incompleto .bar{background:var(--badbar)}
  .card .row1{display:flex;gap:8px;align-items:center}
  .card .tipo{font-size:11px;font-weight:700;color:var(--txt3);text-transform:uppercase;
              letter-spacing:.3px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
  .card.st .tipo{color:var(--bad)}
  .card .estado{margin-left:auto;font-size:11.5px;font-weight:800;white-space:nowrap}
  .card.ok .estado{color:var(--ok)}
  .card.desfase .estado{color:var(--warn)}
  .card.incompleto .estado{color:var(--bad)}
  .card .comp{font-size:16px;font-weight:700;margin-top:3px}
  .card .art{font-size:12.5px;color:var(--txt2);margin-top:3px;overflow:hidden;
             text-overflow:ellipsis;white-space:nowrap}
  .card .serie{font-size:11.5px;color:#d1d5db;margin-top:3px}
  .card .serie.falta{color:var(--bad)}
  .card .serie.sin{color:var(--txt4)}
  .card .meta{font-size:11.5px;color:var(--txt3);margin-top:3px}
  .vacio{grid-column:1/-1;color:var(--txt3);padding:30px 6px;text-align:center}
  dialog#det{border:0;border-radius:14px;background:var(--panel);color:var(--txt);
             width:min(560px,94vw);padding:0}
  dialog#det::backdrop{background:rgba(0,0,0,.6)}
  .dwrap{padding:18px 20px 16px}
  .dtit{font-size:12.5px;font-weight:800;letter-spacing:.4px}
  .dtit.ok{color:var(--ok)} .dtit.desfase{color:var(--warn)} .dtit.incompleto{color:var(--bad)}
  .dcomp{font-size:20px;font-weight:700;margin-top:4px}
  .dart{color:var(--txt2);font-size:13px;margin-top:6px;white-space:pre-line}
  .dserie{font-size:12.5px;margin-top:8px;color:#d1d5db}
  .dserie.falta{color:var(--bad)} .dserie.sin{color:var(--txt3)}
  table.dt{width:100%;border-collapse:collapse;margin-top:14px;font-size:12.5px}
  table.dt td{padding:5px 6px;vertical-align:top;border-top:1px solid rgba(255,255,255,.06)}
  table.dt td.lv{width:74px;font-weight:800;white-space:nowrap}
  td.lv.n0{color:var(--ok)} td.lv.n1{color:var(--warn)} td.lv.n2{color:var(--bad)}
  table.dt td.tb{color:var(--txt2)}
  table.dt td.tb b{color:#fff;font-weight:700}
  .dclose{margin-top:14px;text-align:right;display:flex;justify-content:flex-end;gap:8px}
  .dclose button{background:var(--chipon);color:var(--txt2);border:0;border-radius:8px;
                 padding:8px 16px;font-weight:700;cursor:pointer}
  .dclose button.warn{background:var(--warnbar);color:#fff}
  .dclose button:disabled{opacity:.6;cursor:wait}
  .fix{margin-top:14px;border-top:1px solid rgba(255,255,255,.08);padding-top:12px;font-size:12.5px}
  .fix label{display:block;color:var(--txt3);font-size:11.5px;margin-bottom:4px}
  .fix input{width:100%;background:#0b1220;color:#fff;border:1px solid #475569;border-radius:8px;
             padding:8px 10px;font-size:14px;font-family:inherit;margin-top:4px}
  .fix .srow{margin-top:6px}
  .fix .srow span{display:block;color:var(--txt4);font-size:11px;margin-bottom:2px}
  .fix .ftit{font-weight:800;letter-spacing:.4px;font-size:12px;color:#93c5fd}
  .fix .ftit.ok{color:var(--ok)} .fix .ftit.bad{color:var(--bad)}
  .fix .paso{color:var(--txt2);margin-top:4px}
  .fix .ferr{color:#fca5a5;margin-top:6px}
  .chip[data-f="preparar"]{color:#fdba74}
  .chip[data-f="preparar"].on{color:var(--prep)}
  .card.prep .bar{background:var(--prepbar)}
  .chip[data-f="preparados"]{color:#d8b4fe}
  .chip[data-f="preparados"].on{color:var(--lila)}
  .card.prepok .bar{background:var(--lilabar)}
  .card .pmark.ok{color:var(--lila);border-color:var(--lilabar)}
  .dprep.ok{color:var(--lila)}
  .card .pmark{font-size:10.5px;font-weight:800;color:var(--prep);border:1px solid var(--prepbar);
               border-radius:999px;padding:1px 7px;white-space:nowrap}
  .dclose button.prep{background:#16a34a;color:#fff}
  .dclose button.prepq{background:var(--prepbar);color:#fff}
  .dprep{margin-top:10px;font-size:12px;color:var(--prep);font-weight:700}
  section.armar{padding:4px 16px 24px}
  section.armar h2{font-size:15px;text-transform:uppercase;letter-spacing:.5px;color:var(--prep);margin:10px 4px 10px;
                   border-top:1px solid #334155;padding-top:16px;display:flex;gap:10px;align-items:baseline}
  section.armar h2 .n{color:var(--txt3);font-size:12.5px;font-weight:700;text-transform:none;letter-spacing:0}
  table.arm{width:100%;border-collapse:collapse;background:var(--card);border-radius:12px;overflow:hidden;font-size:13px}
  table.arm th{background:#0b1220;color:var(--txt3);font-size:11px;text-transform:uppercase;text-align:left;padding:8px 10px}
  table.arm td{padding:8px 10px;border-top:1px solid rgba(255,255,255,.06);vertical-align:top}
  table.arm td.n{text-align:right;white-space:nowrap}
  table.arm tr.grp td{background:#172033;color:#fdba74;font-weight:800;border-left:4px solid var(--prepbar)}
  table.arm .quitar{background:transparent;color:#fca5a5;border:1px solid #7f1d1d;border-radius:8px;padding:3px 10px;
                    font-weight:700;font-size:11.5px;cursor:pointer}
  table.arm .quitar.listo{background:#16a34a;color:#fff;border-color:#16a34a}
  table.arm .sub2{color:var(--txt3);font-size:11.5px}
  .armvacio{color:var(--txt3);padding:16px 6px}
  @media (max-width:520px){
    main{grid-template-columns:1fr;padding:12px}
    .chip{flex:1 1 44%;min-width:0}
    .tick{margin-left:0;width:100%}
  }
</style>
<?php menu_sistema_tab_script(true); ?>
</head>
<body>
<header class="top">
  <div class="titlerow">
    <h1>Control remitos / stock</h1>
    <span class="fecha" id="fecha"><?= cr_h($fechaTxt) ?></span>
    <a class="back" href="menu_sistema.php">← Menú</a>
    <a class="back" href="control_movimientos.php">Buscar movimientos</a>
    <span class="tick" id="tick">leyendo…</span>
  </div>
  <div class="err" id="err"></div>
  <div class="chips">
    <button class="chip on" data-f="todos">Todos<span class="n" id="c-todos">0</span></button>
    <button class="chip" data-f="completos">Completos<span class="n" id="c-completos">0</span></button>
    <button class="chip" data-f="desfase">Desfase<span class="n" id="c-desfase">0</span></button>
    <button class="chip" data-f="incompletos">Incompletos<span class="n" id="c-incompletos">0</span></button>
    <button class="chip" data-f="preparar">Preparar<span class="n" id="c-preparar">0</span></button>
    <button class="chip" data-f="preparados">Preparados<span class="n" id="c-preparados">0</span></button>
  </div>
  <div class="sub" id="sub">Mostrando todos</div>
</header>

<main id="board"></main>

<section class="armar" id="armar"></section>
<dialog id="det"><div class="dwrap" id="detBody"></div></dialog>

<script>
(function () {
  var filtro = 'todos';
  var items = [];
  var leyendo = false;
  var board = document.getElementById('board');
  var dlg = document.getElementById('det');
  var puedeArreglar = <?= $puedeArreglar ? 'true' : 'false' ?>;
  var TABLAS_SERIE = ['Serie en MovStock', 'StockPar de esta serie', 'AAPartidas'];
  var abiertoKey = null;
  var resultados = {};
  var puedePreparar = <?= $puedePreparar ? 'true' : 'false' ?>;
  var puedeQuitarPrep = <?= $puedeQuitarPrep ? 'true' : 'false' ?>;
  var txtQuitar = <?= $puedeMarcarPreparado ? "'Marcar preparado'" : "'Quitar'" ?>;
  var prep = {};
  var prepOk = {};

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];
    });
  }

  function num(v) {
    var n = Number(v || 0);
    var s = n.toFixed(4).replace(/0+$/, '').replace(/\.$/, '');
    return s === '' || s === '-' || s === '-0' ? '0' : s;
  }

  function estadoTxt(e) {
    return e === 'ok' ? 'OK' : (e === 'desfase' ? 'DESFASE' : 'INCOMPLETO');
  }

  function pkey(it) { return 'C|' + (it.comprobante || ''); }

  function renglonesDe(it) {
    return items.filter(function (x) { return x.comprobante === it.comprobante; }).map(function (x) {
      return { cod_art: x.cod_art, desc_art: x.desc_art, cantidad: x.cantidad, partida: x.partida, deposito: x.deposito };
    });
  }

  function visible(it) {
    if (filtro === 'todos') return true;
    if (filtro === 'preparar') return !!prep[pkey(it)];
    if (filtro === 'preparados') return !prep[pkey(it)] && !!prepOk[pkey(it)];
    if (filtro === 'completos') return it.estado === 'ok';
    if (filtro === 'desfase') return it.estado === 'desfase';
    return it.estado === 'incompleto';
  }

  function pintar() {
    var html = '';
    var vistos = 0;
    for (var i = 0; i < items.length; i++) {
      var it = items[i];
      if (!visible(it)) continue;
      vistos++;
      var st = (it.tipo === 'SST' || it.tipo === 'IST') ? ' st' : '';
      var art = it.cod_art ? (it.cod_art + '  ' + (it.desc_art || '')) : (it.desc_art || '');
      var serie, clsSerie;
      if (!it.partida || !String(it.partida).trim()) {
        if (it.requiere_serie) { serie = 'Falta la serie'; clsSerie = ' falta'; }
        else { serie = 'Sin serie'; clsSerie = ' sin'; }
      } else { serie = 'Serie  ' + it.partida; clsSerie = ''; }
      var meta = (it.cod_art ? 'cant ' + num(it.cantidad) + '   ' : '') +
                 (it.usuario || '') + '   ' + (it.hora || '');
      var marcado = !!prep[pkey(it)];
      var listo = !marcado && !!prepOk[pkey(it)];
      html += '<div class="card ' + it.estado + st + (marcado ? ' prep' : '') + (listo ? ' prepok' : '') + '" data-i="' + i + '">' +
              '<div class="bar"></div>' +
              '<div class="row1"><div class="tipo">' + esc(it.tipo_nombre || it.tipo) + '</div>' +
              (marcado ? '<span class="pmark">PREPARAR</span>' : '') +
              (listo ? '<span class="pmark ok">PREPARADO · ' + esc(prepOk[pkey(it)].preparado_por || '') + '</span>' : '') +
              '<div class="estado">' + estadoTxt(it.estado) + '</div></div>' +
              '<div class="comp">' + esc(it.comprobante) + '</div>' +
              '<div class="art">' + esc(art) + '</div>' +
              '<div class="serie' + clsSerie + '">' + esc(serie) + '</div>' +
              '<div class="meta">' + esc(meta) + '</div></div>';
    }
    if (!vistos) {
      html = '<div class="vacio">Sin movimientos para mostrar.</div>';
    }
    board.innerHTML = html;
    var nombre = filtro === 'completos' ? 'completos'
               : filtro === 'desfase' ? 'desfase'
               : filtro === 'incompletos' ? 'incompletos'
               : filtro === 'preparar' ? 'para preparar'
               : filtro === 'preparados' ? 'preparados' : 'todos';
    var remListos = {};
    items.forEach(function (x) { if (!prep[pkey(x)] && prepOk[pkey(x)]) remListos[pkey(x)] = 1; });
    document.getElementById('c-preparados').textContent = ' ' + claves(remListos).length;
    document.getElementById('sub').textContent =
      'Mostrando ' + nombre + '  ·  ' + vistos + ' renglón(es)';
    pintarArmar();
  }

  function claves(o) { return Object.keys(o); }

  function pintarArmar() {
    var ks = claves(prep).sort(function (a, b) {
      return String(prep[a].marcado_el).localeCompare(String(prep[b].marcado_el));
    });
    document.getElementById('c-preparar').textContent = ' ' + ks.length;
    var box = document.getElementById('armar');
    var h = '<h2>Para armar <span class="n">' + ks.length + ' remito(s)</span></h2>';
    if (!ks.length) {
      box.innerHTML = h + '<div class="armvacio">No hay nada marcado para preparar.' +
        (puedePreparar ? ' Abrí una tarjeta y apretá Preparar.' : '') + '</div>';
      return;
    }
    h += '<table class="arm"><thead><tr><th>Artículo</th><th class="n">Cant</th><th>Serie</th><th>Depósito</th></tr></thead><tbody>';
    ks.forEach(function (k) {
      var p = prep[k];
      h += '<tr class="grp"><td colspan="4"><div style="display:flex;gap:12px;align-items:center;flex-wrap:wrap">' +
           '<span>' + esc(p.comprobante || '(sin comprobante)') + '</span>' +
           (p.tipo ? '<span style="font-weight:600">' + esc(p.tipo) + '</span>' : '') +
           '<span class="sub2">mov. ' + esc(p.usuario_mov || '') + ' ' + esc((p.fecha_mov || '').slice(0, 16)) +
           '  ·  marcado ' + esc(p.marcado_por || '') + ' ' + esc((p.marcado_el || '').slice(0, 16)) + '</span>' +
           (puedeQuitarPrep ? '<button type="button" class="quitar' + (puedePreparar ? '' : ' listo') + '" style="margin-left:auto" data-k="' + esc(k) + '">' + txtQuitar + '</button>' : '') +
           '</div></td></tr>';
      (p.renglones || []).forEach(function (r) {
        h += '<tr><td><b>' + esc(r.cod_art || '') + '</b> <span class="sub2">' + esc(r.desc_art || '') + '</span></td>' +
             '<td class="n">' + (r.cod_art ? num(Math.abs(Number(r.cantidad || 0))) : '') + '</td>' +
             '<td>' + esc(r.partida || '') + '</td><td>' + esc(r.deposito || '') + '</td></tr>';
      });
    });
    box.innerHTML = h + '</tbody></table>';
  }

  function enviarPrep(accion, lista, btn) {
    if (btn) btn.disabled = true;
    return fetch('control_remitos.php?format=json&preparar=1', {
      method: 'POST', cache: 'no-store', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ accion: accion, items: lista })
    })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (btn) btn.disabled = false;
        if (!d || !d.ok) throw new Error(d && d.error ? d.error : 'sin respuesta');
        prep = d.preparar || {};
        prepOk = d.preparados || {};
        return d;
      })
      .catch(function (e) {
        if (btn) btn.disabled = false;
        document.getElementById('err').textContent = String(e.message || e);
        throw e;
      });
  }

  function contar(c) {
    document.getElementById('c-todos').textContent = ' ' + (c.todos || 0);
    document.getElementById('c-completos').textContent = ' ' + (c.completos || 0);
    document.getElementById('c-desfase').textContent = ' ' + (c.desfase || 0);
    document.getElementById('c-incompletos').textContent = ' ' + (c.incompletos || 0);
  }

  function abrir(it) {
    var tit = it.estado === 'ok' ? 'MOVIMIENTO OK'
            : it.estado === 'desfase' ? 'MOVIMIENTO OK  ·  DESFASE ARRASTRADO'
            : 'INCOMPLETO';
    var art = it.cod_art ? (esc(it.cod_art) + '\n' + esc(it.desc_art || '')) : esc(it.desc_art || '');
    var serie, clsSerie;
    if (it.requiere_serie && (!it.partida || !String(it.partida).trim())) {
      serie = 'Falta la serie (artículo con partida)'; clsSerie = ' falta';
    } else if (!it.partida || !String(it.partida).trim()) {
      serie = 'Sin serie'; clsSerie = ' sin';
    } else { serie = 'Serie  ' + it.partida; clsSerie = ''; }
    var filas = '';
    var tablas = it.tablas || [];
    for (var j = 0; j < tablas.length; j++) {
      var t = tablas[j];
      var et = t.nivel === 0 ? 'OK' : (t.nivel === 1 ? 'DESFASE' : 'FALTA');
      filas += '<tr><td class="lv n' + t.nivel + '">' + et + '</td>' +
               '<td class="tb"><b>' + esc(t.tabla) + '</b>  ·  ' + esc(t.detalle) + '</td></tr>';
    }
    var extra = '';
    if (it.cms_id) extra += 'cms_ID ' + it.cms_id + '   ';
    if (it.deposito) extra += 'dep ' + esc(it.deposito) + '   ';
    if (it.cod_art) extra += 'cant ' + num(it.cantidad) + '   ';
    extra += esc(it.usuario || '') + '   ' + esc(it.fecha || '');
    document.getElementById('detBody').innerHTML =
      '<div class="dtit ' + it.estado + '">' + tit + '</div>' +
      '<div class="dcomp">' + esc(it.comprobante) + '</div>' +
      '<div class="dart">' + art + '</div>' +
      '<div class="dserie' + clsSerie + '">' + esc(serie) + '</div>' +
      '<table class="dt">' + filas + '</table>' +
      '<div class="meta" style="color:#9ca3af;font-size:11.5px;margin-top:10px">' + extra + '</div>' +
      fixHtml(it) +
      (prep[pkey(it)] ? '<div class="dprep">Remito para preparar · marcado por ' + esc(prep[pkey(it)].marcado_por) + ' ' +
        esc((prep[pkey(it)].marcado_el || '').slice(0, 16)) + '</div>' : '') +
      (!prep[pkey(it)] && prepOk[pkey(it)] ? '<div class="dprep ok">Remito preparado por ' + esc(prepOk[pkey(it)].preparado_por) + ' ' +
        esc((prepOk[pkey(it)].preparado_el || '').slice(0, 16)) + '</div>' : '') +
      '<div class="dclose">' +
        (it.comprobante && prep[pkey(it)] && puedeQuitarPrep
          ? '<button type="button" class="' + (puedePreparar ? 'prepq' : 'prep') + '" id="detPrep">' +
            (puedePreparar ? 'Quitar remito de preparar' : 'Marcar preparado') + '</button>'
          : '') +
        (it.comprobante && !prep[pkey(it)] && puedePreparar
          ? '<button type="button" class="prep" id="detPrep">Preparar remito</button>' : '') +
        (arreglable(it) ? '<button type="button" class="warn" id="detFix">Arreglar</button>' : '') +
        '<button type="button" id="detCerrar">Cerrar</button></div>';
    abiertoKey = it.key;
    document.getElementById('detCerrar').onclick = function () { dlg.close(); };
    var bP = document.getElementById('detPrep');
    if (bP) {
      bP.onclick = function () {
        var k = pkey(it);
        var quitar = !!prep[k];
        if (quitar && !puedePreparar &&
            !confirm('¿Marcar ' + it.comprobante + ' como preparado? Sale de la lista "Para armar".')) return;
        var rem = { key: k, comprobante: it.comprobante, tipo_nombre: it.tipo_nombre || it.tipo, tipo: it.tipo, pto: it.pto, nro: it.nro,
                    usuario: it.usuario,
                    fecha: it.fecha, renglones: renglonesDe(it) };
        enviarPrep(quitar ? 'quitar' : 'agregar', [quitar ? k : rem], bP)
          .then(function () { pintar(); abrir(it); })
          .catch(function () {});
      };
    }
    var bF = document.getElementById('detFix');
    if (bF) {
      bF.onclick = function () { arreglar(it, bF); };
      if (faltaSerie(it)) cargarSeries(it);
    }
    if (!dlg.open) {
      if (typeof dlg.showModal === 'function') { dlg.showModal(); } else { dlg.setAttribute('open', 'open'); }
    }
  }

  function faltaSerie(it) {
    return !it.partida || !String(it.partida).trim();
  }

  function arreglable(it) {
    if (!puedeArreglar || !it.mst_id || !it.requiere_serie) return false;
    return (it.tablas || []).some(function (t) {
      return t.nivel !== 0 && TABLAS_SERIE.indexOf(t.tabla) >= 0;
    });
  }

  function unidadesFix(it) {
    var u = Math.round(Math.abs(Number(it.cantidad || 0)));
    return u > 0 ? u : 1;
  }

  function fixHtml(it) {
    var r = resultados[it.key];
    var html = '';
    if (arreglable(it) && faltaSerie(it)) {
      var u = unidadesFix(it);
      html += '<label>Serie' + (u > 1 ? 's' : '') + ' a grabar (' + u + ' unidad' + (u > 1 ? 'es' : '') +
              ' · sugeridas de StockPar, dep ' + esc(it.deposito) + ')</label>' +
              '<datalist id="fixSeries"></datalist>';
      for (var i = 0; i < u; i++) {
        html += '<div class="srow"><span>Serie ' + (i + 1) + ' de ' + u + '</span>' +
                '<input class="fixSerie" list="fixSeries" autocomplete="off" placeholder="escribí o elegí la serie"></div>';
      }
    }
    if (r) {
      html += '<div class="ftit ' + (r.ok ? 'ok' : 'bad') + '" style="margin-top:' + (html ? '10px' : '0') + '">' + esc(r.titulo) + '</div>' +
              (r.pasos || []).map(function (p) { return '<div class="paso">' + p + '</div>'; }).join('') +
              (r.error ? '<div class="ferr">' + esc(r.error) + '</div>' : '');
    }
    return html ? '<div class="fix" id="fixBox">' + html + '</div>' : '<div class="fix" id="fixBox" style="display:none"></div>';
  }

  function cargarSeries(it) {
    fetch('control_remitos.php?format=json&series=' + encodeURIComponent(it.mst_id), { cache: 'no-store', credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        var dl = document.getElementById('fixSeries');
        if (!dl || !d || !d.ok) return;
        dl.innerHTML = (d.series || []).map(function (s) {
          return '<option value="' + esc(s.partida) + '">stock ' + num(s.cant) + '</option>';
        }).join('');
      })
      .catch(function () {});
  }

  function seriesElegidas() {
    return Array.prototype.map.call(document.querySelectorAll('.fixSerie'), function (inp) {
      return inp.value.trim();
    }).filter(Boolean);
  }

  function pintarAvance(it, titulo, pasos, cls) {
    var box = document.getElementById('fixBox');
    if (!box) return;
    box.style.display = '';
    var vals = seriesElegidas();
    var keep = '';
    var lab = box.querySelector('label');
    var dl = box.querySelector('#fixSeries');
    if (lab) {
      keep = lab.outerHTML + (dl ? dl.outerHTML : '<datalist id="fixSeries"></datalist>');
      var u = unidadesFix(it);
      for (var i = 0; i < u; i++) {
        keep += '<div class="srow"><span>Serie ' + (i + 1) + ' de ' + u + '</span>' +
                '<input class="fixSerie" list="fixSeries" autocomplete="off" placeholder="escribí o elegí la serie" value="' + esc(vals[i] || '') + '"></div>';
      }
    }
    box.innerHTML = keep + '<div class="ftit ' + (cls || '') + '" style="margin-top:' + (keep ? '10px' : '0') + '">' + esc(titulo) + '</div>' +
      pasos.map(function (p) { return '<div class="paso">' + p + '</div>'; }).join('');
  }

  function arreglar(it, btn) {
    var u = unidadesFix(it);
    var series = seriesElegidas();
    var inps = document.querySelectorAll('.fixSerie');
    if (inps.length && series.length < u) {
      var vacio = Array.prototype.find.call(inps, function (inp) { return !inp.value.trim(); });
      if (vacio) vacio.focus();
      return;
    }
    var msg = 'Arreglar ' + it.comprobante + ' (' + it.cod_art + ')';
    if (series.length === 1) msg += ' con ' + series[0];
    else if (series.length > 1) msg += ' con ' + series.length + ' series';
    if (!confirm(msg + '?')) return;
    btn.disabled = true;
    pintarAvance(it, 'ARREGLANDO…', ['⏳ Validando series y grabando en MovStock / StockPar / AAPartidas']);
    var body = new URLSearchParams();
    series.forEach(function (s) { body.append('series[]', s); });
    if (series.length === 1) body.set('serie', series[0]);
    fetch('control_remitos.php?format=json&arreglar=' + encodeURIComponent(it.mst_id),
          { method: 'POST', body: body, cache: 'no-store', credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d || !d.ok) {
          btn.disabled = false;
          resultados[it.key] = { ok: false, titulo: 'NO SE ARREGLÓ', error: d && d.error ? d.error : 'sin respuesta' };
          pintarAvance(it, 'NO SE ARREGLÓ', ['<span style="color:#fca5a5">' + esc(resultados[it.key].error) + '</span>'], 'bad');
          return;
        }
        var pasos = (d.pasos || []).map(function (p) { return '✓ ' + esc(p); });
        if (!pasos.length) pasos = ['✓ ' + esc(d.mensaje || 'sin cambios')];
        resultados[it.key] = { ok: true, titulo: d.mensaje || 'ARREGLADO', pasos: pasos };
        pintarAvance(it, d.mensaje || 'ARREGLADO', pasos.concat(['⏳ Actualizando el tablero…']), 'ok');
        refrescar(true);
      })
      .catch(function (e) {
        btn.disabled = false;
        pintarAvance(it, 'ERROR', ['<span style="color:#fca5a5">' + esc(String(e)) + '</span>'], 'bad');
      });
  }

  document.getElementById('armar').addEventListener('click', function (ev) {
    var b = ev.target.closest ? ev.target.closest('.quitar') : null;
    if (!b) return;
    var k = b.getAttribute('data-k');
    var p = prep[k] || {};
    if (!confirm(puedePreparar ? '¿Quitar ' + (p.comprobante || '') + ' de "Para armar"?'
                               : '¿Marcar ' + (p.comprobante || '') + ' como preparado? Sale de la lista "Para armar".')) return;
    enviarPrep('quitar', [k], b).then(function () { pintar(); }).catch(function () {});
  });

  board.addEventListener('click', function (ev) {
    var c = ev.target.closest ? ev.target.closest('.card') : null;
    if (!c) return;
    var it = items[Number(c.getAttribute('data-i'))];
    if (it) abrir(it);
  });

  dlg.addEventListener('click', function (ev) {
    if (ev.target === dlg) dlg.close();
  });
  dlg.addEventListener('close', function () { abiertoKey = null; });

  var chips = document.querySelectorAll('.chip');
  for (var k = 0; k < chips.length; k++) {
    chips[k].addEventListener('click', function () {
      filtro = this.getAttribute('data-f');
      for (var x = 0; x < chips.length; x++) { chips[x].classList.remove('on'); }
      this.classList.add('on');
      pintar();
    });
  }

  function hhmmss() {
    var d = new Date();
    function p(n) { return (n < 10 ? '0' : '') + n; }
    return p(d.getHours()) + ':' + p(d.getMinutes()) + ':' + p(d.getSeconds());
  }

  function reabrir() {
    if (!dlg.open || !abiertoKey) return;
    for (var i = 0; i < items.length; i++) {
      if (items[i].key === abiertoKey) { abrir(items[i]); return; }
    }
  }

  function refrescar(forzar) {
    if (leyendo && !forzar) return;
    leyendo = true;
    document.getElementById('tick').textContent = 'leyendo…';
    fetch('control_remitos.php?format=json', { cache: 'no-store' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        leyendo = false;
        if (!d || !d.ok) {
          document.getElementById('err').textContent = (d && d.error) ? d.error : 'error leyendo la base';
          document.getElementById('tick').textContent = 'error  ' + hhmmss();
          return;
        }
        document.getElementById('err').textContent = d.st_ok === false
          ? 'Sin conexión a SERVICIOTECNICO: los chequeos de SST/IST pueden quedar incompletos.' : '';
        items = d.items || [];
        prep = d.preparar || {};
        prepOk = d.preparados || {};
        contar(d.counts || {});
        if (d.fecha_txt) document.getElementById('fecha').textContent = d.fecha_txt;
        pintar();
        if (forzar) reabrir();
        document.getElementById('tick').textContent = 'última lectura  ' + hhmmss();
      })
      .catch(function (e) {
        leyendo = false;
        document.getElementById('err').textContent = String(e);
        document.getElementById('tick').textContent = 'error  ' + hhmmss();
      });
  }

  refrescar();
  setInterval(refrescar, 15000);
})();
</script>
</body>
</html>
