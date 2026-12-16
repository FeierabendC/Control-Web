<?php
/**
 * Consulta de comprobantes en ARCA (WSAA + WSFEv1 FECompConsultar), solo lectura.
 * Mismo certificado que usa FEAFIP en el POS (alias Operador5); no emite nada.
 * Ticket de acceso (TA) cacheado fuera del webroot y reutilizado hasta su vencimiento.
 */
if (!defined('ARCA_WSFE_INC')) {
    define('ARCA_WSFE_INC', 1);
}

const ARCA_CUIT = '30717305449';
const ARCA_CERT = 'C:\\Users\\Administrador\\Desktop\\Cursor\\Cesar\\Proyectos\\FEAFIP\\30717305449.crt';
const ARCA_KEY = 'C:\\Users\\Administrador\\Desktop\\Cursor\\Cesar\\Proyectos\\FEAFIP\\30717305449.key';
const ARCA_WSAA_URL = 'https://wsaa.afip.gov.ar/ws/services/LoginCms';
const ARCA_WSFE_URL = 'https://servicios1.afip.gov.ar/wsfev1/service.asmx';
const ARCA_CA_BUNDLE = 'C:\\wamp64\\apps\\phpmyadmin5.2.3\\vendor\\composer\\ca-bundle\\res\\cacert.pem';

function arca_cache_dir(): string
{
    $d = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'arca_cache';
    if (!is_dir($d)) {
        @mkdir($d, 0700, true);
    }
    return $d;
}

function arca_http(string $url, string $body, string $soapAction): string
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_CONNECTTIMEOUT => 12,
        CURLOPT_HTTPHEADER => [
            'Content-Type: text/xml; charset=utf-8',
            'SOAPAction: "' . $soapAction . '"',
        ],
        // Los servidores de ARCA usan claves DH cortas; OpenSSL 3 las rechaza con el nivel por defecto.
        CURLOPT_SSL_CIPHER_LIST => 'DEFAULT@SECLEVEL=1',
    ]);
    if (is_file(ARCA_CA_BUNDLE)) {
        curl_setopt($ch, CURLOPT_CAINFO, ARCA_CA_BUNDLE);
    }
    $resp = curl_exec($ch);
    $err = curl_error($ch);
    curl_close($ch);
    if ($resp === false) {
        throw new RuntimeException('Sin conexión con ARCA: ' . $err);
    }
    return (string)$resp;
}

function arca_xpath(string $xml): DOMXPath
{
    $doc = new DOMDocument();
    if (!@$doc->loadXML($xml)) {
        throw new RuntimeException('Respuesta de ARCA ilegible');
    }
    return new DOMXPath($doc);
}

function arca_nodo(DOMXPath $xp, string $name, ?DOMNode $ctx = null): string
{
    $n = $xp->query('.//*[local-name()="' . $name . '"]', $ctx ?? $xp->document)->item(0);
    return $n ? trim($n->textContent) : '';
}

/** @return array{token:string,sign:string,vence:int} */
function arca_ta(): array
{
    $file = arca_cache_dir() . DIRECTORY_SEPARATOR . 'ta_wsfe_' . ARCA_CUIT . '.json';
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
        . '</header><service>wsfe</service></loginTicketRequest>';

    $tmpIn = tempnam(sys_get_temp_dir(), 'tra');
    $tmpOut = tempnam(sys_get_temp_dir(), 'cms');
    file_put_contents($tmpIn, $tra);
    $ok = openssl_pkcs7_sign($tmpIn, $tmpOut, 'file://' . ARCA_CERT, ['file://' . ARCA_KEY, ''], [], PKCS7_BINARY);
    $smime = $ok ? (string)file_get_contents($tmpOut) : '';
    @unlink($tmpIn);
    @unlink($tmpOut);
    if (!$ok) {
        throw new RuntimeException('No se pudo firmar el pedido a ARCA: ' . openssl_error_string());
    }
    $partes = preg_split("/\r?\n\r?\n/", $smime, 2);
    $cms = preg_replace('/\s+/', '', $partes[1] ?? '');

    $soap = '<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/" '
        . 'xmlns:wsaa="http://wsaa.view.sua.dvadac.desein.afip.gov"><soapenv:Header/><soapenv:Body>'
        . '<wsaa:loginCms><wsaa:in0>' . $cms . '</wsaa:in0></wsaa:loginCms></soapenv:Body></soapenv:Envelope>';
    $resp = arca_http(ARCA_WSAA_URL, $soap, '');
    $xp = arca_xpath($resp);
    $fault = arca_nodo($xp, 'faultstring');
    if ($fault !== '') {
        if (stripos($fault, 'ya posee un TA valido') !== false) {
            throw new RuntimeException('ARCA: el certificado ya tiene un acceso vigente pedido desde otro equipo. Probá de nuevo más tarde.');
        }
        throw new RuntimeException('ARCA login: ' . $fault);
    }
    $ret = arca_nodo($xp, 'loginCmsReturn');
    $xp2 = arca_xpath($ret);
    $ta = [
        'token' => arca_nodo($xp2, 'token'),
        'sign' => arca_nodo($xp2, 'sign'),
        'vence' => (int)strtotime(arca_nodo($xp2, 'expirationTime')),
    ];
    if ($ta['token'] === '' || $ta['sign'] === '') {
        throw new RuntimeException('ARCA no devolvió el acceso');
    }
    file_put_contents($file, json_encode($ta));
    return $ta;
}

/** Código de comprobante ARCA para facturas. */
function arca_tipo_cbte(string $tipo, string $letra): int
{
    $map = ['FC' => ['A' => 1, 'B' => 6, 'C' => 11], 'ND' => ['A' => 2, 'B' => 7, 'C' => 12], 'NC' => ['A' => 3, 'B' => 8, 'C' => 13],
            'FCA' => ['A' => 201, 'B' => 206, 'C' => 211], 'NDA' => ['A' => 202, 'B' => 207, 'C' => 212], 'NCA' => ['A' => 203, 'B' => 208, 'C' => 213]];
    $t = $map[strtoupper(trim($tipo))][strtoupper(trim($letra))] ?? 0;
    if ($t === 0) {
        throw new RuntimeException('Tipo de comprobante sin código ARCA: ' . $tipo . ' ' . $letra);
    }
    return $t;
}

/**
 * FECompConsultar. Devuelve lo que ARCA tiene registrado del comprobante.
 */
function arca_consultar(int $cbteTipo, int $ptoVta, int $nro): array
{
    $ta = arca_ta();
    $soap = '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/" xmlns:ar="http://ar.gov.afip.dif.FEV1/">'
        . '<soap:Body><ar:FECompConsultar><ar:Auth>'
        . '<ar:Token>' . htmlspecialchars($ta['token'], ENT_XML1) . '</ar:Token>'
        . '<ar:Sign>' . htmlspecialchars($ta['sign'], ENT_XML1) . '</ar:Sign>'
        . '<ar:Cuit>' . ARCA_CUIT . '</ar:Cuit></ar:Auth>'
        . '<ar:FeCompConsReq><ar:CbteTipo>' . $cbteTipo . '</ar:CbteTipo>'
        . '<ar:CbteNro>' . $nro . '</ar:CbteNro><ar:PtoVta>' . $ptoVta . '</ar:PtoVta></ar:FeCompConsReq>'
        . '</ar:FECompConsultar></soap:Body></soap:Envelope>';
    $xp = arca_xpath(arca_http(ARCA_WSFE_URL, $soap, 'http://ar.gov.afip.dif.FEV1/FECompConsultar'));

    $errs = [];
    foreach ($xp->query('//*[local-name()="Errors"]/*[local-name()="Err"]') as $e) {
        $errs[] = arca_nodo($xp, 'Code', $e) . ' ' . arca_nodo($xp, 'Msg', $e);
    }
    $rg = $xp->query('//*[local-name()="ResultGet"]')->item(0);
    if (!$rg) {
        return ['encontrado' => false, 'error' => $errs ? implode(' · ', $errs) : 'ARCA no devolvió datos'];
    }
    $tributos = [];
    foreach ($xp->query('.//*[local-name()="Tributo"]', $rg) as $t) {
        $tributos[] = [
            'id' => arca_nodo($xp, 'Id', $t),
            'desc' => arca_nodo($xp, 'Desc', $t),
            'base' => (float)arca_nodo($xp, 'BaseImp', $t),
            'alic' => (float)arca_nodo($xp, 'Alic', $t),
            'importe' => (float)arca_nodo($xp, 'Importe', $t),
        ];
    }
    $tasas = [3 => 0.0, 4 => 10.5, 5 => 21.0, 6 => 27.0, 8 => 5.0, 9 => 2.5];
    $alicuotas = [];
    foreach ($xp->query('.//*[local-name()="AlicIva"]', $rg) as $t) {
        $id = (int)arca_nodo($xp, 'Id', $t);
        $alicuotas[] = [
            'id' => $id,
            'tasa' => $tasas[$id] ?? null,
            'base' => (float)arca_nodo($xp, 'BaseImp', $t),
            'importe' => (float)arca_nodo($xp, 'Importe', $t),
        ];
    }
    $f = arca_nodo($xp, 'CbteFch', $rg);
    $v = arca_nodo($xp, 'FchVto', $rg);
    return [
        'encontrado' => true,
        'cae' => arca_nodo($xp, 'CodAutorizacion', $rg),
        'cae_vto' => strlen($v) === 8 ? substr($v, 6, 2) . '/' . substr($v, 4, 2) . '/' . substr($v, 0, 4) : $v,
        'fecha' => strlen($f) === 8 ? substr($f, 0, 4) . '-' . substr($f, 4, 2) . '-' . substr($f, 6, 2) : $f,
        'doc_tipo' => arca_nodo($xp, 'DocTipo', $rg),
        'doc_nro' => arca_nodo($xp, 'DocNro', $rg),
        'total' => (float)arca_nodo($xp, 'ImpTotal', $rg),
        'neto' => (float)arca_nodo($xp, 'ImpNeto', $rg),
        'iva' => (float)arca_nodo($xp, 'ImpIVA', $rg),
        'trib' => (float)arca_nodo($xp, 'ImpTrib', $rg),
        'exento' => (float)arca_nodo($xp, 'ImpOpEx', $rg),
        'no_gravado' => (float)arca_nodo($xp, 'ImpTotConc', $rg),
        'tributos' => $tributos,
        'alicuotas' => $alicuotas,
        'resultado' => arca_nodo($xp, 'Resultado', $rg),
        'error' => $errs ? implode(' · ', $errs) : '',
    ];
}
