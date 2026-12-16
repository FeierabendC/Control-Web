<?php
/**
 * Comparador de precios contra la competencia (lista 005 de Barrios vs tiendas online de Posadas).
 * Solo lee SBDABSRL; los vínculos, precios e historial viven en un SQLite propio fuera de www.
 */

date_default_timezone_set('America/Argentina/Buenos_Aires');

const CP_DB = 'C:\\wamp64\\menu_cfg\\comparador_precios.sqlite';
const CP_LISTA = '005';
const CP_MARGEN = 5.0;
const CP_TOP = 50;
const CP_DEPOSITO = '000';
const CP_UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Safari/537.36';

/** Precio que se compara: el de contado de cada tienda (Anyway descuenta en efectivo; Cyberlink publica contado/transferencia). */
const CP_COMPETIDORES = [
    'em' => ['nombre' => 'Electromisiones', 'base' => 'https://www.electromisiones.com.ar', 'nota' => 'precio publicado'],
    'aw' => ['nombre' => 'Anyway', 'base' => 'https://anyway.com.ar', 'nota' => 'precio pagando en efectivo'],
    'cy' => ['nombre' => 'Cyberlink', 'base' => 'https://cyberlink.com.ar', 'nota' => 'contado efectivo / transferencia'],
    // MercadoLibre bloquea las consultas desde acá; Precialo agrupa sus publicaciones nuevas por producto y da la más barata.
    'ml' => ['nombre' => 'MercadoLibre', 'base' => 'https://precialo.com.ar', 'nota' => 'la publicación nueva más barata (vía Precialo)', 'auto' => true],
];

/** Palabras que delatan un accesorio o repuesto del producto buscado (si no están en nuestra descripción). */
const CP_ACCESORIOS = ['tinta', 'tintas', 'toner', 'cartucho', 'cartuchos', 'botella', 'drum', 'tambor', 'funda', 'protector', 'repuesto',
    'cargador', 'bateria', 'soporte', 'carcasa', 'compatible', 'adaptador', 'estuche', 'vidrio', 'film', 'templado', 'cabezal',
    'rodillo', 'fusor', 'chip', 'reset', 'usado', 'reacondicionado', 'sublimacion', 'curso', 'skin', 'sticker', 'alternativo',
    'alternativa', 'recarga', 'generico', 'pack', 'packs'];

function cp_es_auto(string $comp): bool
{
    return !empty(CP_COMPETIDORES[$comp]['auto']);
}

const CP_MARCAS = ['KINGSTON', 'EPSON', 'BROTHER', 'HP', 'LENOVO', 'SAMSUNG', 'LOGITECH', 'HIKVISION', 'HIKSEMI', 'PANTUM', 'GIGABYTE',
    'WD', 'WESTERN', 'ACER', 'DELL', 'MSI', 'ASUS', 'VIEWSONIC', '3NSTAR', 'GLOBAL', 'INTEL', 'AMD', 'CRUCIAL', 'BANGHO', 'FURUKAWA',
    'BOREAL', 'TP-LINK', 'TPLINK', 'SENTEY', 'GENIUS', 'NISUTA', 'NETMAK', 'REDRAGON', 'THERMALTAKE', 'ADATA', 'LEXAR', 'SEAGATE',
    'TOSHIBA', 'XPG', 'CORSAIR', 'AULA', 'TRV', 'GADNIC', 'NOGA', 'PHILIPS', 'LG', 'XIAOMI', 'MOTOROLA', 'CANON', 'XEROX', 'LEXMARK',
    'KYOCERA', 'RICOH', 'MERCUSYS', 'UBIQUITI', 'MIKROTIK', 'APC', 'GFAST', 'KELYX', 'CX', 'PERFORMANCE', 'MEMOX', 'SOUL', 'SKYWAY',
    'APPLE', 'JBL', 'SONY', 'BGH', 'NOBLEX', 'PHILCO', 'TCL', 'HISENSE', 'DAHUA', 'EZVIZ', 'IMOU', 'TENDA', 'MAGNA', 'COOLER',
    'BIOSTAR', 'ASROCK', 'PNY', 'MARKVISION', 'TEROS', 'LYONN', 'ENOVA', 'EXO', 'POSITIVO', 'NETAC', 'PATRIOT', 'TEAMGROUP'];

const CP_VACIAS = ['de', 'con', 'para', 'y', 'x', 'en', 'la', 'el', 'los', 'las', 'un', 'una', 'p', 'c', 'mas', 'sin', 'por', 'kit',
    'color', 'negro', 'negra', 'blanco', 'blanca', 'nuevo', 'original', 'alt', 'o'];

function cp_db(): PDO
{
    static $db = null;
    if ($db) {
        return $db;
    }
    if (!is_dir(dirname(CP_DB)) && !mkdir(dirname(CP_DB), 0775, true)) {
        throw new RuntimeException('No se pudo crear la carpeta de configuración.');
    }
    $db = new PDO('sqlite:' . CP_DB, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $db->exec('PRAGMA busy_timeout = 8000');
    $db->exec('PRAGMA journal_mode = WAL');
    $db->exec("CREATE TABLE IF NOT EXISTS articulos (cod TEXT PRIMARY KEY, origen TEXT, agregado_por TEXT, agregado_el TEXT)");
    $db->exec("CREATE TABLE IF NOT EXISTS vinculos (cod TEXT, comp TEXT, estado TEXT, url TEXT, ext_id TEXT, titulo TEXT,
        precio REAL, precio_lista REAL, disponible INTEGER, actualizado_el TEXT, error TEXT, vinculado_por TEXT, vinculado_el TEXT,
        PRIMARY KEY (cod, comp))");
    $db->exec("CREATE TABLE IF NOT EXISTS historial (cod TEXT, comp TEXT, fecha TEXT, precio REAL, precio_lista REAL, disponible INTEGER)");
    $db->exec("CREATE INDEX IF NOT EXISTS ix_hist ON historial (cod, comp, fecha)");
    $db->exec("CREATE TABLE IF NOT EXISTS sugerencias (cod TEXT, comp TEXT, json TEXT, buscado_el TEXT, PRIMARY KEY (cod, comp))");
    $db->exec("CREATE TABLE IF NOT EXISTS consultas (cod TEXT, comp TEXT, q TEXT, puesta_por TEXT, puesta_el TEXT, PRIMARY KEY (cod, comp))");
    $db->exec("CREATE TABLE IF NOT EXISTS meta (k TEXT PRIMARY KEY, v TEXT)");
    return $db;
}

function cp_sql(): PDO
{
    static $pdo = null;
    if ($pdo) {
        return $pdo;
    }
    $pdo = new PDO('sqlsrv:Server=serversql;Database=SBDABSRL;TrustServerCertificate=yes;LoginTimeout=12', 'sa', '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::SQLSRV_ATTR_QUERY_TIMEOUT => 60,
    ]);
    $pdo->exec('SET LOCK_TIMEOUT 5000');
    return $pdo;
}

function cp_txt($v): string
{
    $s = trim((string)($v ?? ''));
    return ($s !== '' && !mb_check_encoding($s, 'UTF-8')) ? mb_convert_encoding($s, 'UTF-8', 'Windows-1252') : $s;
}

/** Los más facturados (unidades × lista 005) de los últimos 90 días en RT / RT1 / REN; sin PC armadas propias ni códigos comodín. */
function cp_top_vendidos(int $n = CP_TOP): array
{
    $st = cp_sql()->query("
        SELECT TOP $n RTRIM(m.mstart_CodGen) cod
        FROM MovStock m WITH (NOLOCK)
        JOIN CabMovS c WITH (NOLOCK) ON c.cms_ID = m.mstcms_ID
        JOIN Articulos a WITH (NOLOCK) ON a.art_CodGen = m.mstart_CodGen
        JOIN ListaPrec l WITH (NOLOCK) ON l.lprart_CodGen = m.mstart_CodGen AND RTRIM(l.lprdlp_Cod) = '" . CP_LISTA . "'
        WHERE RTRIM(c.cmstco_Cod) IN ('RT', 'RT1', 'REN') AND c.cms_FComp >= DATEADD(day, -90, GETDATE())
          AND l.lpr_Precio > 0 AND LEN(RTRIM(m.mstart_CodGen)) > 3
          AND a.art_DescGen NOT LIKE 'PC ARMADA%'
        GROUP BY m.mstart_CodGen, l.lpr_Precio
        HAVING SUM(m.mst_CantUM1) < 0
        ORDER BY -SUM(m.mst_CantUM1) * l.lpr_Precio DESC");
    return array_column($st->fetchAll(), 'cod');
}

/** Habilitados para venta, con stock en el depósito 000 y precio en la lista 005. */
function cp_articulos_stock(): array
{
    $st = cp_sql()->query("
        SELECT RTRIM(a.art_CodGen) cod
        FROM Stock s WITH (NOLOCK)
        JOIN Articulos a WITH (NOLOCK) ON a.art_CodGen = s.stkart_CodGen
        JOIN ListaPrec l WITH (NOLOCK) ON l.lprart_CodGen = a.art_CodGen AND RTRIM(l.lprdlp_Cod) = '" . CP_LISTA . "'
        WHERE RTRIM(s.stkdep_Cod) = '" . CP_DEPOSITO . "' AND s.stk_CantUM1 > 0 AND a.art_CircVta = 1 AND l.lpr_Precio > 0
          AND LEN(RTRIM(a.art_CodGen)) > 3 AND a.art_DescGen NOT LIKE 'PC ARMADA%'");
    return $st->fetchAll(PDO::FETCH_COLUMN);
}

/**
 * Deja en el listado los artículos con stock: suma los nuevos y saca los que se quedaron sin stock.
 * Los agregados a mano no se tocan; los vínculos de los que salen quedan guardados por si vuelven.
 */
function cp_sincronizar(string $usuario, int $cadaSeg = 3600): ?array
{
    $db = cp_db();
    $ult = $db->query("SELECT v FROM meta WHERE k = 'sincronizado_el'")->fetchColumn();
    if ($ult && time() - strtotime($ult) < $cadaSeg) {
        return null;
    }
    $conStock = array_flip(cp_articulos_stock());
    $actual = $db->query('SELECT cod, origen FROM articulos')->fetchAll(PDO::FETCH_KEY_PAIR);
    $ahora = date('Y-m-d H:i:s');
    $n = ['nuevos' => 0, 'quitados' => 0];
    $db->beginTransaction();
    $ins = $db->prepare('INSERT OR IGNORE INTO articulos (cod, origen, agregado_por, agregado_el) VALUES (?, ?, ?, ?)');
    foreach ($conStock as $cod => $_) {
        if (!isset($actual[$cod])) {
            $ins->execute([$cod, 'stock', $usuario, $ahora]);
            $n['nuevos']++;
        }
    }
    $del = $db->prepare('DELETE FROM articulos WHERE cod = ?');
    foreach ($actual as $cod => $origen) {
        if ($origen !== 'manual' && !isset($conStock[$cod])) {
            $del->execute([$cod]);
            $n['quitados']++;
        }
    }
    $db->prepare("INSERT OR REPLACE INTO meta (k, v) VALUES ('sincronizado_el', ?)")->execute([$ahora]);
    $db->commit();
    return $n;
}

function cp_agregar(string $cod, string $usuario): void
{
    if (!cp_nuestros([$cod])) {
        throw new RuntimeException('El artículo no existe.');
    }
    cp_db()->prepare('INSERT OR IGNORE INTO articulos (cod, origen, agregado_por, agregado_el) VALUES (?, ?, ?, ?)')
        ->execute([$cod, 'manual', $usuario, date('Y-m-d H:i:s')]);
}

/** Saca el artículo del listado; sus vínculos quedan por si se vuelve a agregar. */
function cp_quitar(string $cod): void
{
    cp_db()->prepare('DELETE FROM articulos WHERE cod = ?')->execute([$cod]);
}

/** Descripción y precio de lista 005 de los códigos pedidos. */
function cp_nuestros(array $cods): array
{
    $out = [];
    foreach (array_chunk(array_values(array_unique($cods)), 200) as $lote) {
        $ph = implode(',', array_fill(0, count($lote), '?'));
        $st = cp_sql()->prepare("
            SELECT RTRIM(a.art_CodGen) cod, RTRIM(a.art_DescGen) descr, CAST(l.lpr_Precio AS float) precio,
                   CONVERT(varchar(19), l.lpr_FecMod, 120) fmod,
                   ISNULL(RTRIM(d1.da1_Desc), '(sin rubro)') rubro, ISNULL(RTRIM(d2.da2_Desc), '(sin subrubro)') subrubro
            FROM Articulos a WITH (NOLOCK)
            LEFT JOIN ListaPrec l WITH (NOLOCK) ON l.lprart_CodGen = a.art_CodGen AND RTRIM(l.lprdlp_Cod) = '" . CP_LISTA . "'
            LEFT JOIN Defi1Art d1 WITH (NOLOCK) ON d1.da1_Cod = a.artda1_Cod
            LEFT JOIN Defi2Art d2 WITH (NOLOCK) ON d2.da2_Cod = a.artda2_Cod
            WHERE RTRIM(a.art_CodGen) IN ($ph)");
        $st->execute($lote);
        foreach ($st->fetchAll() as $r) {
            $r['descr'] = cp_txt($r['descr']);
            $r['rubro'] = cp_txt($r['rubro']);
            $r['subrubro'] = cp_txt($r['subrubro']);
            $out[$r['cod']] = $r;
        }
    }
    return $out;
}

function cp_buscar_nuestros(string $q): array
{
    $q = trim($q);
    if (mb_strlen($q) < 2) {
        return [];
    }
    $st = cp_sql()->prepare("
        SELECT TOP 25 RTRIM(a.art_CodGen) cod, RTRIM(a.art_DescGen) descr, CAST(l.lpr_Precio AS float) precio
        FROM Articulos a WITH (NOLOCK)
        JOIN ListaPrec l WITH (NOLOCK) ON l.lprart_CodGen = a.art_CodGen AND RTRIM(l.lprdlp_Cod) = '" . CP_LISTA . "'
        WHERE l.lpr_Precio > 0 AND (a.art_CodGen LIKE ? OR a.art_DescGen LIKE ?)
        ORDER BY a.art_DescGen");
    $like = '%' . str_replace(['%', '_'], ['[%]', '[_]'], $q) . '%';
    $st->execute([$like, $like]);
    return array_map(static function ($r) {
        $r['descr'] = cp_txt($r['descr']);
        return $r;
    }, $st->fetchAll());
}

// ---------- HTTP y parseo ----------

function cp_get(string $url): string
{
    for ($intento = 0; ; $intento++) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5,
            CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 25, CURLOPT_USERAGENT => CP_UA,
            CURLOPT_HTTPHEADER => ['Accept-Language: es-AR,es;q=0.9'], CURLOPT_ENCODING => '',
            CURLOPT_CAINFO => 'C:\\wamp64\\litoral_vendor\\cacert.pem',
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($code !== 429 || $intento >= 3) {
            break;
        }
        sleep(4 * ($intento + 1));
    }
    if ($body === false || $code >= 400) {
        throw new RuntimeException('No respondió (' . ($err ?: 'HTTP ' . $code) . ')');
    }
    return (string)$body;
}

/** "$ 171.098" → 171098 ; "$140.260,10" → 140260.10 ; "126234.09" → 126234.09 */
function cp_num(string $s): ?float
{
    $s = preg_replace('/[^\d.,]/', '', $s);
    if ($s === '') {
        return null;
    }
    if (strpos($s, ',') !== false) {
        $s = str_replace(['.', ','], ['', '.'], $s);
    } elseif (preg_match('/^\d{1,3}(\.\d{3})+$/', $s)) {
        $s = str_replace('.', '', $s);
    }
    return is_numeric($s) ? (float)$s : null;
}

function cp_html_txt(string $s): string
{
    return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
}

/** @return array<int,array{ext_id:string,titulo:string,url:string,precio:?float}> */
function cp_buscar_comp(string $comp, string $q): array
{
    $base = CP_COMPETIDORES[$comp]['base'];
    $out = [];
    if ($comp === 'em') {
        $h = cp_get($base . '/busqueda?controller=search&s=' . rawurlencode($q));
        foreach (array_slice(explode('data-id-product="', $h), 1) as $chunk) {
            if (!preg_match('/^(\d+)/', $chunk, $id) || !preg_match('/product-title"><a href="([^"]+)">(.*?)<\/a>/s', $chunk, $t)) {
                continue;
            }
            preg_match('/class="price"[^>]*>\s*([^<]+)</', $chunk, $p);
            $out[$id[1]] = ['ext_id' => $id[1], 'titulo' => cp_html_txt($t[2]), 'url' => html_entity_decode($t[1]), 'precio' => isset($p[1]) ? cp_num($p[1]) : null];
        }
    } elseif ($comp === 'aw') {
        $h = cp_get($base . '/buscador/?s=' . rawurlencode($q));
        if (preg_match_all("/<a\s+href='(\/ficha-[^']+)'\s+data-id='(\d+)'\s+data-title='([^']*)'/", $h, $mm, PREG_SET_ORDER)) {
            foreach ($mm as $m) {
                preg_match('/price-id-' . $m[2] . '">\s*([^<]+)</', $h, $p);
                $out[$m[2]] = ['ext_id' => $m[2], 'titulo' => cp_html_txt($m[3]), 'url' => $base . $m[1], 'precio' => isset($p[1]) ? cp_num($p[1]) : null];
            }
        }
    } elseif ($comp === 'cy') {
        $j = json_decode(cp_get($base . '/search/suggest.json?q=' . rawurlencode($q) . '&resources%5Btype%5D=product&resources%5Blimit%5D=10'), true);
        foreach ($j['resources']['results']['products'] ?? [] as $p) {
            $url = $base . strtok((string)$p['url'], '?');
            $out[(string)$p['id']] = ['ext_id' => (string)$p['id'], 'titulo' => cp_html_txt((string)$p['title']), 'url' => $url, 'precio' => cp_num((string)$p['price'])];
        }
    }
    return array_values($out);
}

/** Precio de contado, de lista y disponibilidad desde la página del producto. */
function cp_precio_comp(string $comp, string $url): array
{
    if ($comp === 'cy') {
        // Shopify corta con 429 las páginas de producto pedidas desde PHP; el buscador sí responde.
        $handle = basename(rtrim((string)parse_url($url, PHP_URL_PATH), '/'));
        $q = rawurlencode(str_replace('-', ' ', $handle));
        $j = json_decode(cp_get(CP_COMPETIDORES['cy']['base'] . '/search/suggest.json?q=' . $q . '&resources%5Btype%5D=product&resources%5Blimit%5D=10'), true);
        foreach ($j['resources']['results']['products'] ?? [] as $p) {
            if (($p['handle'] ?? '') === $handle) {
                return ['precio' => cp_num((string)$p['price']), 'precio_lista' => null, 'disponible' => !empty($p['available']) ? 1 : 0, 'titulo' => cp_html_txt((string)$p['title'])];
            }
        }
        throw new RuntimeException('El producto ya no aparece en la tienda');
    }
    $h = cp_get($url);
    $disp = preg_match('#schema\.org/OutOfStock#i', $h) ? 0 : (preg_match('#schema\.org/InStock#i', $h) ? 1 : null);
    $titulo = preg_match('/<h1[^>]*>(.*?)<\/h1>/s', $h, $t) ? cp_html_txt($t[1]) : '';
    if ($comp === 'em') {
        if (preg_match('/current-price-value" content="([\d.]+)"/', $h, $m) || preg_match('/"price"\s*:\s*"?([\d.]+)/', $h, $m)) {
            return ['precio' => (float)$m[1], 'precio_lista' => null, 'disponible' => $disp, 'titulo' => $titulo];
        }
    } elseif ($comp === 'aw') {
        $lista = null;
        $efectivo = preg_match('/id="MDPPrecio">\s*([^<]+)</', $h, $m) ? cp_num($m[1]) : null;
        if ($efectivo === null && preg_match('/"offers"\s*:\s*\{[^}]*?"price"\s*:\s*"([\d.]+)"/', $h, $m)) {
            $efectivo = (float)$m[1];
        }
        if (preg_match('/price-id-\d+">\s*([^<]+)</', $h, $m)) {
            $lista = cp_num($m[1]);
        } elseif (preg_match_all('/"price"\s*:\s*"([\d.]+)"/', $h, $mm)) {
            $lista = max(array_map('floatval', $mm[1]));
        }
        if ($efectivo !== null || $lista !== null) {
            return ['precio' => $efectivo ?? $lista, 'precio_lista' => $lista, 'disponible' => $disp, 'titulo' => $titulo];
        }
    }
    throw new RuntimeException('No se encontró el precio en la página');
}

// ---------- Emparejamiento ----------

function cp_tokens(string $s): array
{
    $s = mb_strtolower(cp_txt($s), 'UTF-8');
    $s = strtr($s, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ñ' => 'n', '´' => '', '`' => '', '"' => ' ', '″' => ' ']);
    $s = preg_replace('/(\d)\s+(gb|tb|mb|w|mhz|ghz|hz|va|mp|mm|ml|m|grs|gr)\b/', '$1$2', $s);
    $s = preg_replace('/(\d)grs\b/', '$1gr', $s);
    $t = preg_split('/[^a-z0-9]+/', $s, -1, PREG_SPLIT_NO_EMPTY);
    // Modelos escritos "PD-219", "PD 219" o "PD219" → también "pd219".
    if (preg_match_all('/\b([a-z]{1,4})[\s-]?(\d{2,}[a-z]{0,3})\b/', $s, $mm, PREG_SET_ORDER)) {
        foreach ($mm as $m) {
            if (!preg_match('/^\d+(gb|tb|mb|w|mhz|ghz|hz|va|mp|mm|ml|m|gr|mts|cm|kg|v|mah)$/', $m[2])) {
                $t[] = $m[1] . $m[2];
            }
        }
    }
    // "16G 512G" de nuestras descripciones = 16gb / 512gb ("5g" de celulares queda igual).
    $t = array_map(static fn($x) => preg_match('/^(\d+)g$/', $x, $m) && (int)$m[1] >= 4 ? $m[1] . 'gb' : $x, $t);
    return array_values(array_unique(array_filter($t, static fn($x) => !in_array($x, CP_VACIAS, true) && $x !== '')));
}

/** Igual o, para palabras largas sin números, mismo comienzo (multifuncion ≈ multifuncional). */
function cp_token_en(string $t, array $suyos): bool
{
    if (isset($suyos[$t])) {
        return true;
    }
    if (strlen($t) >= 6 && !preg_match('/\d/', $t)) {
        foreach ($suyos as $s => $_) {
            if (strncmp($s, $t, 6) === 0) {
                return true;
            }
        }
    }
    return false;
}

/** Búsquedas cortas a probar en cada tienda (sus buscadores exigen todas las palabras). */
function cp_consultas(string $descr, string $cod): array
{
    $words = preg_split('/[\s\/,]+/', strtoupper(cp_txt($descr)), -1, PREG_SPLIT_NO_EMPTY);
    $marca = '';
    foreach ($words as $w) {
        if (in_array($w, CP_MARCAS, true)) {
            $marca = $w;
            break;
        }
    }
    $modelos = [];
    foreach ($words as $w) {
        $w = trim($w, "()`'\".");
        if (strlen($w) >= 3 && preg_match('/\d/', $w) && preg_match('/[A-Z]/', $w) && !preg_match('/^\d+(GB|TB|MB|W|MHZ|GHZ|HZ|VA|MP|ML|MM|RAM)$/', $w)) {
            $modelos[] = $w;
        }
    }
    $cap = [];
    foreach ($words as $w) {
        if (preg_match('/^\d+(GB|TB)$/', $w)) {
            $cap[] = $w;
        }
    }
    $sig = array_values(array_filter($words, static fn($w) => !in_array(strtolower($w), CP_VACIAS, true) && strlen($w) > 1));
    $q = [];
    if ($marca && $modelos) {
        $q[] = $marca . ' ' . $modelos[0];
    }
    if ($modelos) {
        $q[] = $modelos[0];
    }
    if ($marca && $cap) {
        $q[] = $marca . ' ' . $cap[0];
    }
    if (preg_match('/[A-Z]/i', $cod) && preg_match('/\d/', $cod) && strlen($cod) >= 5) {
        $q[] = $cod;
    }
    $q[] = implode(' ', array_slice($sig, 0, 3));
    return array_values(array_unique(array_filter(array_map('trim', $q))));
}

/** 0..1: cuánto del artículo nuestro aparece en el título del otro (los tokens con números pesan triple). */
function cp_puntaje(string $nuestro, string $suyo): float
{
    $a = cp_tokens($nuestro);
    $b = array_flip(cp_tokens($suyo));
    $tot = 0;
    $hit = 0;
    foreach ($a as $t) {
        $w = preg_match('/\d/', $t) ? 3 : 1;
        $tot += $w;
        if (cp_token_en($t, $b)) {
            $hit += $w;
        }
    }
    return $tot ? round($hit / $tot, 3) : 0.0;
}

function cp_sugerir(string $cod, string $descr, string $comp): array
{
    $cand = [];
    $errores = [];
    foreach (cp_consultas($descr, $cod) as $i => $q) {
        if ($i >= 3 && count($cand) >= 4) {
            break;
        }
        try {
            foreach (cp_buscar_comp($comp, $q) as $c) {
                $cand[$c['ext_id']] ??= $c + ['consulta' => $q];
            }
        } catch (Throwable $e) {
            $errores[] = $e->getMessage();
        }
        if (count($cand) >= 8) {
            break;
        }
        usleep(400000);
    }
    foreach ($cand as &$c) {
        $c['puntaje'] = cp_puntaje($descr, $c['titulo']);
    }
    unset($c);
    usort($cand, static fn($x, $y) => $y['puntaje'] <=> $x['puntaje']);
    $cand = array_slice(array_values($cand), 0, 6);
    $db = cp_db();
    $db->prepare('INSERT OR REPLACE INTO sugerencias (cod, comp, json, buscado_el) VALUES (?, ?, ?, ?)')
        ->execute([$cod, $comp, json_encode(['candidatos' => $cand, 'errores' => $errores], JSON_UNESCAPED_UNICODE), date('Y-m-d H:i:s')]);
    return ['candidatos' => $cand, 'errores' => $errores];
}

// ---------- Vínculos y precios ----------

function cp_vincular(string $cod, string $comp, string $url, string $extId, string $titulo, string $usuario): array
{
    $info = cp_precio_comp($comp, $url);
    $ahora = date('Y-m-d H:i:s');
    $db = cp_db();
    $db->prepare('INSERT OR REPLACE INTO vinculos (cod, comp, estado, url, ext_id, titulo, precio, precio_lista, disponible, actualizado_el, error, vinculado_por, vinculado_el)
        VALUES (?, ?, \'ok\', ?, ?, ?, ?, ?, ?, ?, NULL, ?, ?)')
        ->execute([$cod, $comp, $url, $extId, $titulo !== '' ? $titulo : $info['titulo'], $info['precio'], $info['precio_lista'], $info['disponible'], $ahora, $usuario, $ahora]);
    $db->prepare('INSERT INTO historial (cod, comp, fecha, precio, precio_lista, disponible) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$cod, $comp, $ahora, $info['precio'], $info['precio_lista'], $info['disponible']]);
    return $info;
}

function cp_no_vende(string $cod, string $comp, string $usuario): void
{
    $ahora = date('Y-m-d H:i:s');
    cp_db()->prepare('INSERT OR REPLACE INTO vinculos (cod, comp, estado, vinculado_por, vinculado_el) VALUES (?, ?, \'no_vende\', ?, ?)')
        ->execute([$cod, $comp, $usuario, $ahora]);
}

function cp_desvincular(string $cod, string $comp): void
{
    cp_db()->prepare('DELETE FROM vinculos WHERE cod = ? AND comp = ?')->execute([$cod, $comp]);
}

// ---------- MercadoLibre vía Precialo ----------

/** Productos de catálogo con publicaciones nuevas en MercadoLibre; precio = la publicación más barata de cada uno. */
function cp_ml_buscar(string $q): array
{
    $j = json_decode(cp_get('https://precialo.com.ar/gw/search/v3/filter/light?term=' . rawurlencode($q)
        . '&limit=15&sortBy=most_relevant&webDomains=sales-channel-mercado-libre'), true);
    if (!is_array($j)) {
        throw new RuntimeException('Precialo no respondió bien');
    }
    $out = [];
    foreach ($j as $p) {
        $pub = null;
        foreach ($p['publications'] ?? [] as $x) {
            if (($x['webDomain']['slug'] ?? '') === 'sales-channel-mercado-libre') {
                $pub = $x;
                break;
            }
        }
        if (!$pub || empty($p['slug'])) {
            continue;
        }
        $out[$p['slug']] = ['ext_id' => $p['slug'], 'titulo' => cp_html_txt((string)$p['name']), 'url' => 'https://precialo.com.ar/p/' . $p['slug'],
            'precio' => (float)$pub['price'], 'publicaciones' => (int)($p['publicationsCount'] ?? 0), 'vendedor' => (string)($pub['store']['name'] ?? ''),
            'precialo_el' => substr((string)($p['lastProcessedAt'] ?? ''), 0, 10)];
    }
    return $out;
}

/** null si sirve; si no, el motivo por el que no es el mismo producto. */
/** Pulgadas mencionadas: 24", 21.5'', 32´, 24 pulgadas. */
function cp_pulgadas(string $s): array
{
    preg_match_all('/\b(\d{2}(?:[.,]\d)?)\s*(?:"|\'\'|´|`|″|pulgadas|pulg\b|in\b)/iu', cp_txt($s), $m);
    return array_values(array_unique(array_map(static fn($x) => str_replace(',', '.', $x), $m[1])));
}

function cp_ml_descarte(string $descr, string $titulo, string $cod = ''): ?string
{
    $nuestros = cp_tokens($descr);
    $suyos = array_flip(cp_tokens($titulo));
    $esNuestro = array_flip($nuestros);
    // Nuestro código suele ser el part number del fabricante (LS24D300GALXZB): si la publicación lo trae, es el mismo modelo.
    $codNorm = strtolower(preg_replace('/[^A-Za-z0-9]/', '', $cod));
    $tituloNorm = strtolower(preg_replace('/[^A-Za-z0-9]/', '', cp_txt($titulo)));
    $traeCodigo = strlen($codNorm) >= 5 && preg_match('/[a-z]/', $codNorm) && preg_match('/\d/', $codNorm)
        && (strpos($tituloNorm, $codNorm) !== false || (strlen($codNorm) >= 10 && strpos($tituloNorm, substr($codNorm, 0, -1)) !== false));
    $alternativas = ['alternativo', 'alternativa', 'compatible', 'generico', 'recarga'];
    // En nuestras descripciones de insumos "TONER O" = original y "TONER ALT" = alternativo.
    $esAlt = (bool)preg_match('/\b(ALT|ALTERNATIVO|ALTERNATIVA|COMPATIBLE)\b/i', $descr);
    $esInsumo = (bool)preg_match('/\b(TONER|CARTUCHO|CARTUCHOS|TINTA|TINTAS|BOTELLA|DRUM|TAMBOR|CINTA)\b/i', $descr);
    $esOriginal = $esInsumo && !$esAlt && preg_match('/\b(TONER|CARTUCHO|CARTUCHOS|TINTA|TINTAS|BOTELLA|DRUM|TAMBOR|CINTA|KIT)\s+O\b|\bORIGINAL\b/i', $descr);
    foreach (CP_ACCESORIOS as $a) {
        if (isset($suyos[$a]) && !isset($esNuestro[$a]) && !($esAlt && in_array($a, $alternativas, true))) {
            return 'parece accesorio ("' . $a . '")';
        }
    }
    if ($esOriginal && !preg_match('/\boriginal(es)?\b/i', cp_txt($titulo))) {
        return 'no dice original';
    }
    if ($esInsumo) {
        $colores = ['negro' => ['negro', 'black', 'bk', 'ne', 'neg'], 'amarillo' => ['amarillo', 'yellow', 'yel', 'ye'],
            'cian' => ['cyan', 'cian'], 'magenta' => ['magenta', 'mag'], 'color' => ['color', 'tricolor', 'tri']];
        $de = static function (array $toks) use ($colores): array {
            $out = [];
            foreach ($colores as $c => $alias) {
                foreach ($alias as $a) {
                    if (isset($toks[$a])) {
                        $out[$c] = true;
                    }
                }
            }
            return $out;
        };
        $cMios = $de($esNuestro);
        $cSuyos = $de($suyos);
        if ($cMios && $cSuyos && !array_intersect_key($cMios, $cSuyos)) {
            return 'otro color (' . implode(', ', array_keys($cSuyos)) . ')';
        }
    }
    foreach (CP_MARCAS as $marca) {
        $m = strtolower($marca);
        if (isset($esNuestro[$m]) && strlen($m) >= 2 && !isset($suyos[$m]) && !($m === 'wd' && isset($suyos['western']))) {
            return 'otra marca (no dice ' . $marca . ')';
        }
    }
    foreach ([['sodimm', 'udimm'], ['sodimm', 'dimm']] as [$a, $b]) {
        if ((isset($esNuestro[$a]) && isset($suyos[$b]) && !isset($suyos[$a])) || (isset($esNuestro[$b]) && isset($suyos[$a]) && !isset($suyos[$b]))) {
            return 'otro tipo (' . (isset($suyos[$a]) ? $a : $b) . ')';
        }
    }
    $modelos = array_filter($nuestros, static fn($t) => strlen($t) >= 3 && preg_match('/\d/', $t) && preg_match('/[a-z]/', $t)
        && !preg_match('/^\d+(gb|tb|mb|w|mhz|ghz|hz|va|mp|mm|ml|m|grs|gr|mts|lum)$/', $t)
        && !preg_match('/^(ddr\d|lpddr\d|usb\d*|hdmi\d*|rj\d+|cat\d+e?|wifi\d*|m2|nvme\d*|sata\d*|80plus|win\d+|w1[01]|pcie\d*)$/', $t));
    if (!$traeCodigo && $modelos && !array_filter($modelos, static fn($m) => isset($suyos[$m]))) {
        return 'no figura el modelo (' . implode(', ', $modelos) . ')';
    }
    $pMias = cp_pulgadas($descr);
    $pSuyas = cp_pulgadas($titulo);
    if ($pMias && $pSuyas && !array_intersect($pMias, $pSuyas)) {
        return 'otro tamaño (' . implode('", ', $pSuyas) . '")';
    }
    // Procesador (7530u, 7535hs, 12400f…): si lo decimos, tiene que ser el mismo.
    foreach ($nuestros as $t) {
        if (preg_match('/^\d{4,5}(u|h|hs|hx|g|ge|k|kf|f|t)?$/', $t) && preg_match('/[a-z]$/', $t) && !isset($suyos[$t])) {
            return 'otro procesador (no dice ' . $t . ')';
        }
    }
    // La capacidad mayor nuestra (disco/almacenamiento) tiene que estar si ellos mencionan alguna de esa unidad.
    foreach (['gb', 'tb', 'w', 'mhz', 'hz', 'mp'] as $u) {
        $mios = array_values(array_filter($nuestros, static fn($t) => preg_match('/^\d+' . $u . '$/', $t)));
        $deEllos = array_values(array_filter(array_map('strval', array_keys($suyos)), static fn($t) => preg_match('/^\d+' . $u . '$/', $t)));
        if ($mios && $deEllos) {
            usort($mios, static fn($a, $b) => (int)$b <=> (int)$a);
            if (!in_array($mios[0], $deEllos, true)) {
                return 'otra capacidad (' . implode(', ', $deEllos) . ')';
            }
        }
    }
    if (preg_match('/\b(x|por)\s?\d+\s*(u|un|unid|unidades|resmas|cajas)\b/i', cp_txt($titulo)) && !preg_match('/\b(x|por)\s?\d+/i', cp_txt($descr))) {
        return 'parece pack de varias unidades';
    }
    $p = cp_puntaje($descr, $titulo);
    if (!$traeCodigo && $p < ($modelos ? 0.45 : 0.7)) {
        return 'se parece poco (' . round($p * 100) . '%)';
    }
    return null;
}

/** Busca el artículo en MercadoLibre y se queda con la publicación más barata de los productos que coinciden. */
function cp_ml_actualizar(string $cod, string $descr): array
{
    $db = cp_db();
    $st = $db->prepare("SELECT * FROM vinculos WHERE cod = ? AND comp = 'ml'");
    $st->execute([$cod]);
    $antes = $st->fetch() ?: null;
    $st->closeCursor();
    if ($antes && $antes['estado'] === 'no_vende') {
        return ['estado' => 'no_vende'];
    }
    $st = $db->prepare("SELECT q FROM consultas WHERE cod = ? AND comp = 'ml'");
    $st->execute([$cod]);
    $propia = (string)($st->fetchColumn() ?: '');
    // Un SELECT sin cerrar deja abierta la lectura y SQLite rechaza la escritura si otro proceso grabó mientras tanto.
    $st->closeCursor();
    $consultas = $propia !== '' ? [$propia] : array_slice(cp_consultas($descr, $cod), 0, 2);
    $ahora = date('Y-m-d H:i:s');
    $cand = [];
    try {
        foreach ($consultas as $i => $q) {
            if ($i > 0) {
                usleep(500000);
            }
            foreach (cp_ml_buscar($q) as $k => $c) {
                $cand[$k] ??= $c + ['consulta' => $q];
            }
        }
    } catch (Throwable $e) {
        $db->prepare("UPDATE vinculos SET error = ?, actualizado_el = ? WHERE cod = ? AND comp = 'ml'")->execute([$e->getMessage(), $ahora, $cod]);
        return ['estado' => 'error', 'error' => $e->getMessage()];
    }
    $mejor = null;
    foreach ($cand as &$c) {
        $c['puntaje'] = cp_puntaje($descr, $c['titulo']);
        $c['descarte'] = cp_ml_descarte($descr, $c['titulo'], $cod);
        if ($c['descarte'] === null && ($mejor === null || $c['precio'] < $mejor['precio'])) {
            $mejor = $c;
        }
    }
    unset($c);
    usort($cand, static fn($a, $b) => [$a['descarte'] !== null, $a['precio']] <=> [$b['descarte'] !== null, $b['precio']]);
    $db->prepare('INSERT OR REPLACE INTO sugerencias (cod, comp, json, buscado_el) VALUES (?, \'ml\', ?, ?)')
        ->execute([$cod, json_encode(['candidatos' => array_values($cand), 'consultas' => $consultas, 'errores' => []], JSON_UNESCAPED_UNICODE), $ahora]);
    if (!$mejor) {
        $db->prepare("INSERT OR REPLACE INTO vinculos (cod, comp, estado, actualizado_el, vinculado_por, vinculado_el) VALUES (?, 'ml', 'nada', ?, 'AUTO', ?)")
            ->execute([$cod, $ahora, $ahora]);
        return ['estado' => 'nada'];
    }
    $titulo = $mejor['titulo'] . ' · ' . $mejor['publicaciones'] . ' publicaciones' . ($mejor['vendedor'] !== '' ? ' · más barata: ' . $mejor['vendedor'] : '');
    $db->prepare("INSERT OR REPLACE INTO vinculos (cod, comp, estado, url, ext_id, titulo, precio, precio_lista, disponible, actualizado_el, error, vinculado_por, vinculado_el)
        VALUES (?, 'ml', 'ok', ?, ?, ?, ?, NULL, 1, ?, NULL, 'AUTO', ?)")
        ->execute([$cod, $mejor['url'], $mejor['ext_id'], $titulo, $mejor['precio'], $ahora, $antes['vinculado_el'] ?? $ahora]);
    if (!$antes || $antes['estado'] !== 'ok' || abs((float)$antes['precio'] - $mejor['precio']) > 0.009) {
        $db->prepare("INSERT INTO historial (cod, comp, fecha, precio, precio_lista, disponible) VALUES (?, 'ml', ?, ?, NULL, 1)")
            ->execute([$cod, $ahora, $mejor['precio']]);
    }
    return ['estado' => 'ok', 'precio' => $mejor['precio']];
}

function cp_ml_consulta(string $cod, string $q, string $usuario): void
{
    $db = cp_db();
    if (trim($q) === '') {
        $db->prepare("DELETE FROM consultas WHERE cod = ? AND comp = 'ml'")->execute([$cod]);
    } else {
        $db->prepare("INSERT OR REPLACE INTO consultas (cod, comp, q, puesta_por, puesta_el) VALUES (?, 'ml', ?, ?, ?)")
            ->execute([$cod, trim($q), $usuario, date('Y-m-d H:i:s')]);
    }
    // "No lo vende" se levanta al cambiar la búsqueda.
    $db->prepare("DELETE FROM vinculos WHERE cod = ? AND comp = 'ml' AND estado = 'no_vende'")->execute([$cod]);
}

function cp_ml_detalle(string $cod): array
{
    $db = cp_db();
    $st = $db->prepare("SELECT json, buscado_el FROM sugerencias WHERE cod = ? AND comp = 'ml'");
    $st->execute([$cod]);
    $r = $st->fetch();
    $st = $db->prepare("SELECT q FROM consultas WHERE cod = ? AND comp = 'ml'");
    $st->execute([$cod]);
    return ['busqueda' => $r ? json_decode($r['json'], true) : null, 'buscado_el' => $r['buscado_el'] ?? null, 'consulta_propia' => (string)($st->fetchColumn() ?: '')];
}

/** Relee los precios de los vínculos de un artículo (o de todos). Guarda historial solo si cambió algo. */
function cp_actualizar(?string $cod = null): array
{
    $db = cp_db();
    $sinManual = " AND comp <> 'ml'";
    $st = $cod === null
        ? $db->query("SELECT * FROM vinculos WHERE estado = 'ok'$sinManual ORDER BY cod, comp")
        : $db->prepare("SELECT * FROM vinculos WHERE estado = 'ok'$sinManual AND cod = ?");
    if ($cod !== null) {
        $st->execute([$cod]);
    }
    $upd = $db->prepare('UPDATE vinculos SET precio = ?, precio_lista = ?, disponible = ?, actualizado_el = ?, error = NULL WHERE cod = ? AND comp = ?');
    $err = $db->prepare('UPDATE vinculos SET error = ?, actualizado_el = ? WHERE cod = ? AND comp = ?');
    $hist = $db->prepare('INSERT INTO historial (cod, comp, fecha, precio, precio_lista, disponible) VALUES (?, ?, ?, ?, ?, ?)');
    $n = ['ok' => 0, 'error' => 0, 'cambios' => 0];
    $filas = $st->fetchAll();
    foreach ($filas as $i => $v) {
        $ahora = date('Y-m-d H:i:s');
        try {
            $info = cp_precio_comp($v['comp'], $v['url']);
            $upd->execute([$info['precio'], $info['precio_lista'], $info['disponible'], $ahora, $v['cod'], $v['comp']]);
            if (abs((float)$info['precio'] - (float)$v['precio']) > 0.009 || (int)$info['disponible'] !== (int)$v['disponible']) {
                $hist->execute([$v['cod'], $v['comp'], $ahora, $info['precio'], $info['precio_lista'], $info['disponible']]);
                $n['cambios']++;
            }
            $n['ok']++;
        } catch (Throwable $e) {
            $err->execute([$e->getMessage(), $ahora, $v['cod'], $v['comp']]);
            $n['error']++;
        }
        if ($i < count($filas) - 1) {
            usleep(700000);
        }
    }
    $cods = $cod !== null ? [$cod] : $db->query('SELECT cod FROM articulos ORDER BY agregado_el, rowid')->fetchAll(PDO::FETCH_COLUMN);
    $nuestros = cp_nuestros($cods);
    foreach ($cods as $i => $c) {
        if (!isset($nuestros[$c])) {
            continue;
        }
        $r = cp_ml_actualizar($c, $nuestros[$c]['descr']);
        $n[$r['estado'] === 'error' ? 'error' : 'ok']++;
        if ($i < count($cods) - 1) {
            usleep(600000);
        }
    }
    return $n;
}

/** -5..+5 % = parecido. Positivo = nosotros más caros. */
function cp_estado(?float $nuestro, ?float $suyo): ?string
{
    if (!$nuestro || !$suyo) {
        return null;
    }
    $dif = ($nuestro - $suyo) / $suyo * 100;
    return $dif > CP_MARGEN ? 'caro' : ($dif < -CP_MARGEN ? 'barato' : 'parecido');
}

function cp_payload(): array
{
    $db = cp_db();
    $arts = $db->query('SELECT * FROM articulos ORDER BY agregado_el, rowid')->fetchAll();
    $nuestros = cp_nuestros(array_column($arts, 'cod'));
    $vinc = [];
    foreach ($db->query('SELECT * FROM vinculos')->fetchAll() as $v) {
        $vinc[$v['cod']][$v['comp']] = $v;
    }
    $sug = [];
    foreach ($db->query('SELECT cod, comp, json FROM sugerencias')->fetchAll() as $s) {
        $j = json_decode($s['json'], true);
        $mejor = $j['candidatos'][0] ?? null;
        $sug[$s['cod']][$s['comp']] = ($mejor && $mejor['puntaje'] >= 0.35) ? $mejor : null;
    }
    $filas = [];
    foreach ($arts as $a) {
        $n = $nuestros[$a['cod']] ?? ['descr' => '(no existe en Articulos)', 'precio' => null, 'fmod' => null, 'rubro' => '(sin rubro)', 'subrubro' => '(sin subrubro)'];
        $fila = ['cod' => $a['cod'], 'descr' => $n['descr'], 'precio' => $n['precio'] !== null ? (float)$n['precio'] : null,
            'fmod' => $n['fmod'], 'rubro' => $n['rubro'], 'subrubro' => $n['subrubro'], 'origen' => $a['origen'], 'comp' => []];
        $min = null;
        foreach (array_keys(CP_COMPETIDORES) as $c) {
            $v = $vinc[$a['cod']][$c] ?? null;
            $celda = ['estado' => $v['estado'] ?? 'sin', 'sug' => null];
            if ($v && $v['estado'] === 'ok') {
                $celda += ['url' => $v['url'], 'titulo' => $v['titulo'], 'precio' => $v['precio'] !== null ? (float)$v['precio'] : null,
                    'precio_lista' => $v['precio_lista'] !== null ? (float)$v['precio_lista'] : null, 'disponible' => $v['disponible'],
                    'actualizado_el' => $v['actualizado_el'], 'error' => $v['error']];
                $celda['comp_estado'] = cp_estado($fila['precio'], $celda['precio']);
                $celda['dif'] = ($fila['precio'] && $celda['precio']) ? round(($fila['precio'] - $celda['precio']) / $celda['precio'] * 100, 1) : null;
                if ($celda['precio'] && ($min === null || $celda['precio'] < $min['precio'])) {
                    $min = ['comp' => $c, 'precio' => $celda['precio']];
                }
            } elseif ($v && $v['estado'] === 'nada') {
                $celda += ['actualizado_el' => $v['actualizado_el'], 'error' => $v['error']];
            } elseif (!$v && !cp_es_auto($c)) {
                $celda['sug'] = $sug[$a['cod']][$c] ?? null;
                $celda['buscado'] = isset($sug[$a['cod']]) && array_key_exists($c, $sug[$a['cod']]);
            }
            $fila['comp'][$c] = $celda;
        }
        $fila['mejor'] = $min;
        $fila['estado'] = $min ? cp_estado($fila['precio'], $min['precio']) : null;
        $fila['dif'] = ($min && $fila['precio']) ? round(($fila['precio'] - $min['precio']) / $min['precio'] * 100, 1) : null;
        $filas[] = $fila;
    }
    $comps = [];
    foreach (CP_COMPETIDORES as $k => $c) {
        $comps[] = ['id' => $k, 'nombre' => $c['nombre'], 'nota' => $c['nota'], 'base' => $c['base'], 'auto' => cp_es_auto($k)];
    }
    $ult = $db->query("SELECT MAX(actualizado_el) FROM vinculos WHERE estado = 'ok'")->fetchColumn();
    $ml = $db->query("SELECT COUNT(*) n, MAX(v.actualizado_el) ultimo FROM vinculos v JOIN articulos a ON a.cod = v.cod
        WHERE v.comp = 'ml' AND v.actualizado_el >= '" . date('Y-m-d') . "'")->fetch();
    return ['ok' => true, 'margen' => CP_MARGEN, 'lista' => CP_LISTA, 'competidores' => $comps, 'filas' => $filas, 'ultima_actualizacion' => $ult ?: null,
        'ml_hoy' => ['revisados' => (int)$ml['n'], 'ultimo' => $ml['ultimo'], 'ahora' => date('Y-m-d H:i:s')]];
}

function cp_historial(string $cod): array
{
    $st = cp_db()->prepare('SELECT comp, fecha, precio, precio_lista, disponible FROM historial WHERE cod = ? ORDER BY fecha DESC LIMIT 200');
    $st->execute([$cod]);
    return $st->fetchAll();
}
