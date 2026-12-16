<?php
/**
 * Comparador de ventas Fiserv — reemplazo web de ABMComparadordeventas (Litoral).
 * Cruza el Excel "Transacciones_*.xlsx" de Fiserv contra Cheques3 (cupones TC) por autorización + ticket.
 * La vista previa es solo lectura; "Grabar marcas" escribe ch3emp_codigoREM (P / D / F) previo respaldo.
 */
date_default_timezone_set('America/Argentina/Buenos_Aires');

require_once __DIR__ . '/menu_sistema_auth.inc.php';
require_once __DIR__ . '/comprobante_pdf.inc.php';

$esJson = isset($_GET['format']) && strtolower((string)$_GET['format']) === 'json';
menu_sistema_require('comparador_fiserv', $esJson);

const CF_DIR_RESPALDO = 'C:\\wamp64\\menu_cfg\\fiserv_marcas';
const CF_TOL = 0.01;

/** Encabezado normalizado del Excel de Fiserv → campo. Las obligatorias van primero. */
const CF_COLUMNAS = [
    'autorizacion' => 'aut', 'ticket' => 'ticket', 'montototal' => 'monto', 'fecha' => 'fecha',
    'lote' => 'lote', 'producto' => 'producto', 'tarjeta' => 'tarjeta', 'cuotas' => 'cuotas',
    'tipodetransaccion' => 'tipo', 'estado' => 'estado', 'adquirente' => 'adquirente', 'terminal' => 'terminal',
];
const CF_OBLIGATORIAS = ['aut', 'ticket', 'monto', 'fecha'];

function cf_pdo(): PDO
{
    $pdo = new PDO('sqlsrv:Server=serversql;Database=SBDABSRL;TrustServerCertificate=yes;LoginTimeout=12', 'sa', '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::SQLSRV_ATTR_QUERY_TIMEOUT => 30,
    ]);
    $pdo->exec('SET LOCK_TIMEOUT 5000');
    return $pdo;
}

function cf_norm(string $s): string
{
    $s = strtr(mb_strtolower(trim($s), 'UTF-8'), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ñ' => 'n']);
    return preg_replace('/[^a-z0-9]/', '', $s);
}

function cf_col_idx(string $ref): int
{
    $n = 0;
    foreach (str_split(preg_replace('/\d+/', '', $ref)) as $ch) {
        $n = $n * 26 + (ord($ch) - 64);
    }
    return $n;
}

/** Filas de la primera hoja de un .xlsx (índice de columna desde 1). Lectura directa del XML, sin librerías. */
function cf_xlsx_filas(string $path): array
{
    $z = new ZipArchive();
    if ($z->open($path) !== true) {
        throw new InvalidArgumentException('El archivo no es un Excel .xlsx válido.');
    }
    $shared = [];
    if (($xml = $z->getFromName('xl/sharedStrings.xml')) !== false) {
        $sx = simplexml_load_string($xml);
        foreach ($sx->si as $si) {
            $txt = '';
            foreach ($si->xpath('.//*[local-name()="t"]') as $t) {
                $txt .= (string)$t;
            }
            $shared[] = $txt;
        }
    }
    $hoja = 'xl/worksheets/sheet1.xml';
    $wb = simplexml_load_string((string)$z->getFromName('xl/workbook.xml'));
    $rels = simplexml_load_string((string)$z->getFromName('xl/_rels/workbook.xml.rels'));
    if ($wb && $rels && isset($wb->sheets->sheet[0])) {
        $rid = (string)$wb->sheets->sheet[0]->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
        foreach ($rels->Relationship as $r) {
            if ((string)$r['Id'] === $rid) {
                $t = ltrim((string)$r['Target'], '/');
                $hoja = str_starts_with($t, 'xl/') ? $t : 'xl/' . $t;
            }
        }
    }
    $xml = $z->getFromName($hoja);
    $z->close();
    if ($xml === false) {
        throw new InvalidArgumentException('No se encontró la hoja de datos dentro del Excel.');
    }
    $sx = simplexml_load_string($xml);
    $filas = [];
    foreach ($sx->sheetData->row as $row) {
        $f = [];
        foreach ($row->c as $c) {
            $t = (string)$c['t'];
            if ($t === 's') {
                $v = $shared[(int)$c->v] ?? '';
            } elseif ($t === 'inlineStr') {
                $v = (string)$c->is->t;
            } else {
                $v = (string)$c->v;
            }
            $f[cf_col_idx((string)$c['r'])] = ['v' => trim($v), 'num' => $t === '' || $t === 'n'];
        }
        $filas[] = $f;
    }
    return $filas;
}

function cf_monto(string $s): float
{
    $s = trim($s);
    if (preg_match('/^-?\d+(\.\d+)?(E[-+]?\d+)?$/i', $s)) {
        return (float)$s;
    }
    $s = str_replace(['$', ' '], '', $s);
    if (str_contains($s, ',')) {
        $s = str_replace(['.', ','], ['', '.'], $s);
    }
    return (float)$s;
}

/** Fecha de Fiserv: texto "dd/mm/aaaa hh:mm:ss" o número de serie de Excel. Devuelve "aaaa-mm-dd hh:mm:ss". */
function cf_fecha(array $cel): ?string
{
    $v = $cel['v'];
    if ($cel['num'] && is_numeric($v)) {
        return gmdate('Y-m-d H:i:s', (int)round(((float)$v - 25569) * 86400));
    }
    if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})(?:\s+(\d{1,2}):(\d{2})(?::(\d{2}))?)?#', $v, $m)) {
        return sprintf('%04d-%02d-%02d %02d:%02d:%02d', $m[3], $m[2], $m[1], $m[4] ?? 0, $m[5] ?? 0, $m[6] ?? 0);
    }
    return null;
}

function cf_leer_excel(string $path): array
{
    $filas = cf_xlsx_filas($path);
    $mapa = [];
    $filaEnc = null;
    foreach (array_slice($filas, 0, 10, true) as $i => $f) {
        $m = [];
        foreach ($f as $col => $cel) {
            $k = CF_COLUMNAS[cf_norm($cel['v'])] ?? null;
            if ($k !== null && !isset($m[$k])) {
                $m[$k] = $col;
            }
        }
        if (count(array_intersect(CF_OBLIGATORIAS, array_keys($m))) === count(CF_OBLIGATORIAS)) {
            $mapa = $m;
            $filaEnc = $i;
            break;
        }
    }
    if ($filaEnc === null) {
        throw new InvalidArgumentException('No encontré los encabezados "Fecha", "Autorización", "Monto total" y "Ticket" en el Excel. ¿Es el archivo de Transacciones de Fiserv?');
    }
    $out = [];
    foreach (array_slice($filas, $filaEnc + 1) as $f) {
        $g = static fn(string $k) => isset($mapa[$k]) ? ($f[$mapa[$k]]['v'] ?? '') : '';
        $aut = $g('aut');
        $ticket = $g('ticket');
        if ($aut === '' || $ticket === '') {
            continue;
        }
        $out[] = [
            'fecha' => cf_fecha($f[$mapa['fecha']] ?? ['v' => '', 'num' => false]),
            'aut' => $aut, 'ticket' => preg_replace('/\D+/', '', $ticket), 'lote' => $g('lote'),
            'monto' => round(cf_monto($g('monto')), 2), 'producto' => $g('producto'), 'tarjeta' => $g('tarjeta'),
            'cuotas' => $g('cuotas'), 'tipo' => $g('tipo'), 'estado' => $g('estado'),
        ];
    }
    $letra = static function (int $n): string {
        $s = '';
        for (; $n > 0; $n = intdiv($n - 1, 26)) {
            $s = chr(65 + ($n - 1) % 26) . $s;
        }
        return $s;
    };
    $cols = [];
    foreach ($mapa as $k => $c) {
        $cols[$k] = $letra($c);
    }
    return ['filas' => $out, 'columnas' => $cols];
}

function cf_txt($v): string
{
    $s = trim((string)($v ?? ''));
    return ($s !== '' && !mb_check_encoding($s, 'UTF-8')) ? mb_convert_encoding($s, 'UTF-8', 'Windows-1252') : $s;
}

/** Agrega al cupón el comprobante que pagó (vía RelaChq3 → CabVenta) y el link a su PDF si existe. */
function cf_cupon(array $c): array
{
    $c['comp'] = null;
    $c['pdf'] = null;
    $c['crazon'] = cf_txt($c['crazon'] ?? '');
    if (!empty($c['tco'])) {
        $c['comp'] = $c['tco'] . ($c['cletra'] !== '' ? ' ' . $c['cletra'] : '') . ' ' . $c['cpto'] . '-' . $c['cnum'];
        $q = http_build_query(['cli' => $c['ccli'], 'tipo' => $c['tco'], 'letra' => $c['cletra'], 'pto' => $c['cpto'], 'num' => $c['cnum']]);
        if ($c['tco'] === 'FC1') {
            $c['pdf'] = 'portal_pagos_fc1_pdf.php?' . $q;
        } elseif (comp_pdf_ruta($c['tco'], $c['cletra'], $c['cpto'], $c['cnum'])) {
            $c['pdf'] = 'comparador_fiserv.php?pdf=1&' . $q;
        }
    }
    return $c;
}

function cf_previa(string $path, string $nombre): array
{
    $x = cf_leer_excel($path);
    $db = cf_pdo();
    $sel = "SELECT c.ch3_ID id, RTRIM(c.ch3_nroAut) aut, RTRIM(c.ch3_NroCheq) ticket, RTRIM(ISNULL(c.ch3_nroTarj,'')) lote,
               CAST(c.ch3_importe AS float) importe, CONVERT(varchar(19), c.ch3_FecMod, 120) fmod, RTRIM(ISNULL(c.ch3emp_codigoREM,'')) marca,
               RTRIM(c.ch3bco_cod) bco, RTRIM(ISNULL(b.bco_descrip,'')) banco, RTRIM(ISNULL(c.ch3tch_Cod,'')) tch,
               v.tco, v.cletra, v.cpto, v.cnum, v.ccli, v.crazon
        FROM Cheques3 c WITH (NOLOCK) LEFT JOIN Bco b WITH (NOLOCK) ON b.bco_codigo = c.ch3bco_cod
        OUTER APPLY (SELECT TOP 1 RTRIM(cv.cvetco_Cod) tco, RTRIM(ISNULL(cv.cve_Letra,'')) cletra, RTRIM(cv.cve_CodPvt) cpto, RTRIM(cv.cve_Nro) cnum,
                RTRIM(cv.cve_CodCli) ccli, RTRIM(ISNULL(cl.cli_RazSoc,'')) crazon
            FROM RelaChq3 r WITH (NOLOCK)
            JOIN CabVenta cv WITH (NOLOCK) ON cv.cvecmf_ID = r.rchcmf_ID
            LEFT JOIN Clientes cl WITH (NOLOCK) ON cl.cli_Cod = cv.cve_CodCli
            WHERE r.rchch3_ID = c.ch3_ID ORDER BY r.rch_FecHora) v";
    $stMatch = $db->prepare("$sel WHERE c.ch3_nroAut IN (?, ?, ?) AND c.ch3_NroCheq = ?
        ORDER BY CASE WHEN ABS(c.ch3_importe - ?) < 0.01 THEN 0 ELSE 1 END, c.ch3_ID");
    $stSug = $db->prepare("SELECT TOP 3 * FROM ($sel WHERE c.ch3tch_Cod = 'TC' AND c.ch3_FecMod >= DATEADD(day, -3, ?) AND c.ch3_FecMod < DATEADD(day, 4, ?)
          AND (c.ch3_NroCheq = ? OR c.ch3_nroAut IN (?, ?) OR ABS(c.ch3_importe - ?) < 0.01)) s
        ORDER BY CASE WHEN s.ticket = ? THEN 0 ELSE 1 END, ABS(s.importe - ?), s.id");
    $stTkMal = $db->prepare("$sel WHERE c.ch3tch_Cod = 'TC' AND c.ch3_nroAut IN (?, ?, ?)
          AND c.ch3_FecMod >= ? AND c.ch3_FecMod < DATEADD(day, 1, ?) AND ABS(c.ch3_importe - ?) < 0.01
        ORDER BY c.ch3_ID");

    $filas = [];
    $usados = [];
    $minF = null;
    $maxF = null;
    foreach ($x['filas'] as $r) {
        $tk5 = str_pad($r['ticket'], 5, '0', STR_PAD_LEFT);
        $aut6 = str_pad($r['aut'], 6, '0', STR_PAD_LEFT);
        $stMatch->execute([$r['aut'], $aut6, ltrim($r['aut'], '0') ?: '0', $tk5, $r['monto']]);
        $c = null;
        foreach ($stMatch->fetchAll() as $cand) {
            if (!isset($usados[$cand['id']])) {
                $c = $cand;
                break;
            }
        }
        $dia = $r['fecha'] ? substr($r['fecha'], 0, 10) : null;
        if ($dia) {
            $minF = $minF === null || $dia < $minF ? $dia : $minF;
            $maxF = $maxF === null || $dia > $maxF ? $dia : $maxF;
        }
        $r['sug'] = [];
        $r['tkmal'] = null;
        if ($c) {
            $usados[$c['id']] = true;
            $r['res'] = abs((float)$c['importe'] - $r['monto']) < CF_TOL ? 'P' : 'D';
            $r['sis'] = cf_cupon($c);
        } else {
            $r['res'] = 'N';
            $r['sis'] = null;
        }
        $filas[] = $r;
    }

    // Segunda pasada, después de todos los exactos para no robarles el cupón: misma autorización, día, importe y lote
    // pero el ticket tipeado distinto en el Litoral (ej. 2741 cargado como 02714). Cuenta como coincide y se avisa.
    $sinCero = static fn($s) => ltrim(trim((string)$s), '0');
    foreach ($filas as &$r) {
        if ($r['res'] !== 'N' || !$r['fecha']) {
            continue;
        }
        $dia = substr($r['fecha'], 0, 10);
        $tk5 = str_pad($r['ticket'], 5, '0', STR_PAD_LEFT);
        $aut6 = str_pad($r['aut'], 6, '0', STR_PAD_LEFT);
        $stTkMal->execute([$r['aut'], $aut6, ltrim($r['aut'], '0') ?: '0', $dia, $dia, $r['monto']]);
        foreach ($stTkMal->fetchAll() as $cand) {
            $loteOk = $r['lote'] === '' || $cand['lote'] === '' || $sinCero($r['lote']) === $sinCero($cand['lote']);
            if (!isset($usados[$cand['id']]) && $loteOk) {
                $usados[$cand['id']] = true;
                $r['res'] = 'P';
                $r['sis'] = cf_cupon($cand);
                $r['tkmal'] = $cand['ticket'];
                break;
            }
        }
        if ($r['res'] === 'N') {
            $stSug->execute([$dia, $dia, $tk5, $r['aut'], $aut6, $r['monto'], $tk5, $r['monto']]);
            $r['sug'] = array_map('cf_cupon', $stSug->fetchAll());
        }
    }
    unset($r);

    $faltan = [];
    if ($minF !== null) {
        $st = $db->prepare("$sel WHERE c.ch3tch_Cod = 'TC' AND c.ch3emp_codigoREM IS NULL
            AND c.ch3_FecMod >= ? AND c.ch3_FecMod < DATEADD(day, 1, ?) ORDER BY c.ch3_FecMod, c.ch3_ID");
        $st->execute([$minF, $maxF]);
        foreach ($st->fetchAll() as $c) {
            if (!isset($usados[$c['id']])) {
                $faltan[] = cf_cupon($c);
            }
        }
    }

    $ids = ['P' => [], 'D' => []];
    foreach ($filas as $r) {
        if ($r['sis']) {
            $ids[$r['res']][] = (int)$r['sis']['id'];
        }
    }
    $ids['F'] = array_map(static fn($c) => (int)$c['id'], $faltan);
    $token = bin2hex(random_bytes(12));
    $_SESSION['cf_previa'] = ['token' => $token, 'archivo' => $nombre, 'ids' => $ids, 'desde' => $minF, 'hasta' => $maxF, 'hora' => time()];
    $_SESSION['cf_excel'] = ['token' => $token, 'desde' => $minF, 'hasta' => $maxF, 'filas' => $filas, 'faltan' => $faltan];

    return [
        'ok' => true, 'token' => $token, 'archivo' => $nombre, 'columnas' => $x['columnas'], 'desde' => $minF, 'hasta' => $maxF,
        'filas' => $filas, 'faltan' => $faltan,
        'cuenta' => ['P' => count($ids['P']), 'D' => count($ids['D']), 'N' => count($filas) - count($ids['P']) - count($ids['D']), 'F' => count($faltan),
            'T' => count(array_filter($filas, static fn($r) => $r['tkmal'] !== null))],
    ];
}

/**
 * Corrige en Cheques3 ticket y/o autorización para que coincidan con Fiserv.
 * Casos: ticket mal tipeado (tkmal) o "No está" con sugerencia clara (misma plata).
 */
function cf_respetar_fiserv(string $token, int $idx): array
{
    $p = $_SESSION['cf_excel'] ?? null;
    if (!$p || !hash_equals((string)($p['token'] ?? ''), $token)) {
        throw new InvalidArgumentException('La vista previa venció. Volvé a procesar el Excel.');
    }
    if (!isset($p['filas'][$idx])) {
        throw new InvalidArgumentException('Fila inválida.');
    }
    $r = $p['filas'][$idx];
    $autF = preg_replace('/\D+/', '', (string)($r['aut'] ?? ''));
    $tkF = preg_replace('/\D+/', '', (string)($r['ticket'] ?? ''));
    if ($autF === '' || $tkF === '') {
        throw new InvalidArgumentException('Faltan autorización o ticket de Fiserv.');
    }
    $tk5 = str_pad($tkF, 5, '0', STR_PAD_LEFT);
    $aut6 = str_pad($autF, 6, '0', STR_PAD_LEFT);

    $id = 0;
    $fixTicket = false;
    $fixAut = false;
    $mejor = null;
    if (!empty($r['tkmal']) && !empty($r['sis']['id'])) {
        $id = (int)$r['sis']['id'];
        $fixTicket = true;
        // Si además la aut del sistema no matchea Fiserv (raro en tkmal), también la alinea
        $autSis = preg_replace('/\D+/', '', (string)($r['sis']['aut'] ?? ''));
        if ($autSis !== '' && ltrim($autSis, '0') !== ltrim($autF, '0')) {
            $fixAut = true;
        }
    } elseif (($r['res'] ?? '') === 'N' && !empty($r['sug'])) {
        foreach ($r['sug'] as $s) {
            if (abs((float)$s['importe'] - (float)$r['monto']) < CF_TOL) {
                $mejor = $s;
                break;
            }
        }
        if (!$mejor) {
            throw new InvalidArgumentException('No hay sugerencia con el mismo importe para corregir.');
        }
        $id = (int)$mejor['id'];
        $fixAut = true;
        $tkSis = preg_replace('/\D+/', '', (string)($mejor['ticket'] ?? ''));
        if ($tkSis !== '' && ltrim($tkSis, '0') !== ltrim($tkF, '0')) {
            $fixTicket = true;
        }
        // Si solo difiere el padding del ticket, también lo alineamos al de Fiserv (5 dígitos)
        if ($tkSis !== '' && ltrim($tkSis, '0') === ltrim($tkF, '0') && $tkSis !== $tk5) {
            $fixTicket = true;
        }
    } else {
        throw new InvalidArgumentException('Esta fila no tiene corrección automática (hace falta ticket mal cargado o sugerencia).');
    }
    if ($id <= 0) {
        throw new InvalidArgumentException('No encontré el cupón del sistema.');
    }

    $db = cf_pdo();
    $st = $db->prepare("SELECT ch3_ID, RTRIM(ch3_nroAut) aut, RTRIM(ch3_NroCheq) ticket, CAST(ch3_importe AS float) importe
        FROM Cheques3 WITH (UPDLOCK, ROWLOCK) WHERE ch3_ID = ?");
    $st->execute([$id]);
    $cur = $st->fetch();
    if (!$cur) {
        throw new InvalidArgumentException("El cupón $id ya no está en Cheques3.");
    }
    if (abs((float)$cur['importe'] - (float)$r['monto']) >= CF_TOL) {
        throw new InvalidArgumentException('El importe del cupón ya no coincide con Fiserv; no se toca.');
    }

    $nuevoAut = $fixAut ? $aut6 : (string)$cur['aut'];
    $nuevoTk = $fixTicket ? $tk5 : (string)$cur['ticket'];
    if ($nuevoAut === (string)$cur['aut'] && $nuevoTk === (string)$cur['ticket']) {
        throw new InvalidArgumentException('Ya estaba igual a Fiserv; no había nada que corregir.');
    }

    if (!is_dir(CF_DIR_RESPALDO) && !mkdir(CF_DIR_RESPALDO, 0775, true)) {
        throw new RuntimeException('No pude crear la carpeta de respaldo.');
    }
    $usuario = (string)($_SESSION['menu_sistema_user'] ?? '');
    $base = CF_DIR_RESPALDO . '\\respetar_' . date('Ymd_His') . '_' . $id . '_' . preg_replace('/\W+/', '', $usuario);
    $log = [
        'usuario' => $usuario, 'ch3_ID' => $id, 'antes' => ['aut' => $cur['aut'], 'ticket' => $cur['ticket']],
        'despues' => ['aut' => $nuevoAut, 'ticket' => $nuevoTk], 'fiserv' => ['aut' => $autF, 'ticket' => $tkF, 'monto' => $r['monto']],
    ];
    $rb = "-- Rollback Respetar Fiserv ch3_ID=$id\r\nUPDATE Cheques3 SET ch3_nroAut = '"
        . str_replace("'", "''", (string)$cur['aut']) . "', ch3_NroCheq = '"
        . str_replace("'", "''", (string)$cur['ticket']) . "' WHERE ch3_ID = $id;\r\n";
    if (file_put_contents($base . '.json', json_encode($log, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) === false
        || file_put_contents($base . '_rollback.sql', $rb) === false) {
        throw new RuntimeException('No pude escribir el respaldo; no se grabó nada.');
    }

    $bak = $db->prepare("IF OBJECT_ID('dbo._bak_fiserv_respetar') IS NULL
        CREATE TABLE dbo._bak_fiserv_respetar (
            id int IDENTITY PRIMARY KEY, fecha datetime NOT NULL DEFAULT GETDATE(), usuario varchar(40),
            ch3_ID int, aut_antes varchar(25), ticket_antes varchar(8), aut_despues varchar(25), ticket_despues varchar(8)
        )");
    $bak->execute();
    $db->beginTransaction();
    try {
        $db->prepare("INSERT INTO dbo._bak_fiserv_respetar (usuario, ch3_ID, aut_antes, ticket_antes, aut_despues, ticket_despues)
            VALUES (?, ?, ?, ?, ?, ?)")->execute([$usuario, $id, $cur['aut'], $cur['ticket'], $nuevoAut, $nuevoTk]);
        $u = $db->prepare("UPDATE Cheques3 SET ch3_nroAut = ?, ch3_NroCheq = ? WHERE ch3_ID = ?");
        $u->execute([$nuevoAut, $nuevoTk, $id]);
        if ($u->rowCount() < 1) {
            throw new RuntimeException('No se actualizó el cupón.');
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }

    // Actualizar la fila en sesión para que la UI no necesite re-subir el Excel
    $sis = $r['sis'] ?? ($mejor ?? null);
    if (!$sis) {
        $sis = ['id' => $id, 'importe' => (float)$r['monto'], 'banco' => '', 'bco' => '', 'marca' => '', 'comp' => null, 'pdf' => null, 'crazon' => '', 'ccli' => ''];
    }
    $sis['id'] = $id;
    $sis['aut'] = $nuevoAut;
    $sis['ticket'] = $nuevoTk;
    $sis['importe'] = (float)$cur['importe'];
    $r['sis'] = cf_cupon($sis);
    $r['res'] = abs((float)$sis['importe'] - (float)$r['monto']) < CF_TOL ? 'P' : 'D';
    $r['tkmal'] = null;
    $r['sug'] = [];
    $_SESSION['cf_excel']['filas'][$idx] = $r;

    // Recalcular cuentas rápidas
    $filas = $_SESSION['cf_excel']['filas'];
    $cuenta = ['P' => 0, 'D' => 0, 'N' => 0, 'T' => 0];
    foreach ($filas as $f) {
        if (($f['res'] ?? '') === 'P') {
            $cuenta['P']++;
        } elseif (($f['res'] ?? '') === 'D') {
            $cuenta['D']++;
        } elseif (($f['res'] ?? '') === 'N') {
            $cuenta['N']++;
        }
        if (($f['tkmal'] ?? null) !== null) {
            $cuenta['T']++;
        }
    }
    $cuenta['F'] = count($_SESSION['cf_excel']['faltan'] ?? []);

    return [
        'ok' => true,
        'idx' => $idx,
        'fila' => $r,
        'cuenta' => $cuenta,
        'mensaje' => 'Cupón ' . $id . ': aut ' . $cur['aut'] . '→' . $nuevoAut . ', ticket ' . $cur['ticket'] . '→' . $nuevoTk,
        'respaldo' => $base . '_rollback.sql',
    ];
}

function cf_grabar(string $token): array
{
    $p = $_SESSION['cf_previa'] ?? null;
    if (!$p || !hash_equals((string)$p['token'], $token)) {
        throw new InvalidArgumentException('La vista previa venció o es de otra pestaña. Volvé a procesar el Excel.');
    }
    if (time() - (int)$p['hora'] > 3600) {
        throw new InvalidArgumentException('La vista previa tiene más de una hora. Volvé a procesar el Excel.');
    }
    $todos = array_merge($p['ids']['P'], $p['ids']['D'], $p['ids']['F']);
    if (!$todos) {
        throw new InvalidArgumentException('No hay cupones para marcar.');
    }
    $db = cf_pdo();
    $antes = [];
    foreach (array_chunk($todos, 500) as $chunk) {
        foreach ($db->query('SELECT ch3_ID, ch3emp_codigoREM FROM Cheques3 WITH (NOLOCK) WHERE ch3_ID IN (' . implode(',', $chunk) . ')') as $r) {
            $antes[(int)$r['ch3_ID']] = $r['ch3emp_codigoREM'];
        }
    }

    if (!is_dir(CF_DIR_RESPALDO) && !mkdir(CF_DIR_RESPALDO, 0775, true)) {
        throw new RuntimeException('No pude crear la carpeta de respaldo; no se grabó nada.');
    }
    $usuario = (string)($_SESSION['menu_sistema_user'] ?? '');
    $base = CF_DIR_RESPALDO . '\\marcas_' . date('Ymd_His') . '_' . preg_replace('/\W+/', '', $usuario);
    $rollback = "-- Vuelve ch3emp_codigoREM al valor previo a la grabación del comparador Fiserv ({$p['archivo']}).\r\nSET XACT_ABORT ON;\r\nBEGIN TRAN;\r\n";
    $porValor = [];
    foreach ($antes as $id => $v) {
        $porValor[$v === null ? 'NULL' : "'" . str_replace("'", "''", (string)$v) . "'"][] = $id;
    }
    foreach ($porValor as $v => $ids) {
        foreach (array_chunk($ids, 500) as $chunk) {
            $rollback .= "UPDATE Cheques3 SET ch3emp_codigoREM = $v WHERE ch3_ID IN (" . implode(',', $chunk) . ");\r\n";
        }
    }
    $rollback .= "COMMIT;\r\n";
    $okJson = file_put_contents($base . '.json', json_encode(['usuario' => $usuario, 'archivo' => $p['archivo'], 'desde' => $p['desde'],
        'hasta' => $p['hasta'], 'marcas' => $p['ids'], 'antes' => $antes], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    if ($okJson === false || file_put_contents($base . '_rollback.sql', $rollback) === false) {
        throw new RuntimeException('No pude escribir el respaldo; no se grabó nada.');
    }

    $n = ['P' => 0, 'D' => 0, 'F' => 0];
    $db->beginTransaction();
    try {
        foreach ($n as $marca => $_) {
            foreach (array_chunk($p['ids'][$marca], 500) as $chunk) {
                $sql = "UPDATE Cheques3 SET ch3emp_codigoREM = '$marca' WHERE ch3_ID IN (" . implode(',', array_map('intval', $chunk)) . ')'
                    . ($marca === 'F' ? ' AND ch3emp_codigoREM IS NULL' : '');
                $n[$marca] += $db->exec($sql);
            }
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    unset($_SESSION['cf_previa']);
    return ['ok' => true, 'grabado' => $n, 'respaldo' => $base . '_rollback.sql'];
}

/** Escribe un .xlsx simple (una hoja). Celdas: string, float/int o null. $fmt por columna: 'txt', 'num', 'fecha'. */
function cf_xlsx_escribir(string $path, array $enc, array $filas, array $fmt, array $anchos): void
{
    $col = static function (int $n): string {
        $s = '';
        for ($n++; $n > 0; $n = intdiv($n - 1, 26)) {
            $s = chr(65 + ($n - 1) % 26) . $s;
        }
        return $s;
    };
    $x = static fn($s) => htmlspecialchars((string)$s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $rows = '';
    foreach (array_merge([$enc], $filas) as $i => $f) {
        $rn = $i + 1;
        $rows .= '<row r="' . $rn . '">';
        foreach (array_values($f) as $j => $v) {
            $ref = $col($j) . $rn;
            if ($v === null || $v === '') {
                continue;
            }
            if ($i === 0) {
                $rows .= '<c r="' . $ref . '" t="inlineStr" s="1"><is><t>' . $x($v) . '</t></is></c>';
            } elseif (($fmt[$j] ?? 'txt') === 'num' && is_numeric($v)) {
                $rows .= '<c r="' . $ref . '" s="2"><v>' . (float)$v . '</v></c>';
            } elseif (($fmt[$j] ?? 'txt') === 'fecha' && preg_match('/^(\d{4})-(\d{2})-(\d{2})(?: (\d{2}):(\d{2}))?/', (string)$v, $m)) {
                $serie = (gmmktime((int)($m[4] ?? 0), (int)($m[5] ?? 0), 0, (int)$m[2], (int)$m[3], (int)$m[1]) / 86400) + 25569;
                $rows .= '<c r="' . $ref . '" s="3"><v>' . $serie . '</v></c>';
            } else {
                $rows .= '<c r="' . $ref . '" t="inlineStr"><is><t xml:space="preserve">' . $x($v) . '</t></is></c>';
            }
        }
        $rows .= '</row>';
    }
    $cols = '';
    foreach ($anchos as $j => $w) {
        $cols .= '<col min="' . ($j + 1) . '" max="' . ($j + 1) . '" width="' . $w . '" customWidth="1"/>';
    }
    $ultima = $col(count($enc) - 1) . (count($filas) + 1);
    $sheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
        . '<cols>' . $cols . '</cols><sheetData>' . $rows . '</sheetData><autoFilter ref="A1:' . $ultima . '"/></worksheet>';
    $z = new ZipArchive();
    if ($z->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('No se pudo armar el Excel.');
    }
    $z->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
        . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>');
    $z->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
    $z->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
        . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Comparacion" sheetId="1" r:id="rId1"/></sheets>'
        . '<definedNames><definedName name="_xlnm._FilterDatabase" localSheetId="0" hidden="1">Comparacion!$A$1:$' . preg_replace('/\d+/', '', $ultima) . '$' . (count($filas) + 1) . '</definedName></definedNames></workbook>');
    $z->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
        . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
    $z->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<numFmts count="2"><numFmt numFmtId="164" formatCode="#,##0.00"/><numFmt numFmtId="165" formatCode="dd/mm/yyyy hh:mm"/></numFmts>'
        . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
        . '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FFDDEBF7"/></patternFill></fill></fills>'
        . '<borders count="1"><border/></borders><cellStyleXfs count="1"><xf/></cellStyleXfs>'
        . '<cellXfs count="4"><xf/><xf fontId="1" fillId="2" applyFont="1" applyFill="1"/><xf numFmtId="164" applyNumberFormat="1"/><xf numFmtId="165" applyNumberFormat="1"/></cellXfs>'
        . '</styleSheet>');
    $z->addFromString('xl/worksheets/sheet1.xml', $sheet);
    $z->close();
}

function cf_excel(string $token): void
{
    $d = $_SESSION['cf_excel'] ?? null;
    if (!$d || !hash_equals((string)$d['token'], $token)) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'La comparación ya no está disponible. Volvé a procesar el Excel.';
        exit;
    }
    $txt = ['P' => 'Coincide', 'D' => 'Difiere el monto', 'N' => 'No está en el sistema', 'F' => 'Está en el sistema y no en Fiserv'];
    $enc = ['Fecha', 'Producto', 'Tarjeta', 'Cuotas', 'Autorización', 'Ticket', 'Lote', 'Monto Fiserv', 'Monto sistema', 'Diferencia',
        'Banco sistema', 'Comprobante', 'Cliente', 'Resultado', 'Sugerencia'];
    $cli = static fn($c) => $c && $c['ccli'] ? $c['ccli'] . ' · ' . $c['crazon'] : '';
    $out = [];
    foreach ($d['filas'] as $r) {
        $s = $r['sis'];
        $out[] = [$r['fecha'], $r['producto'], $r['tarjeta'], $r['cuotas'], $r['aut'], $r['ticket'], $r['lote'], $r['monto'],
            $s ? $s['importe'] : null, $s ? round((float)$s['importe'] - $r['monto'], 2) : null, $s ? ($s['banco'] ?: $s['bco']) : '',
            $s['comp'] ?? '', $cli($s),
            $txt[$r['res']] . (($r['tkmal'] ?? null) !== null ? ' - TICKET MAL CARGADO en el sistema: ' . $r['tkmal'] . ' (Fiserv ' . $r['ticket'] . '), corregir en el Litoral' : ''),
            implode(' / ', array_map(static fn($c) => 'aut ' . $c['aut'] . ' ticket ' . $c['ticket'] . ' $' . $c['importe'] . ($c['comp'] ? ' ' . $c['comp'] : ''), $r['sug']))];
    }
    foreach ($d['faltan'] as $c) {
        $out[] = [$c['fmod'], '', '', '', $c['aut'], $c['ticket'], $c['lote'], null, $c['importe'], null, $c['banco'] ?: $c['bco'],
            $c['comp'] ?? '', $cli($c), $txt['F'], ''];
    }
    $fmt = ['fecha', 'txt', 'txt', 'txt', 'txt', 'txt', 'txt', 'num', 'num', 'num', 'txt', 'txt', 'txt', 'txt', 'txt'];
    $anchos = [16, 14, 20, 7, 12, 9, 7, 14, 14, 12, 22, 20, 32, 45, 50];
    $tmp = tempnam(sys_get_temp_dir(), 'cfx');
    cf_xlsx_escribir($tmp, $enc, $out, $fmt, $anchos);
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="Comparacion_Fiserv_' . $d['desde'] . '_' . $d['hasta'] . '.xlsx"');
    header('Content-Length: ' . filesize($tmp));
    header('Cache-Control: no-store');
    readfile($tmp);
    @unlink($tmp);
    exit;
}

if (isset($_GET['pdf'])) {
    comp_pdf_servir();
}
if (isset($_GET['excel'])) {
    cf_excel((string)($_GET['token'] ?? ''));
}

if ($esJson) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    try {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            throw new InvalidArgumentException('Método no permitido.');
        }
        $accion = (string)($_POST['accion'] ?? '');
        if ($accion === 'previa') {
            $f = $_FILES['archivo'] ?? null;
            if (!$f || $f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
                throw new InvalidArgumentException('Elegí el Excel de Transacciones de Fiserv.');
            }
            $payload = cf_previa($f['tmp_name'], basename((string)$f['name']));
        } elseif ($accion === 'grabar') {
            $payload = cf_grabar((string)($_POST['token'] ?? ''));
        } elseif ($accion === 'respetar_fiserv') {
            $payload = cf_respetar_fiserv((string)($_POST['token'] ?? ''), (int)($_POST['idx'] ?? -1));
        } else {
            throw new InvalidArgumentException('Acción no válida.');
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
<title>Comparador de ventas Fiserv</title>
<style>
  :root{
    --bg:#e8eef5; --ink:#16324a; --muted:#5b6f82; --card:#ffffff; --line:#d7e2ec;
    --accent:#0d74d1; --accent2:#0a5aa8; --ok:#0f7a3d; --due:#8a2b1a; --warn:#8a5a00;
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
  input.txt{background:#fff;border:1px solid var(--line);border-radius:10px;padding:7px 10px;font:inherit;width:170px}
  input[type=file]{background:#fff;border:1px solid var(--line);border-radius:10px;padding:6px 8px;font:inherit;max-width:420px}
  .btn{background:var(--accent);color:#fff;border:0;border-radius:10px;padding:8px 16px;font-weight:600;cursor:pointer;font-size:13px}
  .btn:hover{filter:brightness(1.06)}
  .btn:disabled{opacity:.55;cursor:wait}
  .btn.sec2{background:#fff;color:var(--accent2);border:1px solid var(--line)}
  .btn.grabar{background:#0f7a3d}
  .btn.respetar{background:#16a34a;padding:4px 10px;font-size:11.5px;margin-top:6px;display:inline-block}
  .err{background:#f8e8e4;color:var(--due);border:1px solid #e5c3bb;padding:.6rem .9rem;border-radius:10px;margin-top:10px;font-size:13px}
  .err:empty{display:none}
  .okmsg{background:#ddf3e4;color:var(--ok);border:1px solid #b9e2c6;padding:.6rem .9rem;border-radius:10px;margin-bottom:12px;font-size:13px}
  main{padding:16px;max-width:1400px;margin:0 auto}
  .info{color:var(--muted);font-size:12.5px;margin:0 2px 10px}
  .cards{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:12px}
  .card{background:var(--card);border:2px solid var(--line);border-radius:14px;padding:10px 14px;min-width:170px;cursor:pointer;flex:1}
  .card.on{border-color:var(--accent)}
  .card b{display:block;font-size:22px}
  .card span{color:var(--muted);font-size:12px}
  .c-P b{color:var(--ok)} .c-D b{color:var(--warn)} .c-N b{color:var(--due)} .c-F b{color:#6b3fa0} .c-T b{color:#c2410c}
  .aviso{background:#fff1e6;color:#9a3412;border:1px solid #fdba8c;border-radius:8px;padding:3px 7px;margin-top:4px;font-size:11.5px}
  .aviso.grande{font-size:13px;padding:.6rem .9rem;margin:0 0 12px}
  .tkmal{color:#c2410c;font-size:11px;font-weight:700;white-space:nowrap}
  .acciones{display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-bottom:12px}
  .acciones .nota{color:var(--muted);font-size:12.5px}
  table{width:100%;border-collapse:collapse;background:var(--card);border:1px solid var(--line);border-radius:14px;overflow:hidden}
  th{background:#f3f8fd;color:var(--muted);font-size:11px;text-transform:uppercase;text-align:left;padding:8px 8px;border-bottom:1px solid var(--line);white-space:nowrap}
  td{padding:7px 8px;border-bottom:1px solid var(--line);font-size:12.5px;vertical-align:top}
  tr:last-child td{border-bottom:0}
  td.n{text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap}
  .badge{display:inline-block;border-radius:999px;padding:2px 9px;font-size:11px;font-weight:700;white-space:nowrap}
  .b-P{background:#ddf3e4;color:var(--ok)} .b-D{background:#fff1d6;color:var(--warn)} .b-N{background:#f4ddd7;color:var(--due)} .b-F{background:#ece2f7;color:#6b3fa0}
  .sug{color:var(--muted);font-size:11.5px}
  .comp{font-weight:700;white-space:nowrap}
  a.pdf{display:inline-block;font-size:11px;font-weight:700;color:#fff;background:var(--accent);border-radius:6px;padding:1px 7px;text-decoration:none;vertical-align:1px}
  a.pdf:hover{filter:brightness(1.1)}
  a.btn{text-decoration:none;display:inline-block}
  .sug b{color:var(--ink)}
  .vacio{text-align:center;color:var(--muted);padding:18px 12px;background:var(--card);border:1px dashed var(--line);border-radius:14px}
  .cargando{display:flex;align-items:center;justify-content:center;gap:12px;color:var(--accent2);font-weight:600;padding:40px}
  .spin{width:22px;height:22px;border:3px solid #d9ecfb;border-top-color:var(--accent);border-radius:50%;animation:gira .8s linear infinite}
  @keyframes gira{to{transform:rotate(360deg)}}
  .hint{color:var(--muted);font-size:12.5px;text-align:center;margin-top:30px;line-height:1.6}
</style>
</head>
<body>
<div class="stick">
<header class="top">
  <div class="titlerow">
    <a class="back" href="menu_sistema.php">← Menú</a>
    <h1>Comparador de ventas Fiserv</h1>
  </div>
</header>
<div class="barra">
  <div class="filtros">
    <div class="grp"><span>Excel de Transacciones (Fiserv)</span><input type="file" id="archivo" accept=".xlsx"></div>
    <div class="grp"><span>&nbsp;</span><button class="btn" id="btnProcesar">Procesar</button></div>
    <div class="grp" id="grpAut" style="display:none"><span>Nro de autorización</span><input type="search" id="fAut" class="txt" placeholder="ej. 8302" inputmode="numeric" autocomplete="off"></div>
  </div>
  <div class="err" id="err"></div>
</div>
</div>
<main id="board"><div class="hint">Subí el Excel "Transacciones_….xlsx" que baja de Fiserv.<br>Primero se muestra la comparación sin tocar nada; las marcas en el sistema se graban recién con el botón "Grabar marcas".</div></main>

<script>
(function () {
  var board = document.getElementById('board'), errEl = document.getElementById('err');
  var datos = null, filtro = 'todos';
  var TXT = { P: 'Coincide', D: 'Difiere el monto', N: 'No está en el sistema', F: 'Está en el sistema y no en Fiserv' };

  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
  function plata(v) { return v == null ? '—' : '$ ' + Number(v).toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function fAr(s) { return s ? s.slice(8, 10) + '/' + s.slice(5, 7) + '/' + s.slice(0, 4) + (s.length > 10 ? ' ' + s.slice(11, 16) : '') : '—'; }
  function badge(r) { return '<span class="badge b-' + r + '">' + TXT[r] + '</span>'; }
  function comp(c) {
    if (!c || !c.comp) return '<span class="sug">sin comprobante</span>';
    return '<span class="comp" title="' + esc(c.ccli + ' · ' + c.crazon) + '">' + esc(c.comp) + '</span>' +
      (c.pdf ? ' <a class="pdf" href="' + esc(c.pdf) + '" target="_blank">PDF</a>' : '') +
      '<div class="sug">' + esc(c.crazon) + '</div>';
  }
  function cup(c) {
    return '<b>aut ' + esc(c.aut) + ' · ticket ' + esc(c.ticket) + ' · ' + plata(c.importe) + ' · ' + fAr(c.fmod) + ' · ' + esc(c.banco || c.bco) +
      (c.comp ? ' · ' + esc(c.comp) + ' ' + esc(c.crazon) : '') + '</b>' + (c.pdf ? ' <a class="pdf" href="' + esc(c.pdf) + '" target="_blank">PDF</a>' : '');
  }

  function autBuscada() { return document.getElementById('fAut').value.replace(/\D+/g, '').replace(/^0+/, ''); }
  function autCoincide() {
    var q = autBuscada();
    if (!q) return true;
    for (var i = 0; i < arguments.length; i++) {
      if (String(arguments[i] == null ? '' : arguments[i]).replace(/\D+/g, '').replace(/^0+/, '').indexOf(q) >= 0) return true;
    }
    return false;
  }

  function filasFiserv() {
    var fs = datos.filas.filter(function (r) {
      return (filtro === 'todos' || r.res === filtro || (filtro === 'T' && r.tkmal != null)) && autCoincide(r.aut, r.sis && r.sis.aut);
    });
    if (!fs.length) return '';
    var h = '<table><thead><tr><th>Fecha</th><th>Producto</th><th>Tarjeta</th><th>Cuotas</th><th>Autorización</th><th>Ticket</th><th>Lote</th>' +
      '<th class="n">Monto Fiserv</th><th class="n">Monto sistema</th><th>Banco sistema</th><th>Comprobante</th><th>Marca actual</th><th>Resultado</th></tr></thead><tbody>';
    fs.forEach(function (r) {
      var s = r.sis;
      var idx = datos.filas.indexOf(r);
      var puedeRespetar = (r.tkmal != null && s && s.id) || (r.res === 'N' && (r.sug || []).some(function (x) {
        return Math.abs(Number(x.importe) - Number(r.monto)) < 0.01;
      }));
      h += '<tr><td>' + fAr(r.fecha) + '</td><td>' + esc(r.producto) + '</td><td>' + esc(r.tarjeta) + '</td><td>' + esc(r.cuotas) + '</td><td>' + esc(r.aut) +
        '</td><td>' + esc(r.ticket) + (r.tkmal != null ? '<div class="tkmal">sistema: ' + esc(r.tkmal) + '</div>' : '') + '</td><td>' + esc(r.lote) + '</td><td class="n">' + plata(r.monto) + '</td><td class="n">' + (s ? plata(s.importe) : '—') +
        '</td><td>' + (s ? esc(s.banco || s.bco) : '') + '</td><td>' + (s ? comp(s) : '') + '</td><td>' + (s && s.marca ? esc(s.marca) : '') + '</td><td>' + badge(r.res);
      if (r.tkmal != null) {
        h += '<div class="aviso">Ticket mal cargado en el sistema: <b>' + esc(r.tkmal) + '</b> (Fiserv ' + esc(r.ticket) + ').</div>';
      }
      if (r.res === 'N') {
        h += r.sug.length ? '<div class="sug">¿Será este? ' + r.sug.map(cup).join('<br>') + '</div>'
          : '<div class="sug">Sin cupón parecido en el sistema (±3 días).</div>';
      }
      if (puedeRespetar) {
        h += '<button type="button" class="btn respetar" data-idx="' + idx + '">Respetar Fiserv</button>';
      }
      h += '</td></tr>';
    });
    return h + '</tbody></table>';
  }

  function filasFaltan() {
    var faltan = datos.faltan.filter(function (c) { return autCoincide(c.aut); });
    if (!(filtro === 'todos' || filtro === 'F') || !faltan.length) return '';
    var h = '<h3 class="info" style="margin-top:16px">Cupones de tarjeta cargados en el sistema entre ' + fAr(datos.desde) + ' y ' + fAr(datos.hasta) + ' que no están en el Excel</h3>' +
      '<table><thead><tr><th>Fecha sistema</th><th>Banco</th><th>Autorización</th><th>Ticket</th><th>Lote</th><th class="n">Importe</th><th>Comprobante</th><th>Resultado</th></tr></thead><tbody>';
    faltan.forEach(function (c) {
      h += '<tr><td>' + fAr(c.fmod) + '</td><td>' + esc(c.banco || c.bco) + '</td><td>' + esc(c.aut) + '</td><td>' + esc(c.ticket) + '</td><td>' + esc(c.lote) +
        '</td><td class="n">' + plata(c.importe) + '</td><td>' + comp(c) + '</td><td>' + badge('F') + '</td></tr>';
    });
    return h + '</tbody></table>';
  }

  function pintar(msg) {
    var k = datos.cuenta, total = datos.filas.length;
    var cols = Object.keys(datos.columnas).map(function (c) { return c + '=' + datos.columnas[c]; }).join(', ');
    var h = (msg || '') + '<div class="info"><b>' + esc(datos.archivo) + '</b> · ' + total + ' ventas del ' + fAr(datos.desde) + ' al ' + fAr(datos.hasta) +
      ' · columnas detectadas: ' + esc(cols) + '</div><div class="cards">';
    [['todos', 'Todas', total + k.F], ['P', TXT.P, k.P], ['D', TXT.D, k.D], ['N', TXT.N, k.N], ['F', TXT.F, k.F]].forEach(function (c) {
      h += '<div class="card c-' + c[0] + (filtro === c[0] ? ' on' : '') + '" data-f="' + c[0] + '"><b>' + c[2] + '</b><span>' + c[1] + '</span></div>';
    });
    if (k.T) {
      h += '<div class="card c-T' + (filtro === 'T' ? ' on' : '') + '" data-f="T"><b>' + k.T + '</b><span>Ticket mal cargado (incluidos en Coincide)</span></div>';
    }
    h += '</div>';
    if (k.T) {
      h += '<div class="aviso grande">Hay ' + k.T + (k.T === 1 ? ' cupón' : ' cupones') + ' con el número de ticket mal cargado en el sistema (coinciden autorización, día, importe y lote). ' +
        'Se toman como Coincide, pero hay que corregir el ticket en el Litoral.</div>';
    }
    h += '<div class="acciones"><a class="btn sec2" href="comparador_fiserv.php?excel=1&token=' + encodeURIComponent(datos.xtoken) + '">Descargar Excel</a>';
    if (datos.token) {
      h += '<button class="btn grabar" id="btnGrabar">Grabar marcas en el sistema</button><span class="nota">Marca ' + k.P + ' como P, ' + k.D + ' como D y ' + k.F +
        ' como F en Cheques3. Antes guarda un respaldo para poder deshacerlo.</span>';
    }
    h += '</div>' + filasFiserv() + filasFaltan();
    if (h.indexOf('<table') < 0) h += '<div class="vacio">No hay filas con este filtro.</div>';
    board.innerHTML = h;
  }

  function post(fd) {
    return fetch('comparador_fiserv.php?format=json', { method: 'POST', body: fd, credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) { return r.json(); })
      .then(function (j) { if (!j || !j.ok) throw new Error(j && j.error ? j.error : 'sin respuesta'); return j; });
  }

  document.getElementById('btnProcesar').onclick = function () {
    var f = document.getElementById('archivo').files[0];
    if (!f) { errEl.textContent = 'Elegí el Excel de Transacciones de Fiserv.'; return; }
    errEl.textContent = '';
    var b = this; b.disabled = true; b.textContent = 'Procesando…';
    board.innerHTML = '<div class="cargando"><div class="spin"></div>Comparando contra el sistema…</div>';
    var fd = new FormData(); fd.append('accion', 'previa'); fd.append('archivo', f);
    post(fd).then(function (j) {
      datos = j; datos.xtoken = j.token; filtro = 'todos';
      document.getElementById('grpAut').style.display = '';
      document.getElementById('fAut').value = '';
      pintar();
    })
      .catch(function (e) { board.innerHTML = ''; errEl.textContent = String(e.message || e); })
      .then(function () { b.disabled = false; b.textContent = 'Procesar'; });
  };

  document.getElementById('fAut').addEventListener('input', function () { if (datos) pintar(); });

  board.addEventListener('click', function (e) {
    var c = e.target.closest('.card');
    if (c) { filtro = c.dataset.f; pintar(); return; }
    var br = e.target.closest('.btn.respetar');
    if (br) {
      var idx = parseInt(br.getAttribute('data-idx'), 10);
      var fila = datos.filas[idx];
      if (!fila || isNaN(idx)) return;
      var msg = '¿Respetar Fiserv y corregir el cupón en Cheques3?\n\nFiserv aut ' + fila.aut + ' · ticket ' + fila.ticket + ' · ' + plata(fila.monto);
      if (fila.tkmal != null) msg += '\nSistema tenía ticket ' + fila.tkmal;
      if (!confirm(msg)) return;
      br.disabled = true; br.textContent = 'Corrigiendo…';
      errEl.textContent = '';
      var fd = new FormData();
      fd.append('accion', 'respetar_fiserv');
      fd.append('token', datos.xtoken || datos.token);
      fd.append('idx', String(idx));
      post(fd).then(function (j) {
        datos.filas[idx] = j.fila;
        if (j.cuenta) {
          datos.cuenta.P = j.cuenta.P; datos.cuenta.D = j.cuenta.D; datos.cuenta.N = j.cuenta.N;
          datos.cuenta.T = j.cuenta.T; datos.cuenta.F = j.cuenta.F;
        }
        pintar('<div class="okmsg">' + esc(j.mensaje) + '. Respaldo: ' + esc(j.respaldo) + '</div>');
      }).catch(function (err) {
        br.disabled = false; br.textContent = 'Respetar Fiserv';
        errEl.textContent = String(err.message || err);
      });
      return;
    }
    if (e.target.id === 'btnGrabar') {
      var k = datos.cuenta;
      if (!confirm('Se van a grabar en Cheques3:\n\n' + k.P + ' cupones como P (coincide)\n' + k.D + ' como D (difiere el monto)\n' + k.F +
        ' como F (no está en Fiserv)\n\n¿Continuar?')) return;
      var b = e.target; b.disabled = true; b.textContent = 'Grabando…';
      var fd = new FormData(); fd.append('accion', 'grabar'); fd.append('token', datos.token);
      post(fd).then(function (j) {
        datos.token = null;
        pintar('<div class="okmsg">Marcas grabadas: ' + j.grabado.P + ' P, ' + j.grabado.D + ' D, ' + j.grabado.F + ' F. Respaldo para deshacer: ' + esc(j.respaldo) + '</div>');
      }).catch(function (e) { b.disabled = false; b.textContent = 'Grabar marcas en el sistema'; errEl.textContent = String(e.message || e); });
    }
  });
})();
</script>
</body>
</html>
