<?php
/**
 * Qué entra al portal Litoral.
 * - Abono: el detalle de la factura dice LITORAL (campaña y resumen de deudores).
 * - Extra: sin abono mensual; solo actualización de certificado (sistema anterior).
 */
function portal_litoral_clientes_extra()
{
    return ['017110', '101520', '100875'];
}

function portal_litoral_excel_path()
{
    $cands = [
        'C:\\Users\\Administrador\\Desktop\\Barrios Computacion.xlsx',
        __DIR__ . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'Barrios Computacion.xlsx',
    ];
    foreach ($cands as $p) {
        if (is_readable($p)) {
            return $p;
        }
    }
    return null;
}

function portal_litoral_cuits_desde_xlsx($path)
{
    if (!class_exists('ZipArchive')) {
        return [];
    }
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) {
        return [];
    }
    $ssXml = $zip->getFromName('xl/sharedStrings.xml');
    $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
    $zip->close();
    if ($sheetXml === false) {
        return [];
    }
    $strings = [];
    if ($ssXml) {
        $sx = @simplexml_load_string($ssXml);
        if ($sx) {
            foreach ($sx->si as $si) {
                $strings[] = (string)$si->t;
            }
        }
    }
    $sheet = @simplexml_load_string($sheetXml);
    if (!$sheet) {
        return [];
    }
    $out = [];
    $seen = [];
    foreach ($sheet->sheetData->row as $row) {
        if ((int)$row['r'] === 1) {
            continue;
        }
        $cuitRaw = '';
        foreach ($row->c as $c) {
            $ref = (string)$c['r'];
            $col = preg_replace('/\d+/', '', $ref);
            if ($col !== 'D') {
                continue;
            }
            $v = (string)$c->v;
            if ((string)$c['t'] === 's') {
                $v = $strings[(int)$v] ?? $v;
            } elseif ($v !== '' && is_numeric($v) && strpos($v, 'E') !== false) {
                $v = sprintf('%.0f', (float)$v);
            }
            $cuitRaw = $v;
            break;
        }
        $cuit = portal_cuit_solo_digitos($cuitRaw);
        if (strlen($cuit) < 8 || isset($seen[$cuit])) {
            continue;
        }
        $seen[$cuit] = true;
        $out[] = $cuit;
    }
    return $out;
}

/** Lista propia de abonados: un CUIT por línea, lo que sigue a # es comentario. */
function portal_litoral_cuits_desde_txt($path)
{
    $out = [];
    foreach (@file($path, FILE_IGNORE_NEW_LINES) ?: [] as $ln) {
        $cuit = portal_cuit_solo_digitos(explode('#', $ln, 2)[0]);
        if (strlen($cuit) >= 8 && !in_array($cuit, $out, true)) {
            $out[] = $cuit;
        }
    }
    return $out;
}

/**
 * CUITs de abonados activos (incluida la empresa).
 * Orden: data/abonados_litoral.txt → Excel de BIT → última copia conocida.
 */
function portal_litoral_abonados_cuit()
{
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }
    $txt = __DIR__ . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'abonados_litoral.txt';
    if (is_readable($txt)) {
        $fromTxt = portal_litoral_cuits_desde_txt($txt);
        if ($fromTxt) {
            $cached = $fromTxt;
            return $cached;
        }
    }
    $path = portal_litoral_excel_path();
    if ($path) {
        $fromFile = portal_litoral_cuits_desde_xlsx($path);
        if ($fromFile) {
            $cached = $fromFile;
            return $cached;
        }
    }
    $cached = [
        '20101817610',
        '20119412472',
        '20170398514',
        '20177518639',
        '20201177600',
        '20217350442',
        '20220871569',
        '20233833186',
        '20257608736',
        '20262863272',
        '20270540792',
        '20273127381',
        '20273591177',
        '20301338717',
        '20311102126',
        '20312584086',
        '20314599986',
        '20331216276',
        '20348964632',
        '20372209608',
        '20409523324',
        '20420030526',
        '23206510579',
        '23246010374',
        '23272990204',
        '27062571506',
        '27105628590',
        '27168323021',
        '27213009325',
        '27218706776',
        '27286758881',
        '27287459047',
        '27303814596',
        '27327354375',
        '27344482255',
        '27360629029',
        '27392213517',
        '30588487284',
        '30709420212',
        '30709826758',
        '30711533679',
        '30712190015',
        '30716175576',
        '30717305449',
        '30717356108',
        '30718102258',
        '30718363965',
        '30718727231',
    ];
    return $cached;
}

function portal_cuit_solo_digitos($s)
{
    return preg_replace('/\D+/', '', (string)$s);
}

function portal_cuit_excel_de($cuit)
{
    static $exacto = null;
    static $nucleo = null;
    if ($exacto === null) {
        $exacto = [];
        $nucleo = [];
        foreach (portal_litoral_abonados_cuit() as $c) {
            $d = portal_cuit_solo_digitos($c);
            if ($d === '') {
                continue;
            }
            $exacto[$d] = $d;
            if (strlen($d) === 11) {
                $nucleo[substr($d, 2, 8)] = $d;
            }
        }
    }
    $d = portal_cuit_solo_digitos($cuit);
    if ($d === '') {
        return null;
    }
    if (isset($exacto[$d])) {
        return $exacto[$d];
    }
    if (strlen($d) === 11) {
        return null;
    }
    if (strlen($d) === 7 || strlen($d) === 8) {
        $k = str_pad($d, 8, '0', STR_PAD_LEFT);
        return $nucleo[$k] ?? null;
    }
    return null;
}

function portal_cuit_es_abonado_activo($cuit)
{
    return portal_cuit_excel_de($cuit) !== null;
}

/**
 * true si el N° de cliente tiene un CUIT del listado de abonados Litoral.
 * null si el cliente no existe.
 */
function portal_cli_es_abonado_listado(PDO $conn, $cli): ?bool
{
    $st = $conn->prepare("
        SELECT RTRIM(ISNULL(cli_CUIT, '')) AS cuit
        FROM Clientes
        WHERE " . portal_sql_mismo_cli('cli_Cod', '?') . "
    ");
    $st->execute([(string)$cli]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) {
        return null;
    }
    foreach ($rows as $r) {
        if (portal_cuit_es_abonado_activo($r['cuit'] ?? '')) {
            return true;
        }
    }
    return false;
}

function portal_sql_cli_pad($expr, $len = 6)
{
    $len = max(4, min(12, (int)$len));
    return "RIGHT(REPLICATE('0', {$len}) + LTRIM(RTRIM({$expr})), {$len})";
}

function portal_sql_mismo_cli($a, $b)
{
    return portal_sql_cli_pad($a) . ' = ' . portal_sql_cli_pad($b);
}

function portal_sql_in_codigos(array $codigos, $col = 'c.Cod_Cli')
{
    $parts = [];
    foreach ($codigos as $cli) {
        $cli = preg_replace('/\D+/', '', (string)$cli);
        if ($cli === '') {
            continue;
        }
        $cli = str_pad($cli, 6, '0', STR_PAD_LEFT);
        $parts[] = "'" . str_replace("'", "''", $cli) . "'";
    }
    if (!$parts) {
        return '1=0';
    }
    return portal_sql_cli_pad($col) . ' IN (' . implode(',', $parts) . ')';
}

function portal_sql_es_abono($d = 'd', $c = 'c')
{
    return "("
        . $d . ".Detalle LIKE '%LITORAL%'"
        . " AND NOT (" . portal_sql_in_codigos(portal_litoral_clientes_extra(), $c . '.Cod_Cli') . ")"
        . ")";
}

function portal_sql_es_certificado_extra($d = 'd', $c = 'c')
{
    return "("
        . portal_sql_in_codigos(portal_litoral_clientes_extra(), $c . '.Cod_Cli')
        . " AND " . $d . ".Detalle LIKE '%CERTIFICADO%'"
        . ")";
}

function portal_sql_es_litoral($d = 'd', $c = 'c')
{
    return "("
        . $d . ".Detalle LIKE '%LITORAL%'"
        . " OR " . portal_sql_es_certificado_extra($d, $c)
        . ")";
}

function portal_sql_tipos_ctacte($col = 'v.cvetco_Cod')
{
    return "RTRIM(" . $col . ") IN ('FC', 'FC1', 'ND', 'ND1', 'FCA', 'FCV', 'AJC')";
}

function portal_sql_tipos_ctacte_mp($col = 'v.cvetco_Cod')
{
    return "RTRIM(" . $col . ") IN ('FC', 'ND', 'ND1', 'FCA', 'FCV', 'AJC')";
}

/**
 * Misma regla que Litoral Pago de Cliente (cargarImpagos):
 * solo Marca 2 = CtaCte real. Marca 1 = Contado/tarjeta/caja (no listar aunque el saldo haya quedado mal).
 */
function portal_sql_es_marca_ctacte($col = 'v.cve_MarcaCdoCtaCteBcoTarj')
{
    return "RTRIM(ISNULL(" . $col . ", '')) = '2'";
}

/**
 * Carpetas Bejerman de PDF (mismo patrón de nombre: Tipo+Letra+Pto+Num.PDF).
 * FC/FCA → Facturas · ND/ND1 → NotasdeDebito
 */
function portal_pdf_dirs($tipo)
{
    $t = strtoupper(rtrim((string)$tipo));
    if (str_starts_with($t, 'ND')) {
        return [
            'D:\\DATOSSQL\\Reportes\\BSRL\\NotasdeDebito',
            'D:\\DatosSQL111\\Reportes\\BSRL\\NotasdeDebito',
        ];
    }
    return [
        'D:\\DATOSSQL\\Reportes\\BSRL\\Facturas',
        'D:\\DatosSQL111\\Reportes\\BSRL\\Facturas',
    ];
}

function portal_pdf_existe($tipo, $letra, $pto, $num)
{
    return portal_pdf_ruta($tipo, $letra, $pto, $num) !== null;
}

function portal_pdf_ruta($tipo, $letra, $pto, $num)
{
    if ($letra === '' || $pto === '' || $num === '') {
        return null;
    }
    $t = strtoupper(rtrim((string)$tipo));
    $letra = strtoupper(rtrim((string)$letra));
    $pto = str_pad(preg_replace('/\D+/', '', (string)$pto), 4, '0', STR_PAD_LEFT);
    $num = str_pad(preg_replace('/\D+/', '', (string)$num), 8, '0', STR_PAD_LEFT);

    // Nombres posibles: FC1B9000… y también FCB9000… por si se exportó como FC.
    $nombres = [$t . $letra . $pto . $num . '.PDF'];
    if ($t === 'FC1') {
        $nombres[] = 'FC' . $letra . $pto . $num . '.PDF';
    }

    foreach (portal_pdf_dirs($t === 'FC1' ? 'FC' : $t) as $dir) {
        foreach ($nombres as $fileName) {
            $candidate = $dir . DIRECTORY_SEPARATOR . $fileName;
            if (is_file($candidate)) {
                return $candidate;
            }
        }
    }
    return null;
}

/** CESAR / ROMINA / ROCIO pueden ver/imprimir FC1 desde portal pagos admin. */
function portal_usuario_puede_pdf_fc1(?string $codigo = null): bool
{
    if ($codigo === null || $codigo === '') {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return false;
        }
        $codigo = (string)($_SESSION['menu_sistema_user'] ?? '');
    }
    $c = strtoupper(trim($codigo));
    return in_array($c, ['CESAR', 'ROMINA', 'ROCIO'], true);
}

function portal_cliente_es_litoral(PDO $conn, $cli)
{
    $st = $conn->prepare("
        SELECT TOP 1 1
        FROM AACabFac c
        INNER JOIN AADetFac d ON d.Id = c.NroId
        WHERE " . portal_sql_mismo_cli('c.Cod_Cli', '?') . "
          AND " . portal_sql_es_litoral() . "
          AND RTRIM(c.Tipo) IN ('FC', 'FC1')
    ");
    $st->execute([$cli]);
    return (bool)$st->fetchColumn();
}

function portal_es_busqueda_nombre($q)
{
    return (bool)preg_match('/\p{L}/u', trim((string)$q));
}

function portal_like_texto($q)
{
    $q = trim((string)$q);
    $q = preg_replace('/[%_\[\]]+/', '', $q);
    $q = preg_replace('/\s+/u', ' ', $q);
    return $q;
}

function portal_clientes_litoral_buscar(PDO $conn, $q, $filtroSql, $limite = 15)
{
    $q = portal_like_texto($q);
    if ($q === '' || mb_strlen($q) < 2) {
        return [];
    }
    $limite = max(1, min(20, (int)$limite));
    $st = $conn->prepare("
        SELECT TOP {$limite}
            RTRIM(cli_Cod) AS NumeroCliente,
            RTRIM(cli_RazSoc) AS RazonSocial,
            RTRIM(ISNULL(cli_NomFantasia,'')) AS Fantasia,
            RTRIM(ISNULL(cli_Tel,'')) AS Telefono,
            RTRIM(ISNULL(cli_EMail,'')) AS Email,
            RTRIM(ISNULL(cli_CUIT,'')) AS Cuit,
            RTRIM(ISNULL(cli_Loc,'')) AS Localidad,
            RTRIM(ISNULL(cli_Direc,'')) AS Direccion,
            1 AS EsLitoral
        FROM Clientes
        WHERE (
                cli_RazSoc COLLATE Latin1_General_CI_AI LIKE ?
             OR cli_NomFantasia COLLATE Latin1_General_CI_AI LIKE ?
              )
          AND EXISTS (
                SELECT 1
                FROM AACabFac c
                INNER JOIN AADetFac d ON d.Id = c.NroId
                WHERE " . portal_sql_mismo_cli('c.Cod_Cli', 'Clientes.cli_Cod') . "
                  AND {$filtroSql}
                  AND RTRIM(c.Tipo) IN ('FC', 'FC1')
              )
        ORDER BY RazonSocial
    ");
    $like = '%' . $q . '%';
    $st->execute([$like, $like]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function portal_clientes_buscar_todos(PDO $conn, $q, $limite = 15)
{
    $q = portal_like_texto($q);
    if ($q === '' || mb_strlen($q) < 2) {
        return [];
    }
    $limite = max(1, min(20, (int)$limite));
    $st = $conn->prepare("
        SELECT TOP {$limite}
            RTRIM(cli_Cod) AS NumeroCliente,
            RTRIM(cli_RazSoc) AS RazonSocial,
            RTRIM(ISNULL(cli_NomFantasia,'')) AS Fantasia,
            RTRIM(ISNULL(cli_Tel,'')) AS Telefono,
            RTRIM(ISNULL(cli_EMail,'')) AS Email,
            RTRIM(ISNULL(cli_CUIT,'')) AS Cuit,
            RTRIM(ISNULL(cli_Loc,'')) AS Localidad,
            RTRIM(ISNULL(cli_Direc,'')) AS Direccion
        FROM Clientes
        WHERE cli_RazSoc COLLATE Latin1_General_CI_AI LIKE ?
           OR cli_NomFantasia COLLATE Latin1_General_CI_AI LIKE ?
        ORDER BY RazonSocial
    ");
    $like = '%' . $q . '%';
    $st->execute([$like, $like]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function portal_salida_suggest(PDO $conn, $filtroSql)
{
    header('Content-Type: application/json; charset=utf-8');
    $q = portal_like_texto((string)($_GET['q'] ?? ''));
    $items = [];
    if (mb_strlen($q) >= 2) {
        foreach (portal_clientes_litoral_buscar($conn, $q, $filtroSql) as $c) {
            $items[] = [
                'cli' => $c['NumeroCliente'],
                'nombre' => $c['RazonSocial'],
                'fantasia' => $c['Fantasia'] ?? '',
                'cuit' => $c['Cuit'] ?? '',
            ];
        }
    }
    echo json_encode(['ok' => true, 'items' => $items], JSON_UNESCAPED_UNICODE);
    exit;
}

function portal_salida_suggest_todos(PDO $conn)
{
    header('Content-Type: application/json; charset=utf-8');
    $q = portal_like_texto((string)($_GET['q'] ?? ''));
    $items = [];
    if (mb_strlen($q) >= 2) {
        foreach (portal_clientes_buscar_todos($conn, $q) as $c) {
            $items[] = [
                'cli' => $c['NumeroCliente'],
                'nombre' => $c['RazonSocial'],
                'fantasia' => $c['Fantasia'] ?? '',
                'cuit' => $c['Cuit'] ?? '',
            ];
        }
    }
    echo json_encode(['ok' => true, 'items' => $items], JSON_UNESCAPED_UNICODE);
    exit;
}
