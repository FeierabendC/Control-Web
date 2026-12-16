<?php
/**
 * Controlar Vínculos — RT pendientes (AACabFac Tipo RT, Pendiente='S') ↔ facturas candidatas.
 * Vincular hace lo mismo que el POS al facturar un remito: AARelRemFc + Pendiente='N'
 * (+ AARmOtroCliente si la FC es de otro cliente). No toca stock: el RT ya descontó.
 *
 * ?format=json                          → RT pendientes del rango
 * ?format=json&cand=1&rts=ID,ID         → FC sin vínculo del cliente por fecha (&otros=1 → por importe, &buscar=nro)
 * ?format=json&det=NroId                → renglones
 * ?format=json&log=1                    → últimos vínculos hechos desde acá
 * POST JSON {accion:'vincular', rts:[], fc} / {accion:'deshacer', log}
 */
date_default_timezone_set('America/Argentina/Buenos_Aires');
@set_time_limit(120);

require_once __DIR__ . '/menu_sistema_auth.inc.php';

$esJson = (isset($_GET['format']) && strtolower((string)$_GET['format']) === 'json') || $_SERVER['REQUEST_METHOD'] === 'POST';
menu_sistema_require('vinculos', $esJson);

const VIN_LOG = '_log_vinculos_rt_fc';

function vin_pdo(): PDO
{
    $pdo = new PDO('sqlsrv:Server=serversql;Database=SBDABSRL;TrustServerCertificate=yes;LoginTimeout=12', 'sa', '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->setAttribute(PDO::SQLSRV_ATTR_QUERY_TIMEOUT, 90);
    return $pdo;
}

function vin_fecha(?string $s, string $def, string $campo): string
{
    if ($s === null || $s === '') {
        return $def;
    }
    $d = DateTime::createFromFormat('!Y-m-d', $s);
    if (!$d || $d->format('Y-m-d') !== $s) {
        throw new InvalidArgumentException("La fecha $campo no es válida");
    }
    return $s;
}

function vin_ids(string $s): array
{
    return array_values(array_unique(array_filter(array_map('intval', explode(',', $s)), static fn($v) => $v > 0)));
}

function vin_log_tabla(PDO $pdo): void
{
    $pdo->exec("IF OBJECT_ID('dbo." . VIN_LOG . "') IS NULL
        CREATE TABLE dbo." . VIN_LOG . " (
            Id int IDENTITY(1,1) PRIMARY KEY,
            Fecha datetime NOT NULL DEFAULT GETDATE(),
            Usuario varchar(30) NOT NULL,
            IdRemito int NOT NULL,
            IdFactura int NOT NULL,
            IdRelRemFc int NULL,
            OtroCliente bit NOT NULL DEFAULT 0,
            CliRemito varchar(10) NULL,
            CliFactura varchar(10) NULL,
            ImpRemitos money NULL,
            ImpFactura money NULL,
            Deshecho datetime NULL,
            DeshechoUsuario varchar(30) NULL
        )");
}

/** Clave de artículo: código si es específico; los genéricos (1, 105, cortos) se comparan por detalle. */
function vin_claves(array $renglones): array
{
    $s = [];
    foreach ($renglones as $d) {
        if ((float)$d['total'] <= 5) {
            continue;
        }
        $cod = strtoupper(trim((string)$d['cod']));
        if (strlen($cod) > 3) {
            $s[$cod] = true;
            continue;
        }
        $t = strtoupper((string)@iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', (string)$d['det']));
        $t = trim(preg_replace('/^OR \d+ /', '', preg_replace('/[^A-Z0-9]+/', ' ', $t)));
        if ($t !== '') {
            $s['DET:' . $t] = true;
        }
    }
    return $s;
}

function vin_detalle(PDO $pdo, array $ids): array
{
    $out = [];
    foreach (array_chunk(array_map('intval', $ids), 800) as $lote) {
        if (!$lote) {
            continue;
        }
        foreach ($pdo->query("SELECT Id, Renglon, CAST(ISNULL(Cant,0) AS float) cant, RTRIM(CodArt) cod, RTRIM(ISNULL(Detalle,'')) det,
                                     CAST(ISNULL(PreUni,0) AS float) pu, CAST(ISNULL(Total,0) AS float) total
                              FROM AADetFac WHERE Id IN (" . implode(',', $lote) . ") ORDER BY Id, Renglon") as $d) {
            $d['cant'] = (float)$d['cant'];
            $d['pu'] = round((float)$d['pu'], 2);
            $d['total'] = round((float)$d['total'], 2);
            $out[(int)$d['Id']][] = $d;
        }
    }
    return $out;
}

const VIN_SEL = "c.NroId nro_id, CONVERT(varchar(10), c.Fecha, 120) fecha, RTRIM(c.Cod_Cli) cli, RTRIM(ISNULL(cl.cli_RazSoc,'')) razon,
                 RTRIM(c.Tipo) tipo, RTRIM(ISNULL(c.Letra,'')) letra, RTRIM(c.Pto) pto, RTRIM(c.Num) num,
                 RTRIM(ISNULL(NULLIF(RTRIM(c.Usuario),''),'(sin usuario)')) usuario, RTRIM(ISNULL(c.Pendiente,'')) pendiente,
                 CAST(ISNULL(c.Total,0) AS float) total";

function vin_fila(array $r): array
{
    $r['nro_id'] = (int)$r['nro_id'];
    $r['total'] = round((float)$r['total'], 2);
    $r['comprobante'] = $r['pto'] . '-' . $r['num'];
    return $r;
}

function vin_remitos(PDO $pdo): array
{
    $desde = vin_fecha($_GET['desde'] ?? null, date('Y-m-01'), 'Desde');
    $hasta = vin_fecha($_GET['hasta'] ?? null, date('Y-m-d'), 'Hasta');
    if ($hasta < $desde) {
        [$desde, $hasta] = [$hasta, $desde];
    }
    $st = $pdo->prepare("SELECT " . VIN_SEL . "
        FROM AACabFac c LEFT JOIN Clientes cl ON cl.cli_Cod = c.Cod_Cli
        WHERE RTRIM(c.Tipo) = 'RT' AND RTRIM(ISNULL(c.Pendiente,'')) = 'S'
          AND c.Fecha >= ? AND c.Fecha < DATEADD(day, 1, ?)
        ORDER BY c.Fecha, c.Cod_Cli, c.Num");
    $st->execute([$desde, $hasta]);
    return ['desde' => $desde, 'hasta' => $hasta, 'remitos' => array_map('vin_fila', $st->fetchAll())];
}

function vin_candidatas(PDO $pdo): array
{
    $ids = vin_ids((string)($_GET['rts'] ?? ''));
    $buscar = preg_replace('/\D/', '', (string)($_GET['buscar'] ?? ''));
    if (!$ids && $buscar === '') {
        return ['facturas' => [], 'suma_rt' => 0];
    }
    $rts = [];
    if ($ids) {
        $rts = array_map('vin_fila', $pdo->query("SELECT " . VIN_SEL . " FROM AACabFac c LEFT JOIN Clientes cl ON cl.cli_Cod = c.Cod_Cli
            WHERE c.NroId IN (" . implode(',', $ids) . ") AND RTRIM(c.Tipo) = 'RT'")->fetchAll());
    }
    $sumaRt = round(array_sum(array_column($rts, 'total')), 2);
    $clis = array_values(array_unique(array_column($rts, 'cli')));
    $fechaRt = $rts ? min(array_column($rts, 'fecha')) : '';
    $minFecha = $rts ? date('Y-m-d', strtotime($fechaRt . ' -15 days')) : '2000-01-01';
    // Por defecto: todas las FC pendientes (sin vínculo) del cliente del RT. “Otros clientes”: por importe parecido, cualquier cliente.
    $otros = ($_GET['otros'] ?? '') === '1' && $sumaRt > 0;

    $cond = [];
    $p = [];
    if ($otros) {
        $tol = max(1, $sumaRt * 0.03);
        $cond[] = "(c.Fecha >= ? AND c.Total BETWEEN ? AND ?)";
        array_push($p, $minFecha, $sumaRt - $tol, $sumaRt + $tol);
    } elseif ($clis) {
        $cond[] = "(RTRIM(c.Cod_Cli) IN (" . implode(',', array_fill(0, count($clis), '?')) . "))";
        array_push($p, ...$clis);
    }
    if ($buscar !== '') {
        $cond[] = "(RTRIM(c.Num) LIKE ?)";
        $p[] = '%' . substr($buscar, -8);
    }
    $libres = " AND NOT EXISTS (SELECT 1 FROM AARelRemFc r WHERE r.IdFactura = c.NroId)
                AND NOT EXISTS (SELECT 1 FROM AARelOrFc o WHERE o.IdFactura = c.NroId)";
    $st = $pdo->prepare("SELECT TOP 1000 " . VIN_SEL . ",
            (SELECT COUNT(*) FROM AARelRemFc r WHERE r.IdFactura = c.NroId) rel_rt,
            (SELECT COUNT(*) FROM AARelOrFc o WHERE o.IdFactura = c.NroId) rel_or
        FROM AACabFac c LEFT JOIN Clientes cl ON cl.cli_Cod = c.Cod_Cli
        WHERE RTRIM(c.Tipo) IN ('FC','FC1') AND (" . implode(' OR ', $cond) . ")$libres
        ORDER BY c.Fecha DESC");
    $st->execute($p);
    $fcs = array_map('vin_fila', $st->fetchAll());

    $det = vin_detalle($pdo, array_merge($ids, array_column($fcs, 'nro_id')));
    $claveRt = [];
    foreach ($ids as $id) {
        $claveRt += vin_claves($det[$id] ?? []);
    }
    $out = [];
    foreach ($fcs as $f) {
        $comunes = $claveRt ? count(array_intersect_key($claveRt, vin_claves($det[$f['nro_id']] ?? []))) : 0;
        $f['rel_rt'] = (int)$f['rel_rt'];
        $f['rel_or'] = (int)$f['rel_or'];
        $f['dif'] = round($f['total'] - $sumaRt, 2);
        $f['items_pct'] = $claveRt ? (int)round($comunes * 100 / count($claveRt)) : 0;
        $f['otro_cliente'] = $clis && !in_array($f['cli'], $clis, true);
        $f['dias'] = $rts ? (int)round((strtotime($f['fecha']) - strtotime($fechaRt)) / 86400) : 0;
        $f['buscada'] = $buscar !== '' && str_ends_with(ltrim($f['num'], '0'), ltrim(substr($buscar, -8), '0'));
        $out[] = $f;
    }
    usort($out, static fn($a, $b) => $b['buscada'] <=> $a['buscada']
        ?: ($otros ? abs($a['dif']) <=> abs($b['dif']) : 0)
        ?: strcmp($a['fecha'], $b['fecha']) ?: $a['nro_id'] <=> $b['nro_id']);
    return ['facturas' => $out, 'suma_rt' => $sumaRt, 'clientes' => $clis, 'fecha_rt' => $fechaRt, 'modo' => $otros ? 'importe' : 'cliente', 'desde_fc' => $otros ? $minFecha : ''];
}

function vin_usuario(): string
{
    return substr(strtoupper((string)($_SESSION['menu_sistema_user'] ?? 'WEB')), 0, 30);
}

function vin_vincular(PDO $pdo, array $rtIds, int $fcId): array
{
    if (!$rtIds || $fcId <= 0) {
        throw new InvalidArgumentException('Elegí al menos un RT y una factura');
    }
    vin_log_tabla($pdo);
    $fc = $pdo->query("SELECT NroId, RTRIM(Tipo) tipo, RTRIM(Cod_Cli) cli, CAST(Total AS float) total FROM AACabFac WHERE NroId = " . $fcId)->fetch();
    if (!$fc || !in_array($fc['tipo'], ['FC', 'FC1'], true)) {
        throw new InvalidArgumentException('La factura elegida no existe o no es FC / FC1');
    }
    $rts = $pdo->query("SELECT NroId, RTRIM(Tipo) tipo, RTRIM(Cod_Cli) cli, RTRIM(ISNULL(Pendiente,'')) pend, CAST(Total AS float) total,
                               RTRIM(Pto)+'-'+RTRIM(Num) comp,
                               (SELECT COUNT(*) FROM AARelRemFc r WHERE r.IdRemito = c.NroId) rel
                        FROM AACabFac c WHERE NroId IN (" . implode(',', $rtIds) . ")")->fetchAll();
    if (count($rts) !== count($rtIds)) {
        throw new InvalidArgumentException('Algún RT ya no existe');
    }
    foreach ($rts as $r) {
        if ($r['tipo'] !== 'RT') {
            throw new InvalidArgumentException("El {$r['comp']} no es un RT");
        }
        if ($r['pend'] !== 'S' || (int)$r['rel'] > 0) {
            throw new InvalidArgumentException("El RT {$r['comp']} ya no está pendiente o ya tiene factura: refrescá la lista");
        }
    }
    $sumaRt = round(array_sum(array_map(static fn($r) => (float)$r['total'], $rts)), 2);
    $usu = vin_usuario();

    $pdo->beginTransaction();
    try {
        $insRel = $pdo->prepare("INSERT INTO AARelRemFc (IdFactura, IdRemito) OUTPUT INSERTED.Id VALUES (?, ?)");
        $updPend = $pdo->prepare("UPDATE AACabFac SET Pendiente = 'N' WHERE NroId = ? AND RTRIM(ISNULL(Pendiente,'')) = 'S'");
        $insOtro = $pdo->prepare("INSERT INTO AARmOtroCliente (CodigoClienteNuevo, IdRemito, CodigoClienteAnterior, IdFactura) VALUES (?, ?, ?, ?)");
        $insLog = $pdo->prepare("INSERT INTO dbo." . VIN_LOG . " (Usuario, IdRemito, IdFactura, IdRelRemFc, OtroCliente, CliRemito, CliFactura, ImpRemitos, ImpFactura)
                                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
        foreach ($rts as $r) {
            $insRel->execute([$fcId, (int)$r['NroId']]);
            $relId = (int)$insRel->fetchColumn();
            $insRel->closeCursor();
            $updPend->execute([(int)$r['NroId']]);
            if ($updPend->rowCount() !== 1) {
                throw new RuntimeException("El RT {$r['comp']} cambió mientras se grababa");
            }
            $otro = $r['cli'] !== $fc['cli'];
            if ($otro) {
                $insOtro->execute([$fc['cli'], (int)$r['NroId'], $r['cli'], $fcId]);
            }
            $insLog->execute([$usu, (int)$r['NroId'], $fcId, $relId ?: null, $otro ? 1 : 0, $r['cli'], $fc['cli'], $sumaRt, round((float)$fc['total'], 2)]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return ['vinculados' => count($rts), 'dif' => round((float)$fc['total'] - $sumaRt, 2)];
}

function vin_deshacer(PDO $pdo, int $logId): array
{
    vin_log_tabla($pdo);
    $l = $pdo->query("SELECT * FROM dbo." . VIN_LOG . " WHERE Id = " . $logId . " AND Deshecho IS NULL")->fetch();
    if (!$l) {
        throw new InvalidArgumentException('Ese vínculo no existe o ya se deshizo');
    }
    $rem = (int)$l['IdRemito'];
    $fac = (int)$l['IdFactura'];
    $pdo->beginTransaction();
    try {
        $del = $pdo->prepare("DELETE FROM AARelRemFc WHERE IdRemito = ? AND IdFactura = ?" . ($l['IdRelRemFc'] ? ' AND Id = ?' : ''));
        $del->execute($l['IdRelRemFc'] ? [$rem, $fac, (int)$l['IdRelRemFc']] : [$rem, $fac]);
        if ($del->rowCount() < 1) {
            throw new RuntimeException('El vínculo ya no está en AARelRemFc: no se toca nada');
        }
        if (!(int)$pdo->query("SELECT COUNT(*) FROM AARelRemFc WHERE IdRemito = $rem")->fetchColumn()) {
            $pdo->exec("UPDATE AACabFac SET Pendiente = 'S' WHERE NroId = $rem AND RTRIM(Tipo) = 'RT'");
        }
        if ((int)$l['OtroCliente']) {
            $pdo->prepare("DELETE FROM AARmOtroCliente WHERE IdRemito = ? AND IdFactura = ?")->execute([$rem, $fac]);
        }
        $pdo->prepare("UPDATE dbo." . VIN_LOG . " SET Deshecho = GETDATE(), DeshechoUsuario = ? WHERE Id = ?")->execute([vin_usuario(), $logId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return ['ok' => true];
}

function vin_log(PDO $pdo): array
{
    vin_log_tabla($pdo);
    $rows = $pdo->query("SELECT TOP 40 l.Id id, CONVERT(varchar(16), l.Fecha, 120) fecha, l.Usuario usuario, l.OtroCliente otro,
            CAST(l.ImpRemitos AS float) imp_rt, CAST(l.ImpFactura AS float) imp_fc, CONVERT(varchar(16), l.Deshecho, 120) deshecho, l.DeshechoUsuario desh_usu,
            RTRIM(r.Pto)+'-'+RTRIM(r.Num) rt, RTRIM(r.Cod_Cli) rt_cli, CAST(r.Total AS float) rt_total,
            RTRIM(f.Tipo)+' '+RTRIM(ISNULL(f.Letra,''))+' '+RTRIM(f.Pto)+'-'+RTRIM(f.Num) fc, RTRIM(f.Cod_Cli) fc_cli
        FROM dbo." . VIN_LOG . " l
        LEFT JOIN AACabFac r ON r.NroId = l.IdRemito
        LEFT JOIN AACabFac f ON f.NroId = l.IdFactura
        ORDER BY l.Id DESC")->fetchAll();
    foreach ($rows as &$r) {
        $r['id'] = (int)$r['id'];
        $r['otro'] = (int)$r['otro'] === 1;
        foreach (['imp_rt', 'imp_fc', 'rt_total'] as $k) {
            $r[$k] = round((float)$r[$k], 2);
        }
    }
    unset($r);
    return $rows;
}

if ($esJson) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    try {
        $pdo = vin_pdo();
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
            $accion = (string)($in['accion'] ?? '');
            if ($accion === 'vincular') {
                $payload = ['ok' => true] + vin_vincular($pdo, vin_ids(implode(',', (array)($in['rts'] ?? []))), (int)($in['fc'] ?? 0));
            } elseif ($accion === 'deshacer') {
                $payload = vin_deshacer($pdo, (int)($in['log'] ?? 0));
            } else {
                throw new InvalidArgumentException('Acción desconocida');
            }
        } elseif (isset($_GET['det'])) {
            $id = (int)$_GET['det'];
            $payload = ['ok' => true, 'renglones' => vin_detalle($pdo, [$id])[$id] ?? []];
        } elseif (isset($_GET['cand'])) {
            $payload = ['ok' => true] + vin_candidatas($pdo);
        } elseif (isset($_GET['log'])) {
            $payload = ['ok' => true, 'log' => vin_log($pdo)];
        } else {
            $payload = ['ok' => true, 'generado' => date('H:i:s')] + vin_remitos($pdo);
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
<title>Controlar Vínculos</title>
<style>
  :root{--bg:#e8eef5;--ink:#16324a;--muted:#5b6f82;--card:#fff;--line:#d7e2ec;--accent:#0d74d1;--accent2:#0a5aa8;--soft:#f3f8fd;--ok:#067647;--okbg:#e7f6ee;--warn:#8a5a12;--warnbg:#fdf3e1;--bad:#b42318;--badbg:#fbeae8}
  *{box-sizing:border-box}
  body{margin:0;background:var(--bg);color:var(--ink);font-family:"Segoe UI",system-ui,sans-serif;font-size:14px}
  header.top{background:#fff;border-bottom:1px solid var(--line);padding:12px 20px;position:sticky;top:0;z-index:5;box-shadow:0 2px 10px rgba(5,40,90,.06)}
  .titlerow{display:flex;align-items:center;gap:14px;flex-wrap:wrap}
  h1{margin:0;font-size:20px;color:var(--accent2)}
  .sub{color:var(--muted);font-size:13px}
  .back{color:var(--accent2);font-weight:700;text-decoration:none;border:1px solid var(--line);border-radius:999px;padding:.4rem .9rem;background:#fff}
  .back:hover{background:#eef6ff}
  .filtros{display:flex;gap:14px;flex-wrap:wrap;align-items:flex-end;margin-top:10px}
  .grp{display:flex;flex-direction:column;gap:4px}
  .grp>span{color:var(--muted);font-size:11px;font-weight:700;text-transform:uppercase}
  .fila{display:flex;gap:6px;flex-wrap:wrap;align-items:center}
  .fechabox{position:relative;display:flex;align-items:center}
  .fechabox input.ftxt{border:1px solid var(--line);border-radius:8px;padding:7px 34px 7px 9px;font:inherit;width:9.2rem;color:var(--ink)}
  .fechabox input.ftxt.mal{border-color:var(--bad);background:var(--badbg)}
  .fechabox button{position:absolute;right:4px;background:transparent;border:0;cursor:pointer;font-size:15px;padding:4px}
  .fechabox input.fcal{position:absolute;right:0;bottom:0;width:1px;height:1px;opacity:0;border:0;padding:0}
  .pill{background:#fff;color:var(--muted);border:1px solid var(--line);border-radius:999px;padding:6px 12px;font-weight:700;font-size:12.5px;cursor:pointer}
  .pill.on{background:var(--accent2);color:#fff;border-color:var(--accent2)}
  .pill[disabled]{cursor:default}
  .btn{background:var(--accent);color:#fff;border:0;border-radius:10px;padding:8px 16px;font-weight:700;cursor:pointer;font-size:13px}
  .btn:hover{filter:brightness(1.05)}
  .btn.gris{background:#fff;color:var(--accent2);border:1px solid var(--line)}
  .btn.verde{background:#067647}
  .btn[disabled]{background:#c7d3df;color:#fff;cursor:not-allowed;border-color:#c7d3df}
  .err{color:var(--bad);font-size:12.5px;margin-top:6px;min-height:14px}
  main{padding:14px 16px 110px;display:grid;grid-template-columns:1fr 1fr;gap:14px;align-items:start}
  @media (max-width:1100px){main{grid-template-columns:1fr}}
  .card{background:var(--card);border:1px solid var(--line);border-radius:14px;padding:12px 14px;min-width:0}
  .card h2{margin:0;font-size:15px;display:flex;align-items:center;gap:8px;flex-wrap:wrap}
  .card h2 .n{background:var(--soft);color:var(--accent2);border-radius:999px;padding:1px 9px;font-size:12px}
  .card .tools{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin:10px 0 8px}
  .card .tools input[type=text]{flex:1;min-width:160px;border:1px solid var(--line);border-radius:8px;padding:7px 9px;font:inherit}
  .card .tools label{display:flex;align-items:center;gap:5px;color:var(--muted);font-size:12.5px;cursor:pointer}
  .lista{max-height:calc(100vh - 330px);min-height:240px;overflow:auto;border:1px solid var(--line);border-radius:10px}
  table.l{width:100%;border-collapse:collapse;font-size:13px}
  table.l th{position:sticky;top:0;background:var(--soft);text-align:left;color:var(--muted);font-size:11px;font-weight:700;padding:6px 8px;border-bottom:1px solid var(--line);text-transform:uppercase;white-space:nowrap;z-index:1}
  table.l td{padding:6px 8px;border-bottom:1px solid #eef3f8;vertical-align:top}
  table.l tr.r{cursor:pointer}
  table.l tr.r:hover td{background:#f7fbff}
  table.l tr.sel td{background:#e6f1fc}
  table.l .mon{text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap}
  table.l .cli{color:var(--muted);font-size:12px}
  table.l tr.det td{background:#fafcfe;color:#334e68;font-size:12px;padding:4px 10px 8px 34px}
  table.ren{width:100%;border-collapse:collapse}
  table.ren td{border:0!important;padding:2px 6px!important;background:transparent!important}
  .ver{border:0;background:transparent;color:var(--accent);cursor:pointer;font-size:12px;padding:0 2px}
  .tag{display:inline-block;border-radius:6px;padding:1px 6px;font-size:11px;font-weight:700;margin:2px 3px 0 0;white-space:nowrap}
  .tag.ok{background:var(--okbg);color:var(--ok)} .tag.warn{background:var(--warnbg);color:var(--warn)} .tag.bad{background:var(--badbg);color:var(--bad)} .tag.info{background:var(--soft);color:var(--accent2)}
  .vacio{padding:30px 12px;text-align:center;color:var(--muted)}
  .barra{position:fixed;left:0;right:0;bottom:0;background:#fff;border-top:1px solid var(--line);box-shadow:0 -6px 18px rgba(5,40,90,.08);padding:10px 20px;display:flex;gap:18px;align-items:center;flex-wrap:wrap;z-index:6}
  .barra .k{display:flex;flex-direction:column}
  .barra .k span{font-size:11px;color:var(--muted);font-weight:700;text-transform:uppercase}
  .barra .k b{font-size:17px;font-variant-numeric:tabular-nums}
  .barra .dif.ok b{color:var(--ok)} .barra .dif.bad b{color:var(--bad)}
  .barra .acc{margin-left:auto;display:flex;gap:8px}
  .hist{grid-column:1/-1}
  dialog{border:0;border-radius:16px;padding:0;width:min(640px,96vw);box-shadow:0 18px 40px rgba(5,40,90,.28);color:var(--ink)}
  dialog::backdrop{background:rgba(10,30,55,.45)}
  .dlg{padding:18px 20px}
  .dlg h3{margin:0 0 8px;font-size:18px}
  .aviso{border-radius:10px;padding:9px 12px;margin:8px 0;font-size:13.5px}
  .aviso.warn{background:var(--warnbg);color:var(--warn);border:1px solid #f0d9ae}
  .aviso.bad{background:var(--badbg);color:var(--bad);border:1px solid #efc6c0}
  .aviso.ok{background:var(--okbg);color:var(--ok);border:1px solid #bfe5cf}
  .dlg .acc{display:flex;justify-content:flex-end;gap:8px;margin-top:14px}
  .resumen td{padding:3px 8px}
</style>
</head>
<body>
<header class="top">
  <div class="titlerow">
    <a class="back" href="menu_sistema.php">← Menú</a>
    <h1>Controlar Vínculos</h1>
    <span class="sub">Elegí uno o más RT pendientes a la izquierda y la factura a la derecha</span>
  </div>
  <div class="filtros">
    <div class="grp"><span>Desde</span><div class="fechabox"><input class="ftxt" id="desde" placeholder="dd/mm/aaaa" maxlength="10" inputmode="numeric" autocomplete="off"><button type="button" data-cal="desde" title="Calendario">📅</button><input type="date" class="fcal" id="desdeCal" tabindex="-1"></div></div>
    <div class="grp"><span>Hasta</span><div class="fechabox"><input class="ftxt" id="hasta" placeholder="dd/mm/aaaa" maxlength="10" inputmode="numeric" autocomplete="off"><button type="button" data-cal="hasta" title="Calendario">📅</button><input type="date" class="fcal" id="hastaCal" tabindex="-1"></div></div>
    <div class="grp"><span>Comprobantes</span><div class="fila"><button class="pill on" disabled>RT pendientes</button></div></div>
    <div class="grp"><span>&nbsp;</span><div class="fila"><button class="btn" id="btnBuscar">Buscar</button></div></div>
  </div>
  <div class="err" id="err"></div>
</header>

<main>
  <section class="card">
    <h2>Remitos pendientes <span class="n" id="nRt">0</span></h2>
    <div class="tools">
      <input type="text" id="filtroRt" placeholder="Filtrar por cliente, número o usuario…">
      <button class="btn gris" id="limpiarRt" type="button">Limpiar selección</button>
    </div>
    <div class="lista" id="listaRt"><div class="vacio">Buscá un rango de fechas.</div></div>
  </section>

  <section class="card">
    <h2>Facturas candidatas <span class="n" id="nFc">0</span> <span class="sub" id="fcInfo"></span></h2>
    <div class="tools">
      <input type="text" id="buscarFc" placeholder="Buscar FC por número (ej. 0003-8954)…">
      <label><input type="checkbox" id="chkOtros"> Otros clientes con importe parecido</label>
    </div>
    <div class="lista" id="listaFc"><div class="vacio">Elegí uno o más RT para ver las facturas posibles.</div></div>
  </section>

  <section class="card hist">
    <h2>Vínculos hechos desde esta página</h2>
    <div class="lista" id="hist" style="min-height:0;max-height:300px;margin-top:10px"><div class="vacio">—</div></div>
  </section>
</main>

<div class="barra">
  <div class="k"><span>RT elegidos</span><b id="bRt">0 · $ 0,00</b></div>
  <div class="k"><span>Factura</span><b id="bFc">—</b></div>
  <div class="k dif" id="bDifBox"><span>Diferencia</span><b id="bDif">—</b></div>
  <div class="acc"><button class="btn verde" id="btnVincular" disabled>Vincular</button></div>
</div>

<dialog id="dlg"><div class="dlg" id="dlgBody"></div></dialog>

<script>
(function () {
  var remitos = [], facturas = [], sumaRt = 0;
  var selRt = {}, selFc = null, detCache = {};
  var dlg = document.getElementById('dlg');

  function $(id) { return document.getElementById(id); }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
  function money(v) { return Number(v || 0).toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function fAr(s) { return s ? s.slice(8, 10) + '/' + s.slice(5, 7) + '/' + s.slice(0, 4) : '—'; }
  function iso(d) { return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); }
  function isoAAr(s) { return /^\d{4}-\d{2}-\d{2}$/.test(s || '') ? s.slice(8, 10) + '/' + s.slice(5, 7) + '/' + s.slice(0, 4) : ''; }
  function api(q) { return fetch('controlar_vinculos.php?format=json&' + q, { credentials: 'same-origin', cache: 'no-store' }).then(function (r) { return r.json(); }); }
  function post(body) {
    return fetch('controlar_vinculos.php?format=json', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) })
      .then(function (r) { return r.json(); });
  }

  // dd/mm/aaaa (también d/m/aa); si el día se pasa del mes lo baja al último (31/09 → 30/09).
  function normalizarFecha(id) {
    var el = $(id), v = el.value.trim();
    var m = v.match(/^(\d{1,2})[\/\-.](\d{1,2})[\/\-.](\d{2}|\d{4})$/) || v.match(/^(\d{2})(\d{2})(\d{4}|\d{2})$/);
    if (!m) { el.classList.add('mal'); return ''; }
    var d = +m[1], mes = +m[2], a = +m[3];
    if (a < 100) a += 2000;
    if (mes < 1 || mes > 12 || d < 1 || a < 2000 || a > 2100) { el.classList.add('mal'); return ''; }
    d = Math.min(d, new Date(a, mes, 0).getDate());
    var s = a + '-' + String(mes).padStart(2, '0') + '-' + String(d).padStart(2, '0');
    el.value = isoAAr(s); el.classList.remove('mal');
    return s;
  }
  function renglonesHtml(rs) {
    if (!rs.length) return 'sin renglones';
    return '<table class="ren">' + rs.map(function (d) {
      return '<tr><td>' + esc(d.cod) + '</td><td>' + esc(d.det) + '</td><td class="mon">' + Number(d.cant).toLocaleString('es-AR') +
        ' × $ ' + money(d.pu) + '</td><td class="mon">$ ' + money(d.total) + '</td></tr>';
    }).join('') + '</table>';
  }
  function toggleDet(tr, id, cols) {
    var sig = tr.nextElementSibling;
    if (sig && sig.classList.contains('det')) { sig.remove(); return; }
    var det = document.createElement('tr');
    det.className = 'det';
    det.innerHTML = '<td colspan="' + cols + '">cargando…</td>';
    tr.after(det);
    (detCache[id] ? Promise.resolve({ ok: true, renglones: detCache[id] }) : api('det=' + id)).then(function (j) {
      if (!j.ok) { det.innerHTML = '<td colspan="' + cols + '">' + esc(j.error) + '</td>'; return; }
      detCache[id] = j.renglones;
      det.innerHTML = '<td colspan="' + cols + '">' + renglonesHtml(j.renglones) + '</td>';
    });
  }

  // ---------- RT ----------
  function rtVisibles() {
    var t = $('filtroRt').value.trim().toLowerCase();
    if (!t) return remitos;
    return remitos.filter(function (r) {
      return selRt[r.nro_id] || (r.cli + ' ' + r.razon + ' ' + r.comprobante + ' ' + r.usuario).toLowerCase().indexOf(t) >= 0;
    });
  }
  function pintarRt() {
    var vis = rtVisibles();
    $('nRt').textContent = remitos.length + (vis.length !== remitos.length ? ' · ' + vis.length + ' visibles' : '');
    if (!vis.length) { $('listaRt').innerHTML = '<div class="vacio">' + (remitos.length ? 'Nada coincide con el filtro.' : 'No hay RT pendientes en ese rango.') + '</div>'; return; }
    $('listaRt').innerHTML = '<table class="l"><thead><tr><th></th><th>Fecha</th><th>RT</th><th>Cliente</th><th>Usuario</th><th style="text-align:right">Total</th></tr></thead><tbody>' +
      vis.map(function (r) {
        var on = !!selRt[r.nro_id];
        return '<tr class="r' + (on ? ' sel' : '') + '" data-id="' + r.nro_id + '"><td><input type="checkbox"' + (on ? ' checked' : '') + '></td>' +
          '<td>' + fAr(r.fecha) + '</td><td><b>' + esc(r.comprobante) + '</b> <button class="ver" data-det="' + r.nro_id + '" title="Ver renglones">▸ ítems</button></td>' +
          '<td>' + esc(r.razon) + '<div class="cli">' + esc(r.cli) + '</div></td><td>' + esc(r.usuario) + '</td><td class="mon">$ ' + money(r.total) + '</td></tr>';
      }).join('') + '</tbody></table>';
  }
  $('listaRt').addEventListener('click', function (e) {
    var tr = e.target.closest('tr.r');
    if (!tr) return;
    var id = +tr.dataset.id;
    if (e.target.closest('[data-det]')) { toggleDet(tr, id, 6); return; }
    if (selRt[id]) delete selRt[id]; else selRt[id] = remitos.find(function (r) { return r.nro_id === id; });
    selFc = null;
    pintarRt(); barra(); candidatas();
  });
  $('filtroRt').addEventListener('input', pintarRt);
  $('limpiarRt').onclick = function () { selRt = {}; selFc = null; pintarRt(); barra(); candidatas(); };

  function cargarRt() {
    var d = normalizarFecha('desde'), h = normalizarFecha('hasta');
    if (!d || !h) { $('err').textContent = 'Revisá las fechas: escribilas como dd/mm/aaaa'; return; }
    $('err').textContent = '';
    $('listaRt').innerHTML = '<div class="vacio">cargando…</div>';
    try { history.replaceState(null, '', 'controlar_vinculos.php?desde=' + d + '&hasta=' + h); } catch (e) {}
    api('desde=' + d + '&hasta=' + h).then(function (j) {
      if (!j.ok) throw new Error(j.error);
      remitos = j.remitos.map(function (r) { r.total = Number(r.total) || 0; return r; });
      var vigentes = {};
      remitos.forEach(function (r) { if (selRt[r.nro_id]) vigentes[r.nro_id] = r; });
      selRt = vigentes;
      pintarRt(); barra(); candidatas();
    }).catch(function (e) { $('err').textContent = String(e.message || e); $('listaRt').innerHTML = ''; });
  }

  // ---------- FC ----------
  var reqFc = 0, tBuscar = null;
  function candidatas() {
    var ids = Object.keys(selRt), buscar = $('buscarFc').value.replace(/\D/g, '');
    if (!ids.length && !buscar) {
      facturas = []; sumaRt = 0; $('nFc').textContent = '0'; $('fcInfo').textContent = '';
      $('listaFc').innerHTML = '<div class="vacio">Elegí uno o más RT para ver las facturas posibles.</div>';
      return;
    }
    var n = ++reqFc;
    $('listaFc').innerHTML = '<div class="vacio">buscando facturas…</div>';
    api('cand=1&rts=' + ids.join(',') + '&otros=' + ($('chkOtros').checked ? 1 : 0) + '&buscar=' + encodeURIComponent(buscar))
      .then(function (j) {
        if (n !== reqFc) return;
        if (!j.ok) throw new Error(j.error);
        facturas = j.facturas.map(function (f) { f.total = Number(f.total) || 0; f.dif = Number(f.dif) || 0; return f; });
        sumaRt = Number(j.suma_rt) || 0;
        $('fcInfo').textContent = !ids.length ? '' : j.modo === 'importe'
          ? '· cualquier cliente, importe ±3%, del ' + fAr(j.desde_fc) + ' en adelante, más parecidas primero'
          : '· pendientes de vincular del cliente, por fecha';
        if (selFc && !facturas.some(function (f) { return f.nro_id === selFc.nro_id; })) selFc = null;
        pintarFc(); barra();
        if (j.modo === 'cliente' && !buscar) {
          var primera = $('listaFc').querySelector('tr.desde-rt');
          if (primera) $('listaFc').scrollTop = Math.max(0, primera.offsetTop - 40);
        }
      })
      .catch(function (e) { if (n === reqFc) $('listaFc').innerHTML = '<div class="vacio">' + esc(e.message || e) + '</div>'; });
  }
  function tags(f) {
    var t = '', hayRt = Object.keys(selRt).length > 0;
    if (f.buscada) t += '<span class="tag info">buscada</span>';
    if (hayRt) {
      if (Math.abs(f.dif) <= 1) t += '<span class="tag ok">importe exacto</span>';
      else if (sumaRt && Math.abs(f.dif) / sumaRt <= 0.03) t += '<span class="tag warn">importe ±3%</span>';
      if (f.items_pct >= 100) t += '<span class="tag ok">mismos artículos</span>';
      else if (f.items_pct > 0) t += '<span class="tag warn">artículos ' + f.items_pct + '%</span>';
      if (f.otro_cliente) t += '<span class="tag bad">otro cliente</span>';
      if (f.dias < 0) t += '<span class="tag info">anterior al RT</span>';
      else if (f.dias > 120) t += '<span class="tag info">' + f.dias + ' días después</span>';
    }
    return t;
  }
  function pintarFc() {
    $('nFc').textContent = facturas.length;
    if (!facturas.length) { $('listaFc').innerHTML = '<div class="vacio">' + ($('chkOtros').checked ? 'No hay facturas sin vincular con importe parecido.' : 'Ese cliente no tiene facturas pendientes de vincular. Probá “Otros clientes con importe parecido” o buscá por número.') + '</div>'; return; }
    var marcada = false;
    $('listaFc').innerHTML = '<table class="l"><thead><tr><th></th><th>Fecha</th><th>Factura</th><th>Cliente</th><th style="text-align:right">Total</th><th style="text-align:right">Dif.</th></tr></thead><tbody>' +
      facturas.map(function (f) {
        var on = selFc && selFc.nro_id === f.nro_id;
        var desde = !marcada && f.dias >= 0 && (marcada = true);
        return '<tr class="r' + (on ? ' sel' : '') + (desde ? ' desde-rt' : '') + '" data-id="' + f.nro_id + '"><td><input type="checkbox"' + (on ? ' checked' : '') + '></td>' +
          '<td>' + fAr(f.fecha) + '</td><td><b>' + esc(f.tipo + ' ' + f.letra + ' ' + f.comprobante) + '</b> <button class="ver" data-det="' + f.nro_id + '">▸ ítems</button><div>' + tags(f) + '</div></td>' +
          '<td>' + esc(f.razon) + '<div class="cli">' + esc(f.cli) + ' · ' + esc(f.usuario) + '</div></td><td class="mon">$ ' + money(f.total) + '</td>' +
          '<td class="mon" style="color:' + (Math.abs(f.dif) <= 1 ? 'var(--ok)' : 'var(--bad)') + '">' + (Object.keys(selRt).length ? '$ ' + money(f.dif) : '') + '</td></tr>';
      }).join('') + '</tbody></table>';
  }
  $('listaFc').addEventListener('click', function (e) {
    var tr = e.target.closest('tr.r');
    if (!tr) return;
    var id = +tr.dataset.id;
    if (e.target.closest('[data-det]')) { toggleDet(tr, id, 6); return; }
    selFc = selFc && selFc.nro_id === id ? null : (facturas.find(function (f) { return f.nro_id === id; }) || null);
    pintarFc(); barra();
  });
  $('chkOtros').onchange = candidatas;
  $('buscarFc').addEventListener('input', function () { clearTimeout(tBuscar); tBuscar = setTimeout(candidatas, 400); });

  // ---------- barra / vincular ----------
  function elegidos() { return Object.keys(selRt).map(function (k) { return selRt[k]; }); }
  function barra() {
    var rs = elegidos(), tot = rs.reduce(function (s, r) { return s + r.total; }, 0);
    $('bRt').textContent = rs.length + ' · $ ' + money(tot);
    $('bFc').textContent = selFc ? selFc.tipo + ' ' + selFc.letra + ' ' + selFc.comprobante + ' · $ ' + money(selFc.total) : '—';
    var box = $('bDifBox');
    box.classList.remove('ok', 'bad');
    if (selFc && rs.length) {
      var d = selFc.total - tot;
      $('bDif').textContent = '$ ' + money(d);
      box.classList.add(Math.abs(d) <= 1 ? 'ok' : 'bad');
    } else $('bDif').textContent = '—';
    $('btnVincular').disabled = !(selFc && rs.length);
  }

  $('btnVincular').onclick = function () {
    var rs = elegidos(), tot = rs.reduce(function (s, r) { return s + r.total; }, 0), d = selFc.total - tot;
    var avisos = '';
    if (Math.abs(d) > 1) avisos += '<div class="aviso bad"><b>Los importes no coinciden.</b> RT $ ' + money(tot) + ' contra factura $ ' + money(selFc.total) + ' (diferencia $ ' + money(d) + ').</div>';
    else avisos += '<div class="aviso ok">Los importes coinciden.</div>';
    var otros = rs.filter(function (r) { return r.cli !== selFc.cli; });
    if (otros.length) avisos += '<div class="aviso warn">La factura es de <b>' + esc(selFc.cli + ' ' + selFc.razon) + '</b> y ' + (otros.length === 1 ? 'el RT es' : otros.length + ' RT son') + ' de otro cliente. Se graba también “remito facturado a otro cliente”, como hace el POS.</div>';
    $('dlgBody').innerHTML = '<h3>¿Vincular?</h3>' +
      '<table class="resumen">' + rs.map(function (r) { return '<tr><td>RT ' + esc(r.comprobante) + '</td><td>' + fAr(r.fecha) + '</td><td>' + esc(r.razon) + '</td><td class="mon">$ ' + money(r.total) + '</td></tr>'; }).join('') +
      '<tr><td colspan="4" style="border-top:1px solid var(--line)"></td></tr><tr><td><b>' + esc(selFc.tipo + ' ' + selFc.letra + ' ' + selFc.comprobante) + '</b></td><td>' + fAr(selFc.fecha) + '</td><td>' + esc(selFc.razon) + '</td><td class="mon"><b>$ ' + money(selFc.total) + '</b></td></tr></table>' +
      avisos + '<div class="aviso ok" style="background:#f3f8fd;color:#334e68;border-color:var(--line)">Se graba la relación remito-factura y el RT deja de estar pendiente. No se mueve stock (el RT ya lo descontó).</div>' +
      '<div class="acc"><button class="btn gris" id="dCancel">Cancelar</button><button class="btn ' + (Math.abs(d) > 1 ? '' : 'verde') + '" id="dOk">' + (Math.abs(d) > 1 ? 'Aceptar y guardar igual' : 'Aceptar') + '</button></div>';
    $('dCancel').onclick = function () { dlg.close(); };
    $('dOk').onclick = function () {
      this.disabled = true; this.textContent = 'Guardando…';
      post({ accion: 'vincular', rts: rs.map(function (r) { return r.nro_id; }), fc: selFc.nro_id }).then(function (j) {
        if (!j.ok) throw new Error(j.error);
        dlg.close();
        selRt = {}; selFc = null;
        cargarRt(); cargarLog();
      }).catch(function (e) {
        $('dlgBody').insertAdjacentHTML('beforeend', '<div class="aviso bad">' + esc(e.message || e) + '</div>');
        $('dOk').disabled = false; $('dOk').textContent = 'Reintentar';
      });
    };
    dlg.showModal();
  };

  // ---------- historial ----------
  function cargarLog() {
    api('log=1').then(function (j) {
      if (!j.ok) { $('hist').innerHTML = '<div class="vacio">' + esc(j.error) + '</div>'; return; }
      if (!j.log.length) { $('hist').innerHTML = '<div class="vacio">Todavía no se vinculó nada desde acá.</div>'; return; }
      $('hist').innerHTML = '<table class="l"><thead><tr><th>Cuándo</th><th>Usuario</th><th>RT</th><th>Factura</th><th style="text-align:right">RT $</th><th style="text-align:right">FC $</th><th></th></tr></thead><tbody>' +
        j.log.map(function (l) {
          return '<tr><td>' + fAr(l.fecha) + ' ' + l.fecha.slice(11) + '</td><td>' + esc(l.usuario) + '</td><td>' + esc(l.rt) + '<div class="cli">' + esc(l.rt_cli) + '</div></td>' +
            '<td>' + esc(l.fc) + '<div class="cli">' + esc(l.fc_cli) + (l.otro ? ' · otro cliente' : '') + '</div></td>' +
            '<td class="mon">$ ' + money(l.rt_total) + '</td><td class="mon">$ ' + money(l.imp_fc) + '</td>' +
            '<td>' + (l.deshecho ? '<span class="tag info">deshecho ' + fAr(l.deshecho) + ' ' + esc(l.desh_usu || '') + '</span>' : '<button class="btn gris" data-undo="' + l.id + '" style="padding:4px 10px">Deshacer</button>') + '</td></tr>';
        }).join('') + '</tbody></table>';
    });
  }
  $('hist').addEventListener('click', function (e) {
    var b = e.target.closest('[data-undo]');
    if (!b || !confirm('¿Deshacer este vínculo? El RT vuelve a quedar pendiente.')) return;
    b.disabled = true;
    post({ accion: 'deshacer', log: +b.dataset.undo }).then(function (j) {
      if (!j.ok) throw new Error(j.error);
      cargarLog(); cargarRt();
    }).catch(function (err) { alert(err.message || err); b.disabled = false; });
  });

  // ---------- inicio ----------
  $('btnBuscar').onclick = cargarRt;
  var p = new URLSearchParams(location.search), hoy = new Date();
  $('desde').value = isoAAr(p.get('desde') || iso(new Date(hoy.getFullYear(), hoy.getMonth(), 1)));
  $('hasta').value = isoAAr(p.get('hasta') || iso(hoy));
  ['desde', 'hasta'].forEach(function (id) {
    var el = $(id), cal = $(id + 'Cal');
    el.addEventListener('blur', function () { normalizarFecha(id); });
    el.addEventListener('keydown', function (e) { if (e.key === 'Enter') cargarRt(); });
    el.addEventListener('input', function (e) {
      if (!/^\d$/.test(e.data || '')) return;
      if (/^\d{2}$/.test(el.value) || /^\d{1,2}\/\d{2}$/.test(el.value)) el.value += '/';
    });
    cal.addEventListener('change', function () { if (cal.value) { el.value = isoAAr(cal.value); normalizarFecha(id); } });
  });
  document.querySelectorAll('[data-cal]').forEach(function (b) {
    b.onclick = function () {
      var cal = $(b.dataset.cal + 'Cal');
      cal.value = normalizarFecha(b.dataset.cal) || '';
      if (typeof cal.showPicker === 'function') { try { cal.showPicker(); return; } catch (e) {} }
      cal.focus(); cal.click();
    };
  });
  cargarRt();
  cargarLog();
})();
</script>
</body>
</html>
