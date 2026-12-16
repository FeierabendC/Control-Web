<?php
// Litoral web · ARCA (WSAA + WSFEv1). Certificado y modo salen de empresa_arca, no de constantes.
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    http_response_code(403);
    exit('Acceso denegado');
}

const LIT_ARCA_URL = [
    'H' => ['wsaa' => 'https://wsaahomo.afip.gov.ar/ws/services/LoginCms', 'wsfe' => 'https://wswhomo.afip.gov.ar/wsfev1/service.asmx'],
    'P' => ['wsaa' => 'https://wsaa.afip.gov.ar/ws/services/LoginCms', 'wsfe' => 'https://servicios1.afip.gov.ar/wsfev1/service.asmx'],
];
const LIT_ARCA_PADRON = [
    'H' => 'https://awshomo.afip.gov.ar/sr-padron/webservices/personaServiceA5',
    'P' => 'https://aws.afip.gov.ar/sr-padron/webservices/personaServiceA5',
];
const LIT_ARCA_IVA_ID = ['0' => 3, '10.5' => 4, '21' => 5, '27' => 6, '5' => 8, '2.5' => 9];

function litoral_arca_ca()
{
    $f = dirname(__DIR__) . '\\litoral_vendor\\cacert.pem';
    return is_file($f) ? $f : '';
}

// Instalador: C:\LitoralWeb\apache\bin. Desarrollo: Apache de WAMP.
function litoral_arca_openssl()
{
    $c = [dirname(__DIR__) . '\\apache\\bin\\openssl.exe'];
    foreach (glob('C:\\wamp64\\bin\\apache\\apache*\\bin\\openssl.exe') ?: [] as $g) {
        $c[] = $g;
    }
    foreach ($c as $f) {
        if (is_file($f)) {
            return $f;
        }
    }
    throw new RuntimeException('No se encontró openssl.exe para abrir el certificado.');
}

function litoral_arca_dir()
{
    $d = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'arca_cache';
    $web = function_exists('litoral_web_empresa') ? litoral_web_empresa() : null;
    if ($web) {
        $d .= DIRECTORY_SEPARATOR . 'empresas' . DIRECTORY_SEPARATOR . (int)$web['id'];
    }
    if (!is_dir($d)) {
        @mkdir($d, 0700, true);
    }
    return $d;
}

// La clave del .pfx no se guarda en claro: se cifra con una llave que vive fuera del webroot.
function litoral_arca_secret()
{
    $f = litoral_arca_dir() . DIRECTORY_SEPARATOR . 'litoral_arca.secret';
    if (!is_file($f)) {
        file_put_contents($f, base64_encode(random_bytes(32)));
    }
    $k = base64_decode((string)file_get_contents($f), true);
    if (!is_string($k) || strlen($k) !== 32) {
        throw new RuntimeException('Llave de cifrado ARCA dañada.');
    }
    return $k;
}

function litoral_arca_enc(#[\SensitiveParameter] $txt)
{
    $iv = random_bytes(16);
    $c = openssl_encrypt((string)$txt, 'aes-256-cbc', litoral_arca_secret(), OPENSSL_RAW_DATA, $iv);
    return base64_encode($iv . $c);
}

function litoral_arca_dec($b64)
{
    $raw = base64_decode((string)$b64, true);
    if (!is_string($raw) || strlen($raw) < 17) {
        return '';
    }
    $p = openssl_decrypt(substr($raw, 16), 'aes-256-cbc', litoral_arca_secret(), OPENSSL_RAW_DATA, substr($raw, 0, 16));
    return $p === false ? '' : $p;
}

/** @return array{cuit:string,cn:string,emisor:string,vence:int,homo:bool} */
function litoral_arca_cert_info($certPem)
{
    $x = openssl_x509_parse($certPem);
    if (!$x) {
        throw new RuntimeException('El certificado no se puede leer.');
    }
    $sn = (string)($x['subject']['serialNumber'] ?? '');
    $emisor = (string)($x['issuer']['CN'] ?? '');
    return [
        'cuit' => preg_replace('/\D+/', '', $sn),
        'cn' => (string)($x['subject']['CN'] ?? ''),
        'emisor' => $emisor,
        'vence' => (int)($x['validTo_time_t'] ?? 0),
        'homo' => stripos($emisor, 'test') !== false,
    ];
}

// Los .pfx viejos (RC2) no abren con OpenSSL 3 de PHP: se leen con openssl.exe + legacy y se re-exportan en AES.
/** @return array{pfx:string,cert:string,key:string} */
function litoral_arca_pfx_abrir(#[\SensitiveParameter] $pfx, #[\SensitiveParameter] $clave)
{
    if (@openssl_pkcs12_read($pfx, $c, $clave)) {
        return ['pfx' => $pfx, 'cert' => $c['cert'], 'key' => $c['pkey']];
    }
    while (openssl_error_string()) {
    }
    $tmp = tempnam(sys_get_temp_dir(), 'pfx');
    file_put_contents($tmp, $pfx);
    $prov = dirname((string)ini_get('extension_dir')) . '\\extras\\ssl';
    if (!is_dir($prov)) {
        $ini = php_ini_loaded_file();
        $prov = ($ini ? dirname($ini) : 'C:\\wamp64\\bin\\php\\php' . PHP_VERSION) . '\\extras\\ssl';
    }
    $cmd = '"' . litoral_arca_openssl() . '" pkcs12 -in "' . $tmp . '" -legacy -provider-path "'
        . $prov . '" -provider legacy -provider default -nodes -passin env:LIT_PFX_PW';
    $env = array_merge(getenv(), ['LIT_PFX_PW' => (string)$clave]);
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
    $out = $p ? stream_get_contents($pipes[1]) : '';
    $err = $p ? stream_get_contents($pipes[2]) : '';
    if ($p) {
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($p);
    }
    @unlink($tmp);
    if (!preg_match('/-----BEGIN CERTIFICATE-----.+?-----END CERTIFICATE-----/s', $out, $mc)
        || !preg_match('/-----BEGIN (?:RSA )?PRIVATE KEY-----.+?-----END (?:RSA )?PRIVATE KEY-----/s', $out, $mk)) {
        if (stripos($err, 'mac verify') !== false || stripos($err, 'invalid password') !== false) {
            throw new RuntimeException('La clave del certificado no es correcta.');
        }
        $det = trim(strtok((string)$err, "\n"));
        throw new RuntimeException('No se pudo abrir el certificado (.pfx)' . ($det !== '' ? ': ' . $det : '.'));
    }
    $nuevo = '';
    if (!openssl_pkcs12_export($mc[0], $nuevo, $mk[0], (string)$clave)) {
        throw new RuntimeException('No se pudo convertir el certificado.');
    }
    return ['pfx' => $nuevo, 'cert' => $mc[0], 'key' => $mk[0]];
}

function litoral_arca_cfg(PDO $pdo, $emp = null)
{
    $sql = 'SELECT TOP 1 a.emp_codigo, a.modo, a.cert_cuit, a.cert_cn, a.cert_emisor, a.cert_vence, a.fec_mod, a.usuario,'
        . ' CASE WHEN a.pfx IS NULL THEN 0 ELSE 1 END AS tiene_cert'
        . ' FROM empresa_arca a' . ($emp !== null ? ' WHERE a.emp_codigo = ?' : '');
    $st = $pdo->prepare($sql);
    $st->execute($emp !== null ? [(string)$emp] : []);
    $r = $st->fetch();
    return $r ?: null;
}

/** @return array{emp:string,modo:string,cuit:string,cert:string,key:string} */
function litoral_arca_cred(PDO $pdo)
{
    // Una entrada por conexión PDO: el ABM multiempresa (Clientes Litoral Web) consulta varios tenants en el mismo request.
    static $cache = [];
    $oid = spl_object_id($pdo);
    if (isset($cache[$oid])) {
        return $cache[$oid];
    }
    $st = $pdo->query('SELECT TOP 1 emp_codigo, modo, pfx_clave, cert_cuit FROM empresa_arca WHERE pfx IS NOT NULL');
    $r = $st->fetch();
    if (!$r) {
        throw new RuntimeException('Falta cargar el certificado de ARCA en Datos empresa.');
    }
    $st = $pdo->prepare('SELECT pfx FROM empresa_arca WHERE emp_codigo = ?');
    $st->execute([$r['emp_codigo']]);
    $st->bindColumn(1, $pfx, PDO::PARAM_LOB, 0, PDO::SQLSRV_ENCODING_BINARY);
    $st->fetch(PDO::FETCH_BOUND);
    if (is_resource($pfx)) {
        $pfx = stream_get_contents($pfx);
    }
    $o = litoral_arca_pfx_abrir((string)$pfx, litoral_arca_dec($r['pfx_clave']));
    $info = litoral_arca_cert_info($o['cert']);
    $modo = $r['modo'] === 'P' ? 'P' : 'H';
    if ($info['homo'] !== ($modo === 'H')) {
        throw new RuntimeException($modo === 'H'
            ? 'El certificado es de producción pero la empresa está en homologación.'
            : 'El certificado es de homologación pero la empresa está en producción.');
    }
    $cache[$oid] = ['emp' => (string)$r['emp_codigo'], 'modo' => $modo, 'cuit' => $info['cuit'], 'cert' => $o['cert'], 'key' => $o['key']];
    return $cache[$oid];
}

function litoral_arca_http($url, $body, $soapAction)
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 40,
        CURLOPT_CONNECTTIMEOUT => 12,
        CURLOPT_HTTPHEADER => ['Content-Type: text/xml; charset=utf-8', 'SOAPAction: "' . $soapAction . '"'],
        // ARCA usa claves DH cortas; OpenSSL 3 las rechaza con el nivel por defecto.
        CURLOPT_SSL_CIPHER_LIST => 'DEFAULT@SECLEVEL=1',
    ]);
    if (litoral_arca_ca() !== '') {
        curl_setopt($ch, CURLOPT_CAINFO, litoral_arca_ca());
    }
    $resp = curl_exec($ch);
    $err = curl_error($ch);
    curl_close($ch);
    if ($resp === false) {
        throw new RuntimeException('Sin conexión con ARCA: ' . $err);
    }
    return (string)$resp;
}

function litoral_arca_xp($xml)
{
    $doc = new DOMDocument();
    if (!@$doc->loadXML($xml)) {
        throw new RuntimeException('Respuesta de ARCA ilegible.');
    }
    return new DOMXPath($doc);
}

function litoral_arca_nodo(DOMXPath $xp, $name, ?DOMNode $ctx = null)
{
    $n = $xp->query('.//*[local-name()="' . $name . '"]', $ctx ?? $xp->document)->item(0);
    return $n ? trim($n->textContent) : '';
}

/** @return array{token:string,sign:string,vence:int} */
function litoral_arca_ta(PDO $pdo, $servicio = 'wsfe')
{
    $c = litoral_arca_cred($pdo);
    $servicio = preg_replace('/[^a-z0-9_]/', '', strtolower((string)$servicio));
    $file = litoral_arca_dir() . DIRECTORY_SEPARATOR . 'litoral_ta_' . $c['cuit'] . '_' . $c['modo']
        . ($servicio === 'wsfe' ? '' : '_' . $servicio) . '.json';
    if (is_file($file)) {
        $ta = json_decode((string)file_get_contents($file), true);
        if (is_array($ta) && ($ta['vence'] ?? 0) > time() + 600) {
            return $ta;
        }
    }
    $now = time();
    $tra = '<?xml version="1.0" encoding="UTF-8"?><loginTicketRequest version="1.0"><header>'
        . '<uniqueId>' . $now . '</uniqueId>'
        . '<generationTime>' . date('c', $now - 600) . '</generationTime>'
        . '<expirationTime>' . date('c', $now + 600) . '</expirationTime>'
        . '</header><service>' . $servicio . '</service></loginTicketRequest>';
    $in = tempnam(sys_get_temp_dir(), 'tra');
    $out = tempnam(sys_get_temp_dir(), 'cms');
    file_put_contents($in, $tra);
    $ok = openssl_pkcs7_sign($in, $out, $c['cert'], [$c['key'], ''], [], PKCS7_BINARY);
    $smime = $ok ? (string)file_get_contents($out) : '';
    @unlink($in);
    @unlink($out);
    if (!$ok) {
        throw new RuntimeException('No se pudo firmar el pedido a ARCA.');
    }
    $partes = preg_split("/\r?\n\r?\n/", $smime, 2);
    $cms = preg_replace('/\s+/', '', $partes[1] ?? '');
    $soap = '<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/" '
        . 'xmlns:wsaa="http://wsaa.view.sua.dvadac.desein.afip.gov"><soapenv:Header/><soapenv:Body>'
        . '<wsaa:loginCms><wsaa:in0>' . $cms . '</wsaa:in0></wsaa:loginCms></soapenv:Body></soapenv:Envelope>';
    $xp = litoral_arca_xp(litoral_arca_http(LIT_ARCA_URL[$c['modo']]['wsaa'], $soap, ''));
    $fault = litoral_arca_nodo($xp, 'faultstring');
    if ($fault !== '') {
        if (stripos($fault, 'ya posee un TA valido') !== false) {
            throw new RuntimeException('ARCA: este certificado ya pidió acceso hace poco desde otro programa (por ej. el Litoral de escritorio). Probá de nuevo en unos minutos.');
        }
        throw new RuntimeException('ARCA login: ' . $fault);
    }
    $xp2 = litoral_arca_xp(litoral_arca_nodo($xp, 'loginCmsReturn'));
    $ta = [
        'token' => litoral_arca_nodo($xp2, 'token'),
        'sign' => litoral_arca_nodo($xp2, 'sign'),
        'vence' => (int)strtotime(litoral_arca_nodo($xp2, 'expirationTime')),
    ];
    if ($ta['token'] === '' || $ta['sign'] === '') {
        throw new RuntimeException('ARCA no devolvió el acceso.');
    }
    file_put_contents($file, json_encode($ta));
    return $ta;
}

function litoral_arca_x($v)
{
    return htmlspecialchars((string)$v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

function litoral_arca_n($v)
{
    return number_format((float)$v, 2, '.', '');
}

/** @return array{xp:DOMXPath,errores:string[]} */
function litoral_arca_wsfe(PDO $pdo, $metodo, $cuerpo)
{
    $c = litoral_arca_cred($pdo);
    $ta = litoral_arca_ta($pdo);
    $soap = '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/" xmlns:ar="http://ar.gov.afip.dif.FEV1/">'
        . '<soap:Body><ar:' . $metodo . '><ar:Auth>'
        . '<ar:Token>' . litoral_arca_x($ta['token']) . '</ar:Token>'
        . '<ar:Sign>' . litoral_arca_x($ta['sign']) . '</ar:Sign>'
        . '<ar:Cuit>' . $c['cuit'] . '</ar:Cuit></ar:Auth>'
        . $cuerpo . '</ar:' . $metodo . '></soap:Body></soap:Envelope>';
    $xp = litoral_arca_xp(litoral_arca_http(LIT_ARCA_URL[$c['modo']]['wsfe'], $soap, 'http://ar.gov.afip.dif.FEV1/' . $metodo));
    $fault = litoral_arca_nodo($xp, 'faultstring');
    if ($fault !== '') {
        throw new RuntimeException('ARCA: ' . $fault);
    }
    $errs = [];
    foreach ($xp->query('//*[local-name()="Errors"]/*[local-name()="Err"]') as $e) {
        $errs[] = litoral_arca_nodo($xp, 'Code', $e) . ' · ' . litoral_arca_nodo($xp, 'Msg', $e);
    }
    return ['xp' => $xp, 'errores' => $errs];
}

/** Estado de los servidores; no necesita certificado. */
function litoral_arca_dummy($modo)
{
    $soap = '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/" xmlns:ar="http://ar.gov.afip.dif.FEV1/">'
        . '<soap:Body><ar:FEDummy/></soap:Body></soap:Envelope>';
    $xp = litoral_arca_xp(litoral_arca_http(LIT_ARCA_URL[$modo === 'P' ? 'P' : 'H']['wsfe'], $soap, 'http://ar.gov.afip.dif.FEV1/FEDummy'));
    return [
        'app' => litoral_arca_nodo($xp, 'AppServer'),
        'db' => litoral_arca_nodo($xp, 'DbServer'),
        'auth' => litoral_arca_nodo($xp, 'AuthServer'),
    ];
}

function litoral_arca_ultimo(PDO $pdo, $ptoVta, $cbteTipo)
{
    $r = litoral_arca_wsfe($pdo, 'FECompUltimoAutorizado',
        '<ar:PtoVta>' . (int)$ptoVta . '</ar:PtoVta><ar:CbteTipo>' . (int)$cbteTipo . '</ar:CbteTipo>');
    if ($r['errores']) {
        throw new RuntimeException('ARCA: ' . implode(' / ', $r['errores']));
    }
    return (int)litoral_arca_nodo($r['xp'], 'CbteNro');
}

/** FECompConsultar (solo lectura): lo que ARCA tiene registrado de un comprobante; null si no existe. */
function litoral_arca_consultar(PDO $pdo, $ptoVta, $cbteTipo, $nro)
{
    $r = litoral_arca_wsfe($pdo, 'FECompConsultar', '<ar:FeCompConsReq><ar:CbteTipo>' . (int)$cbteTipo . '</ar:CbteTipo>'
        . '<ar:CbteNro>' . (int)$nro . '</ar:CbteNro><ar:PtoVta>' . (int)$ptoVta . '</ar:PtoVta></ar:FeCompConsReq>');
    $xp = $r['xp'];
    $rg = $xp->query('//*[local-name()="ResultGet"]')->item(0);
    if (!$rg) {
        if ($r['errores'] && !preg_grep('/^602 /', $r['errores'])) {
            throw new RuntimeException('ARCA: ' . implode(' / ', $r['errores']));
        }
        return null;
    }
    $fecha = static function ($v) {
        return strlen($v) === 8 ? substr($v, 0, 4) . '-' . substr($v, 4, 2) . '-' . substr($v, 6, 2) : '';
    };
    return [
        'fecha' => $fecha(litoral_arca_nodo($xp, 'CbteFch', $rg)),
        'cae' => litoral_arca_nodo($xp, 'CodAutorizacion', $rg),
        'vto' => $fecha(litoral_arca_nodo($xp, 'FchVto', $rg)),
        'resultado' => litoral_arca_nodo($xp, 'Resultado', $rg),
        'docTipo' => (int)litoral_arca_nodo($xp, 'DocTipo', $rg),
        'docNro' => litoral_arca_nodo($xp, 'DocNro', $rg),
        'total' => (float)litoral_arca_nodo($xp, 'ImpTotal', $rg),
        'neto' => (float)litoral_arca_nodo($xp, 'ImpNeto', $rg),
        'iva' => (float)litoral_arca_nodo($xp, 'ImpIVA', $rg),
        'trib' => (float)litoral_arca_nodo($xp, 'ImpTrib', $rg),
    ];
}

function litoral_arca_tipo_cbte($tipo, $letra)
{
    $map = ['FC' => ['A' => 1, 'B' => 6, 'C' => 11], 'ND' => ['A' => 2, 'B' => 7, 'C' => 12], 'NC' => ['A' => 3, 'B' => 8, 'C' => 13]];
    return $map[strtoupper(trim((string)$tipo))][strtoupper(trim((string)$letra))] ?? 0;
}

/**
 * FECAESolicitar de un comprobante.
 * $f: ptoVta, tipo, nro, fecha (Y-m-d), concepto, docTipo, docNro, condIvaRec,
 *     total, noGravado, neto, exento, iva[] (tasa, base, importe), tributos[] (id, desc, base, alic, importe),
 *     asociados[] (tipo, ptoVta, nro, cuit, fecha).
 * @return array{resultado:string,cae:string,vto:string,obs:string[],errores:string[]}
 */
function litoral_arca_solicitar(PDO $pdo, array $f)
{
    $impIva = 0.0;
    $xIva = '';
    foreach ($f['iva'] ?? [] as $a) {
        $id = LIT_ARCA_IVA_ID[rtrim(rtrim(number_format((float)$a['tasa'], 2, '.', ''), '0'), '.')] ?? 0;
        if (!$id) {
            throw new RuntimeException('Tasa de IVA sin código ARCA: ' . $a['tasa']);
        }
        $impIva += round((float)$a['importe'], 2);
        $xIva .= '<ar:AlicIva><ar:Id>' . $id . '</ar:Id><ar:BaseImp>' . litoral_arca_n($a['base']) . '</ar:BaseImp>'
            . '<ar:Importe>' . litoral_arca_n($a['importe']) . '</ar:Importe></ar:AlicIva>';
    }
    $impTrib = 0.0;
    $xTrib = '';
    foreach ($f['tributos'] ?? [] as $t) {
        $impTrib += round((float)$t['importe'], 2);
        $xTrib .= '<ar:Tributo><ar:Id>' . (int)$t['id'] . '</ar:Id><ar:Desc>' . litoral_arca_x($t['desc']) . '</ar:Desc>'
            . '<ar:BaseImp>' . litoral_arca_n($t['base']) . '</ar:BaseImp><ar:Alic>' . litoral_arca_n($t['alic']) . '</ar:Alic>'
            . '<ar:Importe>' . litoral_arca_n($t['importe']) . '</ar:Importe></ar:Tributo>';
    }
    $xAsoc = '';
    foreach ($f['asociados'] ?? [] as $s) {
        $xAsoc .= '<ar:CbteAsoc><ar:Tipo>' . (int)$s['tipo'] . '</ar:Tipo><ar:PtoVta>' . (int)$s['ptoVta'] . '</ar:PtoVta>'
            . '<ar:Nro>' . (int)$s['nro'] . '</ar:Nro>'
            . (!empty($s['cuit']) ? '<ar:Cuit>' . preg_replace('/\D+/', '', $s['cuit']) . '</ar:Cuit>' : '')
            . (!empty($s['fecha']) ? '<ar:CbteFch>' . date('Ymd', strtotime($s['fecha'])) . '</ar:CbteFch>' : '')
            . '</ar:CbteAsoc>';
    }
    $concepto = (int)($f['concepto'] ?? 1);
    $fch = date('Ymd', strtotime((string)($f['fecha'] ?? 'today')));
    $serv = '';
    if ($concepto !== 1) {
        $serv = '<ar:FchServDesde>' . $fch . '</ar:FchServDesde><ar:FchServHasta>' . $fch . '</ar:FchServHasta>'
            . '<ar:FchVtoPago>' . $fch . '</ar:FchVtoPago>';
    }
    $det = '<ar:Concepto>' . $concepto . '</ar:Concepto>'
        . '<ar:DocTipo>' . (int)$f['docTipo'] . '</ar:DocTipo><ar:DocNro>' . preg_replace('/\D+/', '', (string)$f['docNro']) . '</ar:DocNro>'
        . '<ar:CbteDesde>' . (int)$f['nro'] . '</ar:CbteDesde><ar:CbteHasta>' . (int)$f['nro'] . '</ar:CbteHasta>'
        . '<ar:CbteFch>' . $fch . '</ar:CbteFch>'
        . '<ar:ImpTotal>' . litoral_arca_n($f['total']) . '</ar:ImpTotal>'
        . '<ar:ImpTotConc>' . litoral_arca_n($f['noGravado'] ?? 0) . '</ar:ImpTotConc>'
        . '<ar:ImpNeto>' . litoral_arca_n($f['neto']) . '</ar:ImpNeto>'
        . '<ar:ImpOpEx>' . litoral_arca_n($f['exento'] ?? 0) . '</ar:ImpOpEx>'
        . '<ar:ImpTrib>' . litoral_arca_n($impTrib) . '</ar:ImpTrib>'
        . '<ar:ImpIVA>' . litoral_arca_n($impIva) . '</ar:ImpIVA>'
        . $serv
        . '<ar:MonId>PES</ar:MonId><ar:MonCotiz>1</ar:MonCotiz><ar:CanMisMonExt>N</ar:CanMisMonExt>'
        . '<ar:CondicionIVAReceptorId>' . (int)$f['condIvaRec'] . '</ar:CondicionIVAReceptorId>'
        . ($xAsoc !== '' ? '<ar:CbtesAsoc>' . $xAsoc . '</ar:CbtesAsoc>' : '')
        . ($xTrib !== '' ? '<ar:Tributos>' . $xTrib . '</ar:Tributos>' : '')
        . ($xIva !== '' ? '<ar:Iva>' . $xIva . '</ar:Iva>' : '');
    $cuerpo = '<ar:FeCAEReq><ar:FeCabReq><ar:CantReg>1</ar:CantReg><ar:PtoVta>' . (int)$f['ptoVta'] . '</ar:PtoVta>'
        . '<ar:CbteTipo>' . (int)$f['tipo'] . '</ar:CbteTipo></ar:FeCabReq>'
        . '<ar:FeDetReq><ar:FECAEDetRequest>' . $det . '</ar:FECAEDetRequest></ar:FeDetReq></ar:FeCAEReq>';
    $r = litoral_arca_wsfe($pdo, 'FECAESolicitar', $cuerpo);
    $xp = $r['xp'];
    $obs = [];
    foreach ($xp->query('//*[local-name()="Observaciones"]/*[local-name()="Obs"]') as $o) {
        $obs[] = litoral_arca_nodo($xp, 'Code', $o) . ' · ' . litoral_arca_nodo($xp, 'Msg', $o);
    }
    $detResp = $xp->query('//*[local-name()="FECAEDetResponse"]')->item(0);
    $vto = $detResp ? litoral_arca_nodo($xp, 'CAEFchVto', $detResp) : '';
    return [
        'resultado' => $detResp ? litoral_arca_nodo($xp, 'Resultado', $detResp) : litoral_arca_nodo($xp, 'Resultado'),
        'cae' => $detResp ? litoral_arca_nodo($xp, 'CAE', $detResp) : '',
        'vto' => strlen($vto) === 8 ? substr($vto, 0, 4) . '-' . substr($vto, 4, 2) . '-' . substr($vto, 6, 2) : '',
        'obs' => $obs,
        'errores' => $r['errores'],
    ];
}

function litoral_arca_pem($bin, $tipo)
{
    if (strpos($bin, '-----BEGIN') !== false) {
        return $bin;
    }
    return "-----BEGIN {$tipo}-----\n" . chunk_split(base64_encode($bin), 64, "\n") . "-----END {$tipo}-----\n";
}

/**
 * .crt de ARCA + la .key con la que se pidió: se arma el .pfx con una clave al azar (se guarda cifrada como la de un .pfx).
 * @return array{0:string,1:string}
 */
function litoral_arca_pfx_desde_crt($crtB64, #[\SensitiveParameter] $keyB64, #[\SensitiveParameter] $keyClave)
{
    $crt = base64_decode($crtB64, true);
    $key = base64_decode($keyB64, true);
    if (!is_string($crt) || $crt === '' || strlen($crt) > 50000) {
        throw new RuntimeException('El archivo .crt no es válido.');
    }
    if (!is_string($key) || $key === '' || strlen($key) > 50000) {
        throw new RuntimeException('Falta la clave privada (.key) del certificado.');
    }
    $x = @openssl_x509_read(litoral_arca_pem($crt, 'CERTIFICATE'));
    if (!$x) {
        throw new RuntimeException('El .crt no se puede leer como certificado.');
    }
    $pk = @openssl_pkey_get_private(litoral_arca_pem($key, 'PRIVATE KEY'), $keyClave);
    if (!$pk && strpos($key, '-----BEGIN') === false) {
        $pk = @openssl_pkey_get_private(litoral_arca_pem($key, 'RSA PRIVATE KEY'), $keyClave);
    }
    if (!$pk) {
        throw new RuntimeException($keyClave === ''
            ? 'El .key no se puede leer. Si tiene clave, escribila en "Clave".'
            : 'El .key no se puede leer o la clave no es correcta.');
    }
    if (!openssl_x509_check_private_key($x, $pk)) {
        throw new RuntimeException('El .key no corresponde a ese .crt: tiene que ser la misma clave con la que se pidió el certificado en ARCA.');
    }
    $clave = bin2hex(random_bytes(16));
    $pfx = '';
    if (!openssl_pkcs12_export($x, $pfx, $pk, $clave)) {
        throw new RuntimeException('No se pudo armar el certificado con el .crt y el .key.');
    }
    return [$pfx, $clave];
}

// Datos empresa: alta/cambio/baja del certificado. $accion keep|set|quitar.
function litoral_arca_cfg_grabar(PDO $pdo, $emp, #[\SensitiveParameter] array $v, $cuitEmpresa)
{
    $modo = ((string)($v['eArcaModo'] ?? 'H')) === 'P' ? 'P' : 'H';
    $accion = (string)($v['eArcaAccion'] ?? 'keep');
    $cfg = litoral_arca_cfg($pdo, $emp);
    if ($accion === 'quitar') {
        $pdo->prepare('UPDATE empresa_arca SET pfx = NULL, pfx_clave = NULL, cert_cuit = NULL, cert_cn = NULL, cert_emisor = NULL,'
            . ' cert_vence = NULL, modo = ?, fec_mod = GETDATE(), usuario = ? WHERE emp_codigo = ?')
            ->execute([$modo, litoral_usuario(), $emp]);
        return;
    }
    if ($accion !== 'set') {
        if ($cfg && (int)$cfg['tiene_cert'] === 1) {
            $homo = stripos((string)$cfg['cert_emisor'], 'test') !== false;
            if ($homo !== ($modo === 'H')) {
                throw new RuntimeException($homo
                    ? 'El certificado cargado es de homologación: no se puede pasar a producción con él.'
                    : 'El certificado cargado es de producción: no se puede pasar a homologación con él.');
            }
        }
        if ($cfg) {
            $pdo->prepare('UPDATE empresa_arca SET modo = ?, fec_mod = GETDATE(), usuario = ? WHERE emp_codigo = ?')
                ->execute([$modo, litoral_usuario(), $emp]);
        } elseif ($modo !== 'H') {
            $pdo->prepare('INSERT INTO empresa_arca (emp_codigo, modo, usuario) VALUES (?, ?, ?)')
                ->execute([$emp, $modo, litoral_usuario()]);
        }
        return;
    }
    if ((string)($v['eArcaCrt'] ?? '') !== '') {
        [$pfx, $clave] = litoral_arca_pfx_desde_crt((string)$v['eArcaCrt'], (string)($v['eArcaKey'] ?? ''), (string)($v['eArcaClave'] ?? ''));
    } else {
        $pfx = base64_decode((string)($v['eArcaPfx'] ?? ''), true);
        if (!is_string($pfx) || $pfx === '' || strlen($pfx) > 50000) {
            throw new RuntimeException('El archivo del certificado no es válido.');
        }
        $clave = (string)($v['eArcaClave'] ?? '');
    }
    $o = litoral_arca_pfx_abrir($pfx, $clave);
    $info = litoral_arca_cert_info($o['cert']);
    if ($info['cuit'] !== preg_replace('/\D+/', '', (string)$cuitEmpresa)) {
        throw new RuntimeException('El certificado es del CUIT ' . $info['cuit'] . ' y la empresa tiene CUIT ' . $cuitEmpresa . '.');
    }
    if ($info['homo'] !== ($modo === 'H')) {
        throw new RuntimeException($info['homo']
            ? 'El certificado es de homologación: elegí el modo Homologación.'
            : 'El certificado es de producción: elegí el modo Producción.');
    }
    if ($info['vence'] && $info['vence'] < time()) {
        throw new RuntimeException('El certificado venció el ' . date('d/m/Y', $info['vence']) . '.');
    }
    if (!$cfg) {
        $pdo->prepare('INSERT INTO empresa_arca (emp_codigo, modo) VALUES (?, ?)')->execute([$emp, $modo]);
    }
    $nuevo = $o['pfx'];
    $st = $pdo->prepare('UPDATE empresa_arca SET pfx = ?, pfx_clave = ?, cert_cuit = ?, cert_cn = ?, cert_emisor = ?, cert_vence = ?,'
        . ' modo = ?, fec_mod = GETDATE(), usuario = ? WHERE emp_codigo = ?');
    $st->bindParam(1, $nuevo, PDO::PARAM_LOB, 0, PDO::SQLSRV_ENCODING_BINARY);
    $st->bindValue(2, litoral_arca_enc($clave));
    $st->bindValue(3, $info['cuit']);
    $st->bindValue(4, substr($info['cn'], 0, 120));
    $st->bindValue(5, substr($info['emisor'], 0, 120));
    $st->bindValue(6, $info['vence'] ? date('Y-m-d H:i:s', $info['vence']) : null);
    $st->bindValue(7, $modo);
    $st->bindValue(8, litoral_usuario());
    $st->bindValue(9, $emp);
    $st->execute();
    foreach (glob(litoral_arca_dir() . DIRECTORY_SEPARATOR . 'litoral_ta_' . $info['cuit'] . '_*.json') ?: [] as $f) {
        @unlink($f);
    }
}

function litoral_arca_estado(PDO $pdo, $emp)
{
    $cfg = litoral_arca_cfg($pdo, $emp);
    $tiene = $cfg && (int)$cfg['tiene_cert'] === 1;
    return [
        'modo' => $cfg ? (string)$cfg['modo'] : 'H',
        'tieneCert' => $tiene,
        'cuit' => $tiene ? (string)$cfg['cert_cuit'] : '',
        'cn' => $tiene ? (string)$cfg['cert_cn'] : '',
        'emisor' => $tiene ? (string)$cfg['cert_emisor'] : '',
        'vence' => $tiene && $cfg['cert_vence'] ? date('d/m/Y', strtotime((string)$cfg['cert_vence'])) : '',
    ];
}

/**
 * Constancia de inscripción (ws_sr_constancia_inscripcion · getPersona_v2).
 * El certificado tiene que tener ese servicio asociado en ARCA, aparte de wsfe.
 */
function litoral_arca_padron(PDO $pdo, $cuit)
{
    $c = litoral_arca_cred($pdo);
    $ta = litoral_arca_ta($pdo, 'ws_sr_constancia_inscripcion');
    $soap = '<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/" xmlns:a5="http://a5.soap.ws.server.puc.sr/">'
        . '<soapenv:Body><a5:getPersona_v2>'
        . '<token>' . litoral_arca_x($ta['token']) . '</token><sign>' . litoral_arca_x($ta['sign']) . '</sign>'
        . '<cuitRepresentada>' . $c['cuit'] . '</cuitRepresentada><idPersona>' . preg_replace('/\D+/', '', (string)$cuit) . '</idPersona>'
        . '</a5:getPersona_v2></soapenv:Body></soapenv:Envelope>';
    $xp = litoral_arca_xp(litoral_arca_http(LIT_ARCA_PADRON[$c['modo']], $soap, ''));
    $fault = litoral_arca_nodo($xp, 'faultstring');
    if ($fault !== '') {
        throw new RuntimeException('ARCA padrón: ' . $fault);
    }
    $dg = $xp->query('//*[local-name()="datosGenerales"]')->item(0);
    $errores = [];
    foreach ($xp->query('//*[local-name()="errorConstancia" or local-name()="errorRegimenGeneral" or local-name()="errorMonotributo"]/*[local-name()="error"]') as $e) {
        $errores[] = trim($e->textContent);
    }
    if (!$dg) {
        return ['encontrado' => false, 'errores' => $errores];
    }
    $razon = litoral_arca_nodo($xp, 'razonSocial', $dg);
    if ($razon === '') {
        $razon = trim(litoral_arca_nodo($xp, 'apellido', $dg) . ' ' . litoral_arca_nodo($xp, 'nombre', $dg));
    }
    $dom = $xp->query('.//*[local-name()="domicilioFiscal"]', $dg)->item(0);
    $impuestos = [];
    foreach ($xp->query('//*[local-name()="impuesto"]') as $i) {
        $impuestos[(int)litoral_arca_nodo($xp, 'idImpuesto', $i)] = litoral_arca_nodo($xp, 'descripcionImpuesto', $i);
    }
    $mono = $xp->query('//*[local-name()="datosMonotributo"]')->item(0);
    $categoria = $mono ? litoral_arca_nodo($xp, 'descripcionCategoria', $mono) : '';
    if (isset($impuestos[30])) {
        $cond = ['id' => '1', 'nom' => 'IVA Responsable Inscripto'];
    } elseif ($mono || isset($impuestos[20])) {
        $cond = ['id' => '6', 'nom' => 'Responsable Monotributo'];
    } elseif (isset($impuestos[32])) {
        $cond = ['id' => '5', 'nom' => 'IVA Exento'];
    } else {
        $cond = ['id' => '', 'nom' => 'Sin IVA ni monotributo informado'];
    }
    $act = [];
    foreach ($xp->query('//*[local-name()="actividad"]') as $a) {
        $act[] = trim(litoral_arca_nodo($xp, 'idActividad', $a) . ' · ' . litoral_arca_nodo($xp, 'descripcionActividad', $a));
    }
    return [
        'encontrado' => true,
        'cuit' => litoral_arca_nodo($xp, 'idPersona', $dg),
        'razon' => $razon,
        'tipo' => litoral_arca_nodo($xp, 'tipoPersona', $dg),
        'estado' => litoral_arca_nodo($xp, 'estadoClave', $dg),
        'condicion' => $cond,
        'categoria' => $categoria,
        'domicilio' => $dom ? trim(litoral_arca_nodo($xp, 'direccion', $dom)) : '',
        'localidad' => $dom ? trim(litoral_arca_nodo($xp, 'localidad', $dom)) : '',
        'cp' => $dom ? litoral_arca_nodo($xp, 'codPostal', $dom) : '',
        'provincia' => $dom ? litoral_arca_nodo($xp, 'descripcionProvincia', $dom) : '',
        'actividades' => array_values(array_unique($act)),
        'impuestos' => $impuestos,
        'errores' => $errores,
    ];
}

// "Probar conexión": servidores, acceso con el certificado y último número de cada talonario electrónico.
function litoral_arca_probar(PDO $pdo)
{
    $c = litoral_arca_cred($pdo);
    $out = ['modo' => $c['modo'], 'cuit' => $c['cuit'], 'servidores' => litoral_arca_dummy($c['modo'])];
    $ta = litoral_arca_ta($pdo);
    $out['accesoHasta'] = date('d/m/Y H:i', $ta['vence']);
    $tal = $pdo->query("SELECT tal_Cod, tal_Desc, pvta_fe, cod_tipo_afip FROM Talonarios WHERE ISNULL(cod_tipo_afip, '') NOT IN ('', '0', '000') AND ISNULL(pvta_fe, '') <> '' ORDER BY tal_Cod")->fetchAll();
    $out['talonarios'] = [];
    foreach ($tal as $t) {
        $tipo = (int)$t['cod_tipo_afip'];
        if (!in_array($tipo, [1, 2, 3, 6, 7, 8, 11, 12, 13], true)) {
            continue;
        }
        $row = ['tal' => trim((string)$t['tal_Cod']), 'desc' => trim((string)$t['tal_Desc']), 'pv' => (int)$t['pvta_fe'], 'tipo' => $tipo];
        try {
            $row['ultimo'] = litoral_arca_ultimo($pdo, $row['pv'], $tipo);
        } catch (Throwable $e) {
            $row['error'] = $e->getMessage();
        }
        $out['talonarios'][] = $row;
    }
    return $out;
}
