<?php
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    http_response_code(403);
    exit('Acceso denegado');
}

/** Base central: empresa por CUIT → base SQL; roles habilitados en web_usuario; la clave se valida en UsuCab. */
function litoral_web_ensure(PDO $c)
{
    $c->exec("IF OBJECT_ID('web_empresa', 'U') IS NULL CREATE TABLE web_empresa (
        id int IDENTITY(1,1) NOT NULL PRIMARY KEY,
        nombre varchar(80) NOT NULL,
        servidor varchar(100) NOT NULL DEFAULT '',
        base varchar(100) NOT NULL,
        activa bit NOT NULL DEFAULT 1,
        alta datetime NOT NULL DEFAULT GETDATE())");
    $c->exec("IF OBJECT_ID('web_usuario', 'U') IS NULL CREATE TABLE web_usuario (
        usuario varchar(40) NOT NULL PRIMARY KEY,
        empresa_id int NOT NULL REFERENCES web_empresa(id),
        usu_nombre varchar(40) NOT NULL,
        activo bit NOT NULL DEFAULT 1,
        ultimo_ingreso datetime NULL)");
    try {
        $c->exec("IF COL_LENGTH('web_empresa', 'cuit') IS NULL ALTER TABLE web_empresa ADD cuit varchar(11) NULL");
    } catch (Throwable $e) {
        // sin columna cuit en bases viejas: el login por CUIT fallará hasta migrar
    }
}

/** Solo dígitos, 11 caracteres (CUIT argentino). */
function litoral_web_norm_cuit($cuit)
{
    $d = preg_replace('/\D+/', '', (string)$cuit);
    return strlen($d) === 11 ? $d : '';
}

/** Etiqueta de rol para la pantalla de login. */
function litoral_web_rol_label($usuNombre)
{
    $u = strtolower(trim((string)$usuNombre));
    if ($u === 'admin' || $u === 'administrador') {
        return 'Administración';
    }
    if ($u === 'ventas' || $u === 'vendedor') {
        return 'Ventas';
    }
    return trim((string)$usuNombre);
}

/**
 * Lookup por CUIT: razón social + roles habilitados en la central.
 * @return array{ok:bool,cuit?:string,empresa_id?:int,razon?:string,roles?:list<array{usuario:string,usu_nombre:string,label:string}>,error?:string}
 */
function litoral_web_lookup_cuit($cuit)
{
    $cuit = litoral_web_norm_cuit($cuit);
    if ($cuit === '') {
        return ['ok' => false, 'error' => 'CUIT inválido (11 dígitos).'];
    }
    $c = litoral_central_db();
    if (!$c) {
        return ['ok' => false, 'error' => 'No hay conexión a la base central.'];
    }
    litoral_web_ensure($c);
    try {
        $st = $c->prepare('SELECT TOP 1 id, RTRIM(nombre) AS nombre, RTRIM(ISNULL(cuit,\'\')) AS cuit
            FROM web_empresa WHERE RTRIM(ISNULL(cuit,\'\')) = ? AND activa = 1');
        $st->execute([$cuit]);
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => 'La central aún no tiene columna CUIT. Corré el alta de empresa.'];
    }
    $e = $st->fetch();
    if (!$e) {
        return ['ok' => false, 'error' => 'No hay empresa habilitada para ese CUIT.'];
    }
    $st = $c->prepare('SELECT RTRIM(usuario) AS usuario, RTRIM(usu_nombre) AS usu_nombre
        FROM web_usuario WHERE empresa_id = ? AND activo = 1 ORDER BY usu_nombre');
    $st->execute([(int)$e['id']]);
    $roles = [];
    foreach ($st->fetchAll() as $r) {
        $roles[] = [
            'usuario' => (string)$r['usuario'],
            'usu_nombre' => (string)$r['usu_nombre'],
            'label' => litoral_web_rol_label($r['usu_nombre']),
        ];
    }
    if (!$roles) {
        return ['ok' => false, 'error' => 'La empresa no tiene roles habilitados (admin/ventas).'];
    }
    return [
        'ok' => true,
        'cuit' => $cuit,
        'empresa_id' => (int)$e['id'],
        'razon' => (string)$e['nombre'],
        'roles' => $roles,
    ];
}

/** Login web: CUIT + usuario interno de web_usuario (o usu_nombre) + clave de UsuCab. */
function litoral_web_login_cuit($cuit, $rolUsuario, $pass)
{
    $look = litoral_web_lookup_cuit($cuit);
    if (empty($look['ok'])) {
        return false;
    }
    $rolUsuario = trim((string)$rolUsuario);
    $pick = null;
    foreach ($look['roles'] as $r) {
        if ($r['usuario'] === $rolUsuario || strcasecmp($r['usu_nombre'], $rolUsuario) === 0) {
            $pick = $r;
            break;
        }
    }
    if (!$pick) {
        return false;
    }
    return litoral_web_login($pick['usuario'], $pass);
}

function litoral_web_login($user, $pass)
{
    $user = trim((string)$user);
    $c = litoral_central_db();
    if (!$c || $user === '') {
        return false;
    }
    litoral_web_ensure($c);
    $st = $c->prepare('SELECT TOP 1 e.id, RTRIM(e.nombre) AS nombre, RTRIM(e.servidor) AS servidor, RTRIM(e.base) AS base, RTRIM(u.usu_nombre) AS usu, RTRIM(u.usuario) AS login
        FROM web_usuario u JOIN web_empresa e ON e.id = u.empresa_id
        WHERE u.usuario = ? AND u.activo = 1 AND e.activa = 1');
    $st->execute([$user]);
    $r = $st->fetch();
    if (!$r) {
        return false;
    }
    $_SESSION['litoral_web'] = ['id' => (int)$r['id'], 'nombre' => (string)$r['nombre'], 'server' => (string)$r['servidor'], 'base' => (string)$r['base']];
    // Forzar reconexión a la base de la empresa (el PDO estático pudo quedar de otro intento).
    if (function_exists('litoral_db_reset')) {
        litoral_db_reset();
    }
    if (!litoral_try_login($r['usu'], $pass)) {
        unset($_SESSION['litoral_web']);
        return false;
    }
    $c->prepare('UPDATE web_usuario SET ultimo_ingreso = GETDATE() WHERE usuario = ?')->execute([$r['login']]);
    return true;
}
