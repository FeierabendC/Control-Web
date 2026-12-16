<?php
/**
 * PDF de la factura con Chrome/Edge headless (motor Chromium, el mismo con que se validó el diseño contra el original).
 * Guardar en la carpeta de Facturas nunca pisa un archivo existente.
 */
require_once __DIR__ . '/datos.inc.php';
require_once __DIR__ . '/render.inc.php';

/** Chrome primero: Apache corre como LocalSystem y Edge se niega a arrancar con esa cuenta (sale con código 1002). */
const FB_NAVEGADORES = [
    'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',
    'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe',
    'C:\\Program Files\\Microsoft\\Edge\\Application\\msedge.exe',
];

function fb_navegador(): string
{
    foreach (FB_NAVEGADORES as $n) {
        if (is_file($n)) {
            return $n;
        }
    }
    throw new RuntimeException('No se encontró Edge ni Chrome para generar el PDF.');
}

function fb_borrar_dir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($dir);
}

/** Bytes del PDF de la factura ($documento: HTML ya armado; por defecto, la réplica del Litoral). */
function fb_pdf(array $fac, int $timeout = 60, ?string $documento = null): string
{
    $tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fb_pdf_' . bin2hex(random_bytes(6));
    if (!@mkdir($tmp . DIRECTORY_SEPARATOR . 'perfil', 0700, true)) {
        throw new RuntimeException('No se pudo crear la carpeta temporal.');
    }
    try {
        $html = $tmp . DIRECTORY_SEPARATOR . 'factura.html';
        $pdf = $tmp . DIRECTORY_SEPARATOR . 'factura.pdf';
        file_put_contents($html, $documento ?? fb_documento($fac));
        $cmd = [fb_navegador(), '--headless=new', '--disable-gpu', '--no-first-run', '--no-default-browser-check',
                '--disable-extensions', '--user-data-dir=' . $tmp . DIRECTORY_SEPARATOR . 'perfil',
                '--no-pdf-header-footer', '--print-to-pdf=' . $pdf, 'file:///' . str_replace('\\', '/', $html)];
        $log = $tmp . DIRECTORY_SEPARATOR . 'navegador.log';
        $proc = proc_open($cmd, [0 => ['file', 'NUL', 'r'], 1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']], $pipes, $tmp, null, ['bypass_shell' => true]);
        if (!is_resource($proc)) {
            throw new RuntimeException('No se pudo iniciar el navegador.');
        }
        $limite = microtime(true) + $timeout;
        while (proc_get_status($proc)['running']) {
            if (microtime(true) > $limite) {
                proc_terminate($proc);
                proc_close($proc);
                throw new RuntimeException('El navegador tardó más de ' . $timeout . ' s en generar el PDF.');
            }
            usleep(200000);
        }
        $salida = proc_close($proc);
        $bytes = @file_get_contents($pdf);
        if ($bytes === false || strncmp($bytes, '%PDF', 4) !== 0 || strlen($bytes) < 2000) {
            $detalle = trim(substr((string)@file_get_contents($log), -600));
            throw new RuntimeException("El navegador no generó un PDF válido (código $salida)" . ($detalle !== '' ? ": $detalle" : '.'));
        }
        return $bytes;
    } finally {
        fb_borrar_dir($tmp);
    }
}

/** Graba el PDF en la carpeta de Facturas. Devuelve la ruta; falla si ya existe un archivo con ese nombre. */
function fb_guardar_pdf(array $fac, string $bytes): string
{
    $destino = FB_CARPETA_PDF . '\\' . $fac['pdf'];
    $fh = @fopen($destino, 'xb');
    if ($fh === false) {
        throw new RuntimeException(is_file($destino)
            ? "Ya existe {$fac['pdf']} en la carpeta de Facturas: no se pisa."
            : "No se pudo crear {$fac['pdf']} en la carpeta de Facturas (permisos o red).");
    }
    $ok = fwrite($fh, $bytes) === strlen($bytes);
    fclose($fh);
    if (!$ok || filesize($destino) !== strlen($bytes)) {
        @unlink($destino);
        throw new RuntimeException("Falló la escritura de {$fac['pdf']}; no quedó archivo a medias.");
    }
    return $destino;
}
