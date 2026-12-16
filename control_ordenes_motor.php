<?php
/**
 * Motor Control de órdenes ST (solo lectura).
 * Diferencia = OR en AACabFac con Pendiente='S' (entregada, aún no facturada).
 * Agrupa por Usuario de Litoral (quién generó el OR).
 * Períodos: Año 2025 o Año 2026 (no juntos) + meses del año activo.
 * Base: serversql / SBDABSRL.
 */
if (!defined('CONTROL_ORDENES_MOTOR')) {
    define('CONTROL_ORDENES_MOTOR', 1);
}

/** Año por defecto al abrir (el actual de trabajo). */
const CONTROL_ORDENES_ANIO = 2026;

/**
 * Años permitidos (uno solo a la vez en el filtro).
 * @return list<int>
 */
function control_ordenes_anios(): array
{
    return [2026, 2025];
}

function control_ordenes_anio_ok(int $anio): bool
{
    return in_array($anio, control_ordenes_anios(), true);
}

/** Clientes del local / misma empresa (no son “Clientes” externos). */
function control_ordenes_cli_local(): array
{
    return ['012442'];
}

/**
 * @return list<array{id:string,label:string}>
 */
function control_ordenes_ambitos(): array
{
    return [
        ['id' => 'todos', 'label' => 'Todos'],
        ['id' => 'clientes', 'label' => 'Clientes'],
    ];
}

function control_ordenes_normalizar_ambito(?string $ambito): string
{
    $ambito = strtolower(trim((string)$ambito));
    return $ambito === 'todos' ? 'todos' : 'clientes';
}

function control_ordenes_tec_nombre_mostrar(?string $nombre): string
{
    $n = strtoupper(trim((string)$nombre));
    if ($n === '') {
        return '';
    }
    // Alias de pantalla (no cambia maestro tecnico).
    $alias = [
        'MARIANO DI LORETTO' => 'MARIANO',
    ];
    return $alias[$n] ?? trim((string)$nombre);
}

function control_ordenes_pdo(): PDO
{
    $dsn = 'sqlsrv:Server=serversql;Database=SBDABSRL;TrustServerCertificate=yes;LoginTimeout=12';
    return new PDO($dsn, 'sa', '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
}

function control_ordenes_meses_nom(): array
{
    return [
        1 => 'enero', 2 => 'febrero', 3 => 'marzo', 4 => 'abril',
        5 => 'mayo', 6 => 'junio', 7 => 'julio', 8 => 'agosto',
        9 => 'septiembre', 10 => 'octubre', 11 => 'noviembre', 12 => 'diciembre',
    ];
}

/**
 * @return list<array{id:string,label:string,tipo:string}>
 */
function control_ordenes_periodos_disponibles(PDO $conn): array
{
    $mesesNom = control_ordenes_meses_nom();
    $hoy = new DateTimeImmutable('now');
    $anioHoy = (int)$hoy->format('Y');
    $mesHoy = (int)$hoy->format('n');
    $out = [];

    foreach (control_ordenes_anios() as $anio) {
        $out[] = [
            'id' => (string)$anio,
            'label' => 'Año ' . $anio,
            'tipo' => 'anio',
        ];
    }

    foreach (control_ordenes_anios() as $anio) {
        $st = $conn->prepare("
            SELECT DISTINCT CONVERT(varchar(7), Fecha, 120) AS ym
            FROM AACabFac
            WHERE RTRIM(Tipo) = 'OR'
              AND YEAR(Fecha) = ?
            ORDER BY ym DESC
        ");
        $st->execute([$anio]);
        $vistos = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $ym = trim((string)$r['ym']);
            if (!preg_match('/^(\d{4})-(\d{2})$/', $ym, $m) || (int)$m[1] !== $anio) {
                continue;
            }
            $mo = (int)$m[2];
            $vistos[$ym] = true;
            $out[] = [
                'id' => $ym,
                'label' => ($mesesNom[$mo] ?? $ym) . ' ' . $anio,
                'tipo' => 'mes',
            ];
        }
        // Si no hay OR en el año, igual ofrecer meses (hasta el actual si es este año)
        if (!$vistos) {
            $hastaMes = ($anio === $anioHoy) ? $mesHoy : 12;
            for ($mo = $hastaMes; $mo >= 1; $mo--) {
                $ym = sprintf('%d-%02d', $anio, $mo);
                $out[] = [
                    'id' => $ym,
                    'label' => ($mesesNom[$mo] ?? $ym) . ' ' . $anio,
                    'tipo' => 'mes',
                ];
            }
        }
    }

    return $out;
}

function control_ordenes_normalizar_periodo(?string $periodo, array $disponibles): string
{
    $periodo = trim((string)$periodo);
    $ids = array_column($disponibles, 'id');
    if ($periodo !== '' && in_array($periodo, $ids, true)) {
        return $periodo;
    }
    $ahora = (new DateTimeImmutable('now'))->format('Y-m');
    if (in_array($ahora, $ids, true)) {
        return $ahora;
    }
    $anioDef = (string)CONTROL_ORDENES_ANIO;
    if (in_array($anioDef, $ids, true)) {
        return $anioDef;
    }
    return $ids[0] ?? $anioDef;
}

/**
 * @return array{0:string,1:string} [desde Y-m-d, hasta Y-m-d exclusivo]
 */
function control_ordenes_rango(string $periodo): array
{
    if (preg_match('/^\d{4}$/', $periodo)) {
        $anio = (int)$periodo;
        if (!control_ordenes_anio_ok($anio)) {
            throw new RuntimeException('Año no permitido');
        }
        return [sprintf('%d-01-01', $anio), sprintf('%d-01-01', $anio + 1)];
    }
    if (!preg_match('/^(\d{4})-(\d{2})$/', $periodo, $m)) {
        throw new RuntimeException('Período inválido');
    }
    $anio = (int)$m[1];
    if (!control_ordenes_anio_ok($anio)) {
        throw new RuntimeException('Año no permitido (solo 2025 o 2026)');
    }
    $desde = $periodo . '-01';
    $hasta = (new DateTimeImmutable($desde))->modify('first day of next month')->format('Y-m-d');
    return [$desde, $hasta];
}

/**
 * @return array{ok:bool,mes:string,meses:list,ambito:string,ambitos:list,resumen:array,usuarios:list,generated_at:string,error?:string}
 */
function control_ordenes_payload(?string $periodo = null, ?string $ambito = null): array
{
    $conn = control_ordenes_pdo();
    $conn->setAttribute(PDO::SQLSRV_ATTR_QUERY_TIMEOUT, 90);
    $periodos = control_ordenes_periodos_disponibles($conn);
    $periodoOk = control_ordenes_normalizar_periodo($periodo, $periodos);
    $ambitoOk = control_ordenes_normalizar_ambito($ambito);
    $ambitos = control_ordenes_ambitos();
    [$desde, $hasta] = control_ordenes_rango($periodoOk);

    $excluirLocal = '';
    $params = [$desde, $hasta];
    if ($ambitoOk === 'clientes') {
        $locales = control_ordenes_cli_local();
        $ph = implode(',', array_fill(0, count($locales), '?'));
        $excluirLocal = " AND RTRIM(c.Cod_Cli) NOT IN ($ph) ";
        $params = array_merge($locales, $params);
    }

    $st = $conn->prepare("
        SELECT
            RTRIM(c.Num) AS nro,
            c.NroId AS nro_id,
            RTRIM(c.Cod_Cli) AS cli,
            RTRIM(ISNULL(cli.cli_RazSoc, '')) AS razon,
            CAST(c.Total AS decimal(18,2)) AS total,
            CONVERT(varchar(10), c.Fecha, 120) AS fecha,
            RTRIM(ISNULL(NULLIF(RTRIM(c.Usuario), ''), '(sin usuario)')) AS usuario
        FROM AACabFac c
        LEFT JOIN Clientes cli ON RTRIM(cli.cli_Cod) = RTRIM(c.Cod_Cli)
        WHERE RTRIM(c.Tipo) = 'OR'
          AND RTRIM(ISNULL(c.Pendiente, '')) = 'S'
          {$excluirLocal}
          AND c.Fecha >= ? AND c.Fecha < ?
        ORDER BY
            RTRIM(ISNULL(NULLIF(RTRIM(c.Usuario), ''), '(sin usuario)')),
            c.Fecha DESC,
            c.Num DESC
    ");
    $st->execute($params);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);

    $entregados = [];
    $tecnicos = [];
    $nros = [];
    foreach ($rows as $r) {
        $n = (int)preg_replace('/\D+/', '', (string)$r['nro']);
        if ($n > 0) {
            $nros[$n] = true;
        }
    }
    if ($nros) {
        try {
            $dsnSt = 'sqlsrv:Server=serversql;Database=SERVICIOTECNICO;TrustServerCertificate=yes;LoginTimeout=12';
            $connSt = new PDO($dsnSt, 'sa', '', [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            $ids = array_keys($nros);
            $chunkSize = 400;
            for ($i = 0, $n = count($ids); $i < $n; $i += $chunkSize) {
                $chunk = array_slice($ids, $i, $chunkSize);
                $ph = implode(',', array_fill(0, count($chunk), '?'));
                $stE = $connSt->prepare("
                    SELECT DISTINCT NroOrden
                    FROM OrdenEntrega
                    WHERE NroOrden IN ($ph)
                      AND UPPER(RTRIM(ISNULL(Entrega, ''))) = 'SI'
                ");
                $stE->execute($chunk);
                foreach ($stE->fetchAll(PDO::FETCH_ASSOC) as $er) {
                    $entregados[(int)$er['NroOrden']] = true;
                }
                $stT = $connSt->prepare("
                    SELECT
                        o.NroOrden,
                        o.tec_Cod AS tec_cod,
                        RTRIM(ISNULL(t.tec_Nombre, '')) AS tec_nombre
                    FROM Orden o
                    LEFT JOIN tecnico t ON t.tec_Cod = o.tec_Cod
                    WHERE o.NroOrden IN ($ph)
                ");
                $stT->execute($chunk);
                foreach ($stT->fetchAll(PDO::FETCH_ASSOC) as $tr) {
                    $tecnicos[(int)$tr['NroOrden']] = [
                        'tec_cod' => $tr['tec_cod'] !== null ? (int)$tr['tec_cod'] : null,
                        'tec_nombre' => control_ordenes_tec_nombre_mostrar((string)$tr['tec_nombre']),
                    ];
                }
            }
        } catch (Throwable $e) {
            // Sin bloqueo del tablero si falla ST; quedan sin marca ENTREGADO / técnico.
        }
    }

    $porUsu = [];
    $nPend = 0;
    $impPend = 0.0;
    foreach ($rows as $r) {
        $u = (string)$r['usuario'];
        if (!isset($porUsu[$u])) {
            $porUsu[$u] = [
                'usuario' => $u,
                'pendientes' => 0,
                'importe' => 0.0,
                'ordenes' => [],
            ];
        }
        $tot = (float)$r['total'];
        $nroInt = (int)preg_replace('/\D+/', '', (string)$r['nro']);
        $tec = $tecnicos[$nroInt] ?? null;
        $porUsu[$u]['pendientes']++;
        $porUsu[$u]['importe'] += $tot;
        $porUsu[$u]['ordenes'][] = [
            'nro' => (string)$r['nro'],
            'nro_id' => (int)$r['nro_id'],
            'cli' => (string)$r['cli'],
            'razon' => (string)$r['razon'],
            'total' => $tot,
            'fecha' => (string)$r['fecha'],
            'comprobante' => 'OR 0006-' . (string)$r['nro'],
            'entregado' => !empty($entregados[$nroInt]),
            'tec_cod' => $tec['tec_cod'] ?? null,
            'tec_nombre' => $tec['tec_nombre'] ?? '',
        ];
        $nPend++;
        $impPend += $tot;
    }

    $usuarios = array_values($porUsu);
    usort($usuarios, static function ($a, $b) {
        if ($a['pendientes'] !== $b['pendientes']) {
            return $b['pendientes'] <=> $a['pendientes'];
        }
        return $b['importe'] <=> $a['importe'];
    });

    $label = $periodoOk;
    foreach ($periodos as $mx) {
        if ($mx['id'] === $periodoOk) {
            $label = $mx['label'];
            break;
        }
    }

    $ambitoLabel = 'Clientes';
    foreach ($ambitos as $a) {
        if ($a['id'] === $ambitoOk) {
            $ambitoLabel = $a['label'];
            break;
        }
    }

    return [
        'ok' => true,
        'mes' => $periodoOk,
        'mes_label' => $label,
        'meses' => $periodos,
        'ambito' => $ambitoOk,
        'ambito_label' => $ambitoLabel,
        'ambitos' => $ambitos,
        'resumen' => [
            'pendientes' => $nPend,
            'importe' => round($impPend, 2),
            'usuarios' => count($usuarios),
        ],
        'usuarios' => $usuarios,
        'generated_at' => date('Y-m-d H:i:s'),
    ];
}

/**
 * @return array{usuario:string,pendientes:int,importe:float,ordenes:list,grupos?:list,es_todos?:bool,periodo:string,periodo_label:string,ambito:string,ambito_label:string}|null
 */
function control_ordenes_usuario_detalle(string $periodo, string $usuario, ?string $ambito = null): ?array
{
    $payload = control_ordenes_payload($periodo, $ambito);
    $usuario = trim($usuario);
    $base = [
        'periodo' => $payload['mes'],
        'periodo_label' => $payload['mes_label'],
        'ambito' => $payload['ambito'],
        'ambito_label' => $payload['ambito_label'],
    ];

    if (strcasecmp($usuario, 'TODOS') === 0) {
        $grupos = [];
        $ordenes = [];
        foreach ($payload['usuarios'] as $u) {
            $ords = [];
            foreach ($u['ordenes'] as $o) {
                $o['tecnico'] = (string)$u['usuario'];
                $ords[] = $o;
                $ordenes[] = $o;
            }
            $grupos[] = [
                'usuario' => (string)$u['usuario'],
                'pendientes' => (int)$u['pendientes'],
                'importe' => (float)$u['importe'],
                'ordenes' => $ords,
            ];
        }
        if (!$grupos) {
            return null;
        }
        return array_merge($base, [
            'usuario' => 'TODOS',
            'es_todos' => true,
            'pendientes' => (int)($payload['resumen']['pendientes'] ?? 0),
            'importe' => (float)($payload['resumen']['importe'] ?? 0),
            'ordenes' => $ordenes,
            'grupos' => $grupos,
        ]);
    }

    foreach ($payload['usuarios'] as $u) {
        if (strcasecmp((string)$u['usuario'], $usuario) === 0) {
            $ords = [];
            foreach ($u['ordenes'] as $o) {
                $o['tecnico'] = (string)$u['usuario'];
                $ords[] = $o;
            }
            return array_merge($base, [
                'usuario' => (string)$u['usuario'],
                'es_todos' => false,
                'pendientes' => (int)$u['pendientes'],
                'importe' => (float)$u['importe'],
                'ordenes' => $ords,
                'grupos' => [[
                    'usuario' => (string)$u['usuario'],
                    'pendientes' => (int)$u['pendientes'],
                    'importe' => (float)$u['importe'],
                    'ordenes' => $ords,
                ]],
            ]);
        }
    }
    return null;
}

function control_ordenes_money($n): string
{
    return '$ ' . number_format((float)$n, 2, ',', '.');
}

function control_ordenes_fecha_ar(?string $iso): string
{
    if (!$iso || strlen($iso) < 10) {
        return '—';
    }
    $p = explode('-', substr($iso, 0, 10));
    return (isset($p[2], $p[1], $p[0])) ? ($p[2] . '/' . $p[1] . '/' . $p[0]) : $iso;
}
