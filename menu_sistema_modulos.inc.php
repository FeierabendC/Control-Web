<?php
/**
 * Definición de módulos y permisos del menú sistema (compartido con auth).
 */
if (!defined('MENU_SISTEMA_MODULOS')) {
    define('MENU_SISTEMA_MODULOS', 1);
}

function menu_modulos_def()
{
    return [
        'admin' => [
            'titulo' => 'Administración',
            'desc' => 'Rendimientos ST',
            'url' => 'rendimientos.php',
            'icon' => 'chart',
        ],
        'litoral' => [
            'titulo' => 'Litoral',
            'desc' => 'Abonos y avisos',
            'url' => 'portal_litoral_pagos.php',
            'icon' => 'signal',
        ],
        'pagos' => [
            'titulo' => 'Pagos',
            'desc' => 'CtaCte general',
            'url' => 'portal_pagos_admin.php',
            'icon' => 'card',
        ],
        'stock' => [
            'titulo' => 'Stock',
            'desc' => 'Control remitos del día',
            'url' => 'control_remitos.php',
            'icon' => 'box',
        ],
        'movimientos' => [
            'titulo' => 'Buscar Movimientos',
            'desc' => 'Stock por artículo y comodín 1 / 105',
            'url' => 'control_movimientos.php',
            'icon' => 'search',
        ],
        'etiquetas' => [
            'titulo' => 'Etiquetas',
            'desc' => 'Impresión Zebra (prueba)',
            'url' => 'etiquetas.php',
            'icon' => 'tag',
        ],
        'ordenes_st' => [
            'titulo' => 'Control Órdenes',
            'desc' => 'Entregadas vs facturadas',
            'url' => 'control_ordenes.php',
            'icon' => 'wrench',
        ],
        'seguimiento_st' => [
            'titulo' => 'Seguimiento Órdenes',
            'desc' => 'Estado, avance y resumen del mes',
            'url' => 'seguimiento_ordenes.php',
            'icon' => 'route',
        ],
        'aviso_preventivo' => [
            'titulo' => 'Aviso preventivo',
            'desc' => 'Equipos con mantenimiento vencido (baterías UPS)',
            'url' => 'aviso_preventivo.php',
            'icon' => 'bell',
        ],
        'control_fc' => [
            'titulo' => 'Control Facturas',
            'desc' => 'Comprobantes y cruces',
            'url' => 'control_facturas.php',
            'icon' => 'invoice',
        ],
        'control_or_rt' => [
            'titulo' => 'Control OR y RT',
            'desc' => 'Pendientes por fechas y agrupados',
            'url' => 'control_or_rt.php',
            'icon' => 'invoice',
        ],
        'generar_factura' => [
            'titulo' => 'Generar factura',
            'desc' => 'Rehacer FC sin PDF',
            'url' => 'factura_barrios.php',
            'icon' => 'invoice',
        ],
        'vinculos' => [
            'titulo' => 'Controlar Vínculos',
            'desc' => 'RT pendientes ↔ facturas',
            'url' => 'controlar_vinculos.php',
            'icon' => 'route',
        ],
        'control_sectores' => [
            'titulo' => 'Control Bejerman y Litoral',
            'desc' => 'Netos por sector, proyectos y sugerencias',
            'url' => 'control_sectores.php',
            'icon' => 'chart',
        ],
        'variacion_precios' => [
            'titulo' => 'Variación de Precios',
            'desc' => 'Artículos por fecha de modificación',
            'url' => 'variacion_precios.php',
            'icon' => 'trend',
        ],
        'actualizacion_precios' => [
            'titulo' => 'Actualización de Precios',
            'desc' => 'Mano de obra y artículos por %',
            'url' => 'actualizacion_precios.php',
            'icon' => 'percent',
        ],
        'movimientos_mp' => [
            'titulo' => 'Movimientos Mercado Pago',
            'desc' => 'Cobros de la cuenta real por fecha',
            'url' => 'movimientos_mp.php',
            'icon' => 'card',
        ],
        'comprobantes_relacionados' => [
            'titulo' => 'Comprobantes relacionados',
            'desc' => 'Remitos, órdenes, facturas y recibos vinculados',
            'url' => 'comprobantes_relacionados.php',
            'icon' => 'route',
        ],
        'comparador_fiserv' => [
            'titulo' => 'Comparador ventas Fiserv',
            'desc' => 'Excel de Transacciones Fiserv contra cupones del sistema',
            'url' => 'comparador_fiserv.php',
            'icon' => 'card',
        ],
        'comparador_precios' => [
            'titulo' => 'Comparador de precios',
            'desc' => 'Lista 005 contra Electromisiones, Anyway, Cyberlink y MercadoLibre',
            'url' => 'comparador_precios.php',
            'icon' => 'trend',
        ],
        'ctacte_prov' => [
            'titulo' => 'CtaCte proveedores',
            'desc' => 'Estado de cuenta y composición de saldos (acreedoras)',
            'url' => 'ctacte_proveedores.php',
            'icon' => 'invoice',
        ],
        'libro_iva' => [
            'titulo' => 'Libro IVA Bejerman',
            'desc' => 'Análisis de operaciones de ventas por mes de DDJJ',
            'url' => 'libro_iva_bejerman.php',
            'icon' => 'percent',
        ],
        'control_diario_pagos' => [
            'titulo' => 'Control Diario Pagos',
            'desc' => 'Comprobantes del día: tipo, cliente, forma de pago y usuario',
            'url' => 'control_diario_pagos.php',
            'icon' => 'invoice',
        ],
        'clientes_litoral_web' => [
            'titulo' => 'Clientes Litoral Web',
            'desc' => 'Empresas web: conexión SQL, certificado y estado ARCA',
            'url' => 'clientes_litoral_web.php',
            'icon' => 'users',
        ],
        'tareas' => [
            'titulo' => 'Tareas pendientes',
            'desc' => 'Tarjetas por persona, estado y orden',
            'url' => 'tareas_pendientes.php',
            'icon' => 'checklist',
        ],
        'usuarios' => [
            'titulo' => 'Usuarios',
            'desc' => 'Módulos habilitados por usuario',
            'url' => 'usuarios_menu.php',
            'icon' => 'users',
        ],
    ];
}

function menu_icon_svg($key)
{
    $icons = [
        'chart' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 19V5"/><path d="M4 19h16"/><path d="M8 16V10"/><path d="M12 16V7"/><path d="M16 16v-5"/></svg>',
        'signal' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12a7 7 0 0 1 14 0"/><path d="M8.5 12a3.5 3.5 0 0 1 7 0"/><circle cx="12" cy="12" r="1.4" fill="currentColor" stroke="none"/></svg>',
        'card' => '<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="6" width="18" height="12" rx="2"/><path d="M3 10h18"/><path d="M7 14h4"/></svg>',
        'box' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 8.5 12 4l9 4.5v7L12 20l-9-4.5v-7z"/><path d="M12 12v8"/><path d="M3 8.5 12 12l9-3.5"/></svg>',
        'tag' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 10.5 11.5 2H4v7.5L12.5 18 20 10.5z"/><circle cx="7.5" cy="7.5" r="1.2" fill="currentColor" stroke="none"/></svg>',
        'wrench' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14.7 6.3a4 4 0 0 0-5.4 5.4L4 17l3 3 5.3-5.3a4 4 0 0 0 5.4-5.4l-2.5 2.5-2.5-2.5 2.5-2.5z"/></svg>',
        'route' => '<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="5" cy="18" r="2"/><circle cx="19" cy="6" r="2"/><path d="M7 18h8a3 3 0 0 0 0-6H9a3 3 0 0 1 0-6h8"/></svg>',
        'search' => '<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10.5" cy="10.5" r="6"/><path d="M15 15l5.5 5.5"/></svg>',
        'trend' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 17l6-6 4 4 8-8"/><path d="M15 7h6v6"/></svg>',
        'users' => '<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="9" cy="8" r="3.2"/><path d="M3.5 19a5.5 5.5 0 0 1 11 0"/><circle cx="17" cy="9" r="2.4"/><path d="M15.5 14.2A4.5 4.5 0 0 1 21 18.5"/></svg>',
        'percent' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M19 5 5 19"/><circle cx="7" cy="7" r="2.5"/><circle cx="17" cy="17" r="2.5"/></svg>',
        'invoice' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 3h10v18l-2-1.2L13 21l-2-1.2L9 21l-2-1.2V3z"/><path d="M9 8h6"/><path d="M9 12h6"/><path d="M9 16h4"/></svg>',
        'checklist' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 6.5l1.6 1.6L8.5 5"/><path d="M4 12.5l1.6 1.6L8.5 11"/><path d="M4 18.5l1.6 1.6L8.5 17"/><path d="M12 7h8"/><path d="M12 13h8"/><path d="M12 19h8"/></svg>',
        'bell' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 9a6 6 0 1 1 12 0c0 7 2 7 2 9H4c0-2 2-2 2-9z"/><path d="M10 20a2 2 0 0 0 4 0"/></svg>',
    ];
    return $icons[$key] ?? $icons['box'];
}

function menu_alias_codigo($usuario)
{
    $u = strtoupper(trim((string)$usuario));
    $alias = [
        'FACUNDO' => 'FACU',
        'CARLITOS' => 'CARLOS',
        'CARLOS' => 'CARLOS',
    ];
    return $alias[$u] ?? $u;
}

/** Único usuario que entra a Usuarios (y no puede perder ese módulo). */
const MENU_ADMIN = 'CESAR';

/** Fuera de www para que no se pueda descargar por la web. */
function menu_permisos_archivo(): string
{
    return dirname(__DIR__) . '/menu_cfg/menu_permisos.json';
}

/** Permisos de antes del módulo Usuarios: punto de partida si todavía no se grabó el archivo. */
function menu_permisos_iniciales(): array
{
    $base = ['admin', 'litoral', 'pagos', 'stock', 'movimientos', 'ordenes_st', 'seguimiento_st', 'aviso_preventivo'];
    return [
        'FACU' => $base,
        'CESAR' => array_merge($base, ['control_fc', 'control_or_rt', 'generar_factura', 'vinculos', 'etiquetas', 'variacion_precios', 'actualizacion_precios', 'movimientos_mp', 'control_sectores', 'comprobantes_relacionados', 'comparador_fiserv', 'comparador_precios', 'ctacte_prov', 'libro_iva', 'control_diario_pagos', 'clientes_litoral_web', 'tareas', 'usuarios']),
        'OSCAR' => $base,
        'ROMINA' => ['pagos', 'control_or_rt', 'movimientos_mp'],
        'ROCIO' => ['pagos'],
        'FRANCO' => ['stock', 'movimientos', 'etiquetas', 'variacion_precios'],
        'JUAN' => ['stock', 'movimientos', 'etiquetas'],
        'PAO' => ['litoral'],
        'SEBAM' => ['ordenes_st', 'seguimiento_st', 'aviso_preventivo'],
    ];
}

/** @return array<string,string[]> código (con alias) → módulos, en el orden del menú. */
function menu_permisos(): array
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    $mapa = menu_permisos_iniciales();
    $arch = menu_permisos_archivo();
    if (is_file($arch)) {
        $j = json_decode((string)file_get_contents($arch), true);
        if (is_array($j['usuarios'] ?? null)) {
            $mapa = $j['usuarios'];
        }
    }
    return $cache = menu_permisos_normalizar($mapa);
}

function menu_permisos_normalizar(array $mapa): array
{
    $orden = array_keys(menu_modulos_def());
    $out = [];
    foreach ($mapa as $cod => $mods) {
        $cod = menu_alias_codigo($cod);
        if ($cod === '') {
            continue;
        }
        $mods = array_values(array_intersect($orden, array_map('strval', (array)$mods)));
        if ($cod === MENU_ADMIN) {
            $mods = array_values(array_unique(array_merge($mods, ['usuarios'])));
        } else {
            $mods = array_values(array_diff($mods, ['usuarios']));
        }
        if ($mods) {
            $out[$cod] = $mods;
        }
    }
    return $out;
}

function menu_permisos_grabar(array $mapa, string $usuario): void
{
    $mapa = menu_permisos_normalizar($mapa);
    $arch = menu_permisos_archivo();
    if (!is_dir(dirname($arch)) && !mkdir(dirname($arch), 0775, true)) {
        throw new RuntimeException('No se pudo crear la carpeta de configuración.');
    }
    if (is_file($arch)) {
        @copy($arch, dirname($arch) . '/menu_permisos_' . date('Ymd_His') . '.bak.json');
    }
    $json = json_encode(['usuarios' => $mapa, 'modificado' => date('Y-m-d H:i:s'), 'por' => $usuario], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    $tmp = $arch . '.tmp';
    if (file_put_contents($tmp, $json, LOCK_EX) === false || !rename($tmp, $arch)) {
        throw new RuntimeException('No se pudo grabar el archivo de permisos.');
    }
}

/**
 * @return string[] módulos del usuario ([] si no tiene acceso)
 */
function menu_modulos_por_codigo($codigo)
{
    return menu_permisos()[menu_alias_codigo($codigo)] ?? [];
}

/**
 * Módulos visibles como “Próximamente” (sin link).
 * @return string[]
 */
function menu_modulos_proximamente($codigo)
{
    $c = menu_alias_codigo($codigo);
    $mapa = [
        'FACU' => ['control_fc'],
        'OSCAR' => ['control_fc'],
    ];
    return $mapa[$c] ?? [];
}

/**
 * Usuarios con acceso al menú y módulos que ven (solo los asignados).
 * @return list<array{codigo:string,modulos:string[],titulos:string[]}>
 */
function menu_usuarios_activos_con_modulos()
{
    $def = menu_modulos_def();
    $mapa = menu_permisos();
    $out = [];
    foreach ($mapa as $cod => $mods) {
        if (!$mods) {
            continue;
        }
        $titulos = [];
        foreach ($mods as $m) {
            if (!empty($def[$m]['titulo'])) {
                $titulos[] = (string)$def[$m]['titulo'];
            }
        }
        $out[] = [
            'codigo' => $cod,
            'modulos' => $mods,
            'titulos' => $titulos,
        ];
    }
    return $out;
}
