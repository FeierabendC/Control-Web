<?php
// Configuración › Clientes Litoral Web: listado multiempresa (central) + certificado en disco/SQL + estado ARCA.
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    http_response_code(403);
    exit('Acceso denegado');
}
require_once __DIR__ . '/litoral_db.php';
require_once __DIR__ . '/litoral_web.php';

function lcw_cert_root()
{
    return 'C:' . DIRECTORY_SEPARATOR . 'Users' . DIRECTORY_SEPARATOR . 'Administrador' . DIRECTORY_SEPARATOR
        . 'Desktop' . DIRECTORY_SEPARATOR . 'Cursor' . DIRECTORY_SEPARATOR . 'LitoralWeb' . DIRECTORY_SEPARATOR
        . 'certificados';
}

function lcw_cert_dir($cuit)
{
    $cuit = preg_replace('/\D+/', '', (string)$cuit);
    if (strlen($cuit) !== 11) {
        return '';
    }
    return lcw_cert_root() . DIRECTORY_SEPARATOR . $cuit;
}

function lcw_cache_file()
{
    $d = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'arca_cache';
    if (!is_dir($d)) {
        @mkdir($d, 0700, true);
    }
    return $d . DIRECTORY_SEPARATOR . 'lcw_arca_status.json';
}

/** Corre una acción como si la sesión fuera la empresa tenant (secret/cache ARCA por empresa). */
function lcw_as_empresa(array $emp, callable $fn)
{
    $prev = $_SESSION['litoral_web'] ?? null;
    $_SESSION['litoral_web'] = [
        'id' => (int)$emp['id'],
        'nombre' => (string)$emp['nombre'],
        'server' => (string)($emp['servidor'] ?? ''),
        'base' => (string)$emp['base'],
    ];
    try {
        return $fn();
    } finally {
        if ($prev === null) {
            unset($_SESSION['litoral_web']);
        } else {
            $_SESSION['litoral_web'] = $prev;
        }
    }
}

function lcw_tenant_pdo(array $emp)
{
    $w = litoral_web_cfg() ?? [];
    $server = trim((string)($emp['servidor'] ?? ''));
    if ($server === '') {
        $server = (string)($w['server'] ?? '');
    }
    $base = trim((string)($emp['base'] ?? ''));
    if ($base === '') {
        throw new RuntimeException('La empresa no tiene base SQL configurada.');
    }
    return litoral_pdo([
        'server' => $server,
        'database' => $base,
        'user' => (string)($w['user'] ?? ''),
        'pass' => (string)($w['pass'] ?? ''),
    ]);
}

function lcw_empresa_row($id)
{
    $c = litoral_central_db();
    if (!$c) {
        throw new RuntimeException('No hay conexión a la base central.');
    }
    litoral_web_ensure($c);
    $st = $c->prepare('SELECT id, RTRIM(nombre) AS nombre, RTRIM(ISNULL(servidor,\'\')) AS servidor,'
        . ' RTRIM(base) AS base, CAST(activa AS int) AS activa, RTRIM(ISNULL(cuit,\'\')) AS cuit, alta'
        . ' FROM web_empresa WHERE id = ?');
    $st->execute([(int)$id]);
    $r = $st->fetch();
    if (!$r) {
        throw new RuntimeException('Empresa no encontrada.');
    }
    return $r;
}

function lcw_roles(PDO $central, $empresaId)
{
    $st = $central->prepare('SELECT RTRIM(usuario) AS usuario, RTRIM(usu_nombre) AS usu_nombre,'
        . ' CAST(activo AS int) AS activo, ultimo_ingreso'
        . ' FROM web_usuario WHERE empresa_id = ? ORDER BY usu_nombre, usuario');
    $st->execute([(int)$empresaId]);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $out[] = [
            'usuario' => (string)$r['usuario'],
            'usu_nombre' => (string)$r['usu_nombre'],
            'label' => litoral_web_rol_label($r['usu_nombre']),
            'activo' => (int)$r['activo'] === 1,
            'ultimo_ingreso' => $r['ultimo_ingreso'] ? date('d/m/Y H:i', strtotime((string)$r['ultimo_ingreso'])) : '',
        ];
    }
    return $out;
}

function lcw_cert_info_disk($cuit)
{
    $dir = lcw_cert_dir($cuit);
    $empty = [
        'tiene' => false, 'dir' => $dir, 'pfx' => '', 'crt' => '', 'key' => '',
        'pfx_fecha' => '', 'crt_fecha' => '', 'key_fecha' => '', 'archivos' => [],
        'cuit_cert' => '', 'cn' => '', 'emisor' => '', 'vence' => '', 'homo' => null,
    ];
    if ($dir === '' || !is_dir($dir)) {
        return $empty;
    }
    $archivos = [];
    $pfx = $crt = $key = '';
    $pfxF = $crtF = $keyF = '';
    foreach (scandir($dir) ?: [] as $f) {
        if ($f === '.' || $f === '..') {
            continue;
        }
        $path = $dir . DIRECTORY_SEPARATOR . $f;
        if (!is_file($path)) {
            continue;
        }
        $ext = strtolower(pathinfo($f, PATHINFO_EXTENSION));
        $mtime = date('d/m/Y H:i', filemtime($path));
        $archivos[] = ['nom' => $f, 'ext' => $ext, 'fecha' => $mtime, 'bytes' => filesize($path)];
        if (in_array($ext, ['pfx', 'p12'], true) && $pfx === '') {
            $pfx = $f;
            $pfxF = $mtime;
        }
        if (in_array($ext, ['crt', 'cer', 'pem'], true) && $crt === '' && stripos($f, 'key') === false) {
            $crt = $f;
            $crtF = $mtime;
        }
        if ($ext === 'key' || (substr($ext, -3) === 'pem' && stripos($f, 'key') !== false)) {
            if ($key === '') {
                $key = $f;
                $keyF = $mtime;
            }
        }
    }
    $info = [
        'tiene' => $pfx !== '' || ($crt !== '' && $key !== ''),
        'dir' => $dir,
        'pfx' => $pfx,
        'crt' => $crt,
        'key' => $key,
        'pfx_fecha' => $pfxF,
        'crt_fecha' => $crtF,
        'key_fecha' => $keyF,
        'archivos' => $archivos,
        'cuit_cert' => '',
        'cn' => '',
        'emisor' => '',
        'vence' => '',
        'homo' => null,
    ];
    if ($crt !== '') {
        $pem = @file_get_contents($dir . DIRECTORY_SEPARATOR . $crt);
        if (is_string($pem) && $pem !== '') {
            try {
                $ci = litoral_arca_cert_info($pem);
                $info['cuit_cert'] = (string)$ci['cuit'];
                $info['cn'] = (string)$ci['cn'];
                $info['emisor'] = (string)$ci['emisor'];
                $info['vence'] = $ci['vence'] ? date('d/m/Y', $ci['vence']) : '';
                $info['homo'] = (bool)$ci['homo'];
            } catch (Throwable $e) {
                // crt ilegible: se ignora el detalle
            }
        }
    }
    return $info;
}

function lcw_tenant_info(PDO $pdo)
{
    $emp = null;
    try {
        $r = $pdo->query('SELECT TOP 1 emp_codigo, emp_razsoc, emp_cuit FROM Empresa')->fetch();
        if ($r) {
            $emp = [
                'codigo' => trim((string)$r['emp_codigo']),
                'razon' => trim((string)$r['emp_razsoc']),
                'cuit' => preg_replace('/\D+/', '', (string)$r['emp_cuit']),
            ];
        }
    } catch (Throwable $e) {
        $emp = null;
    }
    $arca = null;
    if ($emp) {
        try {
            $arca = litoral_arca_estado($pdo, $emp['codigo']);
        } catch (Throwable $e) {
            $arca = null;
        }
    }
    return ['empresa' => $emp, 'arca' => $arca];
}

function lcw_chip($estado, $txt)
{
    return ['estado' => $estado, 'txt' => $txt];
}

/** Mensaje corto para chips (sin el prefijo "ARCA: "). */
function lcw_msg_corto($msg, $max = 72)
{
    $msg = trim(preg_replace('/^ARCA:\s*/i', '', (string)$msg));
    $msg = preg_replace('/\s+/', ' ', $msg);
    if ($msg === '') {
        return '';
    }
    if (function_exists('mb_strlen') && mb_strlen($msg) > $max) {
        return mb_substr($msg, 0, $max - 1) . '…';
    }
    if (strlen($msg) > $max) {
        return substr($msg, 0, $max - 1) . '…';
    }
    return $msg;
}

/**
 * ¿Los servidores de ARCA responden? (FEDummy, sin certificado).
 * Independiente del estado de cada cliente.
 * @return array{estado:string,txt:string,homo?:array,prod?:array}
 */
function lcw_arca_servicios($force = false)
{
    $file = dirname(lcw_cache_file()) . DIRECTORY_SEPARATOR . 'lcw_arca_servicios.json';
    if (!$force && is_file($file)) {
        $j = json_decode((string)file_get_contents($file), true);
        if (is_array($j) && ($j['ts'] ?? 0) > time() - 120) {
            return $j['data'];
        }
    }
    $data = ['estado' => 'ok', 'txt' => 'Servicios ARCA: OK', 'homo' => null, 'prod' => null];
    try {
        $h = litoral_arca_dummy('H');
        $data['homo'] = $h;
        $okH = ($h['app'] ?? '') === 'OK' && ($h['db'] ?? '') === 'OK' && ($h['auth'] ?? '') === 'OK';
        if (!$okH) {
            $data['estado'] = 'err';
            $data['txt'] = 'Servicios ARCA: falla homologación ('
                . trim(($h['app'] ?? '?') . '/' . ($h['db'] ?? '?') . '/' . ($h['auth'] ?? '?')) . ')';
        }
    } catch (Throwable $e) {
        $data['estado'] = 'err';
        $data['txt'] = 'Servicios ARCA: no responden (' . lcw_msg_corto($e->getMessage(), 48) . ')';
        @file_put_contents($file, json_encode(['ts' => time(), 'data' => $data], JSON_UNESCAPED_UNICODE));
        return $data;
    }
    // Producción: solo avisar si también falla (no pone en rojo si homo está OK).
    try {
        $p = litoral_arca_dummy('P');
        $data['prod'] = $p;
        $okP = ($p['app'] ?? '') === 'OK' && ($p['db'] ?? '') === 'OK' && ($p['auth'] ?? '') === 'OK';
        if ($data['estado'] === 'ok' && !$okP) {
            $data['estado'] = 'warn';
            $data['txt'] = 'Servicios ARCA: homologación OK · producción con aviso';
        }
    } catch (Throwable $e) {
        if ($data['estado'] === 'ok') {
            $data['estado'] = 'warn';
            $data['txt'] = 'Servicios ARCA: homologación OK · producción no responde';
        }
    }
    @file_put_contents($file, json_encode(['ts' => time(), 'data' => $data], JSON_UNESCAPED_UNICODE));
    return $data;
}

/** Busca un ticket WSAA vigente del mismo CUIT en cualquier carpeta de arca_cache (varios clientes pueden compartir cert de prueba). */
function lcw_ta_cache_buscar($cuit, $modo, $servicio = 'wsfe')
{
    $cuit = preg_replace('/\D+/', '', (string)$cuit);
    $modo = $modo === 'P' ? 'P' : 'H';
    $servicio = preg_replace('/[^a-z0-9_]/', '', strtolower((string)$servicio));
    if ($cuit === '') {
        return null;
    }
    $name = 'litoral_ta_' . $cuit . '_' . $modo
        . ($servicio === 'wsfe' ? '' : '_' . $servicio) . '.json';
    $root = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'arca_cache';
    $dirs = [$root];
    foreach (glob($root . DIRECTORY_SEPARATOR . 'empresas' . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) ?: [] as $d) {
        $dirs[] = $d;
    }
    $best = null;
    foreach ($dirs as $d) {
        $f = $d . DIRECTORY_SEPARATOR . $name;
        if (!is_file($f)) {
            continue;
        }
        $ta = json_decode((string)file_get_contents($f), true);
        if (!is_array($ta) || ($ta['vence'] ?? 0) <= time() + 60) {
            continue;
        }
        if ($best === null || (int)$ta['vence'] > (int)$best['vence']) {
            $best = $ta;
        }
    }
    return $best;
}

/** Chequeo rápido ARCA: FEDummy + (si hay pfx en base) ticket wsfe. Cache ~5 min. */
function lcw_arca_check(array $emp, $force = false)
{
    $cuit = preg_replace('/\D+/', '', (string)($emp['cuit'] ?? ''));
    $id = (int)$emp['id'];
    $cache = [];
    $file = lcw_cache_file();
    if (is_file($file)) {
        $cache = json_decode((string)file_get_contents($file), true) ?: [];
    }
    $hit = $cache[(string)$id] ?? null;
    if (!$force && is_array($hit) && ($hit['ts'] ?? 0) > time() - 300) {
        return $hit['data'];
    }

    $data = [
        'wsfe' => lcw_chip('warn', 'Sin probar'),
        'cert' => lcw_chip('warn', 'Sin cert'),
        'modo' => 'H',
        'msg' => '',
    ];

    $disk = lcw_cert_info_disk($cuit);
    try {
        $pdo = lcw_tenant_pdo($emp);
    } catch (Throwable $e) {
        $data['wsfe'] = lcw_chip('err', 'Sin SQL');
        $data['cert'] = $disk['tiene'] ? lcw_chip('warn', 'Solo disco') : lcw_chip('err', 'Sin cert');
        $data['msg'] = $e->getMessage();
        $cache[(string)$id] = ['ts' => time(), 'data' => $data];
        @file_put_contents($file, json_encode($cache, JSON_UNESCAPED_UNICODE));
        return $data;
    }

    $ti = lcw_tenant_info($pdo);
    $arca = $ti['arca'];
    $modo = $arca ? (string)$arca['modo'] : 'H';
    $data['modo'] = $modo;
    $enBase = $arca && !empty($arca['tieneCert']);

    if ($enBase) {
        $data['cert'] = lcw_chip('ok', 'En base'
            . ($arca['vence'] !== '' ? ' · vence ' . $arca['vence'] : ''));
    } elseif ($disk['tiene']) {
        $data['cert'] = lcw_chip('warn', 'Solo disco');
    } else {
        $data['cert'] = lcw_chip('err', 'Sin cert');
    }

    try {
        $dum = litoral_arca_dummy($modo);
        $ok = ($dum['app'] ?? '') === 'OK' && ($dum['db'] ?? '') === 'OK' && ($dum['auth'] ?? '') === 'OK';
        $data['wsfe'] = $ok
            ? lcw_chip('ok', 'Servidores OK')
            : lcw_chip('err', 'Dummy: ' . trim(($dum['app'] ?? '?') . '/' . ($dum['db'] ?? '?') . '/' . ($dum['auth'] ?? '?')));
    } catch (Throwable $e) {
        $data['wsfe'] = lcw_chip('err', 'Timeout/error');
        $data['msg'] = $e->getMessage();
    }

    if ($enBase) {
        $certCuit = (string)($arca['cuit'] ?? $cuit);
        try {
            lcw_as_empresa($emp, function () use ($pdo, &$data, $certCuit, $modo) {
                try {
                    $ta = litoral_arca_ta($pdo, 'wsfe');
                } catch (Throwable $e) {
                    // Mismo .pfx en dos bases: ARCA solo deja un pedido a la vez. Reusar ticket fresco si existe.
                    $ta = lcw_ta_cache_buscar($certCuit, $modo, 'wsfe');
                    if (!$ta) {
                        throw $e;
                    }
                }
                $data['wsfe'] = lcw_chip('ok', 'Acceso OK · hasta ' . date('d/m H:i', (int)$ta['vence']));
            });
        } catch (Throwable $e) {
            $msg = $e->getMessage();
            $data['msg'] = $msg;
            if (stripos($msg, 'ya pidió acceso') !== false) {
                $data['wsfe'] = lcw_chip('warn', 'Ticket ocupado · reintentá en unos min');
            } elseif (stripos($msg, 'clave') !== false || stripos($msg, 'certificado') !== false) {
                $data['wsfe'] = lcw_chip('err', lcw_msg_corto($msg) ?: 'Cert inválido');
            } else {
                $data['wsfe'] = lcw_chip('err', lcw_msg_corto($msg) ?: 'Sin acceso');
            }
        }
    }

    $cache[(string)$id] = ['ts' => time(), 'data' => $data];
    @file_put_contents($file, json_encode($cache, JSON_UNESCAPED_UNICODE));
    return $data;
}

function lcw_fila(array $emp, PDO $central, $forceArca = false)
{
    $w = litoral_web_cfg() ?? [];
    $server = trim((string)$emp['servidor']) !== '' ? trim((string)$emp['servidor']) : (string)($w['server'] ?? '');
    $roles = lcw_roles($central, (int)$emp['id']);
    $st = $central->prepare('SELECT MAX(ultimo_ingreso) FROM web_usuario WHERE empresa_id = ?');
    $st->execute([(int)$emp['id']]);
    $maxIng = $st->fetchColumn();
    $ult = $maxIng ? date('d/m/Y H:i', strtotime((string)$maxIng)) : '';

    $cuit = preg_replace('/\D+/', '', (string)$emp['cuit']);
    $disk = lcw_cert_info_disk($cuit);
    $tenant = null;
    $sqlOk = true;
    $sqlErr = '';
    try {
        $pdo = lcw_tenant_pdo($emp);
        $tenant = lcw_tenant_info($pdo);
    } catch (Throwable $e) {
        $sqlOk = false;
        $sqlErr = $e->getMessage();
    }

    $arca = ($cuit !== '' || $sqlOk) ? lcw_arca_check($emp, $forceArca) : [
        'wsfe' => lcw_chip('warn', 'Sin CUIT'),
        'cert' => $disk['tiene'] ? lcw_chip('warn', 'Solo disco') : lcw_chip('err', 'Sin cert'),
        'modo' => 'H',
        'msg' => '',
    ];

    return [
        'id' => (int)$emp['id'],
        'nombre' => (string)$emp['nombre'],
        'cuit' => $cuit,
        'servidor' => $server,
        'base' => (string)$emp['base'],
        'user' => (string)($w['user'] ?? ''),
        'activa' => (int)$emp['activa'] === 1,
        'alta' => $emp['alta'] ? date('d/m/Y', strtotime((string)$emp['alta'])) : '',
        'roles' => $roles,
        'ultimo_ingreso' => $ult,
        'sql_ok' => $sqlOk,
        'sql_err' => $sqlErr,
        'tenant' => $tenant,
        'disk' => $disk,
        'arca' => $arca,
    ];
}

function lcw_listado($forceArca = false)
{
    $c = litoral_central_db();
    if (!$c) {
        throw new RuntimeException('No hay conexión a la base central (LitoralCentral).');
    }
    litoral_web_ensure($c);
    $rows = $c->query('SELECT id, RTRIM(nombre) AS nombre, RTRIM(ISNULL(servidor,\'\')) AS servidor,'
        . ' RTRIM(base) AS base, CAST(activa AS int) AS activa, RTRIM(ISNULL(cuit,\'\')) AS cuit, alta'
        . ' FROM web_empresa ORDER BY activa DESC, nombre')->fetchAll();
    $out = [];
    foreach ($rows as $r) {
        $out[] = lcw_fila($r, $c, $forceArca);
    }
    return $out;
}

function lcw_detalle($id)
{
    $c = litoral_central_db();
    if (!$c) {
        throw new RuntimeException('No hay conexión a la base central.');
    }
    $emp = lcw_empresa_row($id);
    return lcw_fila($emp, $c, false);
}

function lcw_escribir_disco($cuit, array $v)
{
    $cuit = preg_replace('/\D+/', '', (string)$cuit);
    if (strlen($cuit) !== 11) {
        throw new RuntimeException('CUIT inválido para la carpeta de certificados.');
    }
    $dir = lcw_cert_dir($cuit);
    if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
        throw new RuntimeException('No se pudo crear ' . $dir);
    }
    $accion = (string)($v['eArcaAccion'] ?? 'keep');
    if ($accion === 'quitar') {
        foreach (glob($dir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
        return ['dir' => $dir, 'accion' => 'quitar'];
    }
    if ($accion !== 'set') {
        return ['dir' => $dir, 'accion' => 'keep'];
    }

    if ((string)($v['eArcaCrt'] ?? '') !== '') {
        [$pfx, $clave] = litoral_arca_pfx_desde_crt((string)$v['eArcaCrt'], (string)($v['eArcaKey'] ?? ''), (string)($v['eArcaClave'] ?? ''));
        $crtBin = base64_decode((string)$v['eArcaCrt'], true);
        $keyBin = base64_decode((string)$v['eArcaKey'], true);
        if (!is_string($crtBin) || $crtBin === '') {
            throw new RuntimeException('El .crt no es válido.');
        }
        if (!is_string($keyBin) || $keyBin === '') {
            throw new RuntimeException('El .key no es válido.');
        }
        // Limpiar previos del mismo CUIT y escribir canónicos.
        foreach (glob($dir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
        file_put_contents($dir . DIRECTORY_SEPARATOR . $cuit . '.crt', $crtBin);
        file_put_contents($dir . DIRECTORY_SEPARATOR . $cuit . '.key', $keyBin);
        file_put_contents($dir . DIRECTORY_SEPARATOR . $cuit . '.pfx', $pfx);
        return ['dir' => $dir, 'accion' => 'set', 'pfx' => $cuit . '.pfx', 'clave' => $clave];
    }

    $pfx = base64_decode((string)($v['eArcaPfx'] ?? ''), true);
    if (!is_string($pfx) || $pfx === '' || strlen($pfx) > 50000) {
        throw new RuntimeException('El archivo del certificado no es válido.');
    }
    $clave = (string)($v['eArcaClave'] ?? '');
    $o = litoral_arca_pfx_abrir($pfx, $clave);
    foreach (glob($dir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
        if (is_file($f)) {
            @unlink($f);
        }
    }
    file_put_contents($dir . DIRECTORY_SEPARATOR . $cuit . '.pfx', $o['pfx']);
    if (!empty($o['cert'])) {
        file_put_contents($dir . DIRECTORY_SEPARATOR . $cuit . '.crt', $o['cert']);
    }
    if (!empty($o['key'])) {
        file_put_contents($dir . DIRECTORY_SEPARATOR . $cuit . '.key', $o['key']);
    }
    return ['dir' => $dir, 'accion' => 'set', 'pfx' => $cuit . '.pfx', 'clave' => $clave];
}

/** Sube a empresa_arca el .pfx canónico de disco (misma carpeta CUIT), sin re-subir archivo. */
function lcw_sync_disco_a_base(array $emp, #[\SensitiveParameter] $clave)
{
    $cuit = preg_replace('/\D+/', '', (string)($emp['cuit'] ?? ''));
    $dir = lcw_cert_dir($cuit);
    if ($dir === '' || !is_dir($dir)) {
        throw new RuntimeException('No hay carpeta de certificados para ese CUIT.');
    }
    $disk = lcw_cert_info_disk($cuit);
    if ($disk['pfx'] === '') {
        throw new RuntimeException('No hay .pfx en la carpeta del CUIT.');
    }
    $bin = file_get_contents($dir . DIRECTORY_SEPARATOR . $disk['pfx']);
    if ($bin === false || $bin === '') {
        throw new RuntimeException('No se pudo leer el .pfx del disco.');
    }
    $v = [
        'eArcaModo' => 'H',
        'eArcaAccion' => 'set',
        'eArcaPfx' => base64_encode($bin),
        'eArcaClave' => (string)$clave,
    ];
    $pdo = lcw_tenant_pdo($emp);
    $ti = lcw_tenant_info($pdo);
    if ($ti['arca'] && !empty($ti['arca']['modo'])) {
        $v['eArcaModo'] = $ti['arca']['modo'];
    }
    return lcw_grabar_cert($emp, $v);
}

function lcw_grabar_cert(array $emp, array $v)
{
    $cuit = preg_replace('/\D+/', '', (string)($emp['cuit'] ?? ''));
    if ($cuit === '') {
        throw new RuntimeException('La empresa no tiene CUIT en la central: no se puede ubicar la carpeta de certificados.');
    }
    $disk = lcw_escribir_disco($cuit, $v);
    $pdo = lcw_tenant_pdo($emp);
    $ti = lcw_tenant_info($pdo);
    if (!$ti['empresa']) {
        throw new RuntimeException('En la base tenant no hay fila en Empresa.');
    }
    $cuitEmp = $ti['empresa']['cuit'] !== '' ? $ti['empresa']['cuit'] : $cuit;
    lcw_as_empresa($emp, function () use ($pdo, $ti, $v, $cuitEmp) {
        $pdo->beginTransaction();
        try {
            litoral_arca_cfg_grabar($pdo, $ti['empresa']['codigo'], $v, $cuitEmp);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    });
    // Invalidar cache de estados
    $file = lcw_cache_file();
    if (is_file($file)) {
        $cache = json_decode((string)file_get_contents($file), true) ?: [];
        unset($cache[(string)$emp['id']]);
        @file_put_contents($file, json_encode($cache, JSON_UNESCAPED_UNICODE));
    }
    return [
        'disk' => lcw_cert_info_disk($cuit),
        'arca' => litoral_arca_estado($pdo, $ti['empresa']['codigo']),
        'wrote' => $disk,
    ];
}

function lcw_grabar_empresa($id, array $v)
{
    $c = litoral_central_db();
    if (!$c) {
        throw new RuntimeException('No hay conexión a la base central.');
    }
    $emp = lcw_empresa_row($id);
    $nombre = trim((string)($v['nombre'] ?? ''));
    $servidor = trim((string)($v['servidor'] ?? ''));
    $base = trim((string)($v['base'] ?? ''));
    $cuit = litoral_web_norm_cuit($v['cuit'] ?? '');
    $activa = !empty($v['activa']) ? 1 : 0;
    if ($nombre === '' || $base === '') {
        throw new RuntimeException('Razón social y base SQL son obligatorias.');
    }
    if ($cuit === '' && trim((string)($v['cuit'] ?? '')) !== '') {
        throw new RuntimeException('CUIT inválido (11 dígitos).');
    }
    $c->prepare('UPDATE web_empresa SET nombre = ?, servidor = ?, base = ?, cuit = ?, activa = ? WHERE id = ?')
        ->execute([$nombre, $servidor, $base, $cuit !== '' ? $cuit : null, $activa, (int)$id]);
    return lcw_detalle((int)$id);
}

function lcw_ajax()
{
    $ajax = (string)($_GET['ajax'] ?? '');
    try {
        if ($ajax === 'list') {
            @set_time_limit(120);
            $force = (string)($_GET['force'] ?? '') === '1';
            litoral_json([
                'ok' => true,
                'rows' => lcw_listado($force),
                'servicios' => lcw_arca_servicios($force),
            ]);
        }
        if ($ajax === 'get') {
            $id = (int)($_GET['id'] ?? 0);
            litoral_json(['ok' => true, 'row' => lcw_detalle($id)]);
        }
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            litoral_json(['ok' => false, 'error' => 'Pedido no válido.']);
        }
        $body = litoral_body();
        if ($ajax === 'grabar_empresa') {
            $id = (int)($body['id'] ?? 0);
            litoral_json(['ok' => true, 'msg' => 'Empresa actualizada.', 'row' => lcw_grabar_empresa($id, $body['values'] ?? [])]);
        }
        if ($ajax === 'grabar_cert') {
            $id = (int)($body['id'] ?? 0);
            $emp = lcw_empresa_row($id);
            lcw_grabar_cert($emp, $body['values'] ?? []);
            litoral_json(['ok' => true, 'msg' => 'Certificado actualizado en disco y en la base del cliente.', 'row' => lcw_detalle($id)]);
        }
        if ($ajax === 'sync_disco') {
            $id = (int)($body['id'] ?? 0);
            $emp = lcw_empresa_row($id);
            lcw_sync_disco_a_base($emp, (string)($body['clave'] ?? ''));
            litoral_json(['ok' => true, 'msg' => 'Certificado de disco cargado en empresa_arca.', 'row' => lcw_detalle($id)]);
        }
        if ($ajax === 'probar') {
            $id = (int)($body['id'] ?? ($_GET['id'] ?? 0));
            $emp = lcw_empresa_row($id);
            $pdo = lcw_tenant_pdo($emp);
            $r = lcw_as_empresa($emp, function () use ($pdo) {
                return litoral_arca_probar($pdo);
            });
            litoral_json(['ok' => true, 'r' => $r]);
        }
        if ($ajax === 'arca_refresh') {
            @set_time_limit(120);
            $id = (int)($body['id'] ?? 0);
            if ($id > 0) {
                $emp = lcw_empresa_row($id);
                litoral_json([
                    'ok' => true,
                    'arca' => lcw_arca_check($emp, true),
                    'row' => lcw_detalle($id),
                    'servicios' => lcw_arca_servicios(true),
                ]);
            }
            litoral_json([
                'ok' => true,
                'rows' => lcw_listado(true),
                'servicios' => lcw_arca_servicios(true),
            ]);
        }
    } catch (Throwable $e) {
        $msg = function_exists('litoral_err_txt') ? litoral_err_txt($e) : $e->getMessage();
        if (stripos($msg, 'no autorizado a acceder al servicio') !== false) {
            $msg = 'El certificado no tiene habilitada la consulta de padrón en ARCA.';
        }
        litoral_json(['ok' => false, 'error' => $msg]);
    }
    litoral_json(['ok' => false, 'error' => 'Pedido no válido.']);
}

function litoral_lcw_ajax()
{
    lcw_ajax();
}

function litoral_sim_clientes_web($selId = '')
{
    if (!litoral_perm_es_admin()) {
        echo '<div class="dash-empty"><strong>Sin acceso</strong><span>Clientes Litoral Web es solo para el Administrador.</span></div>';
        return;
    }
    $selId = preg_replace('/\D+/', '', (string)$selId);
    echo '<div class="cli-abm lcw">';
    echo '<p class="abm-hint">Clientes con Litoral Web (base central). Certificados canónicos en '
        . '<code>Desktop\\Cursor\\LitoralWeb\\certificados\\&lt;CUIT&gt;</code>; al grabar también se sincroniza '
        . '<code>empresa_arca</code> de la base del cliente.</p>';
    echo '<div class="diag-bar" id="lcwBar">'
        . '<span class="diag-res" id="lcwRes">Cargando…</span>'
        . '<button type="button" class="btn ghost" id="lcwRefresh" disabled>Actualizar estados ARCA</button>'
        . '<button type="button" class="btn ghost" id="lcwVolver" hidden>← Volver al listado</button>'
        . '</div>';
    echo '<div id="lcwList"></div>';
    echo '<div id="lcwDet" hidden></div>';
    echo '</div>';
    echo '<style>
.lcw-table{width:100%;border-collapse:collapse;font-size:13px;margin-top:8px}
.lcw-table th{text-align:left;font-size:11px;text-transform:uppercase;color:#64748b;padding:8px 10px;border-bottom:1px solid #e3eaf3}
.lcw-table td{padding:10px;border-bottom:1px solid #edf1f6;vertical-align:top}
.lcw-table tr.lcw-row{cursor:pointer}
.lcw-table tr.lcw-row:hover td{background:#f7fafc}
.lcw-chips{display:flex;flex-wrap:wrap;gap:6px}
.lcw-chip{display:inline-flex;align-items:center;gap:4px;font-size:11px;font-weight:700;padding:2px 8px;border-radius:999px;background:#eef2f7;color:#334155}
.lcw-chip.is-ok{background:#e6f6ec;color:#12703a}
.lcw-chip.is-warn{background:#fff6e0;color:#9a6b00}
.lcw-chip.is-err{background:#fdecec;color:#b42318}
.lcw-meta{color:#64748b;font-size:12px}
.lcw-off td{opacity:.55}
.lcw-pass{font-family:ui-monospace,Consolas,monospace;letter-spacing:.04em}
</style>';
    echo '<script>window.LIT_LCW_SEL=' . json_encode($selId, JSON_UNESCAPED_UNICODE) . ';</script>';
    echo <<<'JS'
<script>
(function () {
  var toast = document.getElementById('toast');
  if (!toast) {
    toast = document.createElement('div');
    toast.id = 'toast';
    toast.className = 'toast';
    document.body.appendChild(toast);
  }
  var timer, rows = [], sel = window.LIT_LCW_SEL || '', editando = false, arcaPend = { accion: 'keep' };
  function $(id) { return document.getElementById(id); }
  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c];
    });
  }
  function say(t) {
    toast.textContent = t;
    toast.classList.add('show');
    clearTimeout(timer);
    timer = setTimeout(function () { toast.classList.remove('show'); }, 2600);
  }
  function chip(c) {
    if (!c) return '';
    return '<span class="lcw-chip is-' + esc(c.estado || 'warn') + '">' + esc(c.txt || '') + '</span>';
  }
  function url(ajax, extra) {
    var u = 'dashboardLitoral.php?menu=config&item=clientes-litoral-web&ajax=' + encodeURIComponent(ajax);
    if (extra) u += '&' + extra;
    return u;
  }
  function rolesTxt(roles) {
    if (!roles || !roles.length) return '—';
    return roles.filter(function (r) { return r.activo; }).map(function (r) { return r.label || r.usu_nombre; }).join(' · ') || '—';
  }
  function certResumen(d, tenant) {
    var parts = [];
    if (d && d.tiene) {
      parts.push(d.pfx ? 'pfx ' + d.pfx : (d.crt + ' + ' + d.key));
      if (d.pfx_fecha) parts.push(d.pfx_fecha);
      else if (d.crt_fecha) parts.push(d.crt_fecha);
    } else parts.push('sin carpeta');
    var a = tenant && tenant.arca;
    if (a && a.tieneCert) parts.push('base OK');
    else if (d && d.tiene) parts.push('no en base');
    return parts.join(' · ');
  }
  function pintarListado() {
    $('lcwDet').hidden = true;
    $('lcwList').hidden = false;
    $('lcwVolver').hidden = true;
    var nOk = 0, nErr = 0, nWarn = 0;
    var html = '<table class="lcw-table"><thead><tr>'
      + '<th>Cliente</th><th>Conexión</th><th>Certificado</th><th>ARCA</th><th>Roles / ingreso</th>'
      + '</tr></thead><tbody>';
    rows.forEach(function (r) {
      ['wsfe','padron','cert'].forEach(function (k) {
        var e = (r.arca && r.arca[k] && r.arca[k].estado) || 'warn';
        if (e === 'ok') nOk++; else if (e === 'err') nErr++; else nWarn++;
      });
      html += '<tr class="lcw-row' + (r.activa ? '' : ' lcw-off') + '" data-id="' + r.id + '">'
        + '<td><strong>' + esc(r.nombre) + '</strong><div class="lcw-meta">CUIT ' + esc(r.cuit || '—')
        + (r.activa ? '' : ' · inactiva') + '</div></td>'
        + '<td><div>' + esc(r.servidor) + ' / ' + esc(r.base) + '</div>'
        + '<div class="lcw-meta">' + (r.sql_ok ? 'SQL OK · user ' + esc(r.user) : '<span class="arca-bad">' + esc(r.sql_err || 'Sin SQL') + '</span>')
        + '</div></td>'
        + '<td><div class="lcw-meta">' + esc(certResumen(r.disk, r.tenant)) + '</div>'
        + chip(r.arca && r.arca.cert) + '</td>'
        + '<td><div class="lcw-chips">' + chip(r.arca && r.arca.wsfe) + chip(r.arca && r.arca.padron)
        + '<span class="lcw-chip">Modo ' + esc((r.arca && r.arca.modo) === 'P' ? 'Prod' : 'Homo') + '</span></div></td>'
        + '<td><div>' + esc(rolesTxt(r.roles)) + '</div><div class="lcw-meta">Último ingreso: '
        + esc(r.ultimo_ingreso || '—') + '</div></td></tr>';
    });
    html += '</tbody></table>';
    if (!rows.length) html = '<div class="dash-empty"><strong>Sin clientes</strong><span>No hay filas en web_empresa.</span></div>';
    $('lcwList').innerHTML = html;
    var res = $('lcwRes');
    res.className = 'diag-res ' + (nErr ? 'is-err' : (nWarn ? 'is-warn' : 'is-ok'));
    res.textContent = rows.length + ' cliente' + (rows.length === 1 ? '' : 's')
      + (nErr ? ' · ' + nErr + ' con error ARCA' : '')
      + (nWarn && !nErr ? ' · avisos' : (!nErr && !nWarn ? ' · ARCA OK' : ''));
    Array.prototype.forEach.call(document.querySelectorAll('.lcw-row'), function (tr) {
      tr.addEventListener('click', function () { abrir(+tr.getAttribute('data-id')); });
    });
  }

  function abrir(id) {
    var r = rows.filter(function (x) { return x.id === id; })[0];
    if (!r) {
      fetch(url('get', 'id=' + id), { credentials: 'same-origin' })
        .then(function (x) { return x.json(); })
        .then(function (d) {
          if (!d.ok) throw new Error(d.error || 'No se pudo abrir.');
          rows = rows.filter(function (x) { return x.id !== d.row.id; }).concat([d.row]);
          pintarDetalle(d.row);
        })
        .catch(function (e) { say(e.message); });
      return;
    }
    pintarDetalle(r);
  }

  function pintarDetalle(r) {
    sel = String(r.id);
    editando = false;
    arcaPend = { accion: 'keep' };
    $('lcwList').hidden = true;
    $('lcwDet').hidden = false;
    $('lcwVolver').hidden = false;
    $('lcwRes').className = 'diag-res';
    $('lcwRes').textContent = r.nombre + (r.cuit ? ' · CUIT ' + r.cuit : '');
    var t = r.tenant || {};
    var a = (t.arca) || { modo: 'H', tieneCert: false };
    var d = r.disk || {};
    var empT = t.empresa || null;
    var html = '<section class="abm-ficha" id="fichaLcw">';
    html += '<p class="socio-modo" id="lcwModo">Modo: Consulta</p>';

    html += '<fieldset class="abm-sec"><legend>Cliente (central)</legend><div class="cli-grid">';
    html += '<div class="w4"><label for="lcwNom">Razón social</label><input id="lcwNom" value="' + esc(r.nombre) + '" disabled></div>';
    html += '<div class="w3"><label for="lcwCuit">CUIT</label><input id="lcwCuit" value="' + esc(r.cuit) + '" disabled></div>';
    html += '<div class="w2"><label for="lcwAct">Activa</label><select id="lcwAct" disabled><option value="1">Sí</option><option value="0">No</option></select></div>';
    html += '<div class="w3"><label for="lcwSrv">Servidor SQL</label><input id="lcwSrv" value="' + esc(r.servidor) + '" disabled></div>';
    html += '<div class="w3"><label for="lcwBase">Base</label><input id="lcwBase" value="' + esc(r.base) + '" disabled></div>';
    html += '<div class="w3"><span class="cert-lbl">Usuario SQL</span><strong class="cert-val">' + esc(r.user) + '</strong></div>';
    html += '<div class="w3"><span class="cert-lbl">Password</span><strong class="cert-val lcw-pass" id="lcwPass">••••••••</strong>'
      + ' <button type="button" class="btn ghost" id="lcwShowPass" style="padding:2px 8px;font-size:11px">mostrar</button></div>';
    html += '<p class="abm-hint w12">User/pass salen de <code>litoral_web_config.php</code> (no se editan acá). Alta de empresa/usuario: CLI <code>web_central.php</code>.</p>';
    html += '</div></fieldset>';

    html += '<fieldset class="abm-sec"><legend>En la base del cliente</legend><div class="cli-grid">';
    if (!r.sql_ok) {
      html += '<p class="arca-bad w12">' + esc(r.sql_err || 'No conecta') + '</p>';
    } else if (empT) {
      html += '<div class="w4"><span class="cert-lbl">Empresa</span><strong class="cert-val">' + esc(empT.razon) + '</strong></div>';
      html += '<div class="w3"><span class="cert-lbl">CUIT Empresa</span><strong class="cert-val">' + esc(empT.cuit || '—') + '</strong></div>';
      html += '<div class="w2"><span class="cert-lbl">Código</span><strong class="cert-val">' + esc(empT.codigo) + '</strong></div>';
      html += '<div class="w3"><span class="cert-lbl">Modo ARCA</span><strong class="cert-val">' + esc(a.modo === 'P' ? 'Producción' : 'Homologación') + '</strong></div>';
      html += '<div class="w3"><span class="cert-lbl">Cert en SQL</span><strong class="cert-val">' + (a.tieneCert ? esc(a.cuit + (a.vence ? ' · vence ' + a.vence : '')) : 'No') + '</strong></div>';
    } else {
      html += '<p class="abm-hint w12">Conecta, pero no hay fila en Empresa.</p>';
    }
    html += '</div></fieldset>';

    html += '<fieldset class="abm-sec"><legend>Roles web</legend><div class="cli-grid"><div class="w12">';
    if (!r.roles || !r.roles.length) html += '<p class="abm-hint">Sin usuarios web.</p>';
    else {
      html += '<table class="lcw-table"><thead><tr><th>Usuario</th><th>Rol</th><th>Último ingreso</th><th></th></tr></thead><tbody>';
      r.roles.forEach(function (rol) {
        html += '<tr><td>' + esc(rol.usuario) + '</td><td>' + esc(rol.label) + '</td><td>'
          + esc(rol.ultimo_ingreso || '—') + '</td><td>' + (rol.activo ? '<span class="arca-ok">activo</span>' : '<span class="arca-bad">baja</span>') + '</td></tr>';
      });
      html += '</tbody></table>';
    }
    html += '</div></div></fieldset>';

    html += '<fieldset class="abm-sec"><legend>Certificado (disco + base)</legend><div class="cli-grid">';
    html += '<div class="w12"><p class="abm-hint">Carpeta: <code>' + esc(d.dir || '(sin CUIT)') + '</code></p></div>';
    html += '<div class="w3"><span class="cert-lbl">.pfx</span><strong class="cert-val">' + esc(d.pfx || '—') + (d.pfx_fecha ? ' · ' + esc(d.pfx_fecha) : '') + '</strong></div>';
    html += '<div class="w3"><span class="cert-lbl">.crt</span><strong class="cert-val">' + esc(d.crt || '—') + '</strong></div>';
    html += '<div class="w3"><span class="cert-lbl">.key</span><strong class="cert-val">' + esc(d.key || '—') + '</strong></div>';
    html += '<div class="w3"><span class="cert-lbl">CUIT del cert (disco)</span><strong class="cert-val">' + esc(d.cuit_cert || '—') + '</strong></div>';
    html += '<div class="w3"><label for="eArcaModo">Modo</label><select id="eArcaModo" disabled><option value="H">Homologación</option><option value="P">Producción</option></select></div>';
    html += '<div class="w3"><label for="eArcaClave">Clave del certificado</label><input id="eArcaClave" type="password" autocomplete="new-password" disabled placeholder="Solo al cargar uno nuevo"></div>';
    html += '<div class="w6"><p class="abm-hint" id="eArcaEstado"></p>'
      + '<input id="eArcaFile" type="file" accept=".pfx,.p12" hidden>'
      + '<input id="eArcaCrtFile" type="file" accept=".crt,.cer,.pem" hidden>'
      + '<input id="eArcaKeyFile" type="file" accept=".key,.pem" hidden>'
      + '<div class="form-actions">'
      + '<button type="button" class="btn secondary" id="btnArcaElegir" disabled>Elegir .pfx…</button>'
      + '<button type="button" class="btn secondary" id="btnArcaCrt" disabled>Elegir .crt…</button>'
      + '<button type="button" class="btn secondary" id="btnArcaKey" hidden disabled>Elegir .key…</button>'
      + '<button type="button" class="btn ghost" id="btnArcaQuitar" disabled>Quitar certificado</button>'
      + '</div></div>';
    html += '<div class="w12 form-actions cert-acc">'
      + '<button type="button" class="btn secondary" id="btnArcaProbar"' + (a.tieneCert ? '' : ' disabled') + '>Probar conexión</button>'
      + '<button type="button" class="btn secondary" id="btnArcaPadron"' + (a.tieneCert ? '' : ' disabled') + '>Consultar padrón</button>'
      + '<button type="button" class="btn ghost" id="btnArcaEstado">Rechequear ARCA</button>'
      + ((d.tiene && d.pfx && !a.tieneCert)
        ? '<button type="button" class="btn secondary" id="btnSyncDisco">Cargar .pfx del disco → base</button>'
        : '')
      + '</div>';
    html += '<div class="w12 arca-probar" id="eArcaOut" hidden></div>';
    html += '<div class="w12 lcw-chips" id="lcwChips">' + chip(r.arca && r.arca.wsfe) + chip(r.arca && r.arca.padron) + chip(r.arca && r.arca.cert) + '</div>';
    html += '</div></fieldset>';

    html += '<div class="form-actions">'
      + '<button type="button" class="btn" id="btnGrabar" disabled>Grabar</button>'
      + '<button type="button" class="btn secondary" id="btnModificar">Modificar</button>'
      + '<button type="button" class="btn ghost" id="btnCancelar" disabled>Cancelar</button>'
      + '</div></section>';
    $('lcwDet').innerHTML = html;
    $('lcwAct').value = r.activa ? '1' : '0';
    $('eArcaModo').value = a.modo || 'H';

    var passShown = false;
    $('lcwShowPass').addEventListener('click', function () {
      passShown = !passShown;
      $('lcwPass').textContent = passShown ? '(ver config central)' : '••••••••';
      this.textContent = passShown ? 'ocultar' : 'mostrar';
      if (passShown) say('La clave SQL está en C:\\wamp64\\litoral_web_config.php — no se muestra en claro acá.');
    });

    function setEdit(on) {
      editando = on;
      ['lcwNom','lcwCuit','lcwAct','lcwSrv','lcwBase','eArcaModo'].forEach(function (id) {
        var el = $(id); if (el) el.disabled = !on;
      });
      $('btnArcaElegir').disabled = !on;
      $('btnArcaCrt').disabled = !on;
      $('btnArcaKey').disabled = !on;
      $('btnArcaQuitar').disabled = !on || (arcaPend.accion === 'keep' && !a.tieneCert && !(d && d.tiene));
      $('eArcaClave').disabled = !(on && arcaPend.accion === 'set');
      $('btnGrabar').disabled = !on;
      $('btnModificar').disabled = on;
      $('btnCancelar').disabled = !on;
      $('btnArcaProbar').disabled = on || !a.tieneCert;
      $('btnArcaPadron').disabled = on || !a.tieneCert;
      $('lcwModo').textContent = on ? 'Modo: Edición' : 'Modo: Consulta';
      pintarArcaEstado();
    }
    function pintarArcaEstado() {
      var est = $('eArcaEstado');
      var esCrt = arcaPend.accion === 'set' && arcaPend.tipo === 'crt';
      if (esCrt && !arcaPend.key) est.textContent = 'Certificado: ' + arcaPend.nombre + '. Ahora elegí su .key.';
      else if (esCrt) est.textContent = 'Certificado: ' + arcaPend.nombre + ' · key: ' + arcaPend.keyNom + '.';
      else if (arcaPend.accion === 'set') est.textContent = 'Certificado nuevo: ' + arcaPend.nombre + '. Escribí la clave.';
      else if (arcaPend.accion === 'quitar') est.textContent = 'Se quita del disco y de empresa_arca al Grabar.';
      else est.textContent = a.tieneCert ? 'Certificado en base.' : (d.tiene ? 'Hay archivos en disco; no están en la base (cargá/reemplazá para sincronizar).' : 'Sin certificado.');
      $('btnArcaKey').hidden = !esCrt;
    }
    $('btnModificar').addEventListener('click', function () { setEdit(true); });
    $('btnCancelar').addEventListener('click', function () {
      arcaPend = { accion: 'keep' };
      $('eArcaClave').value = '';
      $('lcwNom').value = r.nombre;
      $('lcwCuit').value = r.cuit;
      $('lcwAct').value = r.activa ? '1' : '0';
      $('lcwSrv').value = r.servidor;
      $('lcwBase').value = r.base;
      $('eArcaModo').value = a.modo || 'H';
      setEdit(false);
    });

    function leer(input, cb) {
      var f = input.files && input.files[0];
      input.value = '';
      if (!f) return;
      if (f.size > 50000) { say('Archivo demasiado grande.'); return; }
      var rd = new FileReader();
      rd.onload = function () {
        var bytes = new Uint8Array(rd.result), bin = '';
        for (var i = 0; i < bytes.length; i++) bin += String.fromCharCode(bytes[i]);
        cb(btoa(bin), f.name);
      };
      rd.readAsArrayBuffer(f);
    }
    $('btnArcaElegir').addEventListener('click', function () { if (!this.disabled) $('eArcaFile').click(); });
    $('eArcaFile').addEventListener('change', function () {
      leer(this, function (b64, nom) {
        arcaPend = { accion: 'set', tipo: 'pfx', data: b64, nombre: nom };
        $('eArcaClave').value = '';
        setEdit(true);
        $('eArcaClave').focus();
      });
    });
    $('btnArcaCrt').addEventListener('click', function () { if (!this.disabled) $('eArcaCrtFile').click(); });
    $('eArcaCrtFile').addEventListener('change', function () {
      leer(this, function (b64, nom) {
        arcaPend = { accion: 'set', tipo: 'crt', crt: b64, nombre: nom, key: '', keyNom: '' };
        $('eArcaClave').value = '';
        setEdit(true);
      });
    });
    $('btnArcaKey').addEventListener('click', function () { if (!this.disabled) $('eArcaKeyFile').click(); });
    $('eArcaKeyFile').addEventListener('change', function () {
      leer(this, function (b64, nom) {
        arcaPend.key = b64; arcaPend.keyNom = nom; pintarArcaEstado();
      });
    });
    $('btnArcaQuitar').addEventListener('click', function () {
      if (this.disabled) return;
      arcaPend = { accion: 'quitar' };
      $('eArcaClave').value = '';
      pintarArcaEstado();
    });

    $('btnGrabar').addEventListener('click', function () {
      if (this.disabled) return;
      if (arcaPend.accion === 'set' && arcaPend.tipo === 'crt' && !arcaPend.key) {
        say('Falta el .key'); return;
      }
      var btn = this; btn.disabled = true;
      var jobs = [];
      jobs.push(fetch(url('grabar_empresa'), {
        method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ id: r.id, values: {
          nombre: $('lcwNom').value, cuit: $('lcwCuit').value,
          servidor: $('lcwSrv').value, base: $('lcwBase').value,
          activa: $('lcwAct').value === '1'
        }})
      }).then(function (x) { return x.json(); }));
      if (arcaPend.accion !== 'keep') {
        var crt = arcaPend.tipo === 'crt';
        jobs.push(fetch(url('grabar_cert'), {
          method: 'POST', credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ id: r.id, values: {
            eArcaModo: $('eArcaModo').value, eArcaAccion: arcaPend.accion,
            eArcaPfx: crt ? '' : (arcaPend.data || ''),
            eArcaCrt: crt ? arcaPend.crt : '', eArcaKey: crt ? arcaPend.key : '',
            eArcaClave: $('eArcaClave').value
          }})
        }).then(function (x) { return x.json(); }));
      } else if ($('eArcaModo').value !== (a.modo || 'H')) {
        jobs.push(fetch(url('grabar_cert'), {
          method: 'POST', credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ id: r.id, values: {
            eArcaModo: $('eArcaModo').value, eArcaAccion: 'keep'
          }})
        }).then(function (x) { return x.json(); }));
      }
      Promise.all(jobs).then(function (ds) {
        for (var i = 0; i < ds.length; i++) {
          if (!ds[i].ok) throw new Error(ds[i].error || 'Error al grabar');
        }
        var last = ds[ds.length - 1];
        var row = last.row || ds[0].row;
        rows = rows.map(function (x) { return x.id === row.id ? row : x; });
        say('Grabado.');
        pintarDetalle(row);
      }).catch(function (e) {
        say(e.message || 'No se pudo grabar');
        btn.disabled = false;
      });
    });

    function llamar(btn, ajax, txt, render) {
      var out = $('eArcaOut'), label = btn.textContent;
      btn.textContent = txt; out.hidden = false;
      out.innerHTML = '<p class="abm-hint">Conectando con ARCA…</p>';
      fetch(url(ajax), {
        method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ id: r.id })
      }).then(function (x) { return x.json(); })
        .then(function (d) { out.innerHTML = d.ok ? render(d.r) : '<p class="arca-bad">' + esc(d.error || 'Error') + '</p>'; })
        .catch(function () { out.innerHTML = '<p class="arca-bad">No se pudo conectar.</p>'; })
        .then(function () { btn.textContent = label; });
    }
    function okS(v) { return '<span class="' + (v === 'OK' ? 'arca-ok' : 'arca-bad') + '">' + esc(v || '?') + '</span>'; }
    $('btnArcaProbar').addEventListener('click', function () {
      if (this.disabled) return;
      llamar(this, 'probar', 'Probando…', function (rr) {
        var s = rr.servidores || {};
        return '<p><strong>Conexión correcta</strong> · ' + (rr.modo === 'P' ? 'Producción' : 'Homologación')
          + ' · CUIT ' + esc(rr.cuit) + ' · hasta ' + esc(rr.accesoHasta) + '</p>'
          + '<p class="abm-hint">App ' + okS(s.app) + ' · DB ' + okS(s.db) + ' · Auth ' + okS(s.auth) + '</p>';
      });
    });
    $('btnArcaPadron').addEventListener('click', function () {
      if (this.disabled) return;
      llamar(this, 'padron', 'Consultando…', function (rr) {
        var p = rr.padron || {};
        if (!p.encontrado) return '<p class="arca-bad">Sin datos de padrón.</p>';
        return '<p><strong>' + esc(p.razon) + '</strong> · ' + esc(p.estado) + '</p>'
          + '<p class="abm-hint">' + esc(p.condicion && p.condicion.nom) + ' · ' + esc(p.domicilio) + '</p>';
      });
    });
    $('btnArcaEstado').addEventListener('click', function () {
      var btn = this; btn.disabled = true;
      fetch(url('arca_refresh'), {
        method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ id: r.id })
      }).then(function (x) { return x.json(); })
        .then(function (d) {
          if (!d.ok) throw new Error(d.error || 'Error');
          rows = rows.map(function (x) { return x.id === d.row.id ? d.row : x; });
          $('lcwChips').innerHTML = chip(d.arca.wsfe) + chip(d.arca.padron) + chip(d.arca.cert);
          say('Estados ARCA actualizados.');
        })
        .catch(function (e) { say(e.message); })
        .then(function () { btn.disabled = false; });
    });
    var btnSync = $('btnSyncDisco');
    if (btnSync) {
      btnSync.addEventListener('click', function () {
        var clave = window.prompt('Clave del .pfx en disco (' + (d.pfx || '') + '):', '');
        if (clave === null) return;
        var btn = this; btn.disabled = true;
        fetch(url('sync_disco'), {
          method: 'POST', credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ id: r.id, clave: clave })
        }).then(function (x) { return x.json(); })
          .then(function (d2) {
            if (!d2.ok) throw new Error(d2.error || 'Error');
            rows = rows.map(function (x) { return x.id === d2.row.id ? d2.row : x; });
            say(d2.msg || 'Sincronizado.');
            pintarDetalle(d2.row);
          })
          .catch(function (e) { say(e.message); btn.disabled = false; });
      });
    }

    setEdit(false);
    history.replaceState(null, '', 'dashboardLitoral.php?menu=config&item=clientes-litoral-web&id=' + r.id);
  }

  function cargar(force) {
    $('lcwRefresh').disabled = true;
    $('lcwRes').className = 'diag-res';
    $('lcwRes').textContent = force ? 'Consultando ARCA…' : 'Cargando clientes…';
    fetch(url('list', force ? 'force=1' : ''), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d.ok) throw new Error(d.error || 'Error');
        rows = d.rows || [];
        if (sel) {
          var r = rows.filter(function (x) { return String(x.id) === String(sel); })[0];
          if (r) pintarDetalle(r); else pintarListado();
        } else pintarListado();
      })
      .catch(function (e) {
        $('lcwRes').className = 'diag-res is-err';
        $('lcwRes').textContent = e.message;
        $('lcwList').innerHTML = '<div class="dash-empty"><strong>Error</strong><span>' + esc(e.message) + '</span></div>';
      })
      .then(function () { $('lcwRefresh').disabled = false; });
  }

  $('lcwRefresh').addEventListener('click', function () { cargar(true); });
  $('lcwVolver').addEventListener('click', function () {
    sel = '';
    history.replaceState(null, '', 'dashboardLitoral.php?menu=config&item=clientes-litoral-web');
    pintarListado();
  });
  cargar(false);
})();
</script>
JS;
}
