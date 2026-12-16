<?php
/**
 * Config privada de la prueba de imputación QR (Litoral).
 * No incluir tokens en pruebaImputacionQR.php.
 */
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    http_response_code(403);
    exit('Acceso denegado');
}

if (!function_exists('mp_access_token')) {
    function mp_access_token()
    {
        $webhook = __DIR__ . '/webhookPruebaPR.php';
        if (is_readable($webhook)) {
            $src = (string)file_get_contents($webhook);
            if (preg_match('/\$accessToken\s*=\s*"([^"]+)"/', $src, $m)
                && str_starts_with($m[1], 'APP_USR-')) {
                return $m[1];
            }
        }
        return '';
    }
}

if (!function_exists('qi_load_cfg')) {
    function qi_load_cfg()
    {
        static $cfg = null;
        if ($cfg !== null) {
            return $cfg;
        }
        $cfg = [
            'db_host' => 'BEJERMANPR',
            'db_name' => 'SBDABSRL',
            'db_user' => 'sa',
            'db_pass' => '',

            'mp_collector_id' => 1041650363,
            'titular_destino' => 'BARRIOS COMPUTACION',
            'cuit_destino' => '30717305449',
            'cuit_destino_fmt' => '30-71730544-9',
            'cbu_macro' => '',
            'cvu_mp' => '',

            'upload_dir' => __DIR__ . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'imputacion_qr',
            'upload_url' => 'uploads/imputacion_qr',
            'max_bytes' => 12 * 1024 * 1024,
            'mimes' => [
                'image/jpeg' => 'jpg',
                'image/png' => 'png',
                'application/pdf' => 'pdf',
            ],
        ];
        return $cfg;
    }
}

return qi_load_cfg();
