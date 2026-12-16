<?php
/**
 * Rendimientos ST: cálculo mensual por técnico y guardado de los meses.
 * G/H (órdenes rendidas e importe) y I/J/K (facturado, mano de obra, repuestos) salen de las bases,
 * con la misma lógica que el tablero de escritorio Cesar\ServicioTecnico\Tablero\Form1.vb.
 * B/C/D/E (sueldo, aguinaldo, SUSS, adicional) se cargan una vez por mes desde la web.
 * Datos guardados: data/rendimientos_st.json (enero–agosto 2026 vienen del Excel ST COSTO OPERATIVO).
 */
date_default_timezone_set('America/Argentina/Buenos_Aires');

const REND_PORC_SUSS = 46.22;
const REND_MESES = [1 => 'Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto',
    'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'];

function rend_archivo(): string
{
    return __DIR__ . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'rendimientos_st.json';
}

/** @return array<int, array> filas de todos los meses guardados */
function rend_leer(): array
{
    $f = rend_archivo();
    if (is_readable($f)) {
        $d = json_decode((string)file_get_contents($f), true);
        if (is_array($d) && isset($d['filas']) && is_array($d['filas'])) {
            return $d['filas'];
        }
    }
    $viejo = __DIR__ . '/rendimientos/filas.json';
    $filas = [];
    if (is_readable($viejo)) {
        $txt = (string)file_get_contents($viejo);
        $txt = preg_replace('/^\xEF\xBB\xBF/', '', $txt);
        foreach ((array)json_decode($txt, true) as $r) {
            $r['anio'] = 2026;
            $r['origen'] = 'excel';
            $filas[] = $r;
        }
        rend_escribir($filas);
    }
    return $filas;
}

function rend_escribir(array $filas): void
{
    usort($filas, static fn($a, $b) => [$a['anio'], $a['mes']] <=> [$b['anio'], $b['mes']]);
    $f = rend_archivo();
    if (is_file($f)) {
        @copy($f, $f . '.bak');
    }
    $json = json_encode(['actualizado' => date('c'), 'filas' => array_values($filas)],
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    if (file_put_contents($f . '.tmp', $json, LOCK_EX) === false || !rename($f . '.tmp', $f)) {
        throw new RuntimeException('No se pudo guardar ' . $f);
    }
}

function rend_pdo(): PDO
{
    return new PDO('sqlsrv:Server=serversql;Database=SBDABSRL;TrustServerCertificate=yes;LoginTimeout=12', 'sa', '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::SQLSRV_ATTR_QUERY_TIMEOUT => 120,
    ]);
}

/** "MARIANO DI LORETTO" → "MARIANO" (los nombres del tablero son la primera palabra). */
function rend_tec_corto($nombre): string
{
    $n = strtoupper(trim((string)$nombre));
    if ($n === '' || $n === 'SIN TECNICO' || $n === 'SIN_TECNICO') {
        return '';
    }
    return preg_split('/\s+/', $n)[0];
}

function rend_in_ints(array $ids): string
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    return $ids ? implode(',', $ids) : 'NULL';
}

/**
 * Datos del mes que salen de las bases, por técnico (nombre corto).
 * @return array{tecnicos: array<string, array>, otros: array<string, array>, desde: string, hasta: string}
 */
function rend_calcular_mes(int $anio, int $mes): array
{
    $pdo = rend_pdo();
    $desde = sprintf('%04d-%02d-01', $anio, $mes);
    $hasta = date('Y-m-t', strtotime($desde)) . ' 23:59:00';
    $tec = [];
    $vacio = ['ordRendidas' => 0, 'impOrden' => 0.0, 'ordFacturadas' => 0, 'ingFacturado' => 0.0, 'repuestos' => 0.0];

    $st = $pdo->prepare("
        SELECT T.tec_Nombre, COUNT(*) n, CAST(SUM(ISNULL(O.TotalManoObra,0)) AS float) mo
        FROM SERVICIOTECNICO.dbo.Orden O
        JOIN SERVICIOTECNICO.dbo.Tecnico T ON T.tec_Cod = O.tec_Cod
        WHERE O.FechaSalida >= ? AND O.FechaSalida <= ? AND O.EstadoTrabajoID >= 5
        GROUP BY T.tec_Nombre
    ");
    $st->execute([$desde, $hasta]);
    foreach ($st->fetchAll() as $r) {
        $k = rend_tec_corto($r['tec_Nombre']);
        if ($k === '') {
            continue;
        }
        $tec[$k] = $tec[$k] ?? $vacio;
        $tec[$k]['ordRendidas'] += (int)$r['n'];
        $tec[$k]['impOrden'] += (float)$r['mo'];
    }

    $st = $pdo->prepare("
        WITH Items AS (
            SELECT C.cvetco_Cod, C.cve_CodPvt, C.cve_Nro,
                CASE WHEN TRY_CAST(A.artda1_cod AS INT) < 9000 OR I.iveart_CodGen IN ('1','105') THEN I.ive_NetoLoc ELSE 0 END Rep,
                CASE WHEN TRY_CAST(A.artda1_cod AS INT) >= 9000 THEN I.ive_NetoLoc ELSE 0 END MO
            FROM CabVenta C JOIN ItemVta I ON I.ivecve_ID = C.cve_ID JOIN Articulos A ON I.iveart_CodGen = A.art_CodGen
            WHERE C.cvepre_Cod = '0001' AND C.cvepry_Cod = '0002' AND C.cvetco_Cod NOT IN ('RFC','RFI','RI')
              AND C.cvetco_Cod NOT LIKE 'NC%' AND C.cve_FEmision BETWEEN :d1 AND :h1
            UNION ALL
            SELECT C.cvetco_Cod, C.cve_CodPvt, C.cve_Nro,
                CASE WHEN TRY_CAST(A.artda1_cod AS INT) < 9000 OR I.iveart_CodGen IN ('1','105') THEN I.ive_NetoLoc + I.ive_IInscLoc ELSE 0 END,
                CASE WHEN TRY_CAST(A.artda1_cod AS INT) >= 9000 THEN I.ive_NetoLoc + I.ive_IInscLoc ELSE 0 END
            FROM CabVenta C JOIN ItemVta I ON I.ivecve_ID = C.cve_ID JOIN Articulos A ON I.iveart_CodGen = A.art_CodGen
            WHERE C.cvepre_Cod = '0002' AND C.cvepry_Cod = '0002' AND C.cvetco_Cod NOT IN ('RFC','RFI','RI')
              AND C.cve_FEmision BETWEEN :d2 AND :h2
            UNION ALL
            SELECT C.cvetco_Cod, C.cve_CodPvt, C.cve_Nro, 0, SUM(D.div_ImpNeto)
            FROM CabVenta C JOIN DetIvaVta D ON C.cve_ID = D.divcve_ID
            WHERE C.cvetco_Cod = 'NC' AND C.cvepry_Cod = '0002' AND C.cve_FEmision BETWEEN :d3 AND :h3 AND D.div_Tasa1 <> 0
            GROUP BY C.cvetco_Cod, C.cve_CodPvt, C.cve_Nro
        ), Agr AS (
            SELECT cvetco_Cod, cve_CodPvt, cve_Nro, SUM(Rep) Rep, SUM(MO) MO FROM Items GROUP BY cvetco_Cod, cve_CodPvt, cve_Nro
        )
        SELECT RTRIM(C.cvetco_Cod) tipo, RTRIM(C.cve_CodPvt) pto, RTRIM(C.cve_Nro) nro, MAX(RTRIM(C.cve_CodCli)) cli,
               CAST(ISNULL(A.Rep,0) AS float) rep, CAST(ISNULL(A.MO,0) AS float) mo,
               (SELECT MAX(F.NroId) FROM AACabFac F WHERE F.Tipo = C.cvetco_Cod AND F.Pto = C.cve_CodPvt AND F.Num = C.cve_Nro) nro_id
        FROM CabVenta C
        LEFT JOIN Agr A ON A.cvetco_Cod = C.cvetco_Cod AND A.cve_CodPvt = C.cve_CodPvt AND A.cve_Nro = C.cve_Nro
        WHERE (C.cvepre_Cod = '0001' OR (C.cvepre_Cod = '0002' AND C.cvetco_Cod <> 'RI'))
          AND C.cvepry_Cod = '0002' AND C.cvetco_Cod NOT IN ('RFC','RFI') AND C.cve_FEmision BETWEEN :d4 AND :h4
        GROUP BY C.cvetco_Cod, C.cve_CodPvt, C.cve_Nro, A.Rep, A.MO
    ");
    $p = [];
    foreach ([1, 2, 3, 4] as $i) {
        $p[":d$i"] = $desde;
        $p[":h$i"] = $hasta;
    }
    $st->execute($p);
    $comps = $st->fetchAll();

    // Asignación de técnico: mismo orden de búsqueda que Form1.vb (agruparPorTecnico / ObtenerTecnicoPorComprobante / ObtenerTecnicoPorNroId).
    $cache = [];
    $uno = static function (string $sql, array $p) use ($pdo, &$cache) {
        $k = $sql . '|' . implode('|', $p);
        if (!array_key_exists($k, $cache)) {
            $q = $pdo->prepare($sql);
            $q->execute($p);
            $v = $q->fetchColumn();
            $cache[$k] = $v === false || $v === null ? null : (string)$v;
        }
        return $cache[$k];
    };
    $tecDeOrden = static fn($nro) => $uno("SELECT TOP 1 T.tec_Nombre FROM SERVICIOTECNICO.dbo.Orden O JOIN SERVICIOTECNICO.dbo.Tecnico T ON T.tec_Cod = O.tec_Cod WHERE O.NroOrden = ?", [(string)$nro]);
    $lineas = static function (int $id) use ($pdo) {
        $q = $pdo->prepare("SELECT RTRIM(ISNULL(Linea1,'')) l1, RTRIM(CodArt) cod FROM AADetFac WHERE Id = ? ORDER BY Renglon");
        $q->execute([$id]);
        return $q->fetchAll();
    };

    $otros = [];
    foreach ($comps as $c) {
        $nroId = (int)$c['nro_id'];
        $comp = $c['tipo'] . '-' . $c['pto'] . '-' . $c['nro'];
        $nombre = '';
        if (stripos($comp, 'NC') === 0) {
            $nombre = 'OTROS';
        } else {
            $dets = $nroId > 0 ? $lineas($nroId) : [];
            if (count($dets) === 1 && strtoupper($dets[0]['cod']) === 'S487') {
                $nombre = 'REVISION';
            } else {
                $nombre = (string)$uno("SELECT TOP 1 T.tec_Nombre FROM SERVICIOTECNICO.dbo.Orden O JOIN SERVICIOTECNICO.dbo.Tecnico T ON O.tec_Cod = T.tec_Cod WHERE O.NroRemito = ? AND O.Cli_Cod = ?",
                    [$comp, str_pad($c['cli'], 6, '0', STR_PAD_LEFT)]);
                if ($nombre === '' && in_array($c['tipo'], ['FC', 'FC1'], true)) {
                    $idFac = $uno("SELECT NroId FROM AACabFac WHERE Num = ? AND Tipo = ? AND Fecha BETWEEN ? AND ?", [$c['nro'], $c['tipo'], $desde, $hasta]);
                    $idOrden = $idFac === null ? null : $uno("SELECT IdOrden FROM AARelOrFc WHERE IdFactura = ?", [$idFac]);
                    if ($idOrden === null) {
                        $nombre = 'SIN TECNICO';
                        foreach ($idFac === null ? [] : $lineas((int)$idFac) as $ren) {
                            if (preg_match('/OR\s+(\d+)/', $ren['l1'], $m)) {
                                $nombre = (string)$tecDeOrden($m[1]);
                                break;
                            }
                        }
                    }
                }
                $nombre = strtoupper(trim($nombre));
                if ($nombre === '' || $nombre === 'SIN TECNICO' || $nombre === 'SIN_TECNICO') {
                    $idRel = $uno("SELECT TOP 1 IdOrden FROM AARelOrFc WHERE IdFactura = ?", [(string)$nroId]) ?? (string)$nroId;
                    $l1 = (string)$uno("SELECT TOP 1 Linea1 FROM AADetFac WHERE Id = ? ORDER BY Renglon", [$idRel]);
                    $nombre = preg_match('/\d+/', $l1, $m) ? strtoupper(trim((string)$tecDeOrden($m[0]))) : '';
                }
                if ($nombre === '' || $nombre === 'SIN TECNICO' || $nombre === 'SIN_TECNICO') {
                    $nombre = 'SIN_TECNICO';
                }
            }
        }
        if (!in_array($nombre, ['OTROS', 'REVISION', 'SIN_TECNICO'], true)) {
            $nombre = rend_tec_corto($nombre);
        }
        $dest = in_array($nombre, ['OTROS', 'REVISION', 'SIN_TECNICO'], true) ? 'otros' : 'tec';
        if ($dest === 'tec') {
            $tec[$nombre] = $tec[$nombre] ?? $vacio;
            $tec[$nombre]['ordFacturadas']++;
            $tec[$nombre]['ingFacturado'] += (float)$c['mo'];
            $tec[$nombre]['repuestos'] += (float)$c['rep'];
        } else {
            $otros[$nombre] = $otros[$nombre] ?? ['cant' => 0, 'mo' => 0.0, 'rep' => 0.0];
            $otros[$nombre]['cant']++;
            $otros[$nombre]['mo'] += (float)$c['mo'];
            $otros[$nombre]['rep'] += (float)$c['rep'];
        }
    }

    if (isset($tec['JAVIER'])) {
        $mo = $tec['JAVIER']['ingFacturado'];
        $nuevo = round($mo / 2.42, 2);
        $tec['JAVIER']['ingFacturado'] = $nuevo;
        $tec['JAVIER']['repuestos'] += $mo - $nuevo;
    }
    foreach ($tec as $k => $v) {
        foreach (['impOrden', 'ingFacturado', 'repuestos'] as $campo) {
            $tec[$k][$campo] = round($v[$campo], 2);
        }
    }
    ksort($tec);
    return ['tecnicos' => $tec, 'otros' => $otros, 'desde' => $desde, 'hasta' => substr($hasta, 0, 10)];
}

/** Propuesta para cargar un mes: datos de la base + B/C/D/E del mes anterior como punto de partida. */
function rend_preparar_mes(int $anio, int $mes): array
{
    $filas = rend_leer();
    $calc = rend_calcular_mes($anio, $mes);
    $actual = [];
    $previo = [];
    foreach ($filas as $r) {
        if ((int)$r['anio'] === $anio && (int)$r['mes'] === $mes) {
            $actual[$r['tecnico']] = $r;
        }
    }
    $ant = $mes === 1 ? [$anio - 1, 12] : [$anio, $mes - 1];
    foreach ($filas as $r) {
        if ((int)$r['anio'] === $ant[0] && (int)$r['mes'] === $ant[1]) {
            $previo[$r['tecnico']] = $r;
        }
    }
    $nombres = array_unique(array_merge(array_keys($previo), array_keys($calc['tecnicos']), array_keys($actual)));
    $out = [];
    foreach ($nombres as $t) {
        $base = $calc['tecnicos'][$t] ?? ['ordRendidas' => 0, 'impOrden' => 0, 'ordFacturadas' => 0, 'ingFacturado' => 0, 'repuestos' => 0];
        if (isset($actual[$t])) {
            $carga = ['sueldo' => $actual[$t]['sueldo'], 'aguinaldo' => $actual[$t]['aguinaldo'],
                      'suss' => $actual[$t]['suss'], 'adicCob' => $actual[$t]['adicCob']];
        } else {
            $pv = $previo[$t] ?? null;
            $sueldo = $pv ? (float)$pv['sueldo'] : 0.0;
            $externo = $sueldo <= 0;
            $carga = [
                'sueldo' => $sueldo,
                'aguinaldo' => 0,
                'suss' => $externo ? ($pv ? (float)$pv['suss'] : 0) : round($sueldo * REND_PORC_SUSS / 100, 2),
                'adicCob' => $externo ? $base['impOrden'] : ($pv ? (float)$pv['adicCob'] : 0),
            ];
        }
        $out[] = ['tecnico' => $t, 'carga' => $carga, 'base' => $base, 'mes_anterior' => isset($previo[$t])];
    }
    usort($out, static function ($a, $b) {
        return [$b['mes_anterior'], $a['tecnico']] <=> [$a['mes_anterior'], $b['tecnico']];
    });
    return ['ok' => true, 'anio' => $anio, 'mes' => $mes, 'mesLabel' => REND_MESES[$mes], 'existe' => (bool)$actual,
            'porc_suss' => REND_PORC_SUSS, 'desde' => $calc['desde'], 'hasta' => $calc['hasta'],
            'tecnicos' => $out, 'otros' => $calc['otros']];
}

/**
 * Guarda (o reemplaza) un mes. Recalcula G–K en el momento para que queden congelados con la carga.
 * @param array $cargas [{tecnico, sueldo, aguinaldo, suss, adicCob}]
 */
function rend_guardar_mes(int $anio, int $mes, array $cargas, string $usuario): array
{
    $calc = rend_calcular_mes($anio, $mes);
    $nuevas = [];
    foreach ($cargas as $c) {
        $t = rend_tec_corto($c['tecnico'] ?? '');
        if ($t === '') {
            continue;
        }
        $num = static fn($k) => round(max(0, (float)str_replace(',', '.', (string)($c[$k] ?? 0))), 2);
        $b = $num('sueldo');
        $ag = $num('aguinaldo');
        $d = $num('suss');
        $e = $num('adicCob');
        $base = $calc['tecnicos'][$t] ?? ['ordRendidas' => 0, 'impOrden' => 0, 'ordFacturadas' => 0, 'ingFacturado' => 0, 'repuestos' => 0];
        $costo = round($b + $ag + $d + $e, 2);
        $nuevas[] = [
            'anio' => $anio, 'mes' => $mes, 'hoja' => strtoupper(substr(REND_MESES[$mes], 0, 3)) . '-' . substr((string)$anio, 2),
            'mesLabel' => REND_MESES[$mes], 'tecnico' => $t,
            'sueldo' => $b, 'aguinaldo' => $ag, 'suss' => $d, 'adicCob' => $e, 'costo' => $costo,
            'ordRendidas' => (int)$base['ordRendidas'], 'impOrden' => (float)$base['impOrden'],
            'ordFacturadas' => (int)$base['ordFacturadas'], 'ingFacturado' => (float)$base['ingFacturado'],
            'repuestos' => (float)$base['repuestos'],
            'diferencia' => round((float)$base['ingFacturado'] - $costo, 2),
            'origen' => 'tablero', 'cargado_por' => $usuario, 'cargado_en' => date('Y-m-d H:i:s'),
        ];
    }
    if (!$nuevas) {
        return ['ok' => false, 'error' => 'No llegó ningún técnico para guardar'];
    }
    $filas = array_values(array_filter(rend_leer(), static fn($r) => !((int)$r['anio'] === $anio && (int)$r['mes'] === $mes)));
    rend_escribir(array_merge($filas, $nuevas));
    return ['ok' => true, 'guardadas' => count($nuevas), 'mesLabel' => REND_MESES[$mes]];
}
