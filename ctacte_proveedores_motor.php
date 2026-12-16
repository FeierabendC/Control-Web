<?php
/**
 * CtaCte acreedoras (proveedores) — Bejerman SBDABSRL / CabCompra + RelCompCpr.
 *
 * Semántica distinta a Bejerman en Composición:
 * - Saldo actual: cco_SaldoMonLoc (como Bejerman hoy).
 * - Saldo al cierre: recalcula con RelCompCpr hasta la fecha Hasta
 *   (emisión del comprobante que aplica = Col2), para que una FC de sep
 *   pagada en oct aparezca si el corte es 30/09.
 *
 * RelCompCpr: Col1 = comprobante que recibe la aplicación (ej. FC);
 * Col2 = el que aplica (OP/NC/retención). Col3/Col4 son referencias
 * (ej. OP padre de una CIB): NO restan otra vez el importe.
 */

function ctcp_pdo(): PDO
{
    /** @var PDO $conn */
    $conn = require __DIR__ . '/conexionQr.php';
    return $conn;
}

function ctcp_h($s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function ctcp_money($n): string
{
    return number_format((float)$n, 2, ',', '.');
}

function ctcp_fecha_param($s): ?string
{
    $s = trim((string)$s);
    if ($s === '') {
        return null;
    }
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m)) {
        throw new InvalidArgumentException('Fecha inválida.');
    }
    $y = (int)$m[1];
    if ($y < 1990 || $y > 2100) {
        throw new InvalidArgumentException('Fecha fuera de rango (1990–2100).');
    }
    $d = DateTime::createFromFormat('!Y-m-d', $s);
    if (!$d || $d->format('Y-m-d') !== $s) {
        throw new InvalidArgumentException('Fecha inválida.');
    }
    return $s;
}

function ctcp_norm_pro($s): string
{
    $d = preg_replace('/\D+/', '', (string)$s);
    if ($d === '') {
        return '';
    }
    return str_pad(substr($d, -6), 6, '0', STR_PAD_LEFT);
}

/**
 * @return array{
 *   tipo:string,modo:string,pro:string,todos:bool,solo_saldo:bool,
 *   desde:?string,hasta:?string,corte:string
 * }
 */
function ctcp_filtros(array $src): array
{
    $tipo = (($src['tipo'] ?? '') === 'estado') ? 'estado' : 'composicion';
    $hasta = ctcp_fecha_param($src['hasta'] ?? '');
    $desde = ctcp_fecha_param($src['desde'] ?? '');
    if ($desde && $hasta && $desde > $hasta) {
        [$desde, $hasta] = [$hasta, $desde];
    }

    // Composición: el rango Desde/Hasta (emisión) define el universo.
    // Con fecha hasta → saldo al cierre de esa fecha; sin fechas → saldo actual (hoy).
    $modo = '';
    if ($tipo === 'composicion') {
        $modo = $hasta ? 'cierre' : 'actual';
    }

    $todos = !empty($src['todos']) || trim((string)($src['pro'] ?? '')) === '';
    $pro = $todos ? '' : ctcp_norm_pro($src['pro'] ?? '');
    if (!$todos && $pro === '') {
        throw new InvalidArgumentException('Ingresá el código de proveedor o elegí Todos.');
    }

    // Solo con saldo: únicamente con “Todos” (filtra la grilla/resumen).
    // Un proveedor puntual siempre se muestra completo; la composición
    // igual lista solo comprobantes abiertos a la fecha.
    $solo = $todos && (
        array_key_exists('solo_saldo', $src)
            ? !empty($src['solo_saldo'])
            : true
    );

    $corte = $hasta ?: date('Y-m-d');

    return [
        'tipo' => $tipo,
        'modo' => $modo,
        'pro' => $pro,
        'todos' => $todos,
        'solo_saldo' => $solo,
        'desde' => $desde,
        'hasta' => $hasta,
        'corte' => $corte,
    ];
}

function ctcp_fecha_larga(?DateTimeInterface $d = null): string
{
    $d = $d ?: new DateTimeImmutable('now');
    $dias = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];
    $meses = [1=>'enero',2=>'febrero',3=>'marzo',4=>'abril',5=>'mayo',6=>'junio',
        7=>'julio',8=>'agosto',9=>'septiembre',10=>'octubre',11=>'noviembre',12=>'diciembre'];
    return $dias[(int)$d->format('w')] . ', ' . (int)$d->format('j') . ' de '
        . $meses[(int)$d->format('n')] . ' de ' . $d->format('Y');
}

function ctcp_f_ar(?string $ymd, bool $corto = true): string
{
    if (!$ymd) {
        return '';
    }
    $p = explode('-', substr($ymd, 0, 10));
    if (count($p) !== 3) {
        return $ymd;
    }
    return $corto
        ? sprintf('%02d/%02d/%02d', (int)$p[2], (int)$p[1], (int)$p[0] % 100)
        : sprintf('%02d/%02d/%04d', (int)$p[2], (int)$p[1], (int)$p[0]);
}

function ctcp_money_pdf($n): string
{
    return '$ ' . number_format((float)$n, 2, ',', '.');
}

function ctcp_comp_txt($tco, $let, $pvt, $nro): string
{
    $s = trim((string)$tco);
    $let = trim((string)$let);
    if ($let !== '') {
        $s .= ' ' . $let;
    }
    return $s . ' ' . trim((string)$pvt) . '-' . trim((string)$nro);
}

/** Emisión >= desde (inclusive). */
function ctcp_sql_desde($alias, array &$params, ?string $desde): ?string
{
    if (!$desde) {
        return null;
    }
    $params[] = $desde;
    return "{$alias}.cco_FEmision >= CAST(? AS datetime)";
}

/** Emisión <= hasta (inclusive, todo el día). */
function ctcp_sql_hasta($alias, array &$params, ?string $hasta): ?string
{
    if (!$hasta) {
        return null;
    }
    $params[] = $hasta;
    return "{$alias}.cco_FEmision < DATEADD(day, 1, CAST(? AS datetime))";
}

/** Presupuestos de compra (PRP) no son CtaCte; Bejerman igual les pone marca 2 (solo ANYWAY). NC1 = NC internas contra esos PRP. */
function ctcp_sql_es_ctacte($alias = 'c'): array
{
    return [
        "ISNULL({$alias}.cco_Anulado, 0) = 0",
        "{$alias}.cco_MarcaCdoCtaCteBcoTarj = 2",
        "RTRIM({$alias}.ccotco_Cod) NOT IN ('PRP', 'NC1')",
    ];
}

function ctcp_sql_base_where(array $f, array &$params, $alias = 'c'): string
{
    $w = ctcp_sql_es_ctacte($alias);
    if (!$f['todos']) {
        $w[] = "RTRIM({$alias}.cco_CodPro) = ?";
        $params[] = $f['pro'];
    }
    if ($x = ctcp_sql_desde($alias, $params, $f['desde'])) {
        $w[] = $x;
    }
    if ($x = ctcp_sql_hasta($alias, $params, $f['hasta'])) {
        $w[] = $x;
    }
    return implode(' AND ', $w);
}

/** Buscador de proveedores (código / razón / CUIT). */
function ctcp_buscar_prov(PDO $pdo, string $q, int $lim = 30): array
{
    $q = trim($q);
    if ($q === '') {
        return [];
    }
    $lim = max(1, min(50, $lim));
    $params = [];
    $where = [];
    $cod = ctcp_norm_pro($q);
    if ($cod !== '' && preg_match('/^\d+$/', preg_replace('/\D+/', '', $q))) {
        $where[] = "RTRIM(pro_Cod) = ?";
        $params[] = $cod;
    }
    $like = '%' . str_replace(['%', '_'], '', $q) . '%';
    $where[] = "pro_RazSoc LIKE ?";
    $params[] = $like;
    $where[] = "REPLACE(REPLACE(REPLACE(ISNULL(pro_CUIT,''),'-',''),' ',''),'.','') LIKE ?";
    $params[] = preg_replace('/\D+/', '', $q) !== ''
        ? ('%' . preg_replace('/\D+/', '', $q) . '%')
        : $like;

    $sql = "
        SELECT TOP ($lim)
            RTRIM(pro_Cod) AS cod,
            RTRIM(pro_RazSoc) AS raz,
            RTRIM(ISNULL(pro_CUIT,'')) AS cuit
        FROM Proveed
        WHERE (" . implode(' OR ', $where) . ")
        ORDER BY CASE WHEN RTRIM(pro_Cod) = ? THEN 0 ELSE 1 END, pro_RazSoc
    ";
    $params[] = $cod !== '' ? $cod : '______';
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

/** Resuelve un código (ej. 16 → 000016) a ficha de proveedor. */
function ctcp_prov_por_cod(PDO $pdo, string $cod): ?array
{
    $cod = ctcp_norm_pro($cod);
    if ($cod === '') {
        return null;
    }
    $st = $pdo->prepare("
        SELECT TOP 1
            RTRIM(pro_Cod) AS cod,
            RTRIM(pro_RazSoc) AS raz,
            RTRIM(ISNULL(pro_CUIT,'')) AS cuit
        FROM Proveed
        WHERE RTRIM(pro_Cod) = ?
    ");
    $st->execute([$cod]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}

/**
 * Estado de cuenta: movimientos del período + saldo corrido.
 * Saldo anterior = SUM(ImpMonLoc) de movimientos anteriores a Desde (o 0).
 */
function ctcp_estado(PDO $pdo, array $f): array
{
    $paramsAnt = [];
    $wAnt = ctcp_sql_es_ctacte('c');
    if (!$f['todos']) {
        $wAnt[] = 'RTRIM(c.cco_CodPro) = ?';
        $paramsAnt[] = $f['pro'];
    }
    if ($f['desde']) {
        $wAnt[] = 'c.cco_FEmision < CAST(? AS datetime)';
        $paramsAnt[] = $f['desde'];
    } else {
        // Sin desde: no hay saldo anterior (el listado es toda la historia)
        $wAnt[] = '1 = 0';
    }

    $sqlAnt = "
        SELECT RTRIM(c.cco_CodPro) AS pro,
               MAX(RTRIM(c.ccopro_RazSoc)) AS raz,
               CAST(SUM(c.cco_ImpMonLoc) AS decimal(18,2)) AS saldo_ant
        FROM CabCompra c
        WHERE " . implode(' AND ', $wAnt) . "
        GROUP BY RTRIM(c.cco_CodPro)
    ";
    $st = $pdo->prepare($sqlAnt);
    $st->execute($paramsAnt);
    $antPorPro = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $antPorPro[$r['pro']] = (float)$r['saldo_ant'];
    }

    $params = [];
    $where = ctcp_sql_base_where($f, $params, 'c');
    $sql = "
        SELECT
            RTRIM(c.cco_CodPro) AS pro,
            RTRIM(c.ccopro_RazSoc) AS raz,
            c.cco_ID AS id,
            RTRIM(c.ccotco_Cod) AS tco,
            RTRIM(ISNULL(c.cco_Letra,'')) AS let,
            RTRIM(c.cco_CodPvt) AS pvt,
            RTRIM(c.cco_Nro) AS nro,
            CONVERT(varchar(10), c.cco_FEmision, 23) AS fem,
            CONVERT(varchar(10), c.cco_FVto, 23) AS fvto,
            CONVERT(varchar(10), c.cco_FContab, 23) AS fcont,
            RTRIM(ISNULL(c.ccocpg_Cod,'')) AS cpg,
            CAST(c.cco_ImpMonLoc AS decimal(18,2)) AS imp
        FROM CabCompra c
        WHERE $where
        ORDER BY RTRIM(c.cco_CodPro), c.cco_FEmision, c.cco_ID
    ";
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $movs = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];

    $porPro = [];
    foreach ($movs as $m) {
        $pro = $m['pro'];
        if (!isset($porPro[$pro])) {
            $porPro[$pro] = [
                'pro' => $pro,
                'raz' => $m['raz'],
                'saldo_ant' => $antPorPro[$pro] ?? 0.0,
                'saldo' => $antPorPro[$pro] ?? 0.0,
                'filas' => [],
                'tot_debe' => 0.0,
                'tot_haber' => 0.0,
            ];
        }
        $imp = (float)$m['imp'];
        $debe = $imp > 0.009 ? $imp : 0.0;
        $haber = $imp < -0.009 ? abs($imp) : 0.0;
        $porPro[$pro]['saldo'] = round($porPro[$pro]['saldo'] + $imp, 2);
        $porPro[$pro]['tot_debe'] = round($porPro[$pro]['tot_debe'] + $debe, 2);
        $porPro[$pro]['tot_haber'] = round($porPro[$pro]['tot_haber'] + $haber, 2);
        $porPro[$pro]['filas'][] = [
            'fecha' => $m['fem'],
            'comp' => ctcp_comp_txt($m['tco'], $m['let'], $m['pvt'], $m['nro']),
            'vto' => $m['fvto'] ?: null,
            'contab' => $m['fcont'] ?: null,
            'cpg' => trim((string)($m['cpg'] ?? '')),
            'debe' => $debe,
            'haber' => $haber,
            'saldo' => $porPro[$pro]['saldo'],
            'imp' => $imp,
            'id' => (int)$m['id'],
        ];
    }

    // Proveedores solo con saldo anterior y sin movimientos en el período
    if ($f['desde']) {
        foreach ($antPorPro as $pro => $sa) {
            if (isset($porPro[$pro])) {
                continue;
            }
            if (!$f['todos'] && $pro !== $f['pro']) {
                continue;
            }
            $porPro[$pro] = [
                'pro' => $pro,
                'raz' => '',
                'saldo_ant' => (float)$sa,
                'saldo' => (float)$sa,
                'filas' => [],
                'tot_debe' => 0.0,
                'tot_haber' => 0.0,
            ];
        }
        if ($porPro) {
            $cods = array_keys($porPro);
            $ph = implode(',', array_fill(0, count($cods), '?'));
            $stN = $pdo->prepare("
                SELECT RTRIM(cco_CodPro) pro, MAX(RTRIM(ccopro_RazSoc)) raz
                FROM CabCompra
                WHERE RTRIM(cco_CodPro) IN ($ph)
                GROUP BY RTRIM(cco_CodPro)
            ");
            $stN->execute($cods);
            foreach ($stN->fetchAll(PDO::FETCH_ASSOC) as $n) {
                if (isset($porPro[$n['pro']]) && $porPro[$n['pro']]['raz'] === '') {
                    $porPro[$n['pro']]['raz'] = $n['raz'];
                }
            }
        }
    }

    if ($f['solo_saldo']) {
        $porPro = array_filter($porPro, static function ($p) {
            return abs((float)$p['saldo']) > 0.01;
        });
    }

    ksort($porPro);
    $lista = array_values($porPro);
    $total = 0.0;
    foreach ($lista as $p) {
        $total = round($total + (float)$p['saldo'], 2);
    }

    return [
        'tipo' => 'estado',
        'proveedores' => $lista,
        'total' => $total,
        'corte' => $f['hasta'] ?: ($f['desde'] ? null : date('Y-m-d')),
    ];
}

/**
 * Composición de saldos.
 * Universo = emisión en Desde/Hasta (o todas si no hay fechas).
 * Con Hasta → saldo al cierre (RelCompCpr hasta esa fecha).
 * Sin Hasta → saldo actual (cco_SaldoMonLoc).
 */
function ctcp_composicion(PDO $pdo, array $f): array
{
    $corte = $f['hasta'] ?: date('Y-m-d');
    $modo = $f['hasta'] ? 'cierre' : 'actual';
    $params = [];
    $where = ctcp_sql_es_ctacte('c');
    if (!$f['todos']) {
        $where[] = 'RTRIM(c.cco_CodPro) = ?';
        $params[] = $f['pro'];
    }
    // Siempre el filtro de emisión que puso la contadora (o todas).
    if ($x = ctcp_sql_desde('c', $params, $f['desde'])) {
        $where[] = $x;
    }
    if ($x = ctcp_sql_hasta('c', $params, $f['hasta'] ?: null)) {
        $where[] = $x;
    }

    $colsExtra = "
        CONVERT(varchar(10), c.cco_FContab, 23) AS fcont,
        RTRIM(ISNULL(c.ccocpg_Cod,'')) AS cpg,
        RTRIM(ISNULL(cp.cpg_Desc,'')) AS cpg_desc
    ";
    $joinCpg = ' LEFT JOIN CondPago cp ON RTRIM(cp.cpg_Cod) = RTRIM(ISNULL(c.ccocpg_Cod,\'\')) ';

    if ($modo === 'actual') {
        $where[] = 'ABS(ISNULL(c.cco_SaldoMonLoc, 0)) >= 0.01';
        $sql = "
            SELECT
                RTRIM(c.cco_CodPro) AS pro,
                RTRIM(c.ccopro_RazSoc) AS raz,
                c.cco_ID AS id,
                RTRIM(c.ccotco_Cod) AS tco,
                RTRIM(ISNULL(c.cco_Letra,'')) AS let,
                RTRIM(c.cco_CodPvt) AS pvt,
                RTRIM(c.cco_Nro) AS nro,
                CONVERT(varchar(10), c.cco_FEmision, 23) AS fem,
                CONVERT(varchar(10), c.cco_FVto, 23) AS fvto,
                $colsExtra,
                CAST(c.cco_ImpMonLoc AS decimal(18,2)) AS orig,
                CAST(c.cco_SaldoMonLoc AS decimal(18,2)) AS saldo
            FROM CabCompra c
            $joinCpg
            WHERE " . implode(' AND ', $where) . "
            ORDER BY RTRIM(c.cco_CodPro), c.cco_FEmision, c.cco_ID
        ";
        $st = $pdo->prepare($sql);
        $st->execute($params);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } else {
        // Saldo al cierre: Imp ± apps con emisión Col2 <= hasta.
        // ? del JOIN primero en el SQL → van al inicio de paramsExec.
        $paramsExec = [$corte, $corte];
        foreach ($params as $p) {
            $paramsExec[] = $p;
        }
        $sql = "
            SELECT
                RTRIM(c.cco_CodPro) AS pro,
                RTRIM(c.ccopro_RazSoc) AS raz,
                c.cco_ID AS id,
                RTRIM(c.ccotco_Cod) AS tco,
                RTRIM(ISNULL(c.cco_Letra,'')) AS let,
                RTRIM(c.cco_CodPvt) AS pvt,
                RTRIM(c.cco_Nro) AS nro,
                CONVERT(varchar(10), c.cco_FEmision, 23) AS fem,
                CONVERT(varchar(10), c.cco_FVto, 23) AS fvto,
                $colsExtra,
                CAST(c.cco_ImpMonLoc AS decimal(18,2)) AS orig,
                CAST(c.cco_ImpMonLoc + ISNULL(a.delta, 0) AS decimal(18,2)) AS saldo
            FROM CabCompra c
            $joinCpg
            LEFT JOIN (
                SELECT x.cco_ID, SUM(x.signed_imp) AS delta
                FROM (
                    SELECT r.rcccco_IDCol1 AS cco_ID, ISNULL(r.rcc_ImpMonLoc, 0) AS signed_imp
                    FROM RelCompCpr r
                    LEFT JOIN CabCompra pag ON pag.cco_ID = r.rcccco_IDCol2
                    WHERE r.rcccco_IDCol1 IS NOT NULL
                      AND COALESCE(pag.cco_FEmision, r.rcc_FecMod) < DATEADD(day, 1, CAST(? AS datetime))
                    UNION ALL
                    SELECT r.rcccco_IDCol2 AS cco_ID, -ISNULL(r.rcc_ImpMonLoc, 0) AS signed_imp
                    FROM RelCompCpr r
                    LEFT JOIN CabCompra pag ON pag.cco_ID = r.rcccco_IDCol2
                    WHERE r.rcccco_IDCol2 IS NOT NULL
                      AND COALESCE(pag.cco_FEmision, r.rcc_FecMod) < DATEADD(day, 1, CAST(? AS datetime))
                ) x
                GROUP BY x.cco_ID
            ) a ON a.cco_ID = c.cco_ID
            WHERE " . implode(' AND ', $where) . "
        ";
        $sql .= ' AND ABS(c.cco_ImpMonLoc + ISNULL(a.delta, 0)) >= 0.01';
        $sql .= ' ORDER BY RTRIM(c.cco_CodPro), c.cco_FEmision, c.cco_ID';
        $st = $pdo->prepare($sql);
        $st->execute($paramsExec);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    $corteTs = strtotime($corte . ' 23:59:59');
    $porPro = [];
    foreach ($rows as $r) {
        $pro = $r['pro'];
        if (!isset($porPro[$pro])) {
            $porPro[$pro] = [
                'pro' => $pro,
                'raz' => $r['raz'],
                'filas' => [],
                'total' => 0.0,
            ];
        }
        $saldo = (float)$r['saldo'];
        if (abs($saldo) < 0.01) {
            continue;
        }
        $fvto = $r['fvto'] ?: null;
        $mora = null;
        if ($fvto) {
            $dias = (int)floor(($corteTs - strtotime($fvto . ' 00:00:00')) / 86400);
            $mora = $dias > 0 ? $dias : 0;
        }
        $cpg = trim((string)($r['cpg'] ?? ''));
        $cpgDesc = trim((string)($r['cpg_desc'] ?? ''));
        $cond = trim($cpg . ($cpgDesc !== '' ? ' ' . $cpgDesc : ''));
        $fila = [
            'fecha' => $r['fem'],
            'comp' => ctcp_comp_txt($r['tco'], $r['let'], $r['pvt'], $r['nro']),
            'vto' => $fvto,
            'contab' => $r['fcont'] ?: null,
            'cond' => $cond,
            'orig' => (float)$r['orig'],
            'saldo' => $saldo,
            'mora' => $mora,
            'id' => (int)$r['id'],
        ];
        $porPro[$pro]['filas'][] = $fila;
        $porPro[$pro]['total'] = round($porPro[$pro]['total'] + $saldo, 2);
    }

    ksort($porPro);
    $lista = array_values($porPro);
    $total = 0.0;
    foreach ($lista as $p) {
        $total = round($total + (float)$p['total'], 2);
    }

    return [
        'tipo' => 'composicion',
        'modo' => $modo,
        'corte' => $corte,
        'proveedores' => $lista,
        'total' => $total,
    ];
}

function ctcp_consultar(PDO $pdo, array $f): array
{
    if ($f['tipo'] === 'estado') {
        return ctcp_estado($pdo, $f) + ['filtros' => $f];
    }
    return ctcp_composicion($pdo, $f) + ['filtros' => $f];
}

/**
 * Control al corte: estado (= Σ Imp con emisión <= corte) vs composición plena
 * (= Σ Imp+apps RelCompCpr hasta el corte, solo comprobantes con saldo).
 * Si no coinciden → desfase de datos (hay que Revisar).
 *
 * @return array{0: array<string,float>, 1: array<string,float>}
 */
function ctcp_saldos_control_al_corte(PDO $pdo, string $corte, array $pros): array
{
    $pros = array_values(array_unique(array_filter(array_map('strval', $pros))));
    if (!$pros) {
        return [[], []];
    }
    $ph = implode(',', array_fill(0, count($pros), '?'));

    $st = $pdo->prepare("
        SELECT RTRIM(c.cco_CodPro) AS pro,
               CAST(SUM(c.cco_ImpMonLoc) AS decimal(18,2)) AS saldo
        FROM CabCompra c
        WHERE ISNULL(c.cco_Anulado, 0) = 0
          AND c.cco_MarcaCdoCtaCteBcoTarj = 2
          AND RTRIM(c.ccotco_Cod) NOT IN ('PRP', 'NC1')
          AND RTRIM(c.cco_CodPro) IN ($ph)
          AND c.cco_FEmision < DATEADD(day, 1, CAST(? AS datetime))
        GROUP BY RTRIM(c.cco_CodPro)
    ");
    $st->execute(array_merge($pros, [$corte]));
    $mapEst = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $mapEst[$r['pro']] = (float)$r['saldo'];
    }

    $st = $pdo->prepare("
        SELECT RTRIM(c.cco_CodPro) AS pro,
               CAST(SUM(c.cco_ImpMonLoc + ISNULL(a.delta, 0)) AS decimal(18,2)) AS saldo
        FROM CabCompra c
        LEFT JOIN (
            SELECT x.cco_ID, SUM(x.signed_imp) AS delta
            FROM (
                SELECT r.rcccco_IDCol1 AS cco_ID, ISNULL(r.rcc_ImpMonLoc, 0) AS signed_imp
                FROM RelCompCpr r
                LEFT JOIN CabCompra pag ON pag.cco_ID = r.rcccco_IDCol2
                WHERE r.rcccco_IDCol1 IS NOT NULL
                  AND COALESCE(pag.cco_FEmision, r.rcc_FecMod) < DATEADD(day, 1, CAST(? AS datetime))
                UNION ALL
                SELECT r.rcccco_IDCol2 AS cco_ID, -ISNULL(r.rcc_ImpMonLoc, 0) AS signed_imp
                FROM RelCompCpr r
                LEFT JOIN CabCompra pag ON pag.cco_ID = r.rcccco_IDCol2
                WHERE r.rcccco_IDCol2 IS NOT NULL
                  AND COALESCE(pag.cco_FEmision, r.rcc_FecMod) < DATEADD(day, 1, CAST(? AS datetime))
            ) x
            GROUP BY x.cco_ID
        ) a ON a.cco_ID = c.cco_ID
        WHERE ISNULL(c.cco_Anulado, 0) = 0
          AND c.cco_MarcaCdoCtaCteBcoTarj = 2
          AND RTRIM(c.ccotco_Cod) NOT IN ('PRP', 'NC1')
          AND RTRIM(c.cco_CodPro) IN ($ph)
          AND c.cco_FEmision < DATEADD(day, 1, CAST(? AS datetime))
        GROUP BY RTRIM(c.cco_CodPro)
    ");
    $st->execute(array_merge([$corte, $corte], $pros, [$corte]));
    $mapComp = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $mapComp[$r['pro']] = (float)$r['saldo'];
    }

    return [$mapEst, $mapComp];
}

/**
 * Lista unificada para grilla “Todos”.
 * Une proveedores del Estado y de la Composición con el mismo filtro,
 * para que no “desaparezcan” los que tienen movimientos/saldo de estado
 * pero ningún comprobante abierto en composición (o al revés).
 * Revisar = desfase estado ↔ composición al corte.
 */
function ctcp_lista_revisar(PDO $pdo, array $f): array
{
    $corte = $f['hasta'] ?: date('Y-m-d');
    $esEstado = ($f['tipo'] ?? '') === 'estado';

    $fEst = $f;
    $fEst['tipo'] = 'estado';
    $fEst['modo'] = '';
    // En la unión no descartamos por saldo del informe activo: miramos ambos.
    $fEst['solo_saldo'] = false;
    $estData = ctcp_estado($pdo, $fEst);

    $fComp = $f;
    $fComp['tipo'] = 'composicion';
    $fComp['modo'] = $f['hasta'] ? 'cierre' : 'actual';
    $fComp['solo_saldo'] = false;
    $compData = ctcp_composicion($pdo, $fComp);

    $porPro = [];
    foreach ($estData['proveedores'] as $p) {
        $pro = $p['pro'];
        $porPro[$pro] = [
            'pro' => $pro,
            'raz' => $p['raz'],
            'saldo_estado' => (float)$p['saldo'],
            'saldo_ant' => (float)($p['saldo_ant'] ?? 0),
            'cant_estado' => count($p['filas'] ?? []),
            'saldo_comp' => 0.0,
            'cant_comp' => 0,
        ];
    }
    foreach ($compData['proveedores'] as $p) {
        $pro = $p['pro'];
        if (!isset($porPro[$pro])) {
            $porPro[$pro] = [
                'pro' => $pro,
                'raz' => $p['raz'],
                'saldo_estado' => 0.0,
                'saldo_ant' => 0.0,
                'cant_estado' => 0,
                'saldo_comp' => 0.0,
                'cant_comp' => 0,
            ];
        }
        $porPro[$pro]['raz'] = $p['raz'] ?: $porPro[$pro]['raz'];
        // Solo comprobantes con saldo abierto (aunque el fetch vino sin filtro).
        $abiertos = 0;
        $sumAbiertos = 0.0;
        foreach ($p['filas'] ?? [] as $fila) {
            $s = (float)($fila['saldo'] ?? 0);
            if (abs($s) <= 0.01) {
                continue;
            }
            $abiertos++;
            $sumAbiertos = round($sumAbiertos + $s, 2);
        }
        $porPro[$pro]['saldo_comp'] = $sumAbiertos;
        $porPro[$pro]['cant_comp'] = $abiertos;
    }

    $pros = array_keys($porPro);
    [$mapEst, $mapComp] = ctcp_saldos_control_al_corte($pdo, $corte, $pros);

    $rows = [];
    $totalVista = 0.0;
    foreach ($porPro as $pro => $p) {
        $ctrlEst = (float)($mapEst[$pro] ?? $p['saldo_estado']);
        $ctrlComp = (float)($mapComp[$pro] ?? $p['saldo_comp']);
        // Preferir controles plenos al corte (sin depender del “desde” de emisión
        // en el cruce de integridad).
        $desfase = round($ctrlEst - $ctrlComp, 2);
        $revisar = abs($desfase) > 0.01;

        $saldoVista = $esEstado ? (float)$p['saldo_estado'] : (float)$p['saldo_comp'];
        $cantVista = $esEstado ? (int)$p['cant_estado'] : (int)$p['cant_comp'];

        if (!empty($f['solo_saldo'])) {
            // Entra si tiene saldo en CUALQUIERA de los dos informes o desfase.
            if (abs($p['saldo_estado']) <= 0.01 && abs($p['saldo_comp']) <= 0.01 && !$revisar) {
                continue;
            }
        }

        $totalVista = round($totalVista + $saldoVista, 2);
        $rows[] = [
            'pro' => $pro,
            'raz' => $p['raz'],
            'saldo' => $saldoVista,
            'saldo_ant' => (float)$p['saldo_ant'],
            'saldo_estado' => (float)$p['saldo_estado'],
            'saldo_comp' => (float)$p['saldo_comp'],
            'saldo_ctrl' => $esEstado ? $ctrlEst : $ctrlComp,
            'desfase' => $desfase,
            'cant' => $cantVista,
            'cant_estado' => (int)$p['cant_estado'],
            'cant_comp' => (int)$p['cant_comp'],
            'sin_movs' => $esEstado && (int)$p['cant_estado'] === 0,
            'sin_abiertos' => !$esEstado && (int)$p['cant_comp'] === 0,
            'revisar' => $revisar,
        ];
    }

    usort($rows, static function ($a, $b) {
        if ($a['revisar'] !== $b['revisar']) {
            return $a['revisar'] ? -1 : 1;
        }
        return abs($b['desfase']) <=> abs($a['desfase'])
            ?: abs($b['saldo']) <=> abs($a['saldo']);
    });

    return [
        'ok' => true,
        'tipo' => $esEstado ? 'estado' : 'composicion',
        'modo' => $esEstado ? '' : ($f['hasta'] ? 'cierre' : 'actual'),
        'corte' => $corte,
        'total' => $totalVista,
        'cantidad' => count($rows),
        'proveedores' => $rows,
        'filtros' => $f,
    ];
}

/**
 * Resumen de Cuentas Corrientes Acreedoras (Bejerman).
 *
 * Importes Originales (emisión en Desde/Hasta o todas):
 *   Debe  = Σ Imp > 0
 *   Haber = Σ |Imp| cuando Imp < 0
 *   Total = Debe − Haber (= Σ Imp)
 *
 * Saldos de Comprobantes: cco_SaldoMonLoc actual de esos mismos comprobantes.
 *   Vencido / a Vencer según FVto vs hoy (fecha del listado).
 *   * = Importes Originales.Total ≠ Saldos.Total
 */
function ctcp_resumen(PDO $pdo, array $f): array
{
    $hoy = date('Y-m-d');
    $refVto = $hoy;

    $params = [];
    $where = ctcp_sql_es_ctacte('c');
    if (!$f['todos']) {
        $where[] = 'RTRIM(c.cco_CodPro) = ?';
        $params[] = $f['pro'];
    }
    if ($x = ctcp_sql_desde('c', $params, $f['desde'])) {
        $where[] = $x;
    }
    if ($x = ctcp_sql_hasta('c', $params, $f['hasta'])) {
        $where[] = $x;
    }
    $whereSql = implode(' AND ', $where);

    $sqlImp = "
        SELECT
            RTRIM(c.cco_CodPro) AS pro,
            MAX(RTRIM(c.ccopro_RazSoc)) AS raz,
            CAST(SUM(CASE WHEN c.cco_ImpMonLoc > 0 THEN c.cco_ImpMonLoc ELSE 0 END) AS decimal(18,2)) AS debe,
            CAST(SUM(CASE WHEN c.cco_ImpMonLoc < 0 THEN -c.cco_ImpMonLoc ELSE 0 END) AS decimal(18,2)) AS haber,
            CAST(SUM(c.cco_ImpMonLoc) AS decimal(18,2)) AS total_imp
        FROM CabCompra c
        WHERE $whereSql
        GROUP BY RTRIM(c.cco_CodPro)
    ";
    $st = $pdo->prepare($sqlImp);
    $st->execute($params);
    $porPro = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $porPro[$r['pro']] = [
            'pro' => $r['pro'],
            'raz' => $r['raz'],
            'debe' => (float)$r['debe'],
            'haber' => (float)$r['haber'],
            'total_imp' => (float)$r['total_imp'],
            'vencido' => 0.0,
            'a_vencer' => 0.0,
            'total_saldo' => 0.0,
            'asterisco' => false,
        ];
    }

    $sqlSal = "
        SELECT
            RTRIM(c.cco_CodPro) AS pro,
            RTRIM(c.ccopro_RazSoc) AS raz,
            CONVERT(varchar(10), c.cco_FVto, 23) AS fvto,
            CAST(c.cco_SaldoMonLoc AS decimal(18,2)) AS saldo
        FROM CabCompra c
        WHERE $whereSql
          AND ABS(ISNULL(c.cco_SaldoMonLoc, 0)) >= 0.01
    ";
    $st = $pdo->prepare($sqlSal);
    $st->execute($params);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $pro = $r['pro'];
        if (!isset($porPro[$pro])) {
            $porPro[$pro] = [
                'pro' => $pro,
                'raz' => $r['raz'],
                'debe' => 0.0,
                'haber' => 0.0,
                'total_imp' => 0.0,
                'vencido' => 0.0,
                'a_vencer' => 0.0,
                'total_saldo' => 0.0,
                'asterisco' => false,
            ];
        } elseif ($porPro[$pro]['raz'] === '' && $r['raz']) {
            $porPro[$pro]['raz'] = $r['raz'];
        }
        $s = (float)$r['saldo'];
        $fv = $r['fvto'] ?? null;
        if ($fv && $fv > $refVto) {
            $porPro[$pro]['a_vencer'] = round($porPro[$pro]['a_vencer'] + $s, 2);
        } else {
            $porPro[$pro]['vencido'] = round($porPro[$pro]['vencido'] + $s, 2);
        }
        $porPro[$pro]['total_saldo'] = round($porPro[$pro]['total_saldo'] + $s, 2);
    }

    $rows = [];
    $tot = [
        'debe' => 0.0, 'haber' => 0.0, 'total_imp' => 0.0,
        'vencido' => 0.0, 'a_vencer' => 0.0, 'total_saldo' => 0.0,
    ];
    foreach ($porPro as $p) {
        $p['asterisco'] = abs($p['total_imp'] - $p['total_saldo']) > 0.01;
        // Bejerman muestra el proveedor si hubo Importes Originales en el período
        // aunque Saldos (vencido/a vencer) den 0 hoy. "Solo con saldo" no debe
        // ocultar filas con movimiento en el rango de emisión (ej. ELIT 000016).
        if (!empty($f['solo_saldo'])
            && abs($p['total_saldo']) <= 0.01
            && abs($p['total_imp']) <= 0.01
        ) {
            continue;
        }
        foreach ($tot as $k => $_) {
            $tot[$k] = round($tot[$k] + (float)$p[$k], 2);
        }
        $rows[] = $p;
    }

    usort($rows, static function ($a, $b) {
        return strcmp($a['pro'], $b['pro']);
    });

    $periodo = 'Todas las fechas';
    if ($f['desde'] || $f['hasta']) {
        $periodo = ($f['desde'] ? ctcp_f_ar($f['desde'], false) : '…')
            . '-'
            . ($f['hasta'] ? ctcp_f_ar($f['hasta'], false) : '…');
    }

    return [
        'ok' => true,
        'tipo' => 'resumen',
        'modo' => 'actual',
        'corte' => $hoy,
        'ref_vto' => $refVto,
        'periodo' => $periodo,
        'proveedores' => $rows,
        'totales' => $tot,
        'cantidad' => count($rows),
        'filtros' => $f,
    ];
}
