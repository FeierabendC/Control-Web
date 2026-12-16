<?php
/**
 * Tareas pendientes (tarjetas): almacenamiento en SQLite fuera de www.
 * No toca SBDABSRL ni ninguna base de Bejerman.
 */
date_default_timezone_set('America/Argentina/Buenos_Aires');

/** A quién se le puede asignar una tarea: código de login (ContraUsuarios) => nombre visible. */
function tp_personas(): array
{
    return ['BETO' => 'Beto', 'PAO' => 'Pao', 'CESAR' => 'Cesar'];
}

/** Estados posibles, en el orden del flujo. */
function tp_estados(): array
{
    return ['pendiente' => 'Pendiente', 'en_curso' => 'En curso', 'hecha' => 'Listo'];
}

function tp_db_archivo(): string
{
    if (defined('TP_DB_FILE')) {
        return (string)TP_DB_FILE;
    }
    return dirname(__DIR__) . '/menu_cfg/tareas_pendientes.sqlite';
}

function tp_db(): PDO
{
    static $db = null;
    if ($db !== null) {
        return $db;
    }
    $arch = tp_db_archivo();
    if (!is_dir(dirname($arch)) && !mkdir(dirname($arch), 0775, true)) {
        throw new RuntimeException('No se pudo crear la carpeta de datos de tareas.');
    }
    $db = new PDO('sqlite:' . $arch, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $db->exec('PRAGMA busy_timeout = 5000');
    $db->exec('PRAGMA journal_mode = WAL');
    $db->exec("
        CREATE TABLE IF NOT EXISTS tareas (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            titulo TEXT NOT NULL,
            detalle TEXT NOT NULL DEFAULT '',
            asignado TEXT NOT NULL,
            estado TEXT NOT NULL DEFAULT 'pendiente',
            orden INTEGER NOT NULL DEFAULT 1,
            fecha TEXT NOT NULL,
            creado_por TEXT NOT NULL DEFAULT '',
            creado_en TEXT NOT NULL,
            actualizado_por TEXT NOT NULL DEFAULT '',
            actualizado_en TEXT NOT NULL,
            hecha_en TEXT NULL,
            borrada INTEGER NOT NULL DEFAULT 0
        )
    ");
    // Horario opcional (HH:MM), cargado a mano. Se agrega a bases creadas antes de existir la columna.
    $cols = array_column($db->query('PRAGMA table_info(tareas)')->fetchAll(), 'name');
    if (!in_array('hora', $cols, true)) {
        $db->exec("ALTER TABLE tareas ADD COLUMN hora TEXT NOT NULL DEFAULT ''");
    }
    $db->exec('CREATE INDEX IF NOT EXISTS ix_tareas_fecha ON tareas (fecha, borrada)');
    $db->exec("
        CREATE TABLE IF NOT EXISTS tareas_historial (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tarea_id INTEGER NOT NULL,
            cuando TEXT NOT NULL,
            usuario TEXT NOT NULL DEFAULT '',
            accion TEXT NOT NULL,
            detalle TEXT NOT NULL DEFAULT ''
        )
    ");
    $db->exec('CREATE INDEX IF NOT EXISTS ix_tareas_hist ON tareas_historial (tarea_id)');
    return $db;
}

function tp_ahora(): string
{
    return date('Y-m-d H:i:s');
}

function tp_fecha_valida(string $f): bool
{
    $d = DateTime::createFromFormat('Y-m-d', $f);
    return $d && $d->format('Y-m-d') === $f;
}

function tp_len(string $s): int
{
    return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s);
}

function tp_hist(int $tareaId, string $usuario, string $accion, string $detalle = ''): void
{
    tp_db()->prepare('INSERT INTO tareas_historial (tarea_id, cuando, usuario, accion, detalle) VALUES (?,?,?,?,?)')
        ->execute([$tareaId, tp_ahora(), $usuario, $accion, $detalle]);
}

/** Próximo número de orden libre para esa persona ese día. */
function tp_siguiente_orden(string $asignado, string $fecha): int
{
    $st = tp_db()->prepare('SELECT COALESCE(MAX(orden), 0) + 1 FROM tareas WHERE asignado = ? AND fecha = ? AND borrada = 0');
    $st->execute([$asignado, $fecha]);
    return (int)$st->fetchColumn();
}

/**
 * Normaliza y valida los datos que llegan del formulario.
 * @throws InvalidArgumentException con mensaje apto para mostrar.
 */
function tp_validar(array $in): array
{
    $asignado = strtoupper(trim((string)($in['asignado'] ?? '')));
    if (!isset(tp_personas()[$asignado])) {
        throw new InvalidArgumentException('Elegí a quién se le asigna la tarea.');
    }
    $titulo = trim(preg_replace('/\s+/u', ' ', (string)($in['titulo'] ?? '')));
    if ($titulo === '') {
        throw new InvalidArgumentException('Escribí un título para la tarea.');
    }
    if (tp_len($titulo) > 120) {
        throw new InvalidArgumentException('El título es muy largo (máximo 120 caracteres).');
    }
    $detalle = trim(str_replace("\r\n", "\n", (string)($in['detalle'] ?? '')));
    if (tp_len($detalle) > 4000) {
        throw new InvalidArgumentException('El detalle es muy largo (máximo 4000 caracteres).');
    }
    $fecha = trim((string)($in['fecha'] ?? ''));
    if ($fecha === '') {
        $fecha = date('Y-m-d');
    }
    if (!tp_fecha_valida($fecha)) {
        throw new InvalidArgumentException('La fecha no es válida.');
    }
    $estado = (string)($in['estado'] ?? 'pendiente');
    if (!isset(tp_estados()[$estado])) {
        throw new InvalidArgumentException('El estado no es válido.');
    }
    $hora = trim((string)($in['hora'] ?? ''));
    if ($hora !== '' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $hora)) {
        throw new InvalidArgumentException('El horario tiene que ser una hora válida (HH:MM).');
    }
    $ordenTxt = trim((string)($in['orden'] ?? ''));
    $orden = 0;
    if ($ordenTxt !== '') {
        if (!ctype_digit($ordenTxt) || (int)$ordenTxt < 1 || (int)$ordenTxt > 9999) {
            throw new InvalidArgumentException('El orden tiene que ser un número entre 1 y 9999.');
        }
        $orden = (int)$ordenTxt;
    }
    return compact('asignado', 'titulo', 'detalle', 'fecha', 'hora', 'estado', 'orden');
}

function tp_fila(array $r, string $fechaBase = ''): array
{
    $per = tp_personas();
    $est = tp_estados();
    $f = (string)$r['fecha'];
    return [
        'id' => (int)$r['id'],
        'titulo' => (string)$r['titulo'],
        'detalle' => (string)$r['detalle'],
        'asignado' => (string)$r['asignado'],
        'asignado_nombre' => $per[$r['asignado']] ?? (string)$r['asignado'],
        'estado' => (string)$r['estado'],
        'estado_nombre' => $est[$r['estado']] ?? (string)$r['estado'],
        'orden' => (int)$r['orden'],
        'fecha' => $f,
        'fecha_txt' => date('d/m/Y', strtotime($f)),
        'hora' => (string)($r['hora'] ?? ''),
        'arrastrada' => $fechaBase !== '' && $f < $fechaBase,
        'creado_por' => (string)$r['creado_por'],
        'creado_en' => (string)$r['creado_en'],
        'actualizado_por' => (string)$r['actualizado_por'],
        'actualizado_en' => (string)$r['actualizado_en'],
        'hecha_en' => $r['hecha_en'] !== null ? (string)$r['hecha_en'] : null,
    ];
}

/**
 * Tareas de un día; con $arrastre suma las no terminadas de días anteriores.
 * Orden: sin terminar primero, después por orden y número.
 * @return array<int,array>
 */
function tp_listar(string $fecha, bool $arrastre = false): array
{
    $sql = 'SELECT * FROM tareas WHERE borrada = 0 AND (fecha = :f' . ($arrastre ? " OR (fecha < :f AND estado <> 'hecha')" : '') . ')
            ORDER BY CASE estado WHEN \'hecha\' THEN 1 ELSE 0 END, fecha, orden, id';
    $st = tp_db()->prepare($sql);
    $st->execute([':f' => $fecha]);
    return array_map(fn($r) => tp_fila($r, $fecha), $st->fetchAll());
}

function tp_obtener(int $id): ?array
{
    $st = tp_db()->prepare('SELECT * FROM tareas WHERE id = ? AND borrada = 0');
    $st->execute([$id]);
    $r = $st->fetch();
    return $r ?: null;
}

function tp_crear(array $in, string $usuario): int
{
    $d = tp_validar($in);
    if ($d['orden'] === 0) {
        $d['orden'] = tp_siguiente_orden($d['asignado'], $d['fecha']);
    }
    $ahora = tp_ahora();
    $db = tp_db();
    $db->prepare('INSERT INTO tareas (titulo, detalle, asignado, estado, orden, fecha, hora, creado_por, creado_en, actualizado_por, actualizado_en, hecha_en)
                  VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$d['titulo'], $d['detalle'], $d['asignado'], $d['estado'], $d['orden'], $d['fecha'], $d['hora'],
            $usuario, $ahora, $usuario, $ahora, $d['estado'] === 'hecha' ? $ahora : null]);
    $id = (int)$db->lastInsertId();
    tp_hist($id, $usuario, 'creada', 'Para ' . tp_personas()[$d['asignado']] . ', día ' . date('d/m/Y', strtotime($d['fecha'])) . ($d['hora'] !== '' ? ' ' . $d['hora'] : ''));
    return $id;
}

function tp_actualizar(int $id, array $in, string $usuario): void
{
    $antes = tp_obtener($id);
    if (!$antes) {
        throw new InvalidArgumentException('La tarea ya no existe.');
    }
    $d = tp_validar($in);
    if ($d['orden'] === 0) {
        $d['orden'] = ($d['asignado'] === $antes['asignado'] && $d['fecha'] === $antes['fecha'])
            ? (int)$antes['orden']
            : tp_siguiente_orden($d['asignado'], $d['fecha']);
    }
    $hechaEn = $antes['hecha_en'];
    if ($d['estado'] === 'hecha' && $antes['estado'] !== 'hecha') {
        $hechaEn = tp_ahora();
    } elseif ($d['estado'] !== 'hecha') {
        $hechaEn = null;
    }
    tp_db()->prepare('UPDATE tareas SET titulo=?, detalle=?, asignado=?, estado=?, orden=?, fecha=?, hora=?, actualizado_por=?, actualizado_en=?, hecha_en=? WHERE id=?')
        ->execute([$d['titulo'], $d['detalle'], $d['asignado'], $d['estado'], $d['orden'], $d['fecha'], $d['hora'], $usuario, tp_ahora(), $hechaEn, $id]);

    $cambios = [];
    $per = tp_personas();
    $est = tp_estados();
    if ($antes['titulo'] !== $d['titulo']) {
        $cambios[] = 'título';
    }
    if ($antes['detalle'] !== $d['detalle']) {
        $cambios[] = 'detalle';
    }
    if ($antes['asignado'] !== $d['asignado']) {
        $cambios[] = 'asignada a ' . $per[$d['asignado']] . ' (era ' . ($per[$antes['asignado']] ?? $antes['asignado']) . ')';
    }
    if ($antes['estado'] !== $d['estado']) {
        $cambios[] = 'estado ' . ($est[$antes['estado']] ?? $antes['estado']) . ' → ' . $est[$d['estado']];
    }
    if ((int)$antes['orden'] !== $d['orden']) {
        $cambios[] = 'orden ' . $antes['orden'] . ' → ' . $d['orden'];
    }
    if ($antes['fecha'] !== $d['fecha']) {
        $cambios[] = 'día ' . date('d/m', strtotime($antes['fecha'])) . ' → ' . date('d/m', strtotime($d['fecha']));
    }
    if ((string)($antes['hora'] ?? '') !== $d['hora']) {
        $cambios[] = 'horario ' . (($antes['hora'] ?? '') !== '' ? $antes['hora'] : 'sin horario') . ' → ' . ($d['hora'] !== '' ? $d['hora'] : 'sin horario');
    }
    if ($cambios) {
        tp_hist($id, $usuario, 'editada', implode(' · ', $cambios));
    }
}

function tp_cambiar_estado(int $id, string $estado, string $usuario): void
{
    $est = tp_estados();
    if (!isset($est[$estado])) {
        throw new InvalidArgumentException('El estado no es válido.');
    }
    $antes = tp_obtener($id);
    if (!$antes) {
        throw new InvalidArgumentException('La tarea ya no existe.');
    }
    if ($antes['estado'] === $estado) {
        return;
    }
    $hechaEn = $estado === 'hecha' ? tp_ahora() : null;
    tp_db()->prepare('UPDATE tareas SET estado=?, hecha_en=?, actualizado_por=?, actualizado_en=? WHERE id=?')
        ->execute([$estado, $hechaEn, $usuario, tp_ahora(), $id]);
    tp_hist($id, $usuario, 'estado', ($est[$antes['estado']] ?? $antes['estado']) . ' → ' . $est[$estado]);
}

/** Borrado lógico: la tarea deja de verse pero queda en la base con su historial. */
function tp_borrar(int $id, string $usuario): void
{
    $antes = tp_obtener($id);
    if (!$antes) {
        throw new InvalidArgumentException('La tarea ya no existe.');
    }
    tp_db()->prepare('UPDATE tareas SET borrada=1, actualizado_por=?, actualizado_en=? WHERE id=?')
        ->execute([$usuario, tp_ahora(), $id]);
    tp_hist($id, $usuario, 'eliminada', $antes['titulo']);
}

/** @return array<int,array{cuando:string,usuario:string,accion:string,detalle:string}> más nuevo primero */
function tp_historial(int $id): array
{
    $st = tp_db()->prepare('SELECT cuando, usuario, accion, detalle FROM tareas_historial WHERE tarea_id = ? ORDER BY id DESC LIMIT 50');
    $st->execute([$id]);
    return $st->fetchAll();
}
