<?php
/**
 * Actualización de Precios — Mano de obra (Articulos.artda1_Cod = '9001').
 * Multiplica por el factor ArtProv.apr_PrProv (costo de proveedor) de los artículos tildados, sin redondeo y sin tocar apr_FecMod.
 * ListaPrec la recalcula Bejerman a partir del costo; los lotes viejos que sí la cambiaron se siguen pudiendo deshacer.
 * Cada ejecución queda en dbo.zweb_actprec_lote / dbo.zweb_actprec_det (precio anterior y nuevo) para poder deshacer.
 * Deshacer: solo la última actualización vigente y únicamente el mismo día en que se hizo (botón junto a Actualizar).
 * ?format=json → artículos + historial · POST accion=aplicar|deshacer_previa|deshacer.
 */
date_default_timezone_set('America/Argentina/Buenos_Aires');
@set_time_limit(120);

require_once __DIR__ . '/menu_sistema_auth.inc.php';

const AP_MODULO = 'actualizacion_precios';
const AP_DA1_MO = '9001';
const AP_EXCLUIDOS_DEF = ['S487'];
const AP_TOL = 0.005;

$esPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$esJson = $esPost || (isset($_GET['format']) && strtolower((string)$_GET['format']) === 'json');
menu_sistema_require(AP_MODULO, $esJson);

if (empty($_SESSION['ap_token'])) {
    $_SESSION['ap_token'] = bin2hex(random_bytes(16));
}

function ap_pdo(): PDO
{
    $pdo = new PDO('sqlsrv:Server=serversql;Database=SBDABSRL;TrustServerCertificate=yes;LoginTimeout=12', 'sa', '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->setAttribute(PDO::SQLSRV_ATTR_QUERY_TIMEOUT, 90);
    $pdo->exec('SET LOCK_TIMEOUT 5000');
    return $pdo;
}

function ap_usuario(): string
{
    return substr(strtoupper(trim((string)($_SESSION['menu_sistema_user'] ?? 'WEB'))), 0, 30);
}

function ap_tablas_existen(PDO $pdo): bool
{
    return (bool)$pdo->query("SELECT CASE WHEN OBJECT_ID('dbo.zweb_actprec_lote') IS NOT NULL AND OBJECT_ID('dbo.zweb_actprec_det') IS NOT NULL THEN 1 ELSE 0 END")->fetchColumn();
}

function ap_crear_tablas(PDO $pdo): void
{
    $pdo->exec("
        IF OBJECT_ID('dbo.zweb_actprec_lote') IS NULL
        CREATE TABLE dbo.zweb_actprec_lote (
            lote_id int IDENTITY(1,1) PRIMARY KEY,
            tipo varchar(10) NOT NULL,
            porc float NOT NULL,
            factor float NOT NULL,
            fecha datetime NOT NULL DEFAULT GETDATE(),
            usuario varchar(30) NOT NULL,
            arts int NOT NULL,
            filas_lp int NOT NULL,
            filas_ap int NOT NULL,
            excluidos varchar(max) NULL,
            deshecho datetime NULL,
            deshecho_usu varchar(30) NULL
        )");
    $pdo->exec("
        IF OBJECT_ID('dbo.zweb_actprec_det') IS NULL
        BEGIN
            CREATE TABLE dbo.zweb_actprec_det (
                lote_id int NOT NULL,
                tabla char(2) NOT NULL,
                art varchar(30) NOT NULL,
                ele1 varchar(30) NOT NULL,
                ele2 varchar(30) NOT NULL,
                ele3 varchar(30) NOT NULL,
                clave varchar(30) NOT NULL,
                precio_ant float NOT NULL,
                precio_nuevo float NOT NULL
            );
            CREATE INDEX IX_zweb_actprec_det_lote ON dbo.zweb_actprec_det (lote_id, tabla);
        END");
}

function ap_articulos(PDO $pdo): array
{
    $st = $pdo->prepare("
        SELECT RTRIM(a.art_CodGen) cod, RTRIM(ISNULL(a.art_DescGen, '')) descr,
               CAST((SELECT MAX(p.apr_PrProv) FROM ArtProv p WITH (NOLOCK) WHERE p.aprart_CodGen = a.art_CodGen) AS float) costo,
               (SELECT COUNT(*) FROM ArtProv p WITH (NOLOCK) WHERE p.aprart_CodGen = a.art_CodGen AND p.apr_PrProv <> 0) n_ap,
               CAST((SELECT MAX(l.lpr_Precio) FROM ListaPrec l WITH (NOLOCK) WHERE l.lprart_CodGen = a.art_CodGen AND l.lprdlp_Cod = '10') AS float) l10,
               CAST((SELECT MAX(l.lpr_Precio) FROM ListaPrec l WITH (NOLOCK) WHERE l.lprart_CodGen = a.art_CodGen AND l.lprdlp_Cod = '005') AS float) l005,
               CAST((SELECT MAX(l.lpr_Precio) FROM ListaPrec l WITH (NOLOCK) WHERE l.lprart_CodGen = a.art_CodGen AND l.lprdlp_Cod = '100') AS float) l100,
               (SELECT COUNT(*) FROM ListaPrec l WITH (NOLOCK) WHERE l.lprart_CodGen = a.art_CodGen AND l.lpr_Precio <> 0) n_lp
        FROM Articulos a WITH (NOLOCK)
        WHERE a.artda1_Cod = ?
        ORDER BY a.art_CodGen
    ");
    $st->execute([AP_DA1_MO]);
    $rows = $st->fetchAll();
    foreach ($rows as &$r) {
        foreach (['costo', 'l10', 'l005', 'l100'] as $k) {
            $r[$k] = $r[$k] === null ? null : (float)$r[$k];
        }
        $r['n_ap'] = (int)$r['n_ap'];
        $r['n_lp'] = (int)$r['n_lp'];
        $r['excluido_def'] = in_array(strtoupper($r['cod']), AP_EXCLUIDOS_DEF, true);
    }
    unset($r);
    return $rows;
}

function ap_historial(PDO $pdo): array
{
    if (!ap_tablas_existen($pdo)) {
        return [];
    }
    $rows = $pdo->query("
        SELECT TOP 30 lote_id, RTRIM(tipo) tipo, porc, CONVERT(varchar(19), fecha, 120) fecha, RTRIM(usuario) usuario,
               arts, filas_lp, filas_ap, ISNULL(excluidos, '') excluidos,
               CONVERT(varchar(19), deshecho, 120) deshecho, RTRIM(ISNULL(deshecho_usu, '')) deshecho_usu,
               CASE WHEN CAST(fecha AS date) = CAST(GETDATE() AS date) THEN 1 ELSE 0 END es_hoy
        FROM dbo.zweb_actprec_lote WITH (NOLOCK)
        ORDER BY lote_id DESC
    ")->fetchAll();
    $ultimoActivo = null;
    foreach ($rows as &$r) {
        $r['lote_id'] = (int)$r['lote_id'];
        $r['porc'] = (float)$r['porc'];
        if ($ultimoActivo === null && $r['deshecho'] === null) {
            $ultimoActivo = $r['lote_id'];
        }
    }
    unset($r);
    // Solo se puede deshacer la última actualización vigente Y únicamente el mismo día en que se hizo.
    foreach ($rows as &$r) {
        $r['es_hoy'] = (int)$r['es_hoy'] === 1;
        $r['deshacible'] = $r['lote_id'] === $ultimoActivo && $r['es_hoy'];
    }
    unset($r);
    return $rows;
}

function ap_porc($v): float
{
    $s = str_replace(',', '.', trim((string)$v));
    if (!preg_match('/^-?\d{1,3}(\.\d{1,4})?$/', $s)) {
        throw new InvalidArgumentException('El porcentaje no es válido (ej.: 4 o 1,9).');
    }
    $p = (float)$s;
    if ($p == 0.0 || $p <= -50 || $p > 100) {
        throw new InvalidArgumentException('El porcentaje tiene que ser distinto de 0, mayor a -50 y hasta 100.');
    }
    return $p;
}

function ap_aplicar(PDO $pdo, array $in): array
{
    $porc = ap_porc($in['porc'] ?? '');
    $factor = round(1 + $porc / 100, 6);
    $arts = array_values(array_unique(array_filter(array_map(static fn($c) => strtoupper(trim((string)$c)), (array)($in['arts'] ?? [])))));
    if (!$arts) {
        throw new InvalidArgumentException('No hay artículos tildados.');
    }
    foreach ($arts as $c) {
        if (!preg_match('/^[A-Z0-9 ._\/\-]{1,30}$/', $c)) {
            throw new InvalidArgumentException('Código de artículo inválido: ' . $c);
        }
    }
    $todos = array_map(static fn($r) => strtoupper($r['cod']), ap_articulos($pdo));
    $fuera = array_diff($arts, $todos);
    if ($fuera) {
        throw new InvalidArgumentException('Estos códigos no son mano de obra (9001): ' . implode(', ', $fuera));
    }
    $excluidos = implode(', ', array_values(array_diff($todos, $arts)));

    ap_crear_tablas($pdo);
    $pdo->exec('IF OBJECT_ID(\'tempdb..#ap_arts\') IS NOT NULL DROP TABLE #ap_arts; CREATE TABLE #ap_arts (cod varchar(30) NOT NULL PRIMARY KEY)');
    $ins = $pdo->prepare('INSERT INTO #ap_arts (cod) VALUES (?)');
    foreach ($arts as $c) {
        $ins->execute([$c]);
    }

    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare("INSERT INTO dbo.zweb_actprec_lote (tipo, porc, factor, usuario, arts, filas_lp, filas_ap, excluidos)
                             OUTPUT INSERTED.lote_id VALUES ('MO', ?, ?, ?, ?, 0, 0, ?)");
        $st->execute([$porc, $factor, ap_usuario(), count($arts), $excluidos]);
        $lote = (int)$st->fetchColumn();
        $st->closeCursor();

        // ListaPrec no se toca: Bejerman la recalcula a partir del costo de proveedor.
        $nLp = 0;

        $st = $pdo->prepare("
            INSERT INTO dbo.zweb_actprec_det (lote_id, tabla, art, ele1, ele2, ele3, clave, precio_ant, precio_nuevo)
            SELECT ?, 'AP', p.aprart_CodGen, p.aprart_CodEle1, p.aprart_CodEle2, p.aprart_CodEle3, p.aprpro_Cod,
                   p.apr_PrProv, p.apr_PrProv * CAST(? AS float)
            FROM ArtProv p WITH (UPDLOCK, HOLDLOCK)
            JOIN Articulos a ON a.art_CodGen = p.aprart_CodGen
            JOIN #ap_arts t ON t.cod = a.art_CodGen
            WHERE a.artda1_Cod = ? AND p.apr_PrProv <> 0");
        $st->execute([$lote, $factor, AP_DA1_MO]);
        $nAp = $st->rowCount();

        $st = $pdo->prepare("
            UPDATE p SET apr_PrProv = d.precio_nuevo
            FROM ArtProv p
            JOIN dbo.zweb_actprec_det d ON d.lote_id = ? AND d.tabla = 'AP' AND d.art = p.aprart_CodGen AND d.ele1 = p.aprart_CodEle1
                 AND d.ele2 = p.aprart_CodEle2 AND d.ele3 = p.aprart_CodEle3 AND d.clave = p.aprpro_Cod");
        $st->execute([$lote]);
        if ($st->rowCount() !== $nAp) {
            throw new RuntimeException("ArtProv: se esperaban $nAp filas y se actualizaron " . $st->rowCount() . '. No se grabó nada.');
        }

        $pdo->prepare('UPDATE dbo.zweb_actprec_lote SET filas_lp = ?, filas_ap = ? WHERE lote_id = ?')->execute([$nLp, $nAp, $lote]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return ['lote' => $lote, 'porc' => $porc, 'arts' => count($arts), 'filas_lp' => $nLp, 'filas_ap' => $nAp];
}

/** Lote deshacible = el último no deshecho. Devuelve cuántas filas cambiaron después del aumento (p. ej. recálculo en Bejerman). */
function ap_deshacer_previa(PDO $pdo, int $lote): array
{
    if (!ap_tablas_existen($pdo)) {
        throw new InvalidArgumentException('No hay actualizaciones registradas.');
    }
    $ult = $pdo->query('SELECT MAX(lote_id) FROM dbo.zweb_actprec_lote WHERE deshecho IS NULL')->fetchColumn();
    if ($ult === null || (int)$ult !== $lote) {
        throw new InvalidArgumentException('Solo se puede deshacer la última actualización vigente.');
    }
    // Ventana de deshacer: solo el día en que se aplicó (fecha del servidor SQL, igual que al grabar el lote).
    $esHoy = $pdo->prepare('SELECT CASE WHEN CAST(fecha AS date) = CAST(GETDATE() AS date) THEN 1 ELSE 0 END FROM dbo.zweb_actprec_lote WHERE lote_id = ?');
    $esHoy->execute([$lote]);
    if ((int)$esHoy->fetchColumn() !== 1) {
        throw new InvalidArgumentException('Solo se puede deshacer una actualización hecha hoy. Esta es de otro día.');
    }
    $st = $pdo->prepare("
        SELECT d.tabla, COUNT(*) filas,
               SUM(CASE WHEN ABS(ISNULL(CASE d.tabla WHEN 'LP' THEN l.lpr_Precio ELSE p.apr_PrProv END, -1) - d.precio_nuevo) > ? THEN 1 ELSE 0 END) cambiadas
        FROM dbo.zweb_actprec_det d
        LEFT JOIN ListaPrec l WITH (NOLOCK) ON d.tabla = 'LP' AND l.lprart_CodGen = d.art AND l.lprart_CodEle1 = d.ele1
             AND l.lprart_CodEle2 = d.ele2 AND l.lprart_CodEle3 = d.ele3 AND l.lprdlp_Cod = d.clave
        LEFT JOIN ArtProv p WITH (NOLOCK) ON d.tabla = 'AP' AND p.aprart_CodGen = d.art AND p.aprart_CodEle1 = d.ele1
             AND p.aprart_CodEle2 = d.ele2 AND p.aprart_CodEle3 = d.ele3 AND p.aprpro_Cod = d.clave
        WHERE d.lote_id = ?
        GROUP BY d.tabla");
    $st->execute([AP_TOL, $lote]);
    $out = ['lote' => $lote, 'LP' => ['filas' => 0, 'cambiadas' => 0], 'AP' => ['filas' => 0, 'cambiadas' => 0]];
    foreach ($st->fetchAll() as $r) {
        $out[trim($r['tabla'])] = ['filas' => (int)$r['filas'], 'cambiadas' => (int)$r['cambiadas']];
    }
    return $out;
}

function ap_deshacer(PDO $pdo, int $lote): array
{
    $previa = ap_deshacer_previa($pdo, $lote);
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare("
            UPDATE l SET lpr_Precio = d.precio_ant
            FROM ListaPrec l
            JOIN dbo.zweb_actprec_det d ON d.lote_id = ? AND d.tabla = 'LP' AND d.art = l.lprart_CodGen AND d.ele1 = l.lprart_CodEle1
                 AND d.ele2 = l.lprart_CodEle2 AND d.ele3 = l.lprart_CodEle3 AND d.clave = l.lprdlp_Cod");
        $st->execute([$lote]);
        $nLp = $st->rowCount();
        $st = $pdo->prepare("
            UPDATE p SET apr_PrProv = d.precio_ant
            FROM ArtProv p
            JOIN dbo.zweb_actprec_det d ON d.lote_id = ? AND d.tabla = 'AP' AND d.art = p.aprart_CodGen AND d.ele1 = p.aprart_CodEle1
                 AND d.ele2 = p.aprart_CodEle2 AND d.ele3 = p.aprart_CodEle3 AND d.clave = p.aprpro_Cod");
        $st->execute([$lote]);
        $nAp = $st->rowCount();
        $st = $pdo->prepare('UPDATE dbo.zweb_actprec_lote SET deshecho = GETDATE(), deshecho_usu = ? WHERE lote_id = ? AND deshecho IS NULL');
        $st->execute([ap_usuario(), $lote]);
        if ($st->rowCount() !== 1) {
            throw new RuntimeException('El lote ya fue deshecho por otro usuario. No se grabó nada.');
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return ['lote' => $lote, 'filas_lp' => $nLp, 'filas_ap' => $nAp, 'previa' => $previa];
}

if ($esJson) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    try {
        $pdo = ap_pdo();
        if ($esPost) {
            $in = json_decode((string)file_get_contents('php://input'), true);
            if (!is_array($in) || !hash_equals((string)$_SESSION['ap_token'], (string)($in['token'] ?? ''))) {
                throw new InvalidArgumentException('Sesión vencida: recargá la página.');
            }
            $accion = (string)($in['accion'] ?? '');
            if ($accion === 'aplicar') {
                $payload = ['ok' => true, 'resultado' => ap_aplicar($pdo, $in)];
            } elseif ($accion === 'deshacer_previa') {
                $payload = ['ok' => true, 'previa' => ap_deshacer_previa($pdo, (int)($in['lote'] ?? 0))];
            } elseif ($accion === 'deshacer') {
                $payload = ['ok' => true, 'resultado' => ap_deshacer($pdo, (int)($in['lote'] ?? 0))];
            } else {
                throw new InvalidArgumentException('Acción desconocida.');
            }
        } else {
            $payload = ['ok' => true, 'articulos' => ap_articulos($pdo), 'historial' => ap_historial($pdo), 'generado' => date('H:i:s')];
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
<title>Actualización de Precios</title>
<style>
  :root{
    --bg:#111827; --panel:#0f172a; --card:#1f2937; --card2:#273347;
    --txt:#ffffff; --txt2:#e5e7eb; --txt3:#9ca3af; --txt4:#6b7280;
    --ok:#34d399; --bad:#f87171; --chip:#1e293b; --warn:#fbbf24;
  }
  *{box-sizing:border-box}
  body{margin:0;background:var(--bg);color:var(--txt);font-family:"Segoe UI",system-ui,-apple-system,Roboto,Arial,sans-serif;font-size:14px}
  header.top{background:var(--panel);padding:14px 20px 12px;position:sticky;top:0;z-index:5;box-shadow:0 2px 10px rgba(0,0,0,.35)}
  .titlerow{display:flex;align-items:baseline;gap:14px;flex-wrap:wrap}
  h1{margin:0;font-size:20px;letter-spacing:.5px;text-transform:uppercase}
  h2{margin:18px 0 8px;font-size:14px;color:var(--txt3);text-transform:uppercase;letter-spacing:.5px}
  .tick{margin-left:auto;color:var(--txt4);font-size:12px}
  .back{display:inline-block;color:#e5e7eb;font-size:.9rem;font-weight:700;text-decoration:none;border:1px solid #64748b;
        border-radius:999px;padding:.4rem .9rem;background:#1e293b;line-height:1.2}
  .back:hover{color:#fff;border-color:#94a3b8;background:#334155}
  .tabs{display:flex;gap:6px;margin-top:12px}
  .tab{background:var(--chip);color:#94a3b8;border:1px solid transparent;border-radius:8px 8px 0 0;padding:8px 16px;font-weight:700;font-size:13px;cursor:pointer}
  .tab.on{background:#0c4a6e;color:#e0f2fe;border-color:#38bdf8}
  .tab.off{cursor:not-allowed;opacity:.55}
  .filtros{display:flex;gap:14px;flex-wrap:wrap;align-items:flex-end;margin-top:12px}
  .grp{display:flex;flex-direction:column;gap:4px}
  .grp > span{color:var(--txt4);font-size:11px;font-weight:700;text-transform:uppercase}
  .grp .fila{display:flex;gap:6px;flex-wrap:wrap}
  .inp{background:#0b1220;color:#e5e7eb;border:1px solid #334155;border-radius:8px;padding:7px 9px;font:inherit}
  .inp.porc{width:7rem;font-size:16px;font-weight:800;text-align:right}
  .inp.mal{border-color:var(--bad)}
  .buscar{width:16rem}
  .btn{background:#0a5aa8;color:#fff;border:0;border-radius:8px;padding:8px 16px;font-weight:700;cursor:pointer;font-size:13px}
  .btn.gris{background:#334155}
  .btn.rojo{background:#b91c1c}
  .btn.verde{background:#047857;font-size:14px;padding:9px 22px}
  .btn:disabled{opacity:.45;cursor:not-allowed}
  .kpis{display:flex;gap:10px;flex-wrap:wrap;margin-top:12px}
  .kpi{background:var(--chip);border-radius:10px;padding:8px 14px;min-width:110px}
  .kpi span{display:block;font-size:11px;color:var(--txt3);font-weight:600;text-transform:uppercase}
  .kpi b{font-size:18px;font-weight:800}
  .nota{color:var(--txt3);font-size:12px;margin-top:8px}
  .err{color:#fca5a5;font-size:12px;margin-top:6px;min-height:14px}
  .okmsg{color:var(--ok);font-size:13px;margin-top:6px}
  main{padding:16px}
  .wrap{background:var(--card);border-radius:14px;padding:6px 10px;overflow:auto}
  .dt{width:100%;border-collapse:collapse;font-size:13px}
  .dt th{text-align:left;color:var(--txt4);font-size:11px;font-weight:700;padding:8px;border-bottom:1px solid #334155;text-transform:uppercase;white-space:nowrap}
  .dt th.n,.dt td.n{text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap}
  .dt td{padding:6px 8px;border-bottom:1px solid rgba(51,65,85,.6)}
  .dt tr:hover td{background:rgba(255,255,255,.03)}
  .dt tr.ex td{opacity:.45}
  .dt td.cod{font-family:Consolas,monospace;color:#93c5fd;white-space:nowrap}
  .nuevo{color:var(--ok);font-weight:700}
  .flecha{color:var(--txt4);padding:0 4px}
  .vacio{text-align:center;color:var(--txt3);padding:40px 12px}
  .estado-d{color:var(--txt4)}
  .estado-v{color:var(--ok);font-weight:700}
  .modal-bg{position:fixed;inset:0;background:rgba(0,0,0,.6);display:none;align-items:center;justify-content:center;z-index:20}
  .modal{background:var(--card);border-radius:14px;padding:20px 22px;max-width:560px;width:92%;box-shadow:0 10px 40px rgba(0,0,0,.5)}
  .modal h3{margin:0 0 10px;font-size:17px}
  .modal ul{margin:8px 0 12px;padding-left:18px;color:var(--txt2);line-height:1.6}
  .modal .aviso{color:var(--warn);font-size:13px;margin:8px 0}
  .modal .acciones{display:flex;gap:8px;justify-content:flex-end;margin-top:14px}
</style>
</head>
<body>
<header class="top">
  <div class="titlerow">
    <a class="back" href="menu_sistema.php">← Menú</a>
    <h1>Actualización de Precios</h1>
    <span class="tick" id="tick"></span>
  </div>
  <div class="tabs">
    <button class="tab on" type="button">Mano de obra</button>
    <button class="tab off" type="button" title="Próximamente" disabled>Artículos (próximamente)</button>
  </div>
  <div class="filtros">
    <div class="grp"><span>Porcentaje</span><div class="fila"><input class="inp porc" id="porc" placeholder="4" inputmode="decimal" autocomplete="off"><b style="align-self:center">%</b></div></div>
    <div class="grp"><span>Buscar</span><input class="inp buscar" id="q" placeholder="Código o descripción" autocomplete="off"></div>
    <div class="grp"><span>Selección</span><div class="fila">
      <button class="btn gris" id="btnTodos" type="button">Tildar todos</button>
      <button class="btn gris" id="btnNinguno" type="button">Destildar todos</button>
    </div></div>
    <div class="grp"><span>&nbsp;</span><div class="fila">
      <button class="btn verde" id="btnActualizar" type="button" disabled>Actualizar</button>
      <button class="btn rojo" id="btnDeshacer" type="button" hidden>Deshacer</button>
    </div></div>
  </div>
  <div class="kpis">
    <div class="kpi"><span>Artículos tildados</span><b id="kArts">0</b></div>
    <div class="kpi"><span>Costos a actualizar (ArtProv)</span><b id="kAp">0</b></div>
    <div class="kpi" hidden><span>Filas listas de precios</span><b id="kLp">0</b></div>
    <div class="kpi"><span>Excluidos</span><b id="kEx">—</b></div>
  </div>
  <div class="nota">Multiplica solo el <b>costo de proveedor</b> (ArtProv · apr_PrProv) por el porcentaje, sin redondear y sin cambiar la fecha de modificación.
    Las <b>listas de precios no se tocan acá</b>: después hay que <b>actualizarlas en Bejerman</b> a partir del costo.</div>
  <div class="err" id="err"></div>
  <div class="okmsg" id="okmsg"></div>
</header>
<main>
  <div class="wrap" id="board"><div class="vacio">Cargando…</div></div>
  <h2>Historial de actualizaciones</h2>
  <div class="wrap" id="hist"></div>
</main>

<div class="modal-bg" id="modalBg"><div class="modal" id="modal"></div></div>

<script>
(function () {
  var TOKEN = <?= json_encode($_SESSION['ap_token']) ?>;
  var arts = [], hist = [], tild = {};
  var board = document.getElementById('board');

  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
  function fmt(v, dec) { return v == null ? '—' : Number(v).toLocaleString('es-AR', { minimumFractionDigits: dec, maximumFractionDigits: dec }); }
  function fAr(s) { return s ? s.slice(8, 10) + '/' + s.slice(5, 7) + '/' + s.slice(0, 4) + ' ' + s.slice(11, 16) : '—'; }
  function porc() {
    var el = document.getElementById('porc');
    var s = el.value.trim().replace(',', '.');
    if (s === '') { el.classList.remove('mal'); return null; }
    var ok = /^-?\d{1,3}(\.\d{1,4})?$/.test(s) && +s !== 0 && +s > -50 && +s <= 100;
    el.classList.toggle('mal', !ok);
    return ok ? +s : null;
  }
  function factor() { var p = porc(); return p == null ? null : Math.round((1 + p / 100) * 1e6) / 1e6; }
  function celda(v, dec, f) {
    if (v == null || v === 0) return '<td class="n">' + (v === 0 ? '0' : '—') + '</td>';
    if (f == null) return '<td class="n">' + fmt(v, dec) + '</td>';
    return '<td class="n">' + fmt(v, dec) + '<span class="flecha">→</span><span class="nuevo">' + fmt(v * f, dec) + '</span></td>';
  }
  function post(body) {
    body.token = TOKEN;
    return fetch('actualizacion_precios.php', { method: 'POST', credentials: 'same-origin', cache: 'no-store',
      headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) })
      .then(function (r) { return r.json(); })
      .then(function (j) { if (!j || !j.ok) throw new Error(j && j.error ? j.error : 'sin respuesta'); return j; });
  }

  function seleccion() { return arts.filter(function (a) { return tild[a.cod]; }); }

  function pintar() {
    var f = factor();
    var t = document.getElementById('q').value.trim().toLowerCase();
    var lista = !t ? arts : arts.filter(function (a) { return (a.cod + ' ' + a.descr).toLowerCase().indexOf(t) >= 0; });
    var sel = seleccion(), nLp = 0, nAp = 0;
    sel.forEach(function (a) { nLp += a.n_lp; nAp += a.n_ap; });
    var ex = arts.filter(function (a) { return !tild[a.cod]; }).map(function (a) { return a.cod; });
    document.getElementById('kArts').textContent = sel.length + ' / ' + arts.length;
    document.getElementById('kLp').textContent = nLp.toLocaleString('es-AR');
    document.getElementById('kAp').textContent = nAp.toLocaleString('es-AR');
    document.getElementById('kEx').textContent = ex.length ? (ex.length > 4 ? ex.slice(0, 4).join(', ') + '… (' + ex.length + ')' : ex.join(', ')) : 'ninguno';
    document.getElementById('btnActualizar').disabled = !(f && sel.length);
    if (!lista.length) { board.innerHTML = '<div class="vacio">Sin artículos.</div>'; return; }
    var html = '<table class="dt"><thead><tr><th></th><th>Código</th><th>Descripción</th><th class="n">Costo técnico (apr_PrProv)</th>' +
      '<th class="n">Lista 10 base $</th><th class="n">Lista 005 contado</th><th class="n">Lista 100 U$S</th><th class="n">Listas</th></tr></thead><tbody>';
    lista.forEach(function (a) {
      var on = !!tild[a.cod], fx = on ? f : null;
      html += '<tr class="' + (on ? '' : 'ex') + '"><td><input type="checkbox" data-cod="' + esc(a.cod) + '"' + (on ? ' checked' : '') + '></td>' +
        '<td class="cod">' + esc(a.cod) + '</td><td>' + esc(a.descr) + '</td>' +
        celda(a.costo, 2, fx) + celda(a.l10, 2, fx) + celda(a.l005, 2, fx) + celda(a.l100, 4, fx) +
        '<td class="n">' + a.n_lp + '</td></tr>';
    });
    board.innerHTML = html + '</tbody></table>';
  }

  // Botón Deshacer junto a Actualizar: solo si hay una actualización vigente hecha hoy (el servidor también lo exige).
  function pintarBtnDeshacer() {
    var b = document.getElementById('btnDeshacer');
    var h = hist.filter(function (x) { return x.deshacible; })[0];
    if (!h) { b.hidden = true; b.removeAttribute('data-lote'); return; }
    b.hidden = false;
    b.dataset.lote = h.lote_id;
    b.textContent = 'Deshacer #' + h.lote_id + ' (' + (h.porc > 0 ? '+' : '') + fmt(h.porc, 2) + '%)';
    b.title = 'Vuelve los costos al valor anterior. Solo disponible el mismo día de la actualización (hecha ' + fAr(h.fecha) + ' por ' + h.usuario + ').';
  }

  function pintarHist() {
    pintarBtnDeshacer();
    var el = document.getElementById('hist');
    if (!hist.length) { el.innerHTML = '<div class="vacio">Todavía no hay actualizaciones hechas desde la web.</div>'; return; }
    var html = '<table class="dt"><thead><tr><th>#</th><th>Fecha</th><th>Usuario</th><th>Tipo</th><th class="n">%</th><th class="n">Artículos</th>' +
      '<th class="n">Filas listas</th><th class="n">Filas costo</th><th>Excluidos</th><th>Estado</th><th></th></tr></thead><tbody>';
    hist.forEach(function (h) {
      html += '<tr><td>' + h.lote_id + '</td><td>' + fAr(h.fecha) + '</td><td>' + esc(h.usuario) + '</td><td>' + (h.tipo === 'MO' ? 'Mano de obra' : esc(h.tipo)) + '</td>' +
        '<td class="n">' + fmt(h.porc, 2) + '</td><td class="n">' + h.arts + '</td><td class="n">' + h.filas_lp + '</td><td class="n">' + h.filas_ap + '</td>' +
        '<td>' + esc(h.excluidos) + '</td>' +
        '<td>' + (h.deshecho ? '<span class="estado-d">Deshecho ' + fAr(h.deshecho) + ' (' + esc(h.deshecho_usu) + ')</span>' : '<span class="estado-v">Vigente</span>') + '</td>' +
        '<td>' + (h.deshacible ? '<button class="btn rojo" type="button" data-deshacer="' + h.lote_id + '">Deshacer</button>' : '') + '</td></tr>';
    });
    el.innerHTML = html + '</tbody></table>';
  }

  function cargar() {
    document.getElementById('tick').textContent = 'cargando…';
    return fetch('actualizacion_precios.php?format=json', { credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) { return r.json(); })
      .then(function (j) {
        if (!j || !j.ok) throw new Error(j && j.error ? j.error : 'sin respuesta');
        var primera = !arts.length;
        arts = j.articulos || [];
        hist = j.historial || [];
        if (primera) arts.forEach(function (a) { tild[a.cod] = !a.excluido_def; });
        document.getElementById('tick').textContent = 'act. ' + j.generado;
        pintar();
        pintarHist();
      })
      .catch(function (e) {
        document.getElementById('err').textContent = String(e.message || e);
        document.getElementById('tick').textContent = '';
      });
  }

  function modal(html) { document.getElementById('modal').innerHTML = html; document.getElementById('modalBg').style.display = 'flex'; }
  function cerrar() { document.getElementById('modalBg').style.display = 'none'; }

  function confirmarActualizar() {
    var p = porc(), sel = seleccion();
    if (p == null || !sel.length) return;
    var nLp = 0, nAp = 0;
    sel.forEach(function (a) { nLp += a.n_lp; nAp += a.n_ap; });
    var ex = arts.filter(function (a) { return !tild[a.cod]; }).map(function (a) { return a.cod; });
    var d = new Date();
    var hoy = d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
    var previo = hist.filter(function (h) { return !h.deshecho && h.fecha.slice(0, 10) === hoy; })[0];
    modal('<h3>Actualizar mano de obra ' + (p > 0 ? '+' : '') + fmt(p, 2) + '%</h3>' +
      '<ul><li><b>' + sel.length + '</b> artículos</li>' +
      '<li><b>' + nAp + '</b> costos de proveedor (ArtProv · apr_PrProv)</li><li>Listas de precios: <b>no se tocan</b></li><li>Excluidos: <b>' + (ex.length ? esc(ex.join(', ')) : 'ninguno') + '</b></li></ul>' +
      (previo ? '<div class="aviso">⚠ Hoy ya se aplicó ' + fmt(previo.porc, 2) + '% a las ' + previo.fecha.slice(11, 16) + ' (' + esc(previo.usuario) + '). Revisá que no sea un doble aumento.</div>' : '') +
      '<div class="aviso">Después actualizá las listas de precios en Bejerman a partir del costo.</div>' +
      '<div class="acciones"><button class="btn gris" type="button" id="mNo">Cancelar</button><button class="btn verde" type="button" id="mSi">Confirmar y actualizar</button></div>');
    document.getElementById('mNo').onclick = cerrar;
    document.getElementById('mSi').onclick = function () {
      this.disabled = true; this.textContent = 'Grabando…';
      post({ accion: 'aplicar', porc: String(p), arts: sel.map(function (a) { return a.cod; }) })
        .then(function (j) {
          var r = j.resultado;
          cerrar();
          document.getElementById('err').textContent = '';
          document.getElementById('okmsg').textContent = 'Actualización #' + r.lote + ' grabada: ' + r.arts + ' artículos, ' + r.filas_ap + ' costos. Falta actualizar las listas en Bejerman.';
          document.getElementById('porc').value = '';
          return cargar();
        })
        .catch(function (e) { cerrar(); document.getElementById('err').textContent = String(e.message || e); });
    };
  }

  function confirmarDeshacer(lote) {
    document.getElementById('err').textContent = '';
    post({ accion: 'deshacer_previa', lote: lote })
      .then(function (j) {
        var pv = j.previa, h = hist.filter(function (x) { return x.lote_id === lote; })[0] || {};
        var camb = pv.LP.cambiadas + pv.AP.cambiadas;
        modal('<h3>Deshacer actualización #' + lote + ' (' + fmt(h.porc, 2) + '%)</h3>' +
          '<ul><li>Vuelve <b>' + pv.LP.filas + '</b> precios de listas y <b>' + pv.AP.filas + '</b> costos al valor anterior.</li></ul>' +
          (camb ? '<div class="aviso">⚠ ' + camb + ' de esos valores cambiaron después del aumento (' + pv.LP.cambiadas + ' en listas, ' + pv.AP.cambiadas +
            ' en costo), por ejemplo por el recálculo en Bejerman. Igual se van a pisar con el valor anterior.</div>' : '') +
          '<div class="acciones"><button class="btn gris" type="button" id="mNo">Cancelar</button><button class="btn rojo" type="button" id="mSi">Deshacer</button></div>');
        document.getElementById('mNo').onclick = cerrar;
        document.getElementById('mSi').onclick = function () {
          this.disabled = true; this.textContent = 'Deshaciendo…';
          post({ accion: 'deshacer', lote: lote })
            .then(function (j2) {
              cerrar();
              document.getElementById('okmsg').textContent = 'Actualización #' + lote + ' deshecha: ' + j2.resultado.filas_lp + ' precios y ' + j2.resultado.filas_ap + ' costos restaurados.';
              return cargar();
            })
            .catch(function (e) { cerrar(); document.getElementById('err').textContent = String(e.message || e); });
        };
      })
      .catch(function (e) { document.getElementById('err').textContent = String(e.message || e); });
  }

  board.addEventListener('change', function (e) {
    var cb = e.target.closest('input[data-cod]');
    if (!cb) return;
    tild[cb.dataset.cod] = cb.checked;
    pintar();
  });
  document.getElementById('hist').addEventListener('click', function (e) {
    var b = e.target.closest('[data-deshacer]');
    if (b) confirmarDeshacer(+b.dataset.deshacer);
  });
  document.getElementById('porc').addEventListener('input', function () { document.getElementById('okmsg').textContent = ''; pintar(); });
  document.getElementById('q').addEventListener('input', pintar);
  document.getElementById('btnTodos').onclick = function () { arts.forEach(function (a) { tild[a.cod] = true; }); pintar(); };
  document.getElementById('btnNinguno').onclick = function () { arts.forEach(function (a) { tild[a.cod] = false; }); pintar(); };
  document.getElementById('btnActualizar').onclick = confirmarActualizar;
  document.getElementById('btnDeshacer').onclick = function () { if (this.dataset.lote) confirmarDeshacer(+this.dataset.lote); };
  document.getElementById('modalBg').addEventListener('click', function (e) { if (e.target === this) cerrar(); });
  cargar();
})();
</script>
</body>
</html>
