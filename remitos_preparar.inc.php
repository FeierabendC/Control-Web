<?php
/**
 * Marcas "Preparar" de remitos (Control remitos / stock). Se guardan fuera de www y fuera de SBDABSRL,
 * una por comprobante entero ("C|" + comprobante) con sus renglones.
 */

const CR_PREP_ARCH = 'C:\\wamp64\\menu_cfg\\remitos_preparar.json';

/** Una línea JSON por remito sacado de la lista: quién, cuándo y si fue "preparado" (JUAN, FRANCO, CARLOS) o "quitado". */
const CR_PREP_HISTORIAL = 'C:\\wamp64\\menu_cfg\\remitos_preparar_historial.jsonl';

/** Remitos que JUAN, FRANCO o CARLOS marcaron como preparados: solo los muestra la web (en lila); VentanaPedidos no los lee. */
const CR_PREPADOS_ARCH = 'C:\\wamp64\\menu_cfg\\remitos_preparados.json';
const CR_PREPADOS_DIAS = 30;

/** Clave que usa VentanaPedidos para leer la lista (remitos_preparar_lista.php?k=...). */
const CR_PREP_CLAVE_LISTA = '7f3c9a51e2d84b06a1c5';

function cr_prep_leer(): array
{
    if (!is_file(CR_PREP_ARCH)) {
        return [];
    }
    $j = json_decode((string)file_get_contents(CR_PREP_ARCH), true);
    return is_array($j) ? $j : [];
}

function cr_prepados_leer(): array
{
    if (!is_file(CR_PREPADOS_ARCH)) {
        return [];
    }
    $j = json_decode((string)file_get_contents(CR_PREPADOS_ARCH), true);
    return is_array($j) ? $j : [];
}

/** Agrega ($agregar) y saca ($sacar, claves) preparados; descarta los de más de CR_PREPADOS_DIAS días. */
function cr_prepados_modificar(array $agregar, array $sacar): void
{
    $fh = fopen(CR_PREPADOS_ARCH, 'c+');
    if (!$fh || !flock($fh, LOCK_EX)) {
        throw new RuntimeException('No se pudo abrir el archivo de preparados.');
    }
    try {
        $m = json_decode((string)stream_get_contents($fh), true);
        $m = is_array($m) ? $m : [];
        foreach ($sacar as $k) {
            unset($m[$k]);
        }
        $m = array_merge($m, $agregar);
        $limite = date('Y-m-d H:i:s', strtotime('-' . CR_PREPADOS_DIAS . ' days'));
        $m = array_filter($m, static fn($p) => (string)($p['preparado_el'] ?? '') >= $limite);
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, json_encode($m, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        fflush($fh);
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}

/** Tipo, punto de venta y número de una marca. Las marcas viejas solo tienen el texto "REN X 0002-00011742". */
function cr_prep_comprobante(array $m): ?array
{
    if (!empty($m['tipo_cod']) && isset($m['pto'], $m['nro'])) {
        return ['tipo' => trim($m['tipo_cod']), 'pto' => trim($m['pto']), 'nro' => trim($m['nro'])];
    }
    if (preg_match('/^(\S+)\s+(?:[A-Z]\s+)?(?:(\d+)-)?(\d+)$/', trim((string)($m['comprobante'] ?? '')), $x)) {
        return ['tipo' => $x[1], 'pto' => $x[2], 'nro' => $x[3]];
    }
    return null;
}
