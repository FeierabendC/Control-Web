<?php
/**
 * Control Bejerman y Litoral — neto discriminado como el Tablero ("Todos"), comprobantes de Bejerman (0004) y Litoral (0003),
 * presupuestos (AACabNP) de Litoral/Bejerman y comprobantes para revisar cuando el detalle tiene una palabra clave.
 * ?format=json → datos · ?csv=xlsx → Excel. Solo lectura sobre serversql / SBDABSRL.
 */
date_default_timezone_set('America/Argentina/Buenos_Aires');
@set_time_limit(180);

require_once __DIR__ . '/menu_sistema_auth.inc.php';

$esJson = isset($_GET['format']) && strtolower((string)$_GET['format']) === 'json';
$esCsv = isset($_GET['csv']);
menu_sistema_require('control_sectores', $esJson);

const CS_BEJ = '0004';
const CS_LIT = '0003';
const CS_CLAVE = '/ABONO|CERTIFICADO|RENOVACI|LITORAL/i';

function cs_pdo(): PDO
{
    $pdo = new PDO('sqlsrv:Server=serversql;Database=SBDABSRL;TrustServerCertificate=yes;LoginTimeout=12', 'sa', '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->setAttribute(PDO::SQLSRV_ATTR_QUERY_TIMEOUT, 150);
    return $pdo;
}

function cs_fecha(?string $s, string $def, string $campo): string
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

function cs_filtros(): array
{
    $desde = cs_fecha($_GET['desde'] ?? null, date('Y-m-01'), 'Desde');
    $hasta = cs_fecha($_GET['hasta'] ?? null, date('Y-m-d'), 'Hasta');
    if ($hasta < $desde) {
        [$desde, $hasta] = [$hasta, $desde];
    }
    return ['desde' => $desde, 'hasta' => $hasta];
}

/** Sector discriminado del renglón, igual que el Tablero ("Todos"). */
function cs_sector_disc(string $pry, string $rub): string
{
    if ($pry === '') {
        return 'SIN';
    }
    $mueve = $rub === 'VVVV' || (ctype_digit($rub) && (int)$rub < 9000);
    if ($pry !== '0001' && $mueve) {
        return $pry === '0002' ? '0002ST' : '0001';
    }
    return $pry;
}

/** Proyecto que corresponde según el texto del renglón; null si no tiene palabra clave, '' si es abono sin saber de quién. */
function cs_pry_clave(string $cod, string $descr): ?string
{
    if ($cod === '1205' || stripos($descr, 'OPORTUNIDAD') !== false) {
        return CS_BEJ;
    }
    if (in_array($cod, ['LITORAL', '151501'], true)) {
        return CS_LIT;
    }
    if (!preg_match(CS_CLAVE, $descr)) {
        return null;
    }
    if (stripos($descr, 'ABONO') !== false && stripos($descr, 'LITORAL') === false) {
        return '';
    }
    return CS_LIT;
}

function cs_datos(PDO $pdo, array $f): array
{
    $proy = [];
    foreach ($pdo->query('SELECT RTRIM(pry_Cod) c, RTRIM(pry_Desc) d FROM Proyectos') as $r) {
        $proy[$r['c']] = $r['d'];
    }
    $nomPry = static fn($k) => $k === '' ? 'Sin proyecto' : ($proy[$k] ?? $k);

    // Renglones como Sectores Discriminados: pto 1 neto del renglón, pto 2 total de la factura prorrateado.
    $st = $pdo->prepare("
        WITH L AS (
            SELECT C.cve_ID id, RTRIM(I.iveart_CodGen) cod, RTRIM(ISNULL(I.ive_Desc, '')) descr,
                   RTRIM(ISNULL(A.artda1_cod, '')) rub, CAST(I.ive_NetoLoc AS float) monto
            FROM CabVenta C
            JOIN ItemVta I ON I.ivecve_ID = C.cve_ID
            JOIN Articulos A ON I.iveart_CodGen = A.art_CodGen
            WHERE C.cvepre_Cod = '0001' AND C.cve_FEmision BETWEEN ? AND ?
              AND I.ive_TipoTasa <> 0 AND C.cvetco_Cod NOT IN ('RFC', 'RFI')
              AND EXISTS (SELECT 1 FROM DetIvaVta D WHERE D.divcve_ID = C.cve_ID AND D.div_Tasa1 <> 0)
            UNION ALL
            SELECT C.cve_ID, RTRIM(I.iveart_CodGen), RTRIM(ISNULL(I.ive_Desc, '')), RTRIM(ISNULL(A.artda1_cod, '')),
                   CAST(C.cve_ImpMonLoc * ((I.ive_NetoLoc + I.ive_IInscLoc) /
                        NULLIF(SUM(I.ive_NetoLoc + I.ive_IInscLoc) OVER (PARTITION BY C.cve_ID), 0)) AS float)
            FROM CabVenta C
            JOIN ItemVta I ON I.ivecve_ID = C.cve_ID
            JOIN Articulos A ON I.iveart_CodGen = A.art_CodGen
            WHERE C.cvepre_Cod = '0002' AND C.cve_FEmision BETWEEN ? AND ?
              AND C.cvetco_Cod NOT IN ('RI', 'RFC', 'RFI')
        )
        SELECT L.id, L.cod, L.descr, L.rub, ISNULL(L.monto, 0) monto FROM L
    ");
    $st->execute([$f['desde'], $f['hasta'], $f['desde'], $f['hasta']]);
    $lineas = [];
    foreach ($st->fetchAll() as $r) {
        $lineas[(int)$r['id']][] = ['cod' => strtoupper($r['cod']), 'descr' => $r['descr'], 'rub' => $r['rub'], 'monto' => (float)$r['monto']];
    }

    $st = $pdo->prepare("
        SELECT C.cve_ID id, RTRIM(C.cvetco_Cod) tco, RTRIM(ISNULL(C.cve_Letra, '')) letra,
               RTRIM(ISNULL(C.cve_CodPvt, '')) pvt, RTRIM(ISNULL(C.cve_Nro, '')) nro,
               CONVERT(varchar(10), C.cve_FEmision, 120) fecha, RTRIM(ISNULL(V.ven_Desc, C.cveven_Cod)) ven,
               RTRIM(ISNULL(C.cvecli_RazSoc, '')) cli, RTRIM(ISNULL(C.cvepry_Cod, '')) pry,
               CAST(ISNULL(C.cve_SaldoMonLoc, 0) AS float) saldo
        FROM CabVenta C
        LEFT JOIN Vendedor V ON V.ven_Cod = C.cveven_Cod
        WHERE C.cve_FEmision BETWEEN ? AND ? AND C.cvetco_Cod NOT IN ('RFC', 'RFI')
          AND C.cvepre_Cod IN ('0001', '0002')
    ");
    $st->execute([$f['desde'], $f['hasta']]);

    $neto = [CS_BEJ => 0.0, CS_LIT => 0.0];
    $comps = [];
    $revisar = [];
    foreach ($st->fetchAll() as $c) {
        $id = (int)$c['id'];
        if (empty($lineas[$id])) {
            continue;
        }
        $pry = $c['pry'];
        $enSector = 0.0;
        $total = 0.0;
        $ren = [];
        $motivos = [];
        $sugiere = null;
        foreach ($lineas[$id] as $l) {
            $s = cs_sector_disc($pry, $l['rub']);
            if ($s === CS_BEJ || $s === CS_LIT) {
                $neto[$s] += $l['monto'];
            }
            if ($s === $pry) {
                $enSector += $l['monto'];
            }
            $total += $l['monto'];
            $ren[] = ['cod' => $l['cod'], 'descr' => $l['descr'], 'rub' => $l['rub'], 'monto' => round($l['monto'], 2), 'sector' => $s];

            $esp = cs_pry_clave($l['cod'], $l['descr']);
            if ($esp === null) {
                continue;
            }
            if ($pry === '') {
                $motivos[] = 'sin proyecto y el renglón dice “' . $l['descr'] . '”';
                $sugiere = $esp;
            } elseif ($esp !== '' && $pry !== $esp) {
                $motivos[] = 'está en ' . $nomPry($pry) . ' y el renglón dice “' . $l['descr'] . '”';
                $sugiere = $esp;
            } elseif ($s !== $pry) {
                $motivos[] = 'el código ' . $l['cod'] . ' (rubro ' . ($l['rub'] ?: '—') . ') manda “' . $l['descr'] . '” a Salón';
                $sugiere = 'COD' . $pry;
            }
        }

        $comp = [
            'id' => $id,
            'comp' => $c['tco'] . '-' . $c['letra'] . '-' . $c['pvt'] . '-' . $c['nro'],
            'fecha' => $c['fecha'],
            'ven' => $c['ven'],
            'cli' => $c['cli'],
            'pry' => $pry,
            'pry_desc' => $nomPry($pry),
            'neto' => round($enSector, 2),
            'total' => round($total, 2),
            'saldo' => round((float)$c['saldo'], 2),
            'lineas' => $ren,
        ];
        if ($pry === CS_BEJ || $pry === CS_LIT) {
            $comps[] = $comp;
        }
        if ($motivos) {
            $comp['motivo'] = implode(' · ', array_unique($motivos));
            $comp['sugerencia'] = $sugiere === null || $sugiere === '' ? 'Litoral o Bejerman'
                : (str_starts_with($sugiere, 'COD') ? 'Usar código ' . (substr($sugiere, 3) === CS_BEJ ? '1205' : 'LITORAL') : $nomPry($sugiere));
            $revisar[] = $comp;
        }
    }
    $orden = static fn($a, $b) => [$a['fecha'], $a['comp']] <=> [$b['fecha'], $b['comp']];
    usort($comps, $orden);
    usort($revisar, $orden);

    return [
        'proyectos' => $proy,
        'neto' => array_map(static fn($v) => round($v, 2), $neto),
        'comprobantes' => $comps,
        'revisar' => $revisar,
        'presupuestos' => cs_presupuestos($pdo, $f, $nomPry),
    ];
}

/** Presupuestos del período con renglones de Litoral/Bejerman y si después tienen factura. */
function cs_presupuestos(PDO $pdo, array $f, callable $nomPry): array
{
    $st = $pdo->prepare("
        SELECT c.NroId id, RTRIM(c.Pto) + '-' + RTRIM(c.Num) pr, CONVERT(varchar(10), c.Fecha, 120) fecha,
               RTRIM(c.Cod_Cli) cli_cod, RTRIM(ISNULL(cl.cli_RazSoc, '')) cli, RTRIM(ISNULL(V.ven_Desc, c.Cod_Vend)) ven,
               RTRIM(ISNULL(c.Usuario, '')) usuario, CAST(c.Neto AS float) neto, CAST(c.Total AS float) total,
               RTRIM(ISNULL(c.EstadoActual, '')) estado,
               fc.comp fc_comp, CONVERT(varchar(10), fc.fecha, 120) fc_fecha,
               CASE WHEN EXISTS (SELECT 1 FROM AACabNPFC x WHERE x.IdPresupuesto = c.NroId) THEN 1 ELSE 0 END vinculado
        FROM AACabNP c
        LEFT JOIN Clientes cl ON cl.cli_Cod = c.Cod_Cli
        LEFT JOIN Vendedor V ON V.ven_Cod = c.Cod_Vend
        OUTER APPLY (
            SELECT TOP 1 RTRIM(F.cvetco_Cod) + '-' + RTRIM(F.cve_Letra) + '-' + RTRIM(F.cve_CodPvt) + '-' + RTRIM(F.cve_Nro) comp, F.cve_FEmision fecha
            FROM CabVenta F
            WHERE F.cve_CodCli = c.Cod_Cli AND F.cvetco_Cod LIKE 'FC%'
              AND F.cve_FEmision >= CAST(c.Fecha AS date) AND F.cve_FEmision < DATEADD(day, 31, c.Fecha)
              AND ABS(F.cve_ImpMonLoc - c.Total) < 1
            ORDER BY F.cve_FEmision
        ) fc
        WHERE c.Tipo = 'PR' AND c.Fecha >= ? AND c.Fecha < DATEADD(day, 1, ?)
          AND EXISTS (SELECT 1 FROM AADetNP d WHERE d.Id = c.NroId AND (
                d.CodArt IN ('LITORAL', '151501', '1205') OR d.Detalle LIKE '%LITORAL%' OR d.Detalle LIKE '%ABONO%'
             OR d.Detalle LIKE '%CERTIFICADO%' OR d.Detalle LIKE '%RENOVACI%'))
        ORDER BY c.Fecha
    ");
    $st->execute([$f['desde'], $f['hasta']]);
    $cabs = $st->fetchAll();
    if (!$cabs) {
        return [];
    }
    $ids = implode(',', array_map(static fn($r) => (int)$r['id'], $cabs));
    $det = [];
    foreach ($pdo->query("SELECT Id, RTRIM(CodArt) cod, RTRIM(ISNULL(Detalle, '')) descr, CAST(Cant * PreUni AS float) imp FROM AADetNP WHERE Id IN ($ids) ORDER BY Id, Renglon") as $r) {
        $det[(int)$r['Id']][] = ['cod' => strtoupper($r['cod']), 'descr' => $r['descr'], 'monto' => round((float)$r['imp'], 2)];
    }
    return array_map(static function ($r) use ($det, $nomPry) {
        $ls = $det[(int)$r['id']] ?? [];
        $pry = CS_LIT;
        foreach ($ls as $l) {
            if (cs_pry_clave($l['cod'], $l['descr']) === CS_BEJ) {
                $pry = CS_BEJ;
            }
        }
        $facturado = $r['fc_comp'] !== null || (int)$r['vinculado'] === 1 || stripos($r['estado'], 'FACTUR') !== false;
        return [
            'id' => (int)$r['id'], 'pr' => $r['pr'], 'fecha' => $r['fecha'], 'cli' => $r['cli'], 'cli_cod' => $r['cli_cod'],
            'ven' => $r['ven'], 'usuario' => $r['usuario'], 'neto' => round((float)$r['neto'], 2), 'total' => round((float)$r['total'], 2),
            'pry' => $pry, 'pry_desc' => $nomPry($pry), 'estado' => $r['estado'],
            'facturado' => $facturado,
            'fc' => $r['fc_comp'] !== null ? $r['fc_comp'] . ' del ' . substr($r['fc_fecha'], 8, 2) . '/' . substr($r['fc_fecha'], 5, 2) : ($facturado ? 'figura facturado' : ''),
            'lineas' => $ls,
        ];
    }, $cabs);
}

if ($esCsv) {
    try {
        $f = cs_filtros();
    } catch (InvalidArgumentException $e) {
        http_response_code(400);
        header('Content-Type: text/plain; charset=utf-8');
        echo $e->getMessage();
        exit;
    }
    require_once __DIR__ . '/xlsx_simple.inc.php';
    $d = cs_datos(cs_pdo(), $f);
    $sumar = array_map('intval', array_filter(explode(',', (string)($_GET['sumar'] ?? ''))));
    $fAr = static fn($s) => substr($s, 8, 2) . '/' . substr($s, 5, 2) . '/' . substr($s, 0, 4);
    $titulo = 'Bejerman y Litoral del ' . $fAr($f['desde']) . ' al ' . $fAr($f['hasta']);

    $prSuma = static fn($k) => array_sum(array_map(static fn($p) => $p['pry'] === $k && in_array($p['id'], $sumar, true) ? $p['neto'] : 0, $d['presupuestos']));
    $resumen = [];
    foreach ([CS_BEJ => 'Bejerman', CS_LIT => 'Litoral'] as $k => $n) {
        $resumen[] = [$n, $d['neto'][$k], $prSuma($k), $d['neto'][$k] + $prSuma($k)];
    }
    $fila = static fn($c) => [$c['fecha'], $c['comp'], $c['cli'], $c['ven'], implode(' / ', array_unique(array_column($c['lineas'], 'descr'))), $c['neto'], $c['saldo']];
    $cols = [['Fecha', 'fecha', 11], ['Comprobante', 'texto', 20], ['Cliente', 'texto', 36], ['Vendedor', 'texto', 18], ['Detalle', 'texto', 50], ['Neto', 'money', 16], ['Saldo', 'money', 15]];
    $bin = xlsx_generar([
        [
            'nombre' => 'Resumen', 'titulo' => $titulo, 'activa' => true,
            'cols' => [['Sector', 'texto', 14], ['Neto discriminado', 'money', 20], ['Presupuestos sumados', 'money', 22], ['Total', 'money', 18]],
            'filas' => $resumen, 'totales' => [1 => true, 2 => true, 3 => true],
        ],
        ['nombre' => 'Bejerman', 'titulo' => $titulo . ' — Bejerman', 'cols' => $cols,
         'filas' => array_map($fila, array_values(array_filter($d['comprobantes'], static fn($c) => $c['pry'] === CS_BEJ))), 'totales' => [5 => true, 6 => true]],
        ['nombre' => 'Litoral', 'titulo' => $titulo . ' — Litoral', 'cols' => $cols,
         'filas' => array_map($fila, array_values(array_filter($d['comprobantes'], static fn($c) => $c['pry'] === CS_LIT))), 'totales' => [5 => true, 6 => true]],
        [
            'nombre' => 'Presupuestos', 'titulo' => $titulo . ' — presupuestos de Litoral / Bejerman',
            'cols' => [['Fecha', 'fecha', 11], ['Presupuesto', 'texto', 16], ['Cliente', 'texto', 34], ['Vendedor', 'texto', 18], ['Sector', 'texto', 12],
                       ['Detalle', 'texto', 46], ['Neto', 'money', 15], ['Factura', 'texto', 28], ['Sumado', 'texto', 9]],
            'filas' => array_map(static fn($p) => [$p['fecha'], $p['pr'], $p['cli'], $p['ven'], $p['pry_desc'], implode(' / ', array_column($p['lineas'], 'descr')), $p['neto'],
                $p['fc'] ?: 'Sin factura', in_array($p['id'], $sumar, true) ? 'Sí' : ''], $d['presupuestos']),
            'totales' => [6 => true],
        ],
        [
            'nombre' => 'Para revisar', 'titulo' => $titulo . ' — proyecto o código para revisar',
            'cols' => [['Fecha', 'fecha', 11], ['Comprobante', 'texto', 20], ['Cliente', 'texto', 34], ['Vendedor', 'texto', 18], ['Proyecto', 'texto', 16],
                       ['Sugerencia', 'texto', 18], ['Motivo', 'texto', 60], ['Neto', 'money', 16]],
            'filas' => array_map(static fn($c) => [$c['fecha'], $c['comp'], $c['cli'], $c['ven'], $c['pry_desc'], $c['sugerencia'], $c['motivo'], $c['total']], $d['revisar']),
            'totales' => [7 => true],
        ],
    ]);
    $nombre = 'Bejerman_Litoral_' . str_replace('-', '', $f['desde']) . '_' . str_replace('-', '', $f['hasta']) . '.xlsx';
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
        $f = cs_filtros();
        $payload = ['ok' => true, 'filtros' => $f] + cs_datos(cs_pdo(), $f) + ['generado' => date('H:i:s')];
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
<title>Control Bejerman y Litoral</title>
<style>
  :root{
    --bg:#111827; --panel:#0f172a; --card:#1f2937;
    --txt:#ffffff; --txt3:#9ca3af; --txt4:#6b7280;
    --bad:#f87171; --warn:#fbbf24; --chip:#1e293b;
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
  .btn{background:#0a5aa8;color:#fff;border:0;border-radius:8px;padding:8px 16px;font-weight:700;cursor:pointer;font-size:13px;text-decoration:none;display:inline-block}
  .btn.gris{background:#334155}
  .kpis{display:flex;gap:10px;flex-wrap:wrap;margin-top:12px}
  .kpi{background:var(--chip);border-radius:10px;padding:8px 14px;min-width:190px}
  .kpi span{display:block;font-size:11px;color:var(--txt3);font-weight:600;text-transform:uppercase}
  .kpi b{font-size:20px;font-weight:800;font-variant-numeric:tabular-nums}
  .kpi small{display:block;color:var(--txt4);font-size:11.5px;margin-top:2px}
  .kpi.real{background:#0c4a6e}
  .err{color:#fca5a5;font-size:12px;margin-top:6px;min-height:14px}
  main{padding:16px;display:flex;flex-direction:column;gap:16px}
  section.box{background:var(--card);border-radius:14px;padding:4px 10px 10px;overflow:auto}
  section.box h2{font-size:15px;margin:10px 4px 4px;display:flex;align-items:baseline;gap:10px;cursor:pointer;user-select:none}
  section.box h2 .cnt{color:var(--txt3);font-size:12.5px;font-weight:600}
  section.box h2 .tot{margin-left:auto;font-variant-numeric:tabular-nums}
  section.box h2::before{content:'▾';color:var(--txt4);font-size:12px}
  section.box.cerrado h2::before{content:'▸'}
  section.box.cerrado .cuerpo{display:none}
  .ayuda{color:var(--txt3);font-size:12.5px;margin:4px 4px 8px;line-height:1.45}
  .dt{width:100%;border-collapse:collapse;font-size:13px}
  .dt th{text-align:left;color:var(--txt4);font-size:11px;font-weight:700;padding:8px;border-bottom:1px solid #334155;text-transform:uppercase;white-space:nowrap}
  .dt td{padding:7px 8px;border-bottom:1px solid rgba(51,65,85,.6);vertical-align:top}
  .dt .n{text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap}
  .dt tr.c{cursor:pointer} .dt tr.c:hover td{background:rgba(255,255,255,.03)}
  .dt tfoot td{font-weight:800;border-top:2px solid #334155;border-bottom:0}
  .dt tr.det td{background:#0b1220;color:#cbd5e1;font-size:12.5px}
  .dt table.ren{width:100%;border-collapse:collapse}
  .dt table.ren td{border:0;padding:3px 6px;background:transparent}
  .comp{font-family:Consolas,monospace;white-space:nowrap}
  .tag{display:inline-block;padding:1px 7px;border-radius:6px;font-size:11px;font-weight:800;white-space:nowrap}
  .tag.ok{background:#14532d;color:#bbf7d0} .tag.no{background:#78350f;color:#fde68a}
  .sug{color:#86efac;font-weight:700}
  .neg{color:var(--bad)}
  .mueve{color:var(--warn)}
  .vacio{color:var(--txt3);padding:14px 6px}
  input[type=checkbox]{width:16px;height:16px;accent-color:#38bdf8;cursor:pointer}
</style>
</head>
<body>
<header class="top">
  <div class="titlerow">
    <a class="back" href="menu_sistema.php">← Menú</a>
    <h1>Control Bejerman y Litoral</h1>
    <span class="fecha" id="rango">—</span>
    <span class="tick" id="tick"></span>
  </div>
  <div class="filtros">
    <div class="grp"><span>Desde</span><div class="fechabox"><input class="ftxt" id="desde" placeholder="dd/mm/aaaa" maxlength="10" inputmode="numeric" autocomplete="off"><button type="button" data-cal="desde" title="Calendario">📅</button><input type="date" class="fcal" id="desdeCal" tabindex="-1"></div></div>
    <div class="grp"><span>Hasta</span><div class="fechabox"><input class="ftxt" id="hasta" placeholder="dd/mm/aaaa" maxlength="10" inputmode="numeric" autocomplete="off"><button type="button" data-cal="hasta" title="Calendario">📅</button><input type="date" class="fcal" id="hastaCal" tabindex="-1"></div></div>
    <div class="grp"><span>&nbsp;</span><div class="fila">
      <button class="btn" id="btnBuscar">Buscar</button>
      <a class="btn gris" id="btnExcel" href="#">Descargar Excel</a>
    </div></div>
  </div>
  <div class="kpis">
    <div class="kpi real"><span>Bejerman</span><b id="kBej">—</b><small id="kBejA"></small></div>
    <div class="kpi real"><span>Litoral</span><b id="kLit">—</b><small id="kLitA"></small></div>
    <div class="kpi"><span>Presupuestos sin factura</span><b id="kPr">—</b><small id="kPrA"></small></div>
  </div>
  <div class="err" id="err"></div>
</header>
<main id="board"><section class="box"><div class="vacio">Cargando…</div></section></main>

<script>
(function () {
  var board = document.getElementById('board');
  var D = null;
  var sumar = {};
  var abiertos = {};
  var cerrados = {};

  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
  function money(v) { return '$ ' + Number(v || 0).toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function m(v) { return '<span class="' + (v < 0 ? 'neg' : '') + '">' + money(v) + '</span>'; }
  function fAr(s) { return s ? s.slice(8, 10) + '/' + s.slice(5, 7) + '/' + s.slice(0, 4) : '—'; }
  function iso(d) { return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); }
  function isoAAr(s) { return /^\d{4}-\d{2}-\d{2}$/.test(s || '') ? s.slice(8, 10) + '/' + s.slice(5, 7) + '/' + s.slice(0, 4) : ''; }
  function sum(arr, f) { return arr.reduce(function (s, x) { return s + f(x); }, 0); }
  function detalle(ls) { return ls.map(function (l) { return l.descr; }).filter(function (v, i, a) { return v && a.indexOf(v) === i; }).join(' / '); }

  function normalizarFecha(id) {
    var el = document.getElementById(id);
    var v = el.value.trim();
    var mm = v.match(/^(\d{1,2})[\/\-.](\d{1,2})[\/\-.](\d{2}|\d{4})$/) || v.match(/^(\d{2})(\d{2})(\d{4}|\d{2})$/);
    if (!mm) { el.classList.add('mal'); return ''; }
    var d = +mm[1], mes = +mm[2], a = +mm[3];
    if (a < 100) a += 2000;
    if (mes < 1 || mes > 12 || d < 1 || a < 2000 || a > 2100) { el.classList.add('mal'); return ''; }
    var ult = new Date(a, mes, 0).getDate();
    if (d > ult) d = ult;
    var s = a + '-' + String(mes).padStart(2, '0') + '-' + String(d).padStart(2, '0');
    el.value = isoAAr(s);
    el.classList.remove('mal');
    return s;
  }
  function qs() { return 'desde=' + encodeURIComponent(normalizarFecha('desde')) + '&hasta=' + encodeURIComponent(normalizarFecha('hasta')); }

  function prSumado(k) { return sum(D.presupuestos, function (p) { return p.pry === k && sumar[p.id] ? p.neto : 0; }); }

  function kpis() {
    var pb = prSumado('0004'), pl = prSumado('0003');
    document.getElementById('kBej').textContent = money(D.neto['0004'] + pb);
    document.getElementById('kBejA').textContent = 'neto discriminado' + (pb ? ' + ' + money(pb) + ' de presupuestos' : '');
    document.getElementById('kLit').textContent = money(D.neto['0003'] + pl);
    document.getElementById('kLitA').textContent = 'neto discriminado' + (pl ? ' + ' + money(pl) + ' de presupuestos' : '');
    var sin = D.presupuestos.filter(function (p) { return !p.facturado; });
    document.getElementById('kPr').textContent = money(sum(sin, function (p) { return p.neto; }));
    document.getElementById('kPrA').textContent = sin.length + ' de ' + D.presupuestos.length + ' presupuestos';
  }

  function renglones(c) {
    return '<table class="ren">' + c.lineas.map(function (l) {
      var mueve = l.sector && l.sector !== c.pry && c.pry !== '' && c.pry !== '0001';
      return '<tr><td class="comp">' + esc(l.cod) + '</td><td>' + esc(l.descr) + '</td><td>' + (l.rub !== undefined ? 'rubro ' + esc(l.rub || '—') : '') + '</td><td class="n">' + m(l.monto) + '</td>' +
        '<td>' + (mueve ? '<span class="mueve">→ va a Salón</span>' : '') + '</td></tr>';
    }).join('') + '</table>';
  }

  function seccion(key, titulo, cnt, tot, cuerpo) {
    return '<section class="box' + (cerrados[key] ? ' cerrado' : '') + '" data-sec="' + key + '"><h2>' + titulo + '<span class="cnt">' + cnt + '</span>' +
      (tot !== null ? '<span class="tot">' + money(tot) + '</span>' : '') + '</h2><div class="cuerpo">' + cuerpo + '</div></section>';
  }

  function tablaComps(lista) {
    if (!lista.length) return '<div class="vacio">No hay comprobantes.</div>';
    var h = '<table class="dt"><thead><tr><th>Fecha</th><th>Comprobante</th><th>Cliente</th><th>Vendedor</th><th>Detalle</th><th class="n">Neto</th><th class="n">Saldo</th></tr></thead><tbody>';
    lista.forEach(function (c) {
      h += '<tr class="c" data-id="c' + c.id + '"><td>' + fAr(c.fecha) + '</td><td class="comp">' + esc(c.comp) + '</td><td>' + esc(c.cli) + '</td><td>' + esc(c.ven) + '</td>' +
        '<td>' + esc(detalle(c.lineas)) + '</td><td class="n">' + m(c.neto) + '</td><td class="n">' + (c.saldo > 0.009 ? money(c.saldo) : '<span style="color:var(--txt4)">—</span>') + '</td></tr>';
      if (abiertos['c' + c.id]) h += '<tr class="det"><td colspan="7">' + renglones(c) + '</td></tr>';
    });
    return h + '</tbody><tfoot><tr><td colspan="5">' + lista.length + ' comprobantes</td><td class="n">' + money(sum(lista, function (c) { return c.neto; })) + '</td><td></td></tr></tfoot></table>';
  }

  function tablaPr() {
    var L = D.presupuestos;
    var h = '<p class="ayuda">Presupuestos del período con detalle de Litoral, abono, certificado o Bejerman. Si después se hizo la factura (mismo cliente y mismo total dentro de los 31 días), ya está sumado arriba. ' +
      'Los que no tienen factura no suman: si sabés que se cobraron, tildá <b>Sumar</b> y su neto se agrega a Bejerman o Litoral.</p>';
    if (!L.length) return h + '<div class="vacio">No hay presupuestos de Litoral o Bejerman en el período.</div>';
    h += '<table class="dt"><thead><tr><th>Sumar</th><th>Fecha</th><th>Presupuesto</th><th>Cliente</th><th>Vendedor</th><th>Sector</th><th>Detalle</th><th class="n">Neto</th><th>Factura</th></tr></thead><tbody>';
    L.forEach(function (p) {
      h += '<tr class="c" data-id="p' + p.id + '"><td>' + (p.facturado ? '' : '<input type="checkbox" data-sumar="' + p.id + '"' + (sumar[p.id] ? ' checked' : '') + '>') + '</td>' +
        '<td>' + fAr(p.fecha) + '</td><td class="comp">PR ' + esc(p.pr) + '</td><td>' + esc(p.cli) + '</td><td>' + esc(p.ven) + '</td><td>' + esc(p.pry_desc) + '</td>' +
        '<td>' + esc(detalle(p.lineas)) + '</td><td class="n">' + m(p.neto) + '</td>' +
        '<td>' + (p.facturado ? '<span class="tag ok">Facturado</span> <span class="comp">' + esc(p.fc) + '</span>' : '<span class="tag no">Sin factura</span>') + '</td></tr>';
      if (abiertos['p' + p.id]) h += '<tr class="det"><td colspan="9">' + renglones(p) + '</td></tr>';
    });
    return h + '</tbody><tfoot><tr><td colspan="7">' + L.length + ' presupuestos</td><td class="n">' + money(sum(L, function (p) { return p.neto; })) + '</td><td></td></tr></tfoot></table>';
  }

  function tablaRevisar() {
    var h = '<p class="ayuda">Solo comprobantes donde un renglón dice <b>Abono</b>, <b>Certificado / Renovación</b> o <b>Litoral</b> (o usa 1205 / LITORAL) y el proyecto no coincide, falta, o el código hace que ese renglón se vaya a Salón. Tocá una fila para ver los renglones.</p>';
    h += '<table class="dt"><thead><tr><th>Fecha</th><th>Comprobante</th><th>Cliente</th><th>Vendedor</th><th>Proyecto</th><th>Sugerencia</th><th class="n">Neto</th></tr></thead><tbody>';
    D.revisar.forEach(function (c) {
      h += '<tr class="c" data-id="r' + c.id + '"><td>' + fAr(c.fecha) + '</td><td class="comp">' + esc(c.comp) + '</td><td>' + esc(c.cli) + '</td><td>' + esc(c.ven) + '</td><td>' + esc(c.pry_desc) + '</td>' +
        '<td><span class="sug">' + esc(c.sugerencia) + '</span><br><small style="color:var(--txt3)">' + esc(c.motivo) + '</small></td><td class="n">' + m(c.total) + '</td></tr>';
      if (abiertos['r' + c.id]) h += '<tr class="det"><td colspan="7">' + renglones(c) + '</td></tr>';
    });
    return h + '</tbody></table>';
  }

  function pintar() {
    if (!D) return;
    kpis();
    var bej = D.comprobantes.filter(function (c) { return c.pry === '0004'; });
    var lit = D.comprobantes.filter(function (c) { return c.pry === '0003'; });
    var h = seccion('bej', 'Bejerman', bej.length + ' comprobantes', D.neto['0004'], tablaComps(bej)) +
      seccion('lit', 'Litoral', lit.length + ' comprobantes', D.neto['0003'], tablaComps(lit)) +
      seccion('pr', 'Presupuestos', D.presupuestos.length + ' en el período', null, tablaPr());
    if (D.revisar.length) h += seccion('rev', 'Para revisar', D.revisar.length + ' comprobantes', null, tablaRevisar());
    board.innerHTML = h;
  }

  function cargar() {
    var malas = ['desde', 'hasta'].filter(function (id) { return !normalizarFecha(id); });
    if (malas.length) { document.getElementById('err').textContent = 'Revisá las fechas: escribilas como dd/mm/aaaa'; return; }
    document.getElementById('err').textContent = '';
    document.getElementById('tick').textContent = 'cargando…';
    var q = qs();
    try { history.replaceState(null, '', 'control_sectores.php?' + q); } catch (e) {}
    fetch('control_sectores.php?format=json&' + q, { credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) { return r.json(); })
      .then(function (j) {
        if (!j || !j.ok) throw new Error(j && j.error ? j.error : 'sin respuesta');
        D = j;
        sumar = {};
        abiertos = {};
        document.getElementById('rango').textContent = fAr(j.filtros.desde) + ' al ' + fAr(j.filtros.hasta);
        document.getElementById('tick').textContent = 'act. ' + j.generado;
        pintar();
      })
      .catch(function (err) {
        document.getElementById('err').textContent = String(err.message || err);
        document.getElementById('tick').textContent = '';
      });
  }

  board.addEventListener('click', function (e) {
    if (e.target.matches('input[type=checkbox]')) return;
    var h2 = e.target.closest('h2');
    if (h2) {
      var k = h2.parentNode.dataset.sec;
      cerrados[k] = !cerrados[k];
      h2.parentNode.classList.toggle('cerrado', cerrados[k]);
      return;
    }
    var tr = e.target.closest('tr.c');
    if (!tr) return;
    abiertos[tr.dataset.id] = !abiertos[tr.dataset.id];
    pintar();
  });
  board.addEventListener('change', function (e) {
    var t = e.target;
    if (t.dataset.sumar) { sumar[t.dataset.sumar] = t.checked; kpis(); }
  });
  document.getElementById('btnBuscar').onclick = cargar;
  document.getElementById('btnExcel').onclick = function (e) {
    e.preventDefault();
    if (!normalizarFecha('desde') || !normalizarFecha('hasta')) { document.getElementById('err').textContent = 'Revisá las fechas Desde / Hasta'; return; }
    var su = Object.keys(sumar).filter(function (k) { return sumar[k]; }).join(',');
    location.href = 'control_sectores.php?csv=xlsx&' + qs() + '&sumar=' + encodeURIComponent(su);
  };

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
