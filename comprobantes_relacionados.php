<?php
/**
 * Comprobantes relacionados — dado un comprobante del Litoral (RT, REN, FC, OR…) muestra con qué otros está vinculado.
 * Remito ↔ factura (AARelRemFc), orden ↔ factura (AARelOrFc) e imputaciones de cta cte Bejerman (RelCompVta). Solo lectura.
 */
date_default_timezone_set('America/Argentina/Buenos_Aires');

require_once __DIR__ . '/menu_sistema_auth.inc.php';
require_once __DIR__ . '/comprobante_pdf.inc.php';

$esJson = isset($_GET['format']) && strtolower((string)$_GET['format']) === 'json';
menu_sistema_require('comprobantes_relacionados', $esJson);

const CR_TIPOS = ['RT' => '0002', 'REN' => '0002', 'RT1' => '9000', 'RTD' => '0002', 'FC' => '0003', 'FC1' => '9000',
    'NC' => '0003', 'NC1' => '9000', 'ND' => '0003', 'OR' => '0006'];
const CR_REMITOS = COMP_PDF_REMITOS;

function cr_pdo(): PDO
{
    $pdo = new PDO('sqlsrv:Server=serversql;Database=SBDABSRL;TrustServerCertificate=yes;LoginTimeout=12', 'sa', '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::SQLSRV_ATTR_QUERY_TIMEOUT => 20,
    ]);
    $pdo->exec('SET LOCK_TIMEOUT 5000');
    return $pdo;
}

function cr_txt($v): string
{
    $s = trim((string)($v ?? ''));
    return ($s !== '' && !mb_check_encoding($s, 'UTF-8')) ? mb_convert_encoding($s, 'UTF-8', 'Windows-1252') : $s;
}

const CR_SEL_CAB = "SELECT c.NroId, RTRIM(c.Tipo) tipo, RTRIM(ISNULL(c.Letra,'')) letra, RTRIM(c.Pto) pto, RTRIM(c.Num) num,
        CONVERT(varchar(16), c.Fecha, 120) fecha, RTRIM(c.Cod_Cli) cli, RTRIM(ISNULL(cl.cli_RazSoc,'')) razon,
        CAST(ISNULL(c.Total,0) AS float) total, RTRIM(ISNULL(c.Pendiente,'')) pend, RTRIM(ISNULL(c.Usuario,'')) usuario
    FROM AACabFac c WITH (NOLOCK)
    LEFT JOIN Clientes cl WITH (NOLOCK) ON cl.cli_Cod = c.Cod_Cli";

function cr_fila(array $r): array
{
    $tipo = (string)$r['tipo'];
    $q = http_build_query(['cli' => $r['cli'], 'tipo' => $tipo, 'letra' => $r['letra'], 'pto' => $r['pto'], 'num' => $r['num']]);
    $pdf = null;
    if ($tipo === 'FC1') {
        $pdf = 'portal_pagos_fc1_pdf.php?' . $q;
    } elseif (comp_pdf_ruta($tipo, (string)$r['letra'], (string)$r['pto'], (string)$r['num'])) {
        $pdf = 'comprobantes_relacionados.php?pdf=1&' . $q;
    }
    return [
        'id' => (int)$r['NroId'], 'tipo' => $tipo, 'letra' => $r['letra'], 'pto' => $r['pto'], 'num' => $r['num'],
        'fecha' => (string)$r['fecha'], 'cli' => $r['cli'], 'razon' => cr_txt($r['razon']), 'total' => round((float)$r['total'], 2),
        'pend' => $r['pend'], 'usuario' => cr_txt($r['usuario']), 'pdf' => $pdf,
    ];
}

function cr_por_ids(PDO $db, array $ids): array
{
    $ids = array_values(array_unique(array_map('intval', $ids)));
    if (!$ids) {
        return [];
    }
    $st = $db->query(CR_SEL_CAB . ' WHERE c.NroId IN (' . implode(',', $ids) . ') ORDER BY c.Fecha, c.NroId');
    return array_map('cr_fila', $st->fetchAll());
}

/** Imputaciones de cta cte (recibos, NC, etc.) que Bejerman guarda en RelCompVta para este comprobante. */
function cr_ctacte(PDO $db, array $c): array
{
    $st = $db->prepare("SELECT cve_ID FROM CabVenta WITH (NOLOCK)
        WHERE RTRIM(cvetco_Cod) = ? AND RTRIM(cve_CodPvt) = ? AND RTRIM(cve_Nro) = ? AND RTRIM(ISNULL(cve_Letra,'')) = ?
          AND RIGHT('000000' + RTRIM(cve_CodCli), 6) = RIGHT('000000' + ?, 6)");
    $st->execute([$c['tipo'], $c['pto'], str_pad($c['num'], 8, '0', STR_PAD_LEFT), $c['letra'], $c['cli']]);
    $cve = $st->fetchColumn();
    if (!$cve) {
        return ['cve' => null, 'saldo' => null, 'items' => []];
    }
    $cve = (int)$cve;
    $saldo = $db->query("SELECT CAST(ISNULL(cve_SaldoMonLoc,0) AS float) FROM CabVenta WITH (NOLOCK) WHERE cve_ID = $cve")->fetchColumn();
    $st = $db->query("
        SELECT CASE WHEN r.rcvcve_IDCol1 = $cve THEN r.rcvcve_IDCol2 ELSE r.rcvcve_IDCol1 END otro,
               CAST(r.rcv_ImpMonLoc AS float) imp, CONVERT(varchar(16), r.rcv_FecMod, 120) fmod, RTRIM(ISNULL(r.rcvusu_Codigo,'')) usu
        FROM RelCompVta r WITH (NOLOCK)
        WHERE (r.rcvcve_IDCol1 = $cve OR r.rcvcve_IDCol2 = $cve) AND NOT (r.rcvcve_IDCol1 = $cve AND r.rcvcve_IDCol2 = $cve)
        ORDER BY r.rcv_FecMod");
    $rels = $st->fetchAll();
    $items = [];
    if ($rels) {
        $otros = implode(',', array_unique(array_map(static fn($r) => (int)$r['otro'], $rels)));
        $cab = [];
        foreach ($db->query("SELECT cve_ID, RTRIM(cvetco_Cod) tipo, RTRIM(ISNULL(cve_Letra,'')) letra, RTRIM(cve_CodPvt) pto, RTRIM(cve_Nro) num,
                CONVERT(varchar(10), cve_FEmision, 120) fecha, CAST(ISNULL(cve_ImpMonLoc,0) AS float) imp, ISNULL(cve_Anulado,0) anulado
                FROM CabVenta WITH (NOLOCK) WHERE cve_ID IN ($otros)") as $r) {
            $cab[(int)$r['cve_ID']] = $r;
        }
        foreach ($rels as $r) {
            $o = $cab[(int)$r['otro']] ?? null;
            $items[] = [
                'tipo' => $o['tipo'] ?? '?', 'letra' => $o['letra'] ?? '', 'pto' => $o['pto'] ?? '', 'num' => $o['num'] ?? (string)$r['otro'],
                'fecha' => $o['fecha'] ?? '', 'imp_comp' => $o ? round(abs((float)$o['imp']), 2) : null, 'anulado' => !empty($o['anulado']),
                'imputado' => round(abs((float)$r['imp']), 2), 'fmod' => (string)$r['fmod'], 'usuario' => cr_txt($r['usu']),
            ];
        }
    }
    return ['cve' => $cve, 'saldo' => round((float)$saldo, 2), 'items' => $items];
}

function cr_relaciones(PDO $db, array $c): array
{
    $id = (int)$c['id'];
    $out = [];
    if (in_array($c['tipo'], CR_REMITOS, true)) {
        $ids = $db->query("SELECT IdFactura FROM AARelRemFc WITH (NOLOCK) WHERE IdRemito = $id")->fetchAll(PDO::FETCH_COLUMN);
        $out[] = ['titulo' => 'Facturas de este remito', 'tabla' => 'AARelRemFc', 'items' => cr_por_ids($db, $ids)];
    } elseif ($c['tipo'] === 'OR') {
        $ids = $db->query("SELECT IdFactura FROM AARelOrFc WITH (NOLOCK) WHERE IdOrden = $id")->fetchAll(PDO::FETCH_COLUMN);
        $out[] = ['titulo' => 'Facturas de esta orden', 'tabla' => 'AARelOrFc', 'items' => cr_por_ids($db, $ids)];
    } else {
        $ids = $db->query("SELECT IdRemito FROM AARelRemFc WITH (NOLOCK) WHERE IdFactura = $id")->fetchAll(PDO::FETCH_COLUMN);
        $out[] = ['titulo' => 'Remitos de esta factura', 'tabla' => 'AARelRemFc', 'items' => cr_por_ids($db, $ids)];
        $ids = $db->query("SELECT IdOrden FROM AARelOrFc WITH (NOLOCK) WHERE IdFactura = $id")->fetchAll(PDO::FETCH_COLUMN);
        if ($ids) {
            $out[] = ['titulo' => 'Órdenes de servicio técnico', 'tabla' => 'AARelOrFc', 'items' => cr_por_ids($db, $ids)];
        }
    }
    return $out;
}

function cr_consultar(string $tipo, string $pto, string $num): array
{
    $tipo = strtoupper(trim($tipo));
    if (!isset(CR_TIPOS[$tipo])) {
        throw new InvalidArgumentException('Tipo de comprobante no válido.');
    }
    $pto = preg_replace('/\D+/', '', $pto);
    $num = preg_replace('/\D+/', '', $num);
    if ($pto === '' || $num === '' || strlen($pto) > 4 || strlen($num) > 8) {
        throw new InvalidArgumentException('Completá punto de venta y número.');
    }
    $pto = str_pad($pto, 4, '0', STR_PAD_LEFT);
    $num = str_pad($num, 8, '0', STR_PAD_LEFT);
    $db = cr_pdo();
    $st = $db->prepare(CR_SEL_CAB . " WHERE RTRIM(c.Tipo) = ? AND RTRIM(c.Pto) = ? AND RIGHT('00000000' + RTRIM(c.Num), 8) = ? ORDER BY c.Letra, c.NroId");
    $st->execute([$tipo, $pto, $num]);
    $res = [];
    foreach ($st->fetchAll() as $r) {
        $c = cr_fila($r);
        $c['relaciones'] = cr_relaciones($db, $c);
        $c['ctacte'] = in_array($tipo, ['FC', 'FC1', 'NC', 'NC1', 'ND'], true) ? cr_ctacte($db, $c) : null;
        $res[] = $c;
    }
    return ['ok' => true, 'buscado' => "$tipo $pto-$num", 'comprobantes' => $res];
}

if (isset($_GET['pdf'])) {
    comp_pdf_servir();
}

if ($esJson) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    try {
        $payload = cr_consultar((string)($_GET['tipo'] ?? ''), (string)($_GET['pto'] ?? ''), (string)($_GET['num'] ?? ''));
    } catch (InvalidArgumentException $e) {
        $payload = ['ok' => false, 'error' => $e->getMessage()];
    } catch (Throwable $e) {
        $payload = ['ok' => false, 'error' => 'No se pudo consultar la base: ' . $e->getMessage()];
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
<title>Comprobantes relacionados</title>
<style>
  :root{
    --bg:#e8eef5; --ink:#16324a; --muted:#5b6f82; --card:#ffffff; --line:#d7e2ec;
    --accent:#0d74d1; --accent2:#0a5aa8; --ok:#0f7a3d; --due:#8a2b1a;
  }
  *{box-sizing:border-box}
  body{margin:0;background:var(--bg);color:var(--ink);font-family:"Segoe UI",system-ui,sans-serif;font-size:14px;min-height:100vh}
  .stick{position:sticky;top:0;z-index:5;box-shadow:0 4px 16px rgba(5,40,90,.16)}
  header.top{background:linear-gradient(135deg,#0a5aa8,#0d74d1);color:#fff;padding:14px 20px}
  .titlerow{display:flex;align-items:baseline;gap:14px;flex-wrap:wrap}
  h1{margin:0;font-size:20px;letter-spacing:.3px}
  .back{display:inline-block;color:#0a4f96;font-size:.9rem;font-weight:700;text-decoration:none;border:1px solid #fff;
        border-radius:999px;padding:.4rem .9rem;background:#fff;line-height:1.2}
  .back:hover{background:#eef5fc}
  .barra{background:var(--card);border-bottom:1px solid var(--line);padding:12px 20px}
  .filtros{display:flex;gap:14px;flex-wrap:wrap;align-items:flex-end}
  .grp{display:flex;flex-direction:column;gap:4px}
  .grp > span{color:var(--muted);font-size:11px;font-weight:700;text-transform:uppercase}
  select,input{background:#fff;color:var(--ink);border:1px solid var(--line);border-radius:10px;padding:8px 10px;font:inherit}
  select:focus,input:focus{outline:0;border-color:var(--accent);box-shadow:0 0 0 3px rgba(13,116,209,.14)}
  #pto{width:6rem} #num{width:10rem}
  .btn{background:var(--accent);color:#fff;border:0;border-radius:10px;padding:8px 16px;font-weight:600;cursor:pointer;font-size:13px;text-decoration:none;display:inline-block}
  .btn:hover{filter:brightness(1.06)}
  .btn:disabled{opacity:.55;cursor:wait}
  .err{background:#f8e8e4;color:var(--due);border:1px solid #e5c3bb;padding:.6rem .9rem;border-radius:10px;margin-top:10px;font-size:13px}
  .err:empty{display:none}
  main{padding:16px;max-width:1100px;margin:0 auto}
  .orig{background:var(--card);border:1px solid var(--line);border-radius:14px;padding:14px 18px;margin-bottom:14px}
  .orig h2{margin:0 0 4px;font-size:19px}
  .orig .sub{color:var(--muted);font-size:13px}
  .badge{display:inline-block;border-radius:999px;padding:2px 10px;font-size:11.5px;font-weight:700;margin-left:6px;vertical-align:middle}
  .b-pend{background:#fff1d6;color:#8a5a00}
  .b-ok{background:#ddf3e4;color:var(--ok)}
  .b-anul{background:#f4ddd7;color:var(--due)}
  .sec{margin:14px 2px 6px;color:var(--muted);font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;display:flex;justify-content:space-between}
  table{width:100%;border-collapse:collapse;background:var(--card);border:1px solid var(--line);border-radius:14px;overflow:hidden}
  th{background:#f3f8fd;color:var(--muted);font-size:11px;text-transform:uppercase;text-align:left;padding:8px 10px;border-bottom:1px solid var(--line)}
  td{padding:8px 10px;border-bottom:1px solid var(--line);font-size:13px}
  tr:last-child td{border-bottom:0}
  td.n{text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap}
  tfoot td{font-weight:800;background:#f3f8fd}
  a.comp{color:var(--accent2);font-weight:700;text-decoration:none;cursor:pointer}
  a.comp:hover{text-decoration:underline}
  a.pdf{font-size:12px;color:var(--accent2);font-weight:600}
  .vacio{text-align:center;color:var(--muted);padding:18px 12px;background:var(--card);border:1px dashed var(--line);border-radius:14px}
  .cargando{display:flex;align-items:center;justify-content:center;gap:12px;color:var(--accent2);font-weight:600;padding:40px}
  .spin{width:22px;height:22px;border:3px solid #d9ecfb;border-top-color:var(--accent);border-radius:50%;animation:gira .8s linear infinite}
  @keyframes gira{to{transform:rotate(360deg)}}
  .hint{color:var(--muted);font-size:12.5px;text-align:center;margin-top:30px}
</style>
</head>
<body>
<div class="stick">
<header class="top">
  <div class="titlerow">
    <a class="back" href="menu_sistema.php">← Menú</a>
    <h1>Comprobantes relacionados</h1>
  </div>
</header>
<div class="barra">
  <div class="filtros">
    <div class="grp"><span>Tipo</span>
      <select id="tipo">
        <?php foreach (CR_TIPOS as $t => $p): ?><option value="<?= $t ?>" data-pto="<?= $p ?>"><?= $t ?></option><?php endforeach; ?>
      </select>
    </div>
    <div class="grp"><span>Punto de venta</span><input id="pto" maxlength="4" inputmode="numeric" autocomplete="off"></div>
    <div class="grp"><span>Número</span><input id="num" maxlength="8" inputmode="numeric" autocomplete="off" placeholder="ej. 9736"></div>
    <div class="grp"><span>&nbsp;</span><button class="btn" id="btnBuscar">Buscar</button></div>
  </div>
  <div class="err" id="err"></div>
</div>
</div>
<main id="board"><div class="hint">Elegí el tipo, el punto de venta y el número del comprobante.</div></main>

<script>
(function () {
  var board = document.getElementById('board');
  var pedido = 0;
  var REMITOS = ['RT', 'REN', 'RT1', 'RTD'];

  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
  function plata(v) { return '$ ' + Number(v || 0).toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function fAr(s) { return s ? s.slice(8, 10) + '/' + s.slice(5, 7) + '/' + s.slice(0, 4) + (s.length > 10 ? ' ' + s.slice(11, 16) : '') : '—'; }
  function nombre(c) { return c.tipo + (c.letra ? ' ' + c.letra : '') + ' ' + c.pto + '-' + c.num; }
  function link(c) {
    return '<a class="comp" data-tipo="' + esc(c.tipo) + '" data-pto="' + esc(c.pto) + '" data-num="' + esc(c.num) + '">' + esc(nombre(c)) + '</a>';
  }
  function estado(c) {
    if (c.tipo === 'OR' || REMITOS.indexOf(c.tipo) >= 0) {
      return c.pend === 'S' ? '<span class="badge b-pend">Pendiente</span>' : '<span class="badge b-ok">Cerrado</span>';
    }
    return '';
  }

  function tablaComp(items, vacio) {
    if (!items.length) return '<div class="vacio">' + vacio + '</div>';
    var tot = 0;
    var h = '<table><thead><tr><th>Comprobante</th><th>Fecha</th><th>Cliente</th><th>Usuario</th><th>Estado</th><th class="n">Total</th><th></th></tr></thead><tbody>';
    items.forEach(function (c) {
      tot += c.total;
      h += '<tr><td>' + link(c) + '</td><td>' + fAr(c.fecha) + '</td><td>' + esc(c.cli + ' · ' + c.razon) + '</td><td>' + esc(c.usuario) +
        '</td><td>' + estado(c) + '</td><td class="n">' + plata(c.total) + '</td><td>' + (c.pdf ? '<a class="pdf" href="' + esc(c.pdf) + '" target="_blank">PDF</a>' : '') + '</td></tr>';
    });
    h += '</tbody>' + (items.length > 1 ? '<tfoot><tr><td colspan="5">' + items.length + ' comprobantes</td><td class="n">' + plata(tot) + '</td><td></td></tr></tfoot>' : '') + '</table>';
    return h;
  }

  function tablaCtaCte(cc) {
    if (!cc) return '';
    var h = '<div class="sec"><span>Cuenta corriente Bejerman · imputaciones (RelCompVta)</span><span>' +
      (cc.saldo == null ? 'sin CabVenta' : 'saldo ' + plata(cc.saldo)) + '</span></div>';
    if (!cc.items.length) return h + '<div class="vacio">Sin recibos ni notas imputadas.</div>';
    h += '<table><thead><tr><th>Comprobante</th><th>Fecha</th><th>Imputado el</th><th>Usuario</th><th class="n">Importe comp.</th><th class="n">Imputado</th></tr></thead><tbody>';
    var tot = 0;
    cc.items.forEach(function (i) {
      tot += i.imputado;
      h += '<tr><td><b>' + esc(i.tipo + (i.letra ? ' ' + i.letra : '') + ' ' + i.pto + '-' + i.num) + '</b>' + (i.anulado ? '<span class="badge b-anul">Anulado</span>' : '') +
        '</td><td>' + fAr(i.fecha) + '</td><td>' + fAr(i.fmod) + '</td><td>' + esc(i.usuario) + '</td><td class="n">' + (i.imp_comp == null ? '—' : plata(i.imp_comp)) +
        '</td><td class="n">' + plata(i.imputado) + '</td></tr>';
    });
    return h + '</tbody>' + (cc.items.length > 1 ? '<tfoot><tr><td colspan="5">Total imputado</td><td class="n">' + plata(tot) + '</td></tr></tfoot>' : '') + '</table>';
  }

  function pintar(j) {
    if (!j.comprobantes.length) { board.innerHTML = '<div class="vacio">No existe ' + esc(j.buscado) + ' en el Litoral.</div>'; return; }
    var h = '';
    j.comprobantes.forEach(function (c) {
      h += '<div class="orig"><h2>' + esc(nombre(c)) + estado(c) + '</h2><div class="sub">' + fAr(c.fecha) + ' · ' + esc(c.cli + ' · ' + c.razon) +
        ' · ' + esc(c.usuario) + ' · <b>' + plata(c.total) + '</b>' + (c.pdf ? ' · <a class="pdf" href="' + esc(c.pdf) + '" target="_blank">Ver PDF</a>' : '') + '</div></div>';
      c.relaciones.forEach(function (r) {
        h += '<div class="sec"><span>' + esc(r.titulo) + ' (' + esc(r.tabla) + ')</span></div>' +
          tablaComp(r.items, 'No tiene comprobantes relacionados en ' + esc(r.tabla) + '.');
      });
      h += tablaCtaCte(c.ctacte);
    });
    board.innerHTML = h;
  }

  function buscar() {
    var tipo = document.getElementById('tipo').value, pto = document.getElementById('pto').value.trim(), num = document.getElementById('num').value.trim();
    if (!pto || !num) { document.getElementById('err').textContent = 'Completá punto de venta y número.'; return; }
    document.getElementById('err').textContent = '';
    var q = 'tipo=' + encodeURIComponent(tipo) + '&pto=' + encodeURIComponent(pto) + '&num=' + encodeURIComponent(num);
    try { history.replaceState(null, '', 'comprobantes_relacionados.php?' + q); } catch (e) {}
    var mio = ++pedido, b = document.getElementById('btnBuscar');
    b.disabled = true; b.textContent = 'Buscando…';
    board.innerHTML = '<div class="cargando"><div class="spin"></div>Buscando comprobantes relacionados…</div>';
    fetch('comprobantes_relacionados.php?format=json&' + q, { credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) { return r.json(); })
      .then(function (j) {
        if (mio !== pedido) return;
        if (!j || !j.ok) throw new Error(j && j.error ? j.error : 'sin respuesta');
        pintar(j);
      })
      .catch(function (e) {
        if (mio !== pedido) return;
        board.innerHTML = '';
        document.getElementById('err').textContent = String(e.message || e);
      })
      .then(function () { if (mio === pedido) { b.disabled = false; b.textContent = 'Buscar'; } });
  }

  var selTipo = document.getElementById('tipo');
  selTipo.addEventListener('change', function () { document.getElementById('pto').value = selTipo.selectedOptions[0].dataset.pto; document.getElementById('num').focus(); });
  ['pto', 'num'].forEach(function (id) {
    document.getElementById(id).addEventListener('keydown', function (e) { if (e.key === 'Enter') buscar(); });
  });
  document.getElementById('btnBuscar').onclick = buscar;
  board.addEventListener('click', function (e) {
    var a = e.target.closest('a.comp');
    if (!a) return;
    e.preventDefault();
    selTipo.value = a.dataset.tipo;
    document.getElementById('pto').value = a.dataset.pto;
    document.getElementById('num').value = a.dataset.num.replace(/^0+(?=\d)/, '');
    buscar();
    window.scrollTo(0, 0);
  });

  var p = new URLSearchParams(location.search);
  if (p.get('tipo') && selTipo.querySelector('option[value="' + p.get('tipo') + '"]')) selTipo.value = p.get('tipo');
  document.getElementById('pto').value = p.get('pto') || selTipo.selectedOptions[0].dataset.pto;
  if (p.get('num')) { document.getElementById('num').value = p.get('num'); buscar(); } else { document.getElementById('num').focus(); }
})();
</script>
</body>
</html>
