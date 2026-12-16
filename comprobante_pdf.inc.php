<?php
/**
 * PDF que guarda el Litoral en DATOSSQL\Reportes\BSRL (remitos, facturas, NC, ND). FC1 no tiene archivo: se arma aparte.
 */

const COMP_PDF_REMITOS = ['RT', 'REN', 'RT1', 'RTD'];

function comp_pdf_ruta(string $tipo, string $letra, string $pto, string $num): ?string
{
    if (!preg_match('/^[A-Z0-9]{1,4}$/', $tipo) || !preg_match('/^[A-Z]$/', $letra) || !ctype_digit($pto) || !ctype_digit($num)) {
        return null;
    }
    $carpeta = in_array($tipo, COMP_PDF_REMITOS, true) ? 'Remitos' : ['NC' => 'NotasdeCredito', 'ND' => 'NotasdeDebito', 'FC' => 'Facturas'][$tipo] ?? null;
    if ($carpeta === null) {
        return null;
    }
    $nombre = $tipo . $letra . str_pad($pto, 4, '0', STR_PAD_LEFT) . str_pad($num, 8, '0', STR_PAD_LEFT) . '.pdf';
    foreach (['D:\\DATOSSQL\\Reportes\\BSRL\\', 'D:\\DatosSQL111\\Reportes\\BSRL\\'] as $base) {
        if (is_file($base . $carpeta . '\\' . $nombre)) {
            return $base . $carpeta . '\\' . $nombre;
        }
    }
    return null;
}

/** Atiende ?pdf=1&tipo&letra&pto&num y termina el request. */
function comp_pdf_servir(): void
{
    $tipo = strtoupper(trim((string)($_GET['tipo'] ?? '')));
    $letra = strtoupper(trim((string)($_GET['letra'] ?? '')));
    $pto = preg_replace('/\D+/', '', (string)($_GET['pto'] ?? ''));
    $num = preg_replace('/\D+/', '', (string)($_GET['num'] ?? ''));
    $ruta = comp_pdf_ruta($tipo, $letra, $pto, $num);
    if ($ruta === null) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'No hay PDF guardado para ' . "$tipo $letra $pto-$num";
        exit;
    }
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . basename($ruta) . '"');
    header('Content-Length: ' . filesize($ruta));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=300');
    readfile($ruta);
    exit;
}
