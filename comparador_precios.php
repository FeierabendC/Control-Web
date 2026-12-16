<?php
/**
 * Comparador de precios: lista 005 de Barrios contra Electromisiones, Anyway y Cyberlink.
 * Solo lee SBDABSRL. Vínculos e historial en C:\wamp64\menu_cfg\comparador_precios.sqlite.
 */
date_default_timezone_set('America/Argentina/Buenos_Aires');

require_once __DIR__ . '/menu_sistema_auth.inc.php';
require_once __DIR__ . '/comparador_precios.inc.php';

$esJson = (isset($_GET['format']) && strtolower((string)$_GET['format']) === 'json') || isset($_GET['buscar_art']);
menu_sistema_require('comparador_precios', $esJson);
$usuario = (string)($_SESSION['menu_sistema_user'] ?? '');
// Las búsquedas en las tiendas tardan; sin esto cada pedido en paralelo esperaría al anterior.
session_write_close();

if ($esJson) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    set_time_limit(180);
    try {
        if (isset($_GET['buscar_art'])) {
            $payload = ['ok' => true, 'items' => cp_buscar_nuestros((string)$_GET['buscar_art'])];
        } elseif ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            cp_sincronizar($usuario);
            $payload = cp_payload();
        } else {
            $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
            $cod = trim((string)($in['cod'] ?? ''));
            $comp = (string)($in['comp'] ?? '');
            if ($comp !== '' && !isset(CP_COMPETIDORES[$comp])) {
                throw new InvalidArgumentException('Tienda no válida.');
            }
            $accion = (string)($in['accion'] ?? '');
            if ($cod === '' && $accion !== 'buscar') {
                throw new InvalidArgumentException('Falta el artículo.');
            }
            if (in_array($accion, ['sugerir', 'buscar', 'vincular'], true) && cp_es_auto($comp)) {
                throw new InvalidArgumentException(CP_COMPETIDORES[$comp]['nombre'] . ' se busca solo.');
            }
            switch ($accion) {
                case 'ml_buscar':
                    $n = cp_nuestros([$cod])[$cod] ?? null;
                    if (!$n) {
                        throw new InvalidArgumentException('El artículo no existe.');
                    }
                    if (array_key_exists('q', $in)) {
                        cp_ml_consulta($cod, (string)$in['q'], $usuario);
                    }
                    $payload = ['ok' => true] + cp_ml_actualizar($cod, $n['descr']) + cp_ml_detalle($cod);
                    break;
                case 'ml_detalle':
                    $payload = ['ok' => true] + cp_ml_detalle($cod);
                    break;
                case 'sugerir':
                    $n = cp_nuestros([$cod])[$cod] ?? null;
                    if (!$n) {
                        throw new InvalidArgumentException('El artículo no existe.');
                    }
                    $payload = ['ok' => true] + cp_sugerir($cod, $n['descr'], $comp);
                    break;
                case 'buscar':
                    $q = trim((string)($in['q'] ?? ''));
                    if (mb_strlen($q) < 2) {
                        throw new InvalidArgumentException('Escribí qué buscar.');
                    }
                    $n = $cod !== '' ? (cp_nuestros([$cod])[$cod] ?? null) : null;
                    $cand = cp_buscar_comp($comp, $q);
                    foreach ($cand as &$c) {
                        $c['puntaje'] = $n ? cp_puntaje($n['descr'], $c['titulo']) : null;
                    }
                    unset($c);
                    $payload = ['ok' => true, 'candidatos' => array_slice($cand, 0, 15), 'errores' => []];
                    break;
                case 'vincular':
                    $url = trim((string)($in['url'] ?? ''));
                    $base = CP_COMPETIDORES[$comp]['base'] ?? '';
                    if ($comp === '' || $url === '' || stripos(preg_replace('#^https?://(www\.)?#i', '', $url), preg_replace('#^https?://(www\.)?#i', '', $base)) !== 0) {
                        throw new InvalidArgumentException('El link tiene que ser de ' . (CP_COMPETIDORES[$comp]['nombre'] ?? 'la tienda') . '.');
                    }
                    $payload = ['ok' => true, 'info' => cp_vincular($cod, $comp, $url, (string)($in['ext_id'] ?? ''), (string)($in['titulo'] ?? ''), $usuario)];
                    break;
                case 'no_vende':
                    cp_no_vende($cod, $comp, $usuario);
                    $payload = ['ok' => true];
                    break;
                case 'desvincular':
                    cp_desvincular($cod, $comp);
                    $payload = ['ok' => true];
                    break;
                case 'actualizar':
                    $payload = ['ok' => true] + cp_actualizar($cod);
                    break;
                case 'agregar':
                    cp_agregar($cod, $usuario);
                    $payload = ['ok' => true];
                    break;
                case 'quitar':
                    cp_quitar($cod);
                    $payload = ['ok' => true];
                    break;
                case 'historial':
                    $payload = ['ok' => true, 'historial' => cp_historial($cod)];
                    break;
                default:
                    throw new InvalidArgumentException('Acción no válida.');
            }
        }
    } catch (InvalidArgumentException $e) {
        $payload = ['ok' => false, 'error' => $e->getMessage()];
    } catch (Throwable $e) {
        $payload = ['ok' => false, 'error' => 'Error: ' . $e->getMessage()];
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
<title>Comparador de precios</title>
<style>
  :root{
    --bg:#e8eef5; --ink:#16324a; --muted:#5b6f82; --card:#ffffff; --line:#d7e2ec;
    --accent:#0d74d1; --accent2:#0a5aa8; --ok:#0f7a3d; --due:#b42318; --gris:#64748b; --warn:#8a5a00;
  }
  *{box-sizing:border-box}
  body{margin:0;background:var(--bg);color:var(--ink);font-family:"Segoe UI",system-ui,sans-serif;font-size:14px;min-height:100vh}
  .stick{position:sticky;top:0;z-index:5;box-shadow:0 4px 16px rgba(5,40,90,.16)}
  header.top{background:linear-gradient(135deg,#0a5aa8,#0d74d1);color:#fff;padding:14px 20px}
  .titlerow{display:flex;align-items:baseline;gap:14px;flex-wrap:wrap}
  h1{margin:0;font-size:20px;letter-spacing:.3px}
  .sub{opacity:.85;font-size:12.5px}
  .back{display:inline-block;color:#0a4f96;font-size:.9rem;font-weight:700;text-decoration:none;border:1px solid #fff;
        border-radius:999px;padding:.4rem .9rem;background:#fff;line-height:1.2}
  .back:hover{background:#eef5fc}
  .barra{background:var(--card);border-bottom:1px solid var(--line);padding:12px 20px}
  .filtros{display:flex;gap:12px;flex-wrap:wrap;align-items:flex-end}
  .grp{display:flex;flex-direction:column;gap:4px}
  .grp > span{color:var(--muted);font-size:11px;font-weight:700;text-transform:uppercase}
  input.txt,select.txt{background:#fff;border:1px solid var(--line);border-radius:10px;padding:7px 10px;font:inherit;width:220px}
  .btn{background:var(--accent);color:#fff;border:0;border-radius:10px;padding:8px 14px;font-weight:600;cursor:pointer;font-size:13px}
  .btn:hover{filter:brightness(1.06)}
  .btn:disabled{opacity:.55;cursor:wait}
  .btn.sec2{background:#fff;color:var(--accent2);border:1px solid var(--line)}
  .btn.verde{background:var(--ok)}
  .btn.mini{padding:3px 9px;font-size:11.5px;border-radius:8px}
  .err{background:#f8e8e4;color:var(--due);border:1px solid #e5c3bb;padding:.6rem .9rem;border-radius:10px;margin-top:10px;font-size:13px}
  .err:empty{display:none}
  .prog{color:var(--accent2);font-weight:600;font-size:12.5px;margin-top:8px}
  .prog:empty{display:none}
  main{padding:16px 20px;max-width:2200px;margin:0 auto}
  .progBox{margin-top:10px}
  .progTxt{display:flex;justify-content:space-between;align-items:center;gap:10px;font-size:12.5px;font-weight:600;color:var(--accent2);margin-bottom:5px}
  .progTxt .btn{padding:3px 10px;font-size:11.5px}
  .progBar{height:12px;border-radius:999px;background:#e2e8f0;overflow:hidden}
  .progBar i{display:block;height:100%;width:0;background:linear-gradient(90deg,#0d74d1,#38bdf8);transition:width .3s}
  .lista-rubros{max-height:440px;overflow:auto}
  .masFilas{display:block;margin:10px auto 0}
  .cards{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:12px}
  .card{background:var(--card);border:2px solid var(--line);border-radius:14px;padding:10px 14px;min-width:150px;cursor:pointer;flex:1}
  .card.on{border-color:var(--accent)}
  .card b{display:block;font-size:22px}
  .card span{color:var(--muted);font-size:12px}
  .c-barato b{color:var(--ok)} .c-parecido b{color:var(--gris)} .c-caro b{color:var(--due)} .c-sin b{color:var(--warn)} .c-confirmar b{color:#6b3fa0}
  .resumen{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:12px}
  .rcomp{background:var(--card);border:1px solid var(--line);border-radius:12px;padding:8px 12px;font-size:12.5px;flex:1;min-width:230px}
  .rcomp b{font-size:13.5px}
  .rcomp .nota{color:var(--muted);font-size:11.5px}
  table{width:100%;border-collapse:collapse;background:var(--card);border:1px solid var(--line);border-radius:14px;overflow:hidden}
  th{background:#f3f8fd;color:var(--muted);font-size:11px;text-transform:uppercase;text-align:left;padding:8px;border-bottom:1px solid var(--line);white-space:nowrap}
  td{padding:7px 8px;border-bottom:1px solid var(--line);font-size:12.5px;vertical-align:top}
  tr:last-child td{border-bottom:0}
  td.n{text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap}
  .art{cursor:pointer}
  .art:hover .descr{text-decoration:underline}
  .cod{color:var(--muted);font-size:11px}
  .precio{font-weight:700;font-variant-numeric:tabular-nums;white-space:nowrap}
  .precio a{color:inherit;text-decoration:none}
  .precio a:hover{text-decoration:underline}
  .dif{font-size:11.5px;font-weight:700;white-space:nowrap}
  .d-barato{color:var(--ok)} .d-parecido{color:var(--gris)} .d-caro{color:var(--due)}
  .chico{color:var(--muted);font-size:11px}
  .malo{color:var(--due);font-size:11px}
  .sugc{background:#f6f0fd;border:1px dashed #c4a6ea;border-radius:8px;padding:4px 6px;font-size:11.5px}
  .sugc .t{display:block;max-width:320px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;color:#4c1d95;text-decoration:underline dotted}
  .sugc .t:hover{text-decoration:underline}
  .sugc a.lnk{font-size:11.5px}
  .lnk{background:none;border:0;color:var(--accent2);cursor:pointer;font:inherit;font-size:11.5px;padding:0;text-decoration:underline}
  .badge{display:inline-block;border-radius:999px;padding:2px 9px;font-size:11px;font-weight:700;white-space:nowrap}
  .b-barato{background:#ddf3e4;color:var(--ok)} .b-parecido{background:#eef1f5;color:var(--gris)} .b-caro{background:#f8e0dc;color:var(--due)} .b-sin{background:#fff1d6;color:var(--warn)}
  .vacio{text-align:center;color:var(--muted);padding:18px 12px;background:var(--card);border:1px dashed var(--line);border-radius:14px}
  .cargando{display:flex;align-items:center;justify-content:center;gap:12px;color:var(--accent2);font-weight:600;padding:40px}
  .spin{width:22px;height:22px;border:3px solid #d9ecfb;border-top-color:var(--accent);border-radius:50%;animation:gira .8s linear infinite}
  @keyframes gira{to{transform:rotate(360deg)}}
  dialog{border:0;border-radius:16px;padding:0;width:min(860px,95vw);box-shadow:0 20px 60px rgba(5,40,90,.35)}
  dialog::backdrop{background:rgba(10,30,60,.45)}
  .dhead{background:linear-gradient(135deg,#0a5aa8,#0d74d1);color:#fff;padding:12px 16px;display:flex;justify-content:space-between;gap:10px;align-items:flex-start}
  .dhead h2{margin:0;font-size:16px}
  .dhead .x{background:none;border:0;color:#fff;font-size:22px;cursor:pointer;line-height:1}
  .dbody{padding:14px 16px;max-height:70vh;overflow:auto}
  .dfila{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-bottom:10px}
  .cand{display:flex;gap:10px;align-items:center;border:1px solid var(--line);border-radius:10px;padding:8px 10px;margin-bottom:6px}
  .cand .t{flex:1}
  .cand .p{font-weight:700;white-space:nowrap}
  .pt{display:inline-block;min-width:44px;text-align:center;border-radius:6px;font-size:11px;font-weight:700;padding:1px 4px}
  .pt-a{background:#ddf3e4;color:var(--ok)} .pt-m{background:#fff1d6;color:var(--warn)} .pt-b{background:#eef1f5;color:var(--gris)}
  .ranks{display:flex;gap:12px;flex-wrap:wrap;margin-bottom:14px}
  .rank{flex:1;min-width:440px;background:var(--card);border:1px solid var(--line);border-radius:14px;padding:10px 12px}
  .rtit{font-weight:800;font-size:14px;margin-bottom:2px}
  .rtab{border:0;border-radius:0}
  .rtab td,.rtab th{padding:5px 6px;font-size:12px}
  .rtab tr.art:hover{background:#f3f8fd}
  /* Dashboard */
  .kpis{display:grid;grid-template-columns:repeat(5,minmax(150px,1fr));gap:12px;margin-bottom:10px}
  .kpi{border-radius:16px;padding:14px 16px;cursor:pointer;color:#fff;box-shadow:0 6px 18px rgba(5,40,90,.12);transition:transform .08s}
  .kpi:hover{transform:translateY(-2px)}
  .kpi b{display:block;font-size:34px;line-height:1.1}
  .kpi span{font-size:13px;font-weight:600;opacity:.95}
  .kpi small{display:block;font-size:11.5px;opacity:.85;margin-top:2px}
  .k-barato{background:linear-gradient(135deg,#0f7a3d,#16a34a)}
  .k-parecido{background:linear-gradient(135deg,#475569,#64748b)}
  .k-caro{background:linear-gradient(135deg,#b42318,#dc2626)}
  .k-sin{background:linear-gradient(135deg,#a16207,#d97706)}
  .k-prom{background:#fff;color:var(--ink);cursor:default;border:2px solid var(--line)}
  .k-prom:hover{transform:none}
  .barra3{display:flex;height:12px;border-radius:999px;overflow:hidden;background:#e2e8f0}
  .barra3 i{display:block;height:100%}
  .barra3 .g{background:#16a34a} .barra3 .p{background:#94a3b8} .barra3 .r{background:#dc2626}
  .barra3 .s{background:repeating-linear-gradient(45deg,#e2e8f0 0 5px,#f1f5f9 5px 10px)}
  .cargaMl{background:#eff6ff;border:1px solid #bfdbfe;color:#1e3a8a;border-radius:12px;padding:9px 14px;margin-bottom:14px;font-size:13px}
  .cargaMl .progBar{margin-top:6px;height:8px}
  .barra3.grande{height:16px;margin-bottom:14px}
  .aviso{display:flex;align-items:center;gap:10px;background:#f3e8ff;border:1px solid #d8b4fe;color:#6b21a8;border-radius:12px;padding:9px 14px;margin-bottom:14px;cursor:pointer;font-weight:600}
  .aviso:hover{background:#ede0fd}
  .paneles{display:grid;grid-template-columns:1.3fr 1fr;gap:14px;margin-bottom:14px}
  .panel{background:var(--card);border:1px solid var(--line);border-radius:16px;padding:12px 14px}
  .panel h3{margin:0 0 8px;font-size:14px;display:flex;justify-content:space-between;align-items:baseline}
  .panel h3 small{font-weight:400;color:var(--muted);font-size:11.5px}
  .prow{display:grid;grid-template-columns:minmax(120px,1.2fr) 90px minmax(90px,2fr) 70px;gap:10px;align-items:center;padding:6px 6px;border-radius:8px;cursor:pointer;font-size:12.5px}
  .prow:hover{background:#f3f8fd}
  .prow .nom{font-weight:600;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
  .prow .num{color:var(--muted);text-align:right;font-size:11.5px}
  .prow .avg{text-align:right;font-weight:800}
  .dot{display:inline-block;width:10px;height:10px;border-radius:50%;margin-right:6px;vertical-align:0}
  .t-em{background:#2563eb} .t-aw{background:#ea580c} .t-cy{background:#0d9488} .t-ml{background:#eab308}
  th.th-em{border-top:4px solid #2563eb} th.th-aw{border-top:4px solid #ea580c} th.th-cy{border-top:4px solid #0d9488} th.th-ml{border-top:4px solid #eab308}
  .rk{border-radius:16px;overflow:hidden;background:var(--card);border:1px solid var(--line)}
  .rk .rkh{padding:10px 14px;color:#fff;font-weight:800}
  .rk .rkh small{display:block;font-weight:400;opacity:.9;font-size:11.5px}
  .rk.bueno .rkh{background:linear-gradient(135deg,#0f7a3d,#16a34a)}
  .rk.malo2 .rkh{background:linear-gradient(135deg,#b42318,#dc2626)}
  .rki{display:grid;grid-template-columns:22px 1fr auto;gap:8px;align-items:center;padding:7px 14px;border-top:1px solid var(--line);cursor:pointer;font-size:12.5px}
  .rki:hover{background:#f3f8fd}
  .rki .pos{color:var(--muted);font-weight:700}
  .rki .nm{overflow:hidden}
  .rki .nm div:first-child{white-space:nowrap;overflow:hidden;text-overflow:ellipsis;font-weight:600}
  .pill{display:inline-block;border-radius:999px;padding:3px 10px;font-weight:800;font-size:12px;white-space:nowrap}
  .pill.barato{background:#dcfce7;color:#166534} .pill.parecido{background:#e2e8f0;color:#334155} .pill.caro{background:#fee2e2;color:#991b1b}
  .verTodo{display:block;width:100%;margin-top:4px}
  .filtroActivo{display:inline-flex;gap:8px;align-items:center;background:#dbeafe;color:#1e3a8a;border-radius:999px;padding:4px 12px;font-size:12.5px;font-weight:600;margin:0 0 12px}
  .filtroActivo button{background:none;border:0;color:#1e3a8a;cursor:pointer;font-size:15px;line-height:1}
  .dethead{display:flex;gap:12px;align-items:center;flex-wrap:wrap;margin-bottom:12px}
  .dethead h2{margin:0;font-size:17px}
  .chips{display:flex;gap:6px;flex-wrap:wrap;margin-bottom:12px}
  .chip{border:2px solid transparent;border-radius:999px;padding:5px 12px;font-size:12.5px;font-weight:700;cursor:pointer;background:#fff;color:var(--ink)}
  .chip.on{border-color:var(--ink)}
  .chip.barato{background:#dcfce7;color:#166534} .chip.parecido{background:#e2e8f0;color:#334155} .chip.caro{background:#fee2e2;color:#991b1b}
  .chip.sin{background:#fef3c7;color:#92400e} .chip.confirmar{background:#f3e8ff;color:#6b21a8}
  tr.f-barato td:first-child{box-shadow:inset 4px 0 #16a34a} tr.f-caro td:first-child{box-shadow:inset 4px 0 #dc2626} tr.f-parecido td:first-child{box-shadow:inset 4px 0 #94a3b8}
  .herr{margin-left:auto;display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end}
  .herr .btn{padding:6px 11px;font-size:12px}
  @media (max-width:1100px){.kpis{grid-template-columns:repeat(2,1fr)} .paneles{grid-template-columns:1fr}}
  .hlist{width:100%}
  .hlist td,.hlist th{font-size:12px}
</style>
</head>
<body>
<div class="stick">
<header class="top">
  <div class="titlerow">
    <a class="back" href="menu_sistema.php">← Menú</a>
    <h1>Comparador de precios</h1>
    <span class="sub" id="sub">Lista <?= CP_LISTA ?> contra la competencia · ±<?= (int)CP_MARGEN ?>% se toma como parecido</span>
  </div>
</header>
<div class="barra">
  <div class="filtros">
    <div class="grp"><span>Rubro</span><select id="fRubro" class="txt" style="width:190px"><option value="">Todos</option></select></div>
    <div class="grp"><span>Subrubro</span><select id="fSub" class="txt" style="width:190px"><option value="">Todos</option></select></div>
    <div class="grp"><span>Comparar contra</span><select id="fComp" class="txt" style="width:170px"><option value="">la más barata</option></select></div>
    <div class="grp"><span>Buscar artículo</span><input type="search" id="fTxt" class="txt" style="width:190px" placeholder="código o descripción" autocomplete="off"></div>
    <div class="herr">
      <button class="btn sec2" id="btnActualizar" title="Vuelve a leer los precios de todas las tiendas">Actualizar precios</button>
      <button class="btn sec2" id="btnBuscar" title="Busca en las tiendas los artículos que todavía no tienen vínculo">Buscar coincidencias</button>
      <button class="btn sec2" id="btnAgregar">+ Agregar artículo</button>
    </div>
  </div>
  <div class="prog" id="prog"></div>
  <div class="progBox" id="progBox" hidden>
    <div class="progTxt"><span id="progTxt"></span><button class="btn sec2" id="btnCortar" type="button">Detener</button></div>
    <div class="progBar"><i id="progFill"></i></div>
  </div>
  <div class="err" id="err"></div>
</div>
</div>
<main id="board"><div class="cargando"><div class="spin"></div>Cargando…</div></main>

<dialog id="dlg">
  <div class="dhead"><div><h2 id="dTit"></h2><div class="sub" id="dSub"></div></div><button class="x" data-cerrar>×</button></div>
  <div class="dbody" id="dBody"></div>
</dialog>

<script>
(function () {
  var URL_JSON = 'comparador_precios.php?format=json';
  var board = document.getElementById('board'), errEl = document.getElementById('err'), progEl = document.getElementById('prog');
  var dlg = document.getElementById('dlg'), dBody = document.getElementById('dBody');
  var datos = null, filtro = 'todos', vista = 'dash', ocupado = false;
  var TXT = { barato: 'Estamos más baratos', parecido: 'Parecido', caro: 'Estamos más caros', sin: 'Sin datos' };

  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
  function plata(v) { return v == null ? '—' : '$ ' + Number(v).toLocaleString('es-AR', { maximumFractionDigits: 0 }); }
  function fAr(s) { return s ? s.slice(8, 10) + '/' + s.slice(5, 7) + '/' + s.slice(0, 4) + (s.length > 10 ? ' ' + s.slice(11, 16) : '') : '—'; }
  function pct(d) { return d == null ? '' : (d > 0 ? '+' : '') + d.toLocaleString('es-AR', { maximumFractionDigits: 1 }) + '%'; }
  function compNombre(id) { for (var i = 0; i < datos.competidores.length; i++) if (datos.competidores[i].id === id) return datos.competidores[i].nombre; return id; }
  function ptClase(p) { return p >= 0.99 ? 'pt-a' : (p >= 0.6 ? 'pt-m' : 'pt-b'); }
  function ptTxt(p) { return p == null ? '' : '<span class="pt ' + ptClase(p) + '" title="Cuánto del artículo nuestro aparece en el título">' + Math.round(p * 100) + '%</span>'; }

  function post(body) {
    return fetch(URL_JSON, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body), credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (j) { if (!j.ok) throw new Error(j.error || 'Error'); return j; });
  }

  function cargar() {
    return fetch(URL_JSON, { credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) { return r.json(); })
      .then(function (j) {
        if (!j.ok) throw new Error(j.error || 'Error');
        datos = j;
        armarSelect();
        pintar();
        programarRefresco();
      })
      ["catch"](function (e) { errEl.textContent = e.message; if (!datos) board.innerHTML = ''; });
  }

  function armarSelect() {
    var sel = document.getElementById('fComp');
    if (sel.options.length === 1) {
      datos.competidores.forEach(function (c) { var o = document.createElement('option'); o.value = c.id; o.textContent = c.nombre; sel.appendChild(o); });
    }
    armarRubros();
  }

  function opciones(sel, valores) {
    var actual = sel.value;
    sel.innerHTML = '<option value="">Todos</option>' + valores.map(function (v) { return '<option>' + esc(v) + '</option>'; }).join('');
    sel.value = valores.indexOf(actual) >= 0 ? actual : '';
  }
  function armarRubros() {
    var rub = {}, sub = {}, r = document.getElementById('fRubro').value;
    datos.filas.forEach(function (f) { rub[f.rubro] = 1; if (!r || f.rubro === r) sub[f.subrubro] = 1; });
    opciones(document.getElementById('fRubro'), Object.keys(rub).sort());
    opciones(document.getElementById('fSub'), Object.keys(sub).sort());
  }

  /** Estado y diferencia de la fila según el selector "Comparar contra". */
  function evaluar(f) {
    var c = document.getElementById('fComp').value;
    if (!c) return { estado: f.estado, dif: f.dif, comp: f.mejor ? f.mejor.comp : null, precio: f.mejor ? f.mejor.precio : null };
    var x = f.comp[c];
    return x && x.estado === 'ok' && x.precio ? { estado: x.comp_estado, dif: x.dif, comp: c, precio: x.precio } : { estado: null, dif: null, comp: null, precio: null };
  }
  function porConfirmar(f) {
    for (var k in f.comp) if (f.comp[k].estado === 'sin' && f.comp[k].sug) return true;
    return false;
  }
  function coincideTxt(f) {
    var q = document.getElementById('fTxt').value.trim().toLowerCase(), r = document.getElementById('fRubro').value, s = document.getElementById('fSub').value;
    return (!q || (f.cod + ' ' + f.descr).toLowerCase().indexOf(q) >= 0) && (!r || f.rubro === r) && (!s || f.subrubro === s);
  }

  /** Conteo barato / parecido / caro / sin y diferencia promedio de un grupo de filas. */
  function resumir(filas, ev) {
    var r = { barato: 0, parecido: 0, caro: 0, sin: 0, n: 0, suma: 0, total: filas.length };
    filas.forEach(function (f) { var e = ev(f); if (e.estado) { r[e.estado]++; r.n++; r.suma += e.dif; } else r.sin++; });
    r.prom = r.n ? Math.round(r.suma / r.n * 10) / 10 : null;
    return r;
  }
  /** Barra sobre el total del grupo: verde / gris / rojo lo comparado y rayado lo que falta comparar. */
  function barra3(r, grande) {
    var tot = r.total || 1, w = function (x) { return (x / tot * 100).toFixed(2) + '%'; };
    return '<div class="barra3' + (grande ? ' grande' : '') + '" title="' + r.barato + ' más baratos · ' + r.parecido + ' parecidos · ' + r.caro + ' más caros · ' + r.sin + ' sin comparar">' +
      '<i class="g" style="width:' + w(r.barato) + '"></i><i class="p" style="width:' + w(r.parecido) + '"></i><i class="r" style="width:' + w(r.caro) + '"></i>' +
      '<i class="s" style="width:' + w(r.sin) + '"></i></div>';
  }
  function cargaEnCurso() {
    var m = datos && datos.ml_hoy;
    return !!(m && m.revisados < datos.filas.length && m.ultimo && (new Date(m.ahora.replace(' ', 'T')) - new Date(m.ultimo.replace(' ', 'T'))) < 5 * 60000);
  }
  // Mientras corre la carga del servidor, la pantalla se refresca sola cada minuto (salvo que haya un proceso o una ventana abierta).
  var timerRefresco = null;
  function programarRefresco() {
    clearTimeout(timerRefresco);
    if (!cargaEnCurso()) return;
    timerRefresco = setTimeout(function () {
      if (ocupado || dlg.open) programarRefresco(); else cargar();
    }, 60000);
  }
  function avisoCarga() {
    var m = datos.ml_hoy, tot = datos.filas.length;
    if (!m || m.revisados >= tot) return '';
    var enCurso = cargaEnCurso();
    var pct = Math.round(m.revisados / tot * 100);
    return '<div class="cargaMl"><div>' + (enCurso
      ? '⏳ Cargando MercadoLibre: <b>' + m.revisados + ' de ' + tot + '</b> artículos revisados hoy (' + pct + '%). Corre en el servidor: podés cerrar esta página y termina igual. Esta pantalla se refresca sola cada minuto.'
      : 'MercadoLibre revisado hoy en ' + m.revisados + ' de ' + tot + ' artículos. El resto se completa en la pasada diaria de las 5:30 o con "Actualizar precios".') +
      '</div><div class="progBar"><i style="width:' + pct + '%"></i></div></div>';
  }
  function estadoDe(d) { return d == null ? 'parecido' : (d > datos.margen ? 'caro' : (d < -datos.margen ? 'barato' : 'parecido')); }
  function filtrosTxt() {
    var p = [], r = document.getElementById('fRubro').value, s = document.getElementById('fSub').value, c = document.getElementById('fComp').value, q = document.getElementById('fTxt').value.trim();
    if (r) p.push(r); if (s) p.push(s); if (c) p.push('contra ' + compNombre(c)); if (q) p.push('"' + q + '"');
    return p.length ? '<div class="filtroActivo">Viendo: ' + esc(p.join(' › ')) + ' <button data-limpiar title="Quitar filtros">×</button></div>' : '';
  }

  var mostrar = 100;
  function pintar() {
    var filas = datos.filas.filter(coincideTxt), hayFiltro = filas.length < datos.filas.length;
    board.innerHTML = vista === 'dash' ? dashboard(filas) : detalle(filas);
    if (!ocupado) {
      document.getElementById('btnActualizar').textContent = 'Actualizar precios (' + filas.length + (hayFiltro ? ' filtrados' : '') + ')';
      document.getElementById('btnBuscar').textContent = 'Buscar coincidencias (' + filas.length + (hayFiltro ? ' filtrados' : '') + ')';
    }
  }

  function dashboard(filas) {
    var r = resumir(filas, evaluar), conf = filas.filter(porConfirmar).length;
    var pc = function (x) { return r.n ? Math.round(x / r.n * 100) + '% de lo comparado' : ''; };
    var h = avisoCarga() + filtrosTxt() + '<div class="kpis">' +
      '<div class="kpi k-barato" data-ir="barato"><b>' + r.barato + '</b><span>Estamos más baratos</span><small>' + pc(r.barato) + '</small></div>' +
      '<div class="kpi k-parecido" data-ir="parecido"><b>' + r.parecido + '</b><span>Parecido (±' + datos.margen + '%)</span><small>' + pc(r.parecido) + '</small></div>' +
      '<div class="kpi k-caro" data-ir="caro"><b>' + r.caro + '</b><span>Estamos más caros</span><small>' + pc(r.caro) + '</small></div>' +
      '<div class="kpi k-sin" data-ir="sin"><b>' + r.sin + '</b><span>Sin comparar</span><small>de ' + r.total + ' artículos</small></div>' +
      '<div class="kpi k-prom"><b class="d-' + estadoDe(r.prom) + '">' + (r.prom == null ? '—' : pct(r.prom)) + '</b><span>Diferencia promedio</span><small>positivo = estamos más caros</small></div>' +
      '</div>' + barra3(r, true);
    if (conf) h += '<div class="aviso" data-ir="confirmar">🔎 ' + conf + ' artículo' + (conf === 1 ? '' : 's') + ' con sugerencias para confirmar en Electromisiones / Anyway / Cyberlink — tocá para revisarlas</div>';

    // Por rubro (o por subrubro si ya hay rubro elegido)
    var rubroSel = document.getElementById('fRubro').value, campo = rubroSel ? 'subrubro' : 'rubro', grupos = {};
    filas.forEach(function (f) { (grupos[f[campo]] = grupos[f[campo]] || []).push(f); });
    var gl = Object.keys(grupos).map(function (k) { return { k: k, r: resumir(grupos[k], evaluar) }; })
      .sort(function (a, b) { return (b.r.prom == null ? -999 : b.r.prom) - (a.r.prom == null ? -999 : a.r.prom); });
    h += '<div class="paneles"><div class="panel"><h3>Por ' + campo + '<small>tocá uno para filtrar · ordenado de más caros a más baratos</small></h3><div class="lista-rubros">' +
      gl.map(function (g) {
        return '<div class="prow" data-' + campo + '="' + esc(g.k) + '"><span class="nom">' + esc(g.k) + '</span><span class="num" title="comparados / artículos">' + g.r.n + ' de ' + g.r.total + '</span>' + barra3(g.r) +
          '<span class="avg d-' + estadoDe(g.r.prom) + '">' + (g.r.prom == null ? '—' : pct(g.r.prom)) + '</span></div>';
      }).join('') + '</div></div>';

    // Por tienda
    h += '<div class="panel"><h3>Por tienda<small>tocá una para comparar solo contra esa</small></h3>' +
      datos.competidores.map(function (c) {
        var rc = resumir(filas, function (f) { var x = f.comp[c.id]; return x.estado === 'ok' && x.comp_estado ? { estado: x.comp_estado, dif: x.dif } : { estado: null }; });
        return '<div class="prow" data-tienda="' + c.id + '" title="' + esc(c.nota) + '"><span class="nom"><span class="dot t-' + c.id + '"></span>' + esc(c.nombre) + '</span>' +
          '<span class="num" title="artículos comparados con esta tienda">' + rc.n + ' de ' + rc.total + '</span>' + barra3(rc) + '<span class="avg d-' + estadoDe(rc.prom) + '">' + (rc.prom == null ? '—' : pct(rc.prom)) + '</span></div>';
      }).join('') +
      '<p class="chico" style="margin:8px 6px 0">Número = artículos comparados. Verde: estamos más baratos · gris: parecido · rojo: más caros.</p></div></div>';

    h += ranking(filas);
    h += '<button class="btn sec2 verTodo" data-ir="todos">Ver listado completo (' + filas.length + ' artículos) →</button>';
    h += pie();
    return h;
  }

  function detalle(filas) {
    var cuenta = { todos: filas.length, barato: 0, parecido: 0, caro: 0, sin: 0, confirmar: 0 };
    filas.forEach(function (f) { var e = evaluar(f).estado; cuenta[e || 'sin']++; if (porConfirmar(f)) cuenta.confirmar++; });
    var vis = filas.filter(function (f) {
      if (filtro === 'todos') return true;
      if (filtro === 'confirmar') return porConfirmar(f);
      return (evaluar(f).estado || 'sin') === filtro;
    });
    var nombres = { todos: 'Todos', barato: 'Más baratos', parecido: 'Parecidos', caro: 'Más caros', sin: 'Sin comparar', confirmar: 'Por confirmar' };
    var h = '<div class="dethead"><button class="btn sec2" data-volver>← Resumen</button><h2>' + nombres[filtro] + ' · ' + vis.length + ' artículos</h2></div>' + filtrosTxt() +
      '<div class="chips">' + ['todos', 'barato', 'parecido', 'caro', 'sin', 'confirmar'].map(function (k) {
        return '<span class="chip ' + k + (filtro === k ? ' on' : '') + '" data-chip="' + k + '">' + nombres[k] + ' (' + cuenta[k] + ')</span>';
      }).join('') + '</div>';
    if (!vis.length) return h + '<div class="vacio">No hay artículos en este filtro.</div>';
    vis.sort(function (a, b) { var x = evaluar(a).dif, y = evaluar(b).dif; return (y == null ? -999 : y) - (x == null ? -999 : x); });
    h += '<table><thead><tr><th>Artículo</th><th style="text-align:right">Nuestro (005)</th>' +
      datos.competidores.map(function (c) { return '<th class="th-' + c.id + '">' + esc(c.nombre) + '</th>'; }).join('') + '</tr></thead><tbody>';
    var resto = vis.length - mostrar;
    vis.slice(0, mostrar).forEach(function (f) {
      var ev = evaluar(f);
      h += '<tr class="f-' + (ev.estado || 'sin') + '"><td class="art" data-hist="' + esc(f.cod) + '"><span class="descr">' + esc(f.descr) + '</span><div class="cod">' + esc(f.cod) +
        ' · ' + esc(f.rubro) + ' › ' + esc(f.subrubro) + (f.origen === 'manual' ? ' · agregado a mano' : '') + '</div></td>' +
        '<td class="n"><span class="precio">' + plata(f.precio) + '</span>' + (f.fmod ? '<div class="chico">mod. ' + fAr(f.fmod).slice(0, 10) + '</div>' : '') + '</td>';
      datos.competidores.forEach(function (c) { h += '<td>' + celda(f, c.id) + '</td>'; });
      h += '</tr>';
    });
    h += '</tbody></table>';
    if (resto > 0) h += '<button class="btn sec2 masFilas" data-mas>Mostrar ' + Math.min(100, resto) + ' más (quedan ' + resto + ')</button>';
    return h + pie();
  }

  function pie() {
    return '<p class="chico" style="margin-top:10px">Diferencia = (nuestro − de ellos) / de ellos. Positivo: estamos más caros. ' +
      'Última lectura de precios: ' + (datos.ultima_actualizacion ? fAr(datos.ultima_actualizacion) : 'nunca') + '. Se actualiza solo todos los días a las 5:30 (tarda cerca de una hora y media).</p>';
  }

  function diasDesde(s) { return s ? Math.floor((Date.now() - new Date(s.replace(' ', 'T')).getTime()) / 86400000) : null; }

  /** Los 10 donde más baratos estamos y los 10 donde más caros, con la antigüedad de nuestro precio 005. */
  function ranking(filas) {
    var con = filas.map(function (f) { return { f: f, ev: evaluar(f) }; }).filter(function (x) { return x.ev.dif != null; });
    if (!con.length) return '';
    var mejores = con.slice().sort(function (a, b) { return a.ev.dif - b.ev.dif; }).slice(0, 10);
    var peores = con.slice().sort(function (a, b) { return b.ev.dif - a.ev.dif; }).slice(0, 10);
    function lista(titulo, items, cls, ayuda) {
      return '<div class="rk ' + cls + '"><div class="rkh">' + titulo + '<small>' + ayuda + '</small></div>' +
        items.map(function (x, i) {
          var d = diasDesde(x.f.fmod);
          return '<div class="rki" data-hist="' + esc(x.f.cod) + '" title="Nuestro ' + plata(x.f.precio) + ' · ' + esc(compNombre(x.ev.comp)) + ' ' + plata(x.ev.precio) + '"><span class="pos">' + (i + 1) + '</span>' +
            '<div class="nm"><div>' + esc(x.f.descr) + '</div><div class="cod">' + plata(x.f.precio) + ' vs ' + plata(x.ev.precio) + ' en ' + esc(compNombre(x.ev.comp)) +
            ' · <span class="' + (d != null && d > 30 ? 'malo' : '') + '">' + (d == null ? '—' : (d === 0 ? 'precio de hoy' : 'precio de hace ' + d + ' día' + (d === 1 ? '' : 's'))) + '</span></div></div>' +
            '<span class="pill ' + (x.ev.estado || 'parecido') + '">' + pct(x.ev.dif) + '</span></div>';
        }).join('') + '</div>';
    }
    return '<div class="paneles" style="grid-template-columns:1fr 1fr">' +
      lista('Top 10 · nuestros mejores precios', mejores, 'bueno', 'Si la diferencia es muy grande, revisar que no haya quedado un precio viejo.') +
      lista('Top 10 · donde más caros estamos', peores, 'malo2', 'Candidatos a revisar el precio de la lista 005.') + '</div>';
  }

  function esAuto(id) { for (var i = 0; i < datos.competidores.length; i++) if (datos.competidores[i].id === id) return datos.competidores[i].auto; return false; }

  function celda(f, c) {
    var x = f.comp[c], data = ' data-cod="' + esc(f.cod) + '" data-comp="' + c + '"';
    if (esAuto(c) && x.estado === 'ok') {
      var pubs = /· (\d+) publicaciones/.exec(x.titulo || '');
      return '<div class="precio"><a href="' + esc(x.url) + '" target="_blank" rel="noopener" title="' + esc(x.titulo) + '">' + plata(x.precio) + '</a></div>' +
        (x.comp_estado ? '<div class="dif d-' + x.comp_estado + '">' + pct(x.dif) + '</div>' : '') +
        (pubs ? '<div class="chico">el más barato de ' + pubs[1] + ' publ.</div>' : '') +
        (x.error ? '<div class="malo" title="' + esc(x.error) + '">no se pudo leer (' + fAr(x.actualizado_el) + ')</div>' : '') +
        '<button class="lnk"' + data + ' data-acc="vinc">ver</button>';
    }
    if (esAuto(c) && x.estado === 'nada') return '<span class="chico">Sin coincidencias</span><br><button class="lnk"' + data + ' data-acc="vinc">ver / buscar distinto</button>';
    if (esAuto(c) && x.estado === 'sin') return '<span class="chico">Pendiente</span><br><button class="lnk"' + data + ' data-acc="vinc">buscar</button>';
    if (x.estado === 'ok') {
      return '<div class="precio"><a href="' + esc(x.url) + '" target="_blank" rel="noopener" title="' + esc(x.titulo) + '">' + plata(x.precio) + '</a></div>' +
        (x.comp_estado ? '<div class="dif d-' + x.comp_estado + '">' + pct(x.dif) + '</div>' : '') +
        (x.precio_lista && x.precio_lista > x.precio ? '<div class="chico">lista ' + plata(x.precio_lista) + '</div>' : '') +
        (x.disponible === 0 ? '<div class="malo">sin stock</div>' : '') +
        (x.error ? '<div class="malo" title="' + esc(x.error) + '">no se pudo leer (' + fAr(x.actualizado_el) + ')</div>' : '') +
        '<button class="lnk"' + data + ' data-acc="vinc">cambiar</button>';
    }
    if (x.estado === 'no_vende') return '<span class="chico">No lo vende</span><br><button class="lnk"' + data + ' data-acc="vinc">cambiar</button>';
    if (x.sug) {
      return '<div class="sugc"><a class="t" href="' + esc(x.sug.url) + '" target="_blank" rel="noopener" title="Abrir en ' + esc(compNombre(c)) + ': ' + esc(x.sug.titulo) + '">¿' + esc(x.sug.titulo) + '?</a>' +
        ptTxt(x.sug.puntaje) + ' <b>' + plata(x.sug.precio) + '</b><br>' +
        '<button class="btn mini verde"' + data + ' data-acc="ok">Es este</button> <a class="lnk" href="' + esc(x.sug.url) + '" target="_blank" rel="noopener">abrir ↗</a> ' +
        '<button class="lnk"' + data + ' data-acc="vinc">ver otros</button></div>';
    }
    if (x.buscado) return '<span class="chico">No encontrado</span><br><button class="lnk"' + data + ' data-acc="vinc">buscar a mano</button>';
    return '<button class="lnk"' + data + ' data-acc="vinc">buscar</button>';
  }

  function fila(cod) { for (var i = 0; i < datos.filas.length; i++) if (datos.filas[i].cod === cod) return datos.filas[i]; return null; }

  // ---------- Diálogo de vínculo ----------
  function abrirVinculo(cod, comp) {
    var f = fila(cod), x = f.comp[comp];
    document.getElementById('dTit').textContent = compNombre(comp) + ' · ' + f.descr;
    document.getElementById('dSub').textContent = f.cod + ' · nuestro ' + plata(f.precio);
    dBody.innerHTML =
      '<div class="dfila"><input type="search" class="txt" id="vQ" style="flex:1" placeholder="Buscar en ' + esc(compNombre(comp)) + ' (palabras cortas: marca y modelo)">' +
      '<button class="btn" id="vBuscar">Buscar</button></div>' +
      '<div class="dfila"><input type="url" class="txt" id="vUrl" style="flex:1" placeholder="…o pegá el link del producto">' +
      '<button class="btn sec2" id="vPegar">Vincular link</button></div>' +
      '<div class="dfila"><button class="btn sec2" id="vNo">No lo vende</button>' +
      (x.estado !== 'sin' ? ' <button class="btn sec2" id="vDes">Quitar vínculo</button>' : '') + '</div>' +
      '<div id="vRes"><div class="cargando"><div class="spin"></div>Buscando coincidencias…</div></div>';
    dlg.showModal();
    var res = document.getElementById('vRes');
    function mostrar(j) {
      var errs = (j.errores || []).length ? '<div class="err">' + esc(j.errores.join(' · ')) + '</div>' : '';
      res.innerHTML = errs + (j.candidatos.length ? j.candidatos.map(function (c, i) {
        return '<div class="cand">' + ptTxt(c.puntaje) + '<div class="t"><a href="' + esc(c.url) + '" target="_blank" rel="noopener">' + esc(c.titulo) + '</a>' +
          (c.consulta ? '<div class="chico">buscado como "' + esc(c.consulta) + '"</div>' : '') + '</div>' +
          '<span class="p">' + plata(c.precio) + '</span><button class="btn mini verde" data-i="' + i + '">Es este</button></div>';
      }).join('') : '<div class="vacio">Sin resultados. Probá con otras palabras (la búsqueda de cada tienda exige todas las palabras).</div>');
      res.querySelectorAll('[data-i]').forEach(function (b) {
        b.onclick = function () { var c = j.candidatos[+b.getAttribute('data-i')]; vincular(cod, comp, c.url, c.ext_id, c.titulo, b); };
      });
    }
    function falla(e) { res.innerHTML = '<div class="err">' + esc(e.message) + '</div>'; }
    post({ accion: 'sugerir', cod: cod, comp: comp }).then(function (j) { mostrar(j); actualizarSug(cod, comp, j); })["catch"](falla);
    document.getElementById('vBuscar').onclick = function () {
      res.innerHTML = '<div class="cargando"><div class="spin"></div>Buscando…</div>';
      post({ accion: 'buscar', cod: cod, comp: comp, q: document.getElementById('vQ').value }).then(mostrar)["catch"](falla);
    };
    document.getElementById('vQ').onkeydown = function (e) { if (e.key === 'Enter') document.getElementById('vBuscar').click(); };
    document.getElementById('vPegar').onclick = function () { vincular(cod, comp, document.getElementById('vUrl').value.trim(), '', '', this); };
    document.getElementById('vNo').onclick = function () { accionSimple('no_vende', cod, comp, this); };
    var des = document.getElementById('vDes');
    if (des) des.onclick = function () { accionSimple('desvincular', cod, comp, this); };
  }

  /** MercadoLibre: muestra qué publicaciones contaron y por qué se descartaron las otras. */
  function abrirAuto(cod, comp) {
    var f = fila(cod), x = f.comp[comp];
    document.getElementById('dTit').textContent = compNombre(comp) + ' · ' + f.descr;
    document.getElementById('dSub').textContent = f.cod + ' · nuestro ' + plata(f.precio);
    dBody.innerHTML =
      '<p class="chico" style="margin-top:0">Se busca en MercadoLibre a través de Precialo (solo publicaciones nuevas) y se toma la más barata de los productos que coinciden ' +
      '(mismo modelo y capacidad, sin tintas ni accesorios). Precialo actualiza sus precios al menos una vez por día.</p>' +
      '<div class="dfila"><input type="search" class="txt" id="aQ" style="flex:1" placeholder="Buscar como… (vacío = automático)">' +
      '<button class="btn" id="aBuscar">Buscar de nuevo</button></div>' +
      '<div class="dfila">' + (x.estado === 'no_vende' ? '<button class="btn sec2" id="vDes">Volver a comparar</button>' : '<button class="btn sec2" id="vNo">No lo vende / no comparar</button>') + '</div>' +
      '<div id="aRes"><div class="cargando"><div class="spin"></div>Cargando…</div></div>';
    dlg.showModal();
    var res = document.getElementById('aRes');
    function mostrar(j) {
      if (j.consulta_propia != null) document.getElementById('aQ').value = j.consulta_propia;
      var b = j.busqueda;
      if (!b) { res.innerHTML = '<div class="vacio">Todavía no se buscó.</div>'; return; }
      var c = b.candidatos || [];
      res.innerHTML = '<div class="chico" style="margin-bottom:6px">Buscado como: <b>' + esc((b.consultas || []).join(' / ')) + '</b>' + (j.buscado_el ? ' · ' + fAr(j.buscado_el) : '') + '</div>' +
        (c.length ? c.map(function (k) {
          return '<div class="cand"' + (k.descarte ? ' style="opacity:.6"' : '') + '><span class="pt ' + (k.descarte ? 'pt-b' : 'pt-a') + '">' + (k.descarte ? 'no' : 'cuenta') + '</span>' +
            '<div class="t"><a href="' + esc(k.url) + '" target="_blank" rel="noopener">' + esc(k.titulo) + '</a>' +
            '<div class="chico">' + k.publicaciones + ' publicaciones · más barata: ' + esc(k.vendedor) + (k.descarte ? ' · <span class="malo">' + esc(k.descarte) + '</span>' : '') + '</div></div>' +
            '<span class="p">' + plata(k.precio) + '</span></div>';
        }).join('') : '<div class="vacio">Precialo no encontró nada. Probá "Buscar como…" con marca y modelo cortos.</div>');
    }
    function falla(e) { res.innerHTML = '<div class="err">' + esc(e.message) + '</div>'; }
    post({ accion: 'ml_detalle', cod: cod }).then(mostrar)["catch"](falla);
    document.getElementById('aBuscar').onclick = function () {
      var b = this; b.disabled = true;
      res.innerHTML = '<div class="cargando"><div class="spin"></div>Buscando…</div>';
      post({ accion: 'ml_buscar', cod: cod, q: document.getElementById('aQ').value.trim() })
        .then(function (j) { b.disabled = false; mostrar(j); cargar(); })["catch"](function (e) { b.disabled = false; falla(e); });
    };
    document.getElementById('aQ').onkeydown = function (e) { if (e.key === 'Enter') document.getElementById('aBuscar').click(); };
    var no = document.getElementById('vNo');
    if (no) no.onclick = function () { accionSimple('no_vende', cod, comp, this); };
    var des = document.getElementById('vDes');
    if (des) des.onclick = function () {
      var b = this; b.disabled = true;
      post({ accion: 'desvincular', cod: cod, comp: comp }).then(function () { return post({ accion: 'ml_buscar', cod: cod }); })
        .then(function () { dlg.close(); return cargar(); })["catch"](function (e) { b.disabled = false; alert(e.message); });
    };
  }

  function actualizarSug(cod, comp, j) {
    var x = fila(cod).comp[comp];
    if (x.estado === 'sin') { x.sug = j.candidatos[0] || null; x.buscado = true; }
  }

  function vincular(cod, comp, url, extId, titulo, btn) {
    if (!url) { alert('Pegá el link del producto.'); return; }
    btn.disabled = true;
    post({ accion: 'vincular', cod: cod, comp: comp, url: url, ext_id: extId, titulo: titulo })
      .then(function () { dlg.close(); return cargar(); })
      ["catch"](function (e) { btn.disabled = false; alert(e.message); });
  }
  function accionSimple(acc, cod, comp, btn) {
    btn.disabled = true;
    post({ accion: acc, cod: cod, comp: comp }).then(function () { dlg.close(); return cargar(); })["catch"](function (e) { btn.disabled = false; alert(e.message); });
  }

  // ---------- Historial / quitar ----------
  function abrirHistorial(cod) {
    var f = fila(cod);
    document.getElementById('dTit').textContent = f.descr;
    document.getElementById('dSub').textContent = f.cod + ' · nuestro ' + plata(f.precio);
    dBody.innerHTML = '<div class="dfila"><button class="btn sec2" id="hAct">Actualizar precios de este artículo</button>' +
      '<button class="btn sec2" id="hQuitar">Quitar del listado</button></div><div id="hRes"><div class="cargando"><div class="spin"></div>Cargando historial…</div></div>';
    dlg.showModal();
    post({ accion: 'historial', cod: cod }).then(function (j) {
      document.getElementById('hRes').innerHTML = j.historial.length
        ? '<table class="hlist"><thead><tr><th>Fecha</th><th>Tienda</th><th style="text-align:right">Precio</th><th style="text-align:right">Lista</th><th>Stock</th></tr></thead><tbody>' +
          j.historial.map(function (r) {
            return '<tr><td>' + fAr(r.fecha) + '</td><td>' + esc(compNombre(r.comp)) + '</td><td class="n">' + plata(r.precio) + '</td><td class="n">' +
              (r.precio_lista ? plata(r.precio_lista) : '') + '</td><td>' + (r.disponible === 0 ? 'sin stock' : (r.disponible === 1 ? 'sí' : '')) + '</td></tr>';
          }).join('') + '</tbody></table>'
        : '<div class="vacio">Todavía no hay precios guardados. Se guarda una línea cada vez que cambia el precio de alguna tienda.</div>';
    })["catch"](function (e) { document.getElementById('hRes').innerHTML = '<div class="err">' + esc(e.message) + '</div>'; });
    document.getElementById('hAct').onclick = function () {
      var b = this; b.disabled = true;
      post({ accion: 'actualizar', cod: cod }).then(function () { dlg.close(); return cargar(); })["catch"](function (e) { b.disabled = false; alert(e.message); });
    };
    document.getElementById('hQuitar').onclick = function () {
      if (!confirm('¿Sacar "' + f.descr + '" del comparador?')) return;
      accionSimple('quitar', cod, '', this);
    };
  }

  // ---------- Agregar artículo ----------
  function abrirAgregar() {
    document.getElementById('dTit').textContent = 'Agregar artículo al comparador';
    document.getElementById('dSub').textContent = 'Solo artículos con precio en la lista ' + datos.lista;
    dBody.innerHTML = '<div class="dfila"><input type="search" class="txt" id="aQ" style="flex:1" placeholder="código o descripción" autocomplete="off"></div><div id="aRes"></div>';
    dlg.showModal();
    var t = null, q = document.getElementById('aQ'), res = document.getElementById('aRes');
    q.focus();
    q.oninput = function () {
      clearTimeout(t);
      t = setTimeout(function () {
        if (q.value.trim().length < 2) { res.innerHTML = ''; return; }
        fetch('comparador_precios.php?buscar_art=' + encodeURIComponent(q.value.trim()), { credentials: 'same-origin' })
          .then(function (r) { return r.json(); })
          .then(function (j) {
            if (!j.ok) throw new Error(j.error);
            var ya = {}; datos.filas.forEach(function (f) { ya[f.cod] = 1; });
            res.innerHTML = j.items.length ? j.items.map(function (a) {
              return '<div class="cand"><div class="t">' + esc(a.descr) + '<div class="chico">' + esc(a.cod) + '</div></div><span class="p">' + plata(a.precio) + '</span>' +
                (ya[a.cod] ? '<span class="chico">ya está</span>' : '<button class="btn mini" data-cod="' + esc(a.cod) + '">Agregar</button>') + '</div>';
            }).join('') : '<div class="vacio">Sin resultados.</div>';
            res.querySelectorAll('button[data-cod]').forEach(function (b) {
              b.onclick = function () {
                b.disabled = true;
                post({ accion: 'agregar', cod: b.getAttribute('data-cod') }).then(function () { dlg.close(); return cargar(); })["catch"](function (e) { b.disabled = false; alert(e.message); });
              };
            });
          })["catch"](function (e) { res.innerHTML = '<div class="err">' + esc(e.message) + '</div>'; });
      }, 300);
    };
  }

  // ---------- Procesos en lote ----------
  var cortar = false;
  function duracion(seg) {
    seg = Math.max(0, Math.round(seg));
    if (seg < 60) return seg + ' s';
    var m = Math.floor(seg / 60), h = Math.floor(m / 60);
    return h ? h + ' h ' + (m % 60) + ' min' : m + ' min ' + (seg % 60 < 10 ? '0' : '') + (seg % 60) + ' s';
  }
  function lote(btn, tareas, txt, alTerminar) {
    if (ocupado) return;
    if (!tareas.length) { alert('No hay nada pendiente para ' + txt.toLowerCase() + '.'); return; }
    ocupado = true; cortar = false;
    var botones = document.querySelectorAll('.barra .btn');
    botones.forEach(function (b) { b.disabled = true; });
    var bc = document.getElementById('btnCortar'); bc.disabled = false; bc.textContent = 'Detener';
    var box = document.getElementById('progBox'), fill = document.getElementById('progFill'), ptxt = document.getElementById('progTxt');
    box.hidden = false; progEl.textContent = '';
    var hechas = 0, errores = 0, i = 0, t0 = Date.now();
    function sigue() {
      var pct = Math.round(hechas / tareas.length * 100), falta = '';
      if (hechas >= 3) falta = ' · faltan unos ' + duracion((Date.now() - t0) / hechas * (tareas.length - hechas) / 1000);
      fill.style.width = pct + '%';
      ptxt.textContent = txt + ': ' + hechas + ' de ' + tareas.length + ' (' + pct + '%)' + falta + (errores ? ' · ' + errores + ' con error' : '');
    }
    // Hasta 3 pedidos a la vez: uno por tienda en las búsquedas, así ninguna recibe ráfagas.
    function trabajador() {
      if (cortar || i >= tareas.length) return Promise.resolve();
      var t = tareas[i++];
      return t().then(function (j) { if (j && j.error) errores += j.error; }, function () { errores++; })
        .then(function () { hechas++; sigue(); return trabajador(); });
    }
    sigue();
    Promise.all([trabajador(), trabajador(), trabajador()]).then(function () {
      ocupado = false;
      botones.forEach(function (b) { b.disabled = false; });
      box.hidden = true;
      progEl.textContent = txt + (cortar ? ' detenido' : ' terminado') + ': ' + hechas + ' de ' + tareas.length + ' en ' + duracion((Date.now() - t0) / 1000) +
        (errores ? ' · ' + errores + ' con error' : '');
      if (alTerminar) alTerminar();
      return cargar();
    });
  }
  document.getElementById('btnCortar').onclick = function () { cortar = true; this.disabled = true; this.textContent = 'Deteniendo…'; };

  /** Artículos que se ven con los filtros de rubro / subrubro / búsqueda: lo que se actualiza o busca. */
  function filasFiltradas() { return datos.filas.filter(coincideTxt); }
  function alcance(n) {
    var p = [], r = document.getElementById('fRubro').value, s = document.getElementById('fSub').value, q = document.getElementById('fTxt').value.trim();
    if (r) p.push(r); if (s) p.push(s); if (q) p.push('"' + q + '"');
    return n + ' artículo' + (n === 1 ? '' : 's') + (p.length ? ' de ' + p.join(' › ') : ' (todos, sin filtro)');
  }

  document.getElementById('btnBuscar').onclick = function () {
    var porComp = {}, filas = filasFiltradas(), unico = document.getElementById('fComp').value;
    filas.forEach(function (f) {
      datos.competidores.forEach(function (c) {
        if (unico && c.id !== unico) return;
        var x = f.comp[c.id];
        if (x.estado === 'sin' && (c.auto || !x.buscado)) (porComp[c.id] = porComp[c.id] || []).push({ cod: f.cod, comp: c.id, auto: c.auto });
      });
    });
    // Intercalar tiendas para que los 3 pedidos simultáneos vayan a tiendas distintas.
    var tareas = [], max = 0, k;
    for (k in porComp) max = Math.max(max, porComp[k].length);
    for (var n = 0; n < max; n++) for (k in porComp) if (porComp[k][n]) (function (p) {
      tareas.push(function () { return post(p.auto ? { accion: 'ml_buscar', cod: p.cod } : { accion: 'sugerir', cod: p.cod, comp: p.comp }); });
    })(porComp[k][n]);
    if (tareas.length > 150 && !confirm('Se van a hacer ' + tareas.length + ' búsquedas para ' + alcance(filas.length) + '.\nPuede tardar un rato. ¿Seguir?')) return;
    lote(this, tareas, 'Buscando coincidencias');
  };

  document.getElementById('btnActualizar').onclick = function () {
    var filas = filasFiltradas();
    if (filas.length > 150 && !confirm('Se van a actualizar ' + alcance(filas.length) + '.\nTarda unos 2 segundos por artículo. ¿Seguir?\n\nTip: elegí un rubro o subrubro para actualizar solo eso.')) return;
    lote(this, filas.map(function (f) {
      return function () { return post({ accion: 'actualizar', cod: f.cod }); };
    }), 'Actualizando ' + alcance(filas.length));
  };

  document.getElementById('btnAgregar').onclick = abrirAgregar;

  board.addEventListener('click', function (e) {
    if (e.target.closest('[data-mas]')) { mostrar += 100; pintar(); return; }
    var t = e.target.closest('[data-ir],[data-chip],[data-volver],[data-limpiar],[data-rubro],[data-subrubro],[data-tienda]');
    if (t) {
      mostrar = 100;
      if (t.hasAttribute('data-ir')) { filtro = t.getAttribute('data-ir'); vista = 'det'; }
      else if (t.hasAttribute('data-chip')) filtro = t.getAttribute('data-chip');
      else if (t.hasAttribute('data-volver')) vista = 'dash';
      else if (t.hasAttribute('data-limpiar')) { ['fRubro', 'fSub', 'fComp', 'fTxt'].forEach(function (id) { document.getElementById(id).value = ''; }); armarRubros(); }
      else if (t.hasAttribute('data-rubro')) { document.getElementById('fRubro').value = t.getAttribute('data-rubro'); document.getElementById('fSub').value = ''; armarRubros(); }
      else if (t.hasAttribute('data-subrubro')) { document.getElementById('fSub').value = t.getAttribute('data-subrubro'); filtro = 'todos'; vista = 'det'; }
      else if (t.hasAttribute('data-tienda')) document.getElementById('fComp').value = t.getAttribute('data-tienda');
      pintar(); window.scrollTo(0, 0); return;
    }
    var b = e.target.closest('[data-acc]');
    if (b) {
      if (ocupado) return;
      var cod = b.getAttribute('data-cod'), comp = b.getAttribute('data-comp');
      if (b.getAttribute('data-acc') === 'ok') {
        var s = fila(cod).comp[comp].sug;
        vincular(cod, comp, s.url, s.ext_id, s.titulo, b);
      } else if (esAuto(comp)) {
        abrirAuto(cod, comp);
      } else {
        abrirVinculo(cod, comp);
      }
      return;
    }
    var a = e.target.closest('[data-hist]');
    if (a && !ocupado) abrirHistorial(a.getAttribute('data-hist'));
  });
  dlg.addEventListener('click', function (e) { if (e.target === dlg || e.target.hasAttribute('data-cerrar')) dlg.close(); });
  document.getElementById('fTxt').addEventListener('input', function () { mostrar = 100; if (datos) pintar(); });
  document.getElementById('fComp').addEventListener('change', function () { mostrar = 100; if (datos) pintar(); });
  document.getElementById('fRubro').addEventListener('change', function () { if (!datos) return; mostrar = 100; document.getElementById('fSub').value = ''; armarRubros(); pintar(); });
  document.getElementById('fSub').addEventListener('change', function () { mostrar = 100; if (datos) pintar(); });

  cargar();
})();
</script>
</body>
</html>
