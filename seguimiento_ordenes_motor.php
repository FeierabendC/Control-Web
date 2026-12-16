<?php
/**
 * Motor Seguimiento de órdenes ST (solo lectura).
 * Orden / estados / técnico / repuestos: SERVICIOTECNICO @ serversql.
 * Cliente, artículos, series (MovStock) y facturación (OR + AARelOrFc): SBDABSRL.
 */
if (!defined('SEGUIMIENTO_ORDENES_MOTOR')) {
    define('SEGUIMIENTO_ORDENES_MOTOR', 1);
}

require_once __DIR__ . '/control_ordenes_motor.php';

/** Pasos de la barra de avance (6 = entregado, 7 = finalizado quedan como “completo”). */
const SEG_PASOS = [1, 2, 3, 4, 5];

function seg_pdo_st(): PDO
{
    $dsn = 'sqlsrv:Server=serversql;Database=SERVICIOTECNICO;TrustServerCertificate=yes;LoginTimeout=12';
    $pdo = new PDO($dsn, 'sa', '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->setAttribute(PDO::SQLSRV_ATTR_QUERY_TIMEOUT, 60);
    return $pdo;
}

function seg_pdo_sbda(): PDO
{
    $pdo = control_ordenes_pdo();
    $pdo->setAttribute(PDO::SQLSRV_ATTR_QUERY_TIMEOUT, 60);
    return $pdo;
}

function seg_txt($v): string
{
    $s = trim((string)($v ?? ''));
    if ($s !== '' && !mb_check_encoding($s, 'UTF-8')) {
        $s = mb_convert_encoding($s, 'UTF-8', 'Windows-1252');
    }
    return $s;
}

function seg_fecha($v): string
{
    $v = seg_txt($v);
    return $v === '' ? '' : substr($v, 0, 16);
}

/** @return array<int,string> */
function seg_estados(PDO $st): array
{
    $out = [];
    foreach ($st->query("SELECT EstadoTrabajoID, RTRIM(Descripcion) AS d FROM EstadoTrabajo ORDER BY EstadoTrabajoID") as $r) {
        $out[(int)$r['EstadoTrabajoID']] = (string)$r['d'];
    }
    return $out;
}

/** @return array<int,string> */
function seg_tecnicos_map(PDO $st): array
{
    $out = [];
    foreach ($st->query("SELECT tec_Cod, RTRIM(ISNULL(tec_Nombre,'')) AS n FROM Tecnico") as $r) {
        $out[(int)$r['tec_Cod']] = control_ordenes_tec_nombre_mostrar(seg_txt($r['n']));
    }
    return $out;
}

/**
 * Técnicos con órdenes en los últimos 12 meses (para el filtro).
 * @return list<array{cod:int,nombre:string}>
 */
function seg_tecnicos_activos(PDO $st): array
{
    $map = seg_tecnicos_map($st);
    $rows = $st->query("
        SELECT DISTINCT tec_Cod FROM Orden
        WHERE tec_Cod IS NOT NULL AND FechaIngreso >= DATEADD(month, -12, GETDATE())
    ")->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($rows as $r) {
        $c = (int)$r['tec_Cod'];
        if (isset($map[$c]) && $map[$c] !== '' && !in_array(strtoupper($map[$c]), ['PRUEBA', 'SISTEMA LITORAL'], true)) {
            $out[] = ['cod' => $c, 'nombre' => $map[$c]];
        }
    }
    usort($out, static fn($a, $b) => strcasecmp($a['nombre'], $b['nombre']));
    return $out;
}

/**
 * Razón social por código (SBDABSRL.Clientes), comparando con ceros a la izquierda.
 * @param string[] $codigos
 * @return array<string,string> clave = código con pad 6
 */
function seg_clientes_razon(PDO $sb, array $codigos): array
{
    $pads = [];
    foreach ($codigos as $c) {
        $d = preg_replace('/\D+/', '', (string)$c);
        if ($d !== '') {
            $pads[str_pad(ltrim($d, '0') ?: '0', 6, '0', STR_PAD_LEFT)] = true;
        }
    }
    if (!$pads) {
        return [];
    }
    $out = [];
    foreach (array_chunk(array_keys($pads), 400) as $chunk) {
        $ph = implode(',', array_fill(0, count($chunk), '?'));
        $st = $sb->prepare("
            SELECT " . seg_pad_expr('cli_Cod') . " AS cli, RTRIM(ISNULL(cli_RazSoc,'')) AS razon
            FROM Clientes WHERE " . seg_pad_expr('cli_Cod') . " IN ($ph)
        ");
        $st->execute($chunk);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(string)$r['cli']] = seg_txt($r['razon']);
        }
    }
    return $out;
}

function seg_pad_expr(string $col): string
{
    return "RIGHT('000000' + LTRIM(RTRIM({$col})), 6)";
}

function seg_pad_cli($c): string
{
    $d = preg_replace('/\D+/', '', (string)$c);
    return str_pad(ltrim($d, '0') ?: '0', 6, '0', STR_PAD_LEFT);
}

/**
 * Estado de facturación de un lote de órdenes (OR en AACabFac + AARelOrFc).
 * @param int[] $nros
 * @return array<int,array{or:bool,pendiente:bool,facturado:bool,factura:string,fecha_fc:string,total_or:float}>
 */
function seg_facturacion(PDO $sb, array $nros): array
{
    $nros = array_values(array_unique(array_filter(array_map('intval', $nros))));
    if (!$nros) {
        return [];
    }
    $out = [];
    foreach (array_chunk($nros, 400) as $chunk) {
        $vals = array_map('strval', $chunk);
        $ph = implode(',', array_fill(0, count($vals), '?'));
        $st = $sb->prepare("
            SELECT
                TRY_CONVERT(int, RTRIM(c.Num)) AS nro,
                RTRIM(ISNULL(c.Pendiente,'')) AS pend,
                CAST(c.Total AS decimal(18,2)) AS total,
                RTRIM(f.Tipo) AS ft, RTRIM(ISNULL(f.Letra,'')) AS fl, RTRIM(f.Pto) AS fp, RTRIM(f.Num) AS fn,
                CONVERT(varchar(10), f.Fecha, 120) AS ffecha
            FROM AACabFac c
            LEFT JOIN AARelOrFc r ON r.IdOrden = c.NroId
            LEFT JOIN AACabFac f ON f.NroId = r.IdFactura
            WHERE RTRIM(c.Tipo) = 'OR' AND RTRIM(c.Num) IN ($ph)
        ");
        $st->execute($vals);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $n = (int)$r['nro'];
            $fac = seg_txt($r['fn']) !== '';
            $prev = $out[$n] ?? null;
            if ($prev && $prev['facturado'] && !$fac) {
                continue;
            }
            $out[$n] = [
                'or' => true,
                'pendiente' => strtoupper(seg_txt($r['pend'])) === 'S',
                'facturado' => $fac,
                'factura' => $fac ? trim($r['ft'] . ' ' . $r['fl'] . ' ' . $r['fp'] . '-' . $r['fn']) : '',
                'fecha_fc' => seg_txt($r['ffecha']),
                'total_or' => (float)$r['total'],
            ];
        }
    }
    return $out;
}

/** Primer año que muestra el filtro (lo anterior se cerró como FINALIZADO el 06/10/2026). */
const SEG_ANIO_DESDE = 2025;

/** @return int[] años del filtro, del más nuevo al más viejo */
function seg_anios_filtro(): array
{
    return range((int)date('Y'), SEG_ANIO_DESDE);
}

/**
 * Período del filtro: año ('' = todos desde SEG_ANIO_DESDE) y mes opcional ('' = año entero).
 * Acepta también el formato viejo YYYY-MM en $anio.
 * @return array{desde:string,hasta:string,label:string,ym:string}
 */
function seg_rango_periodo(?string $anio, ?string $mes = null): array
{
    $anio = trim((string)$anio);
    $mes = trim((string)$mes);
    if (preg_match('/^(\d{4})-(\d{2})$/', $anio, $m)) {
        $anio = $m[1];
        $mes = $m[2];
    }
    $nom = control_ordenes_meses_nom();
    $finHoy = (new DateTimeImmutable('first day of next month'))->format('Y-m-d');

    if ($anio === '' || strtolower($anio) === 'todos') {
        return [
            'desde' => SEG_ANIO_DESDE . '-01-01',
            'hasta' => $finHoy,
            'label' => 'desde enero ' . SEG_ANIO_DESDE,
            'ym' => '',
        ];
    }
    $y = (int)$anio;
    if ($y < SEG_ANIO_DESDE || $y > (int)date('Y')) {
        $y = (int)date('Y');
    }
    $mi = (int)$mes;
    if ($mi < 1 || $mi > 12) {
        return [
            'desde' => $y . '-01-01',
            'hasta' => ($y + 1) . '-01-01',
            'label' => 'año ' . $y,
            'ym' => (string)$y,
        ];
    }
    $desde = sprintf('%04d-%02d-01', $y, $mi);
    $hasta = (new DateTimeImmutable($desde))->modify('first day of next month')->format('Y-m-d');
    return [
        'desde' => $desde,
        'hasta' => $hasta,
        'label' => ($nom[$mi] ?? (string)$mi) . ' ' . $y,
        'ym' => sprintf('%04d-%02d', $y, $mi),
    ];
}

/**
 * Resumen del mes: ingresadas / terminadas / facturadas + en taller + por técnico.
 */
function seg_resumen_mes(?string $anio = null, ?string $mes = null): array
{
    $st = seg_pdo_st();
    $sb = seg_pdo_sbda();
    $r = seg_rango_periodo($anio, $mes);
    $estados = seg_estados($st);
    $tecs = seg_tecnicos_map($st);

    $q = $st->prepare("SELECT COUNT(*) AS n FROM Orden WHERE FechaIngreso >= ? AND FechaIngreso < ?");
    $q->execute([$r['desde'], $r['hasta']]);
    $ingresadas = (int)$q->fetchColumn();

    $q = $st->prepare("SELECT COUNT(DISTINCT NroOrden) FROM OrdenFin WHERE FechaFin >= ? AND FechaFin < ?");
    $q->execute([$r['desde'], $r['hasta']]);
    $terminadas = (int)$q->fetchColumn();

    $q = $sb->prepare("
        SELECT COUNT(DISTINCT r.IdOrden)
        FROM AARelOrFc r
        JOIN AACabFac f ON f.NroId = r.IdFactura
        WHERE f.Fecha >= ? AND f.Fecha < ?
    ");
    $q->execute([$r['desde'], $r['hasta']]);
    $facturadas = (int)$q->fetchColumn();

    // Ingresadas del mes según su estado actual; "en taller" = estados 1–4.
    $enTaller = [];
    $totTaller = 0;
    $q = $st->prepare("
        SELECT EstadoTrabajoID AS e, COUNT(*) AS n FROM Orden
        WHERE FechaIngreso >= ? AND FechaIngreso < ?
        GROUP BY EstadoTrabajoID ORDER BY EstadoTrabajoID
    ");
    $q->execute([$r['desde'], $r['hasta']]);
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $e = (int)$row['e'];
        $enTaller[] = ['estado' => $e, 'desc' => $estados[$e] ?? ('Estado ' . $e), 'n' => (int)$row['n']];
        if ($e >= 1 && $e <= 4) {
            $totTaller += (int)$row['n'];
        }
    }

    $porTec = [];
    $q = $st->prepare("
        SELECT tec_Cod AS t, COUNT(*) AS n,
               SUM(CASE WHEN EstadoTrabajoID >= 5 THEN 1 ELSE 0 END) AS listas
        FROM Orden WHERE FechaIngreso >= ? AND FechaIngreso < ?
        GROUP BY tec_Cod
    ");
    $q->execute([$r['desde'], $r['hasta']]);
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $t = (int)$row['t'];
        $porTec[$t] = [
            'cod' => $t,
            'nombre' => $tecs[$t] ?? '(sin técnico)',
            'ingresadas' => (int)$row['n'],
            'terminadas' => 0,
        ];
    }
    $q = $st->prepare("
        SELECT o.tec_Cod AS t, COUNT(DISTINCT f.NroOrden) AS n
        FROM OrdenFin f JOIN Orden o ON o.NroOrden = f.NroOrden
        WHERE f.FechaFin >= ? AND f.FechaFin < ?
        GROUP BY o.tec_Cod
    ");
    $q->execute([$r['desde'], $r['hasta']]);
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $t = (int)$row['t'];
        if (!isset($porTec[$t])) {
            $porTec[$t] = ['cod' => $t, 'nombre' => $tecs[$t] ?? '(sin técnico)', 'ingresadas' => 0, 'terminadas' => 0];
        }
        $porTec[$t]['terminadas'] = (int)$row['n'];
    }
    $porTec = array_values($porTec);
    usort($porTec, static fn($a, $b) => ($b['ingresadas'] + $b['terminadas']) <=> ($a['ingresadas'] + $a['terminadas']));

    return [
        'ok' => true,
        'mes' => $r['ym'],
        'mes_label' => $r['label'],
        'desde' => $r['desde'],
        'hasta' => (new DateTimeImmutable($r['hasta']))->modify('-1 day')->format('Y-m-d'),
        'anios' => seg_anios_filtro(),
        'ingresadas' => $ingresadas,
        'terminadas' => $terminadas,
        'facturadas' => $facturadas,
        'en_taller' => $enTaller,
        'en_taller_total' => $totTaller,
        'por_tecnico' => $porTec,
        'tecnicos' => seg_tecnicos_activos($st),
        'generated_at' => date('Y-m-d H:i:s'),
    ];
}

/**
 * Órdenes de un técnico por fecha de ingreso.
 */
function seg_ordenes_tecnico(int $tec, string $desde, string $hasta): array
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $desde) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $hasta)) {
        throw new RuntimeException('Fechas inválidas');
    }
    $hastaExcl = (new DateTimeImmutable($hasta))->modify('+1 day')->format('Y-m-d');
    $st = seg_pdo_st();
    $sb = seg_pdo_sbda();
    $tecs = seg_tecnicos_map($st);
    $lista = seg_listar_ordenes($st, $sb, 'o.tec_Cod = ? AND o.FechaIngreso >= ? AND o.FechaIngreso < ?', [$tec, $desde, $hastaExcl]);

    return [
        'ok' => true,
        'tecnico' => ['cod' => $tec, 'nombre' => $tecs[$tec] ?? ('Técnico ' . $tec)],
        'desde' => $desde,
        'hasta' => $hasta,
        'total' => count($lista['ordenes']),
        'por_estado' => $lista['por_estado'],
        'ordenes' => $lista['ordenes'],
    ];
}

/**
 * Órdenes ingresadas en el período que hoy están en un estado (0 = todos los estados).
 */
function seg_ordenes_mes_estado(?string $anio, ?string $mes, int $estado): array
{
    $r = seg_rango_periodo($anio, $mes);
    $st = seg_pdo_st();
    $sb = seg_pdo_sbda();
    $estados = seg_estados($st);
    if ($estado > 0) {
        $lista = seg_listar_ordenes($st, $sb, 'o.EstadoTrabajoID = ? AND o.FechaIngreso >= ? AND o.FechaIngreso < ?', [$estado, $r['desde'], $r['hasta']]);
    } else {
        $lista = seg_listar_ordenes($st, $sb, 'o.FechaIngreso >= ? AND o.FechaIngreso < ?', [$r['desde'], $r['hasta']]);
    }

    return [
        'ok' => true,
        'mes' => $r['ym'],
        'mes_label' => $r['label'],
        'estado' => $estado,
        'estado_desc' => $estado > 0 ? ($estados[$estado] ?? ('Estado ' . $estado)) : 'Todos los estados',
        'total' => count($lista['ordenes']),
        'ordenes' => $lista['ordenes'],
    ];
}

/**
 * Listado de órdenes con cliente, técnico, equipo y facturación.
 * @return array{ordenes:list<array>,por_estado:list<array>}
 */
function seg_listar_ordenes(PDO $st, PDO $sb, string $where, array $params): array
{
    $estados = seg_estados($st);
    $tecs = seg_tecnicos_map($st);

    $q = $st->prepare("
        SELECT o.NroOrden, o.cli_Cod, o.EstadoTrabajoID, o.tec_Cod,
               CONVERT(varchar(16), o.FechaIngreso, 120) AS ingreso,
               CONVERT(varchar(16), o.FechaPrometida, 120) AS prometida,
               RTRIM(ISNULL(NULLIF(RTRIM(o.TipoEntrega),''), ISNULL(tp.Descripcion,''))) AS equipo,
               RTRIM(ISNULL(ma.Descripcion,'')) AS marca,
               RTRIM(ISNULL(mo.Descripcion,'')) AS modelo,
               RTRIM(ISNULL(o.NroSerie,'')) AS serie,
               (SELECT CONVERT(varchar(16), MAX(f.FechaFin), 120) FROM OrdenFin f WHERE f.NroOrden = o.NroOrden) AS fin
        FROM Orden o
        LEFT JOIN ClienteProducto cp ON cp.ClienteProductoID = o.ClienteProductoID
        LEFT JOIN Producto p ON p.ProductoID = cp.ProductoID
        LEFT JOIN Marca ma ON ma.MarcaID = p.MarcaID
        LEFT JOIN Modelo mo ON mo.ModeloID = p.ModeloID
        LEFT JOIN TipoProducto tp ON tp.TipoProductoID = p.TipoProductoID
        WHERE {$where}
        ORDER BY o.FechaIngreso DESC
    ");
    $q->execute($params);
    $rows = $q->fetchAll(PDO::FETCH_ASSOC);

    $razones = seg_clientes_razon($sb, array_column($rows, 'cli_Cod'));
    $fact = seg_facturacion($sb, array_column($rows, 'NroOrden'));

    $ordenes = [];
    $porEstado = [];
    foreach ($rows as $o) {
        $n = (int)$o['NroOrden'];
        $e = (int)$o['EstadoTrabajoID'];
        $cli = seg_pad_cli($o['cli_Cod']);
        $f = $fact[$n] ?? null;
        $ordenes[] = [
            'nro' => $n,
            'cli' => $cli,
            'razon' => $razones[$cli] ?? '',
            'estado' => $e,
            'estado_desc' => $estados[$e] ?? ('Estado ' . $e),
            'tecnico' => $tecs[(int)$o['tec_Cod']] ?? '',
            'ingreso' => seg_fecha($o['ingreso']),
            'prometida' => seg_fecha($o['prometida']),
            'fin' => seg_fecha($o['fin']),
            'equipo' => implode(' · ', array_filter(
                [seg_txt($o['equipo']), seg_txt($o['marca']), seg_txt($o['modelo'])],
                static fn($x) => $x !== '' && strtoupper($x) !== 'NO DEFINIDO'
            )),
            'serie' => seg_txt($o['serie']),
            'facturado' => $f ? $f['facturado'] : false,
            'factura' => $f['factura'] ?? '',
        ];
        $porEstado[$e] = ($porEstado[$e] ?? 0) + 1;
    }
    ksort($porEstado);
    $resEstados = [];
    foreach ($porEstado as $e => $cnt) {
        $resEstados[] = ['estado' => $e, 'desc' => $estados[$e] ?? ('Estado ' . $e), 'n' => $cnt];
    }

    return ['ordenes' => $ordenes, 'por_estado' => $resEstados];
}

/**
 * Ficha completa de una orden.
 */
function seg_orden_detalle(int $nro): ?array
{
    $st = seg_pdo_st();
    $sb = seg_pdo_sbda();
    $estados = seg_estados($st);
    $tecs = seg_tecnicos_map($st);

    $q = $st->prepare("
        SELECT o.*,
               CONVERT(varchar(16), o.FechaIngreso, 120) AS f_ingreso,
               CONVERT(varchar(16), o.FechaPrometida, 120) AS f_prometida,
               CONVERT(varchar(16), o.FechaSalida, 120) AS f_salida,
               RTRIM(ISNULL(ma.Descripcion,'')) AS marca,
               RTRIM(ISNULL(mo.Descripcion,'')) AS modelo,
               RTRIM(ISNULL(tp.Descripcion,'')) AS tipo_producto,
               RTRIM(ISNULL(mt.Descripcion,'')) AS motivo,
               RTRIM(ISNULL(ci.Descripcion,'')) AS cierre
        FROM Orden o
        LEFT JOIN ClienteProducto cp ON cp.ClienteProductoID = o.ClienteProductoID
        LEFT JOIN Producto p ON p.ProductoID = cp.ProductoID
        LEFT JOIN Marca ma ON ma.MarcaID = p.MarcaID
        LEFT JOIN Modelo mo ON mo.ModeloID = p.ModeloID
        LEFT JOIN TipoProducto tp ON tp.TipoProductoID = p.TipoProductoID
        LEFT JOIN Motivo mt ON mt.MotivoID = o.MotivoID
        LEFT JOIN Cierre ci ON ci.CierreID = o.CierreID
        WHERE o.NroOrden = ?
    ");
    $q->execute([$nro]);
    $o = $q->fetch(PDO::FETCH_ASSOC);
    if (!$o) {
        return null;
    }

    $estado = (int)$o['EstadoTrabajoID'];
    $cli = seg_pad_cli($o['cli_Cod']);
    $razon = seg_clientes_razon($sb, [$cli])[$cli] ?? '';

    // Historial de estados
    $hist = [];
    $q = $st->prepare("
        SELECT EstadoTrabajoID AS e, CONVERT(varchar(16), FechaIngresoEstado, 120) AS f, RTRIM(ISNULL(UsuarioID,'')) AS u
        FROM CambioEstadoOrden WHERE NroOrden = ? ORDER BY FechaIngresoEstado, CambioEstadoID
    ");
    $q->execute([$nro]);
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $h) {
        $e = (int)$h['e'];
        $hist[] = ['estado' => $e, 'desc' => $estados[$e] ?? ('Estado ' . $e), 'fecha' => seg_fecha($h['f']), 'usuario' => seg_txt($h['u'])];
    }

    $q = $st->prepare("SELECT CONVERT(varchar(16), MAX(FechaFin), 120) AS f, MAX(RTRIM(ISNULL(UsuarioID,''))) AS u FROM OrdenFin WHERE NroOrden = ?");
    $q->execute([$nro]);
    $fin = $q->fetch(PDO::FETCH_ASSOC) ?: [];

    $q = $st->prepare("SELECT TOP 1 RTRIM(ISNULL(Entrega,'')) AS e, CONVERT(varchar(16), Fecha, 120) AS f, RTRIM(ISNULL(Usuario,'')) AS u FROM OrdenEntrega WHERE NroOrden = ? ORDER BY Fecha DESC");
    $q->execute([$nro]);
    $ent = $q->fetch(PDO::FETCH_ASSOC) ?: [];

    // Repuestos + serie del movimiento SST
    $q = $st->prepare("
        SELECT r.OrdenRepuestoID AS id, RTRIM(r.art_CodGen) AS art, r.Cantidad AS cant,
               CONVERT(varchar(16), r.FechaAutorizacion, 120) AS f,
               RTRIM(ISNULL(r.MotivoDevolucion,'')) AS dev, RTRIM(ISNULL(r.UsuarioID,'')) AS u,
               (SELECT MAX(n.cms_id) FROM OrdenRepuestoNotas n
                 WHERE n.OrdenRepuestoID = r.OrdenRepuestoID AND RTRIM(n.TipoNota) = 'SST' AND n.cms_id > 0) AS cms_sst,
               (SELECT MAX(n.cms_id) FROM OrdenRepuestoNotas n
                 WHERE n.OrdenRepuestoID = r.OrdenRepuestoID AND RTRIM(n.TipoNota) = 'IST' AND n.cms_id > 0) AS cms_ist
        FROM OrdenRepuestos r WHERE r.NroOrden = ? ORDER BY r.OrdenRepuestoID
    ");
    $q->execute([$nro]);
    $reps = $q->fetchAll(PDO::FETCH_ASSOC);

    $descArt = [];
    $seriesPor = [];
    if ($reps) {
        $arts = array_values(array_unique(array_map(static fn($r) => seg_txt($r['art']), $reps)));
        $ph = implode(',', array_fill(0, count($arts), '?'));
        $qa = $sb->prepare("SELECT RTRIM(art_CodGen) AS a, RTRIM(ISNULL(art_DescGen,'')) AS d FROM Articulos WHERE RTRIM(art_CodGen) IN ($ph)");
        $qa->execute($arts);
        foreach ($qa->fetchAll(PDO::FETCH_ASSOC) as $a) {
            $descArt[strtoupper($a['a'])] = $a['d'];
        }
        $cmsIds = [];
        foreach ($reps as $r) {
            if ((int)$r['cms_sst'] > 0) {
                $cmsIds[(int)$r['cms_sst']] = true;
            }
        }
        if ($cmsIds) {
            $ids = array_keys($cmsIds);
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $qm = $sb->prepare("
                SELECT mstcms_ID AS cms, RTRIM(mstart_CodGen) AS a, RTRIM(ISNULL(mststp_Partida,'')) AS p
                FROM MovStock WHERE mstcms_ID IN ($ph) AND LTRIM(RTRIM(ISNULL(mststp_Partida,''))) <> ''
            ");
            $qm->execute($ids);
            foreach ($qm->fetchAll(PDO::FETCH_ASSOC) as $m) {
                $seriesPor[(int)$m['cms'] . '|' . strtoupper($m['a'])][] = $m['p'];
            }
        }
    }
    $repuestos = [];
    foreach ($reps as $r) {
        $a = seg_txt($r['art']);
        $key = (int)$r['cms_sst'] . '|' . strtoupper($a);
        $repuestos[] = [
            'art' => $a,
            'desc' => $descArt[strtoupper($a)] ?? '',
            'cant' => (float)$r['cant'],
            'fecha' => seg_fecha($r['f']),
            'usuario' => seg_txt($r['u']),
            'series' => array_values(array_unique($seriesPor[$key] ?? [])),
            'devuelto' => (int)$r['cms_ist'] > 0 || seg_txt($r['dev']) !== '',
            'motivo_dev' => seg_txt($r['dev']),
        ];
    }

    // Mano de obra
    $q = $st->prepare("
        SELECT RTRIM(ISNULL(OperacionID,'')) AS op, tec_Cod AS t, Precio AS p,
               CONVERT(varchar(8), TiempoTrabajado, 108) AS tiempo,
               CONVERT(varchar(16), FechaInicio, 120) AS f
        FROM OrdenManoObra WHERE NroOrden = ? ORDER BY ManoObraID
    ");
    $q->execute([$nro]);
    $manoRows = $q->fetchAll(PDO::FETCH_ASSOC);
    $descOp = [];
    $ops = array_values(array_unique(array_filter(array_map(static fn($m) => seg_txt($m['op']), $manoRows))));
    if ($ops) {
        $ph = implode(',', array_fill(0, count($ops), '?'));
        $qo = $sb->prepare("SELECT RTRIM(art_CodGen) AS a, RTRIM(ISNULL(art_DescGen,'')) AS d FROM Articulos WHERE RTRIM(art_CodGen) IN ($ph)");
        $qo->execute($ops);
        foreach ($qo->fetchAll(PDO::FETCH_ASSOC) as $a) {
            $descOp[strtoupper($a['a'])] = seg_txt($a['d']);
        }
    }
    $mano = [];
    foreach ($manoRows as $m) {
        $mano[] = [
            'operacion' => seg_txt($m['op']),
            'desc' => $descOp[strtoupper(seg_txt($m['op']))] ?? '',
            'tecnico' => $tecs[(int)$m['t']] ?? '',
            'precio' => (float)$m['p'],
            'tiempo' => seg_txt($m['tiempo']),
            'fecha' => seg_fecha($m['f']),
        ];
    }

    $fact = seg_facturacion($sb, [$nro])[$nro] ?? null;

    $pasos = [];
    foreach (SEG_PASOS as $p) {
        $pasos[] = [
            'estado' => $p,
            'desc' => $estados[$p] ?? ('Estado ' . $p),
            'hecho' => $estado > $p || ($estado >= 5 && $p === 5),
            'actual' => $estado === $p,
        ];
    }

    return [
        'ok' => true,
        'nro' => $nro,
        'estado' => $estado,
        'estado_desc' => $estados[$estado] ?? ('Estado ' . $estado),
        'entregado' => $estado >= 6 || strtoupper(seg_txt($ent['e'] ?? '')) === 'SI',
        'pasos' => $pasos,
        'cliente' => ['cod' => $cli, 'razon' => $razon, 'contacto' => seg_txt($o['Contacto']), 'telefono' => seg_txt($o['Telefono'])],
        'tecnico' => $tecs[(int)$o['tec_Cod']] ?? '',
        'equipo' => [
            'tipo' => seg_txt($o['TipoEntrega']) !== '' ? seg_txt($o['TipoEntrega']) : seg_txt($o['tipo_producto']),
            'marca' => seg_txt($o['marca']),
            'modelo' => seg_txt($o['modelo']),
            'serie' => seg_txt($o['NroSerie']),
        ],
        'fechas' => [
            'ingreso' => seg_fecha($o['f_ingreso']),
            'prometida' => seg_fecha($o['f_prometida']),
            'fin' => seg_fecha($fin['f'] ?? ''),
            'fin_usuario' => seg_txt($fin['u'] ?? ''),
            'salida' => seg_fecha($o['f_salida']),
        ],
        'falla' => seg_txt($o['VozCliente']),
        'informe' => seg_txt($o['ObservacionEquipo']),
        'comentario' => seg_txt($o['ComentarioMostrador']),
        'observaciones' => seg_txt($o['Observaciones']),
        'motivo' => seg_txt($o['motivo']),
        'cierre' => seg_txt($o['cierre']),
        'garantia' => seg_txt($o['Garantia']),
        'prioridad' => seg_txt($o['Prioridad']),
        'recibio' => seg_txt($o['UsuarioID']),
        'totales' => [
            'mano_obra' => (float)$o['TotalManoObra'],
            'repuestos' => (float)$o['TotalRepuesto'],
            'cliente' => (float)$o['TotalCliente'],
        ],
        'entrega' => [
            'marcada' => strtoupper(seg_txt($ent['e'] ?? '')) === 'SI',
            'fecha' => seg_fecha($ent['f'] ?? ''),
            'usuario' => seg_txt($ent['u'] ?? ''),
        ],
        'historial' => $hist,
        'repuestos' => $repuestos,
        'mano_obra' => $mano,
        'facturacion' => [
            'or_generado' => $fact !== null,
            'pendiente' => $fact['pendiente'] ?? false,
            'facturado' => $fact['facturado'] ?? false,
            'factura' => $fact['factura'] ?? '',
            'fecha' => $fact['fecha_fc'] ?? '',
            'total_or' => $fact['total_or'] ?? 0.0,
        ],
    ];
}
