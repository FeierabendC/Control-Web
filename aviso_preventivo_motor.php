<?php
/**
 * Aviso preventivo — equipos con histórico en ST.
 * Arranque: operación "CAMBIO DE BATERIAS UPS" (OperacionID 6).
 * Naranja 1–2 años, rojo 2–3 años. Menos de 1 año no se lista.
 */
if (!defined('AVISO_PREVENTIVO_MOTOR')) {
    define('AVISO_PREVENTIVO_MOTOR', 1);
}

require_once __DIR__ . '/control_ordenes_motor.php';

/** 6 = código viejo; S453 = CAMBIO DE BATERIAS UPS en artículos (desde ~2024). */
const AVP_OPERACIONES_UPS = ['6', 'S453'];
const AVP_ANIOS_MIN = 1;
const AVP_ANIOS_MAX = 3;

function avp_pdo_st(): PDO
{
    $dsn = 'sqlsrv:Server=serversql;Database=SERVICIOTECNICO;TrustServerCertificate=yes;LoginTimeout=12';
    $pdo = new PDO($dsn, 'sa', '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->setAttribute(PDO::SQLSRV_ATTR_QUERY_TIMEOUT, 60);
    return $pdo;
}

function avp_txt($v): string
{
    $s = trim((string)($v ?? ''));
    if ($s !== '' && !mb_check_encoding($s, 'UTF-8')) {
        $s = mb_convert_encoding($s, 'UTF-8', 'Windows-1252');
    }
    return $s;
}

function avp_pad_cli($c): string
{
    $d = preg_replace('/\D+/', '', (string)$c);
    return str_pad(ltrim($d, '0') ?: '0', 6, '0', STR_PAD_LEFT);
}

function avp_fecha_larga(DateTimeInterface $f): string
{
    $dias = [
        'Sunday' => 'domingo', 'Monday' => 'lunes', 'Tuesday' => 'martes',
        'Wednesday' => 'miércoles', 'Thursday' => 'jueves', 'Friday' => 'viernes',
        'Saturday' => 'sábado',
    ];
    $meses = control_ordenes_meses_nom();
    $d = $dias[$f->format('l')] ?? $f->format('l');
    $m = $meses[(int)$f->format('n')] ?? $f->format('F');
    return $d . ' ' . (int)$f->format('j') . ' de ' . $m . ' ' . $f->format('Y');
}

function avp_hace(DateTimeInterface $ult, DateTimeInterface $hoy): string
{
    $diff = $ult->diff($hoy);
    $y = (int)$diff->y;
    $m = (int)$diff->m;
    if ($y <= 0) {
        return $m <= 1 ? 'hace ' . max(1, $m) . ' mes' : 'hace ' . $m . ' meses';
    }
    $anios = $y === 1 ? '1 año' : $y . ' años';
    if ($m <= 0) {
        return 'hace ' . $anios;
    }
    $meses = $m === 1 ? '1 mes' : $m . ' meses';
    return 'hace ' . $anios . ' y ' . $meses;
}

/** naranja = 1–2 años, rojo = 2–3 años; null = no listar. */
function avp_nivel(DateTimeInterface $ult, DateTimeInterface $hoy): ?string
{
    $d = $ult->diff($hoy);
    if ($d->invert) {
        return null;
    }
    $meses = ((int)$d->y * 12) + (int)$d->m;
    if ($meses < 12) {
        return null;
    }
    if ($meses < 24) {
        return 'naranja';
    }
    if ($meses < 36) {
        return 'rojo';
    }
    return null;
}

const AVP_AVISADOS_ARCH = 'C:\\wamp64\\menu_cfg\\aviso_preventivo_avisados.json';

function avp_clave(string $cli, $cpId, string $serie): string
{
    return avp_pad_cli($cli) . '|' . (int)$cpId . '|' . avp_txt($serie);
}

function avp_avisados_leer(): array
{
    if (!is_file(AVP_AVISADOS_ARCH)) {
        return [];
    }
    $j = json_decode((string)file_get_contents(AVP_AVISADOS_ARCH), true);
    return is_array($j) ? $j : [];
}

function avp_avisados_grabar(array $mapa): void
{
    $dir = dirname(AVP_AVISADOS_ARCH);
    if (!is_dir($dir) && !mkdir($dir, 0775, true)) {
        throw new RuntimeException('No se pudo crear la carpeta de avisos.');
    }
    $tmp = AVP_AVISADOS_ARCH . '.tmp';
    $json = json_encode($mapa, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    if (file_put_contents($tmp, $json, LOCK_EX) === false || !rename($tmp, AVP_AVISADOS_ARCH)) {
        throw new RuntimeException('No se pudo grabar el aviso.');
    }
}

function avp_avisados_marcar(string $id, bool $avisado, string $usuario, array $extra = []): array
{
    $id = trim($id);
    if ($id === '' || substr_count($id, '|') < 2) {
        throw new InvalidArgumentException('Equipo inválido.');
    }
    $mapa = avp_avisados_leer();
    if ($avisado) {
        $mapa[$id] = [
            'por' => $usuario,
            'el' => date('Y-m-d H:i:s'),
            'cli' => $extra['cli'] ?? '',
            'nro' => (int)($extra['nro'] ?? 0),
            'razon' => $extra['razon'] ?? '',
        ];
    } else {
        unset($mapa[$id]);
    }
    avp_avisados_grabar($mapa);
    return $mapa;
}

function avp_mensaje(array $it): string
{
    $eq = avp_txt($it['equipo'] ?? '') !== '' ? ' del UPS ' . $it['equipo'] : ' del UPS';
    $ser = avp_txt($it['serie'] ?? '') !== '' ? ' (serie ' . $it['serie'] . ')' : '';
    $cuando = avp_txt($it['fecha_txt'] ?? '') !== '' ? 'En ' . $it['fecha_txt'] : 'Hace más de 2 años';
    return "Hola, le escribimos de Barrios Computación.\n\n"
        . $cuando . " le cambiamos las baterías" . $eq . $ser . ". "
        . "Ya pasaron más de 2 años y conviene revisarlas o reemplazarlas para evitar que no respalde ante un corte.\n\n"
        . "Quedamos a disposición.";
}

/**
 * @param string[] $codigos
 * @return array<string,array{razon:string,tel:string,contacto:string}>
 */
function avp_clientes_ficha(PDO $sb, array $codigos): array
{
    $pads = [];
    foreach ($codigos as $c) {
        if (avp_txt($c) !== '') {
            $pads[avp_pad_cli($c)] = true;
        }
    }
    if (!$pads) {
        return [];
    }
    $out = [];
    $expr = "RIGHT('000000' + LTRIM(RTRIM(cli_Cod)), 6)";
    foreach (array_chunk(array_keys($pads), 400) as $chunk) {
        $ph = implode(',', array_fill(0, count($chunk), '?'));
        $st = $sb->prepare("
            SELECT {$expr} AS cli,
                   RTRIM(ISNULL(cli_RazSoc,'')) AS razon,
                   RTRIM(ISNULL(cli_Tel,'')) AS tel,
                   RTRIM(ISNULL(cli_Contacto,'')) AS contacto
            FROM Clientes WHERE {$expr} IN ($ph)
        ");
        $st->execute($chunk);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(string)$r['cli']] = [
                'razon' => avp_txt($r['razon']),
                'tel' => avp_txt($r['tel']),
                'contacto' => avp_txt($r['contacto']),
            ];
        }
    }
    return $out;
}

function avp_payload(): array
{
    $hoy = new DateTimeImmutable('today');
    $st = avp_pdo_st();
    $ops = AVP_OPERACIONES_UPS;
    $phOps = implode(',', array_fill(0, count($ops), '?'));
    $sql = "
        WITH jobs AS (
            SELECT DISTINCT NroOrden
            FROM OrdenManoObra
            WHERE RTRIM(OperacionID) IN ($phOps)
        ),
        base AS (
            SELECT
                o.NroOrden,
                o.FechaIngreso,
                o.FechaSalida,
                RTRIM(ISNULL(o.cli_Cod,'')) AS cli,
                o.ClienteProductoID AS cp_id,
                RTRIM(ISNULL(o.NroSerie,'')) AS serie,
                RTRIM(ISNULL(o.Contacto,'')) AS contacto,
                RTRIM(ISNULL(o.Telefono,'')) AS telefono,
                o.EstadoTrabajoID AS estado,
                RTRIM(ISNULL(ma.Descripcion,'')) AS marca,
                RTRIM(ISNULL(md.Descripcion,'')) AS modelo,
                ROW_NUMBER() OVER (
                    PARTITION BY RTRIM(ISNULL(o.cli_Cod,'')), ISNULL(o.ClienteProductoID, 0), RTRIM(ISNULL(o.NroSerie,''))
                    ORDER BY o.FechaIngreso DESC, o.NroOrden DESC
                ) AS rn
            FROM jobs j
            JOIN Orden o ON o.NroOrden = j.NroOrden
            LEFT JOIN ClienteProducto cp ON cp.ClienteProductoID = o.ClienteProductoID
            LEFT JOIN Producto p ON p.ProductoID = cp.ProductoID
            LEFT JOIN Marca ma ON ma.MarcaID = p.MarcaID
            LEFT JOIN Modelo md ON md.ModeloID = p.ModeloID
        )
        SELECT *
        FROM base
        WHERE rn = 1
          AND FechaIngreso >= DATEADD(year, -" . (int)AVP_ANIOS_MAX . ", CAST(GETDATE() AS date))
          AND FechaIngreso < DATEADD(year, -" . (int)AVP_ANIOS_MIN . ", CAST(GETDATE() AS date))
        ORDER BY FechaIngreso ASC, NroOrden ASC
    ";
    $q = $st->prepare($sql);
    $q->execute($ops);
    $rows = $q->fetchAll(PDO::FETCH_ASSOC) ?: [];

    $codigos = [];
    foreach ($rows as $r) {
        $codigos[] = avp_txt($r['cli']);
    }
    $fichas = avp_clientes_ficha(control_ordenes_pdo(), $codigos);
    $avisados = avp_avisados_leer();

    $items = [];
    $nAvi = 0;
    $nNar = 0;
    $nRoj = 0;
    foreach ($rows as $r) {
        $ing = $r['FechaIngreso'] ? new DateTimeImmutable((string)$r['FechaIngreso']) : null;
        if (!$ing) {
            continue;
        }
        $nivel = avp_nivel($ing, $hoy);
        if ($nivel === null) {
            continue;
        }
        $cli = avp_pad_cli($r['cli']);
        $ficha = $fichas[$cli] ?? ['razon' => '', 'tel' => '', 'contacto' => ''];
        $sal = $r['FechaSalida'] ? new DateTimeImmutable((string)$r['FechaSalida']) : null;
        $marca = avp_txt($r['marca']);
        $modelo = avp_txt($r['modelo']);
        $equipo = trim($marca . ' ' . $modelo);
        $id = avp_clave($cli, $r['cp_id'], avp_txt($r['serie']));
        $avi = $avisados[$id] ?? null;
        if ($avi) {
            $nAvi++;
        }
        if ($nivel === 'naranja') {
            $nNar++;
        } else {
            $nRoj++;
        }
        $tel = avp_txt($r['telefono']) !== '' ? avp_txt($r['telefono']) : $ficha['tel'];
        $contacto = avp_txt($r['contacto']) !== '' ? avp_txt($r['contacto']) : $ficha['contacto'];
        $it = [
            'id' => $id,
            'cli' => $cli,
            'razon' => $ficha['razon'],
            'nro' => (int)$r['NroOrden'],
            'fecha' => $ing->format('Y-m-d'),
            'fecha_txt' => $ing->format('d/m/Y'),
            'salida' => $sal ? $sal->format('d/m/Y') : '',
            'hace' => avp_hace($ing, $hoy),
            'nivel' => $nivel,
            'serie' => avp_txt($r['serie']),
            'equipo' => $equipo,
            'marca' => $marca,
            'modelo' => $modelo,
            'contacto' => $contacto,
            'telefono' => $tel,
            'tipo' => 'Cambio de baterías UPS',
            'avisado' => (bool)$avi,
            'avisado_por' => $avi['por'] ?? '',
            'avisado_el' => $avi['el'] ?? '',
        ];
        $it['mensaje'] = avp_mensaje($it);
        $items[] = $it;
    }

    return [
        'ok' => true,
        'hoy' => $hoy->format('Y-m-d'),
        'hoy_txt' => avp_fecha_larga($hoy),
        'tipo' => 'Cambio de baterías UPS',
        'total' => count($items),
        'pendientes' => count($items) - $nAvi,
        'avisados' => $nAvi,
        'naranja' => $nNar,
        'rojo' => $nRoj,
        'items' => $items,
        'generated_at' => date('Y-m-d H:i:s'),
    ];
}
