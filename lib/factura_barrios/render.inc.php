<?php
/**
 * Dibuja una factura en HTML/CSS (A4, medidas en mm) a partir de la plantilla ReportBuilder del Litoral.
 * Cada componente de la plantilla se ubica en su posición original; las reglas RAP de la plantilla
 * (visibilidad de regiones, textos condicionales) se interpretan desde su código fuente.
 */
require_once __DIR__ . '/rtm.inc.php';
require_once __DIR__ . '/qr.inc.php';

const FB_CARPETA_PLANTILLAS = '\\\\serversql\\DATOSSQL\\Reportes\\BSRL\\Templates';
/** Logo de la plantilla y logo en alta: [ancho, alto, tinta x0, y0, x1, y1] en píxeles; el de alta se apoya sobre la tinta del original. */
const FB_LOGO_ORIGINAL = [342, 75, 8, 13, 333, 64];
const FB_LOGO_ALTA = [1024, 176, 9, 9, 1019, 164];

/**
 * Desde cuándo rige cada plantilla actual (logo nuevo). Antes se usa plantillas/anterior (versión 02/06/2025).
 * Fijado por la fecha en que se grabó cada .rtm y confirmado en los PDFs de Facturas.
 */
const FB_PLANTILLAS_DESDE = [
    'FCEA' => '2026-09-11 17:01:19',
    'FCEA2' => '2026-09-17 15:13:16',
    'FCEB' => '2026-09-17 15:16:28',
    'FCEB2' => '2026-09-17 15:19:04',
];

/** Versión de la plantilla vigente a la fecha de la factura: '' (actual) o 'anterior'. */
function fb_version_plantilla(string $nombre, string $fecha): string
{
    $desde = FB_PLANTILLAS_DESDE[$nombre] ?? null;
    return ($desde !== null && $fecha !== '' && substr($fecha, 0, 19) < $desde) ? 'anterior' : '';
}

function fb_plantilla(string $nombre, string $version = ''): array
{
    static $cache = [];
    $k = $version . '/' . $nombre;
    if (isset($cache[$k])) {
        return $cache[$k];
    }
    if ($version !== '') {
        return $cache[$k] = FbRtm::leer(__DIR__ . '/plantillas/' . $version . '/' . $nombre . '.rtm');
    }
    $local = __DIR__ . '/plantillas/' . $nombre . '.rtm';
    $red = FB_CARPETA_PLANTILLAS . '\\' . $nombre . '.rtm';
    $archivo = @is_file($red) ? $red : $local;
    return $cache[$k] = FbRtm::leer($archivo);
}

function fb_e(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function fb_mm(float $v): string
{
    return rtrim(rtrim(number_format($v, 3, '.', ''), '0'), '.') . 'mm';
}

/** FormatFloat de Delphi para las máscaras usadas en las plantillas ($#,0.00;($#,0.00) | #,0 | 0000 ...). */
function fb_formato(float $v, string $fmt): string
{
    $sec = explode(';', $fmt);
    $neg = $v < 0;
    $mask = ($neg && isset($sec[1])) ? $sec[1] : $sec[0];
    $abs = ($neg && isset($sec[1])) ? -$v : $v;
    if (!preg_match('/^([^#0,.]*)([#0,]*)(?:\.(0+))?(.*)$/', $mask, $m)) {
        return (string)$v;
    }
    $dec = isset($m[3]) ? strlen($m[3]) : 0;
    $miles = strpos($m[2], ',') !== false;
    $minEnteros = substr_count($m[2], '0');
    $num = number_format(abs($abs), $dec, '.', $miles ? ',' : '');
    if ($abs < 0) {
        $num = '-' . $num;
    }
    [$ent] = explode('.', ltrim($num, '-'));
    if (strlen(str_replace(',', '', $ent)) < $minEnteros) {
        $num = str_pad($num, strlen($num) + $minEnteros - strlen(str_replace(',', '', $ent)), '0', STR_PAD_LEFT);
    }
    return $m[1] . $num . $m[4];
}

function fb_texto_valor($v): string
{
    if (is_float($v)) {
        return floor($v) == $v ? (string)(int)$v : rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.');
    }
    return (string)$v;
}

function fb_color($c): string
{
    $nombres = ['clBlack' => '#000', 'clWindowText' => '#000', 'clBlue' => '#00f', 'clNavy' => '#000080', 'clRed' => '#f00',
                'clMaroon' => '#800000', 'clGreen' => '#008000', 'clGray' => '#808080', 'clSilver' => '#c0c0c0', 'clWhite' => '#fff'];
    if (is_string($c)) {
        return $nombres[$c] ?? '#000';
    }
    if (is_int($c) && $c >= 0) {
        return sprintf('#%02x%02x%02x', $c & 255, ($c >> 8) & 255, ($c >> 16) & 255);
    }
    return '#000';
}

/** Texto de un literal RAP: si quedó con doble codificación UTF-8 ("CrÃ©dito"), lo devuelve a "Crédito". */
function fb_texto_rap(string $t): string
{
    if ($t !== '' && preg_match('/Ã[\x80-\xBF]|Â[\x80-\xBF]/u', $t)) {
        $x = @mb_convert_encoding($t, 'Windows-1252', 'UTF-8');
        if (is_string($x) && $x !== '' && mb_check_encoding($x, 'UTF-8')) {
            return $x;
        }
    }
    return $t;
}

/** Reglas RAP de la plantilla: visibilidad, captions y textos condicionales. */
function fb_reglas_rap(array $nodo): array
{
    $src = '';
    $buscar = static function (array $n) use (&$buscar, &$src) {
        if ($n['clase'] === 'TraCodeModule' && isset($n['props']['ProgramStream']['binario'])) {
            $src .= "\n" . $n['props']['ProgramStream']['binario'];
        }
        foreach ($n['hijos'] as $h) {
            $buscar($h);
        }
    };
    $buscar($nodo);
    if (!mb_check_encoding($src, 'UTF-8')) {
        $src = mb_convert_encoding($src, 'UTF-8', 'Windows-1252');
    }
    $reglas = ['si' => [], 'textos' => []];
    preg_match_all("/IF\s+(\w+)\['(\w+)'\]\s*(=|>|<|<>)\s*('[^']*'|[\w.]+)\s*then\s*(\w+)\.(\w+)\s*:=\s*('[^']*'|\w+)\s*else\s*(\w+)\.(\w+)\s*:=\s*('[^']*'|\w+)\s*;/i", $src, $mm, PREG_SET_ORDER);
    foreach ($mm as $m) {
        $reglas['si'][] = [
            'pipe' => $m[1], 'campo' => $m[2], 'op' => $m[3], 'valor' => trim($m[4], "'"),
            'comp' => $m[5], 'prop' => strtolower($m[6]), 'si' => trim(trim($m[7]), "'"), 'sino' => trim(trim($m[10]), "'"),
        ];
    }
    if (preg_match("/procedure\s+(\w+)OnGetText.*?case\s+(\w+)\['(\w+)'\]\s+of(.*?)end;/is", $src, $m)) {
        preg_match_all("/([\d,\s]+):\s*Text\s*:=\s*'([^']*)'/", $m[4], $casos, PREG_SET_ORDER);
        foreach ($casos as $c) {
            foreach (explode(',', $c[1]) as $k) {
                $reglas['textos'][$m[1]][(int)trim($k)] = fb_texto_rap($c[2]);
            }
        }
        $reglas['textos'][$m[1]]['_campo'] = [$m[2], $m[3]];
    }
    return $reglas;
}

final class FbRender
{
    private array $fac;
    private array $reglas;
    private array $visible = [];
    private array $caption = [];
    private string $logo;

    public function __construct(array $fac)
    {
        $this->fac = $fac;
        $raiz = fb_plantilla($fac['plantilla'], fb_version_plantilla($fac['plantilla'], $fac['fecha'] ?? ''));
        $this->reglas = fb_reglas_rap($raiz);
        $this->raiz = $raiz;
        $logo = __DIR__ . '/recursos/logo_barrios.png';
        $info = @getimagesize($logo);
        $this->logo = $info ? 'data:' . $info['mime'] . ';base64,' . base64_encode(file_get_contents($logo)) : '';
        $this->evaluarReglas();
    }

    private array $raiz;
    private float $limiteY = 297.0;

    private function pipe(string $nombre): array
    {
        $n = strtolower(preg_replace('/^pp/', '', $nombre));
        if ($n === 'cabecera') {
            return $this->fac['cab'];
        }
        if ($n === 'datosvendedor') {
            return $this->fac['vend'];
        }
        return $this->fac['det'][0] ?? [];
    }

    private function evaluarReglas(): void
    {
        foreach ($this->reglas['si'] as $r) {
            $v = $this->pipe($r['pipe'])[$r['campo']] ?? '';
            $cmp = $r['valor'];
            if (is_numeric($cmp) && (is_numeric($v) || $v === '')) {
                $a = (float)$v;
                $b = (float)$cmp;
            } else {
                $a = (string)$v;
                $b = $cmp;
            }
            switch ($r['op']) {
                case '>': $ok = $a > $b; break;
                case '<': $ok = $a < $b; break;
                case '<>': $ok = $a != $b; break;
                default: $ok = $a == $b;
            }
            $val = $ok ? $r['si'] : $r['sino'];
            if ($r['prop'] === 'visible') {
                $this->visible[$r['comp']] = strtolower($val) === 'true';
            } elseif ($r['prop'] === 'caption') {
                $this->caption[$r['comp']] = $val;
            }
        }
        foreach ($this->reglas['textos'] as $comp => $casos) {
            [$pipe, $campo] = $casos['_campo'];
            $v = (int)($this->pipe($pipe)[$campo] ?? 0);
            if (isset($casos[$v])) {
                $this->caption[$comp] = $casos[$v];
            }
        }
    }

    /**
     * Etiquetas e imágenes de la plantilla con las reglas RAP ya aplicadas.
     * @return array{textos: array<string, array{texto:string, visible:bool}>, imagenes: array<string, string>}
     */
    public function elementos(): array
    {
        $res = ['textos' => [], 'imagenes' => []];
        $ver = function (array $n, bool $padreVisible) use (&$ver, &$res) {
            $p = $n['props'];
            $user = (string)($p['UserName'] ?? '');
            $visible = $padreVisible && ($p['Visible'] ?? true) !== false && ($this->visible[$user] ?? true);
            if ($n['clase'] === 'TppLabel') {
                $res['textos'][$n['nombre']] = ['texto' => $this->caption[$user] ?? (string)($p['Caption'] ?? ''), 'visible' => $visible];
            } elseif ($n['clase'] === 'TppImage') {
                $res['imagenes'][$n['nombre']] = FbRtm::imagenDataUri($p);
            }
            foreach ($n['hijos'] as $h) {
                $ver($h, $visible);
            }
        };
        $ver($this->raiz, true);
        return $res;
    }

    public function html(): string
    {
        $banda = null;
        $margenX = 6.35;
        $margenY = 6.35;
        foreach ($this->raiz['hijos'] as $h) {
            if ($h['clase'] === 'TppDetailBand') {
                $banda = $h;
            }
        }
        $margenX = (float)($this->raiz['props']['PrinterSetup.mmMarginLeft'] ?? 6.35);
        $margenY = (float)($this->raiz['props']['PrinterSetup.mmMarginTop'] ?? 6.35);
        if ($banda === null) {
            throw new RuntimeException('La plantilla no tiene banda de detalle');
        }
        // La banda es más alta que el área imprimible: en el PDF original el borde inferior del marco cae 1,73 mm antes del margen.
        $this->limiteY = min($margenY + (float)($banda['props']['mmHeight'] ?? 297),
            (float)($this->raiz['props']['PrinterSetup.mmPaperHeight'] ?? 297) - (float)($this->raiz['props']['PrinterSetup.mmMarginBottom'] ?? 6.35) - 1.73);

        $sub = null;
        foreach ($banda['hijos'] as $h) {
            if ($h['clase'] === 'TppSubReport') {
                $sub = $h;
            }
        }
        $filasPorHoja = PHP_INT_MAX;
        $subBanda = null;
        if ($sub) {
            foreach ($sub['hijos'] as $child) {
                foreach ($child['hijos'] as $b) {
                    if ($b['clase'] === 'TppDetailBand') {
                        $subBanda = $b;
                    }
                }
            }
            if ($subBanda) {
                $alto = (float)$subBanda['props']['mmHeight'];
                // Solo renglones enteros: el Litoral imprime 30 de 5 mm en 151,3 mm y descarta el resto (FC B 10140 perdió el 31).
                $filasPorHoja = max(1, (int)floor((float)$sub['props']['mmHeight'] / $alto + 0.001));
            }
        }
        $grupos = array_chunk($this->fac['det'], $filasPorHoja === PHP_INT_MAX ? max(1, count($this->fac['det'])) : $filasPorHoja);
        if (!$grupos) {
            $grupos = [[]];
        }

        // Lo que está debajo del detalle (forma de pago, totales, QR, CAE) va solo en la última hoja.
        $inicioPie = $sub ? (float)$sub['props']['mmTop'] + (float)$sub['props']['mmHeight'] - 2 : PHP_FLOAT_MAX;
        $total = count($grupos);
        $paginas = '';
        foreach ($grupos as $n => $filas) {
            $ultima = $n === $total - 1;
            $out = '';
            foreach ($banda['hijos'] as $h) {
                if ($h['clase'] === 'TppSubReport') {
                    $out .= $this->subreporte($h, $subBanda, $filas, $margenX, $margenY);
                } elseif ($ultima || (float)($h['props']['mmTop'] ?? 0) < $inicioPie) {
                    $out .= $this->componente($h, $margenX, $margenY);
                }
            }
            if ($total > 1) {
                $out .= '<div class="txt auto hojas" style="right:' . fb_mm(210 - 200) . ';top:' . fb_mm($margenY + $inicioPie + 4) . '">'
                    . 'Hoja ' . ($n + 1) . ' de ' . $total . ($ultima ? '' : ' — continúa en la hoja siguiente') . '</div>';
            }
            $paginas .= '<div class="hoja">' . $out . '</div>';
        }
        return $paginas;
    }

    private function subreporte(array $sub, ?array $subBanda, array $filas, float $mx, float $my): string
    {
        if (!$subBanda) {
            return '';
        }
        $sx = (float)$sub['props']['mmLeft'];
        $sy = (float)$sub['props']['mmTop'];
        $alto = (float)$subBanda['props']['mmHeight'];
        $out = '';
        foreach ($filas as $i => $fila) {
            foreach ($subBanda['hijos'] as $c) {
                $out .= $this->componente($c, $mx + $sx, $my + $sy + $i * $alto, $fila);
            }
        }
        return $out;
    }

    private function componente(array $c, float $ox, float $oy, ?array $fila = null): string
    {
        $p = $c['props'];
        $user = (string)($p['UserName'] ?? '');
        if (($p['Visible'] ?? true) === false || (isset($this->visible[$user]) && !$this->visible[$user])) {
            return '';
        }
        $x = $ox + (float)($p['mmLeft'] ?? 0);
        $y = $oy + (float)($p['mmTop'] ?? 0);
        $w = (float)($p['mmWidth'] ?? 0);
        $h = (float)($p['mmHeight'] ?? 0);
        $caja = 'left:' . fb_mm($x) . ';top:' . fb_mm($y);

        switch ($c['clase']) {
            case 'TppRegion':
                $out = '';
                if (($p['Pen.Style'] ?? 'psSolid') !== 'psClear') {
                    $out .= '<div class="fig" style="' . $caja . ';width:' . fb_mm($w) . ';height:' . fb_mm($h) . ';border:0.75pt solid #000"></div>';
                }
                foreach ($c['hijos'] as $hijo) {
                    $out .= $this->componente($hijo, $ox, $oy, $fila);
                }
                return $out;

            case 'TppShape':
                $lw = ($p['Pen.Width'] ?? 1) * 0.75;
                $sinBorde = ($p['Pen.Style'] ?? '') === 'psClear';
                $fondo = ($p['Brush.Style'] ?? '') === 'bsClear' ? 'transparent' : fb_color($p['Brush.Color'] ?? 'clWhite');
                // El trazo va centrado sobre la caja metida floor(pen/2) píxeles (medido en el PDF original).
                $in = intdiv((int)($p['Pen.Width'] ?? 1), 2) * 25.4 / 96;
                $mlw = $sinBorde ? 0 : $lw * 25.4 / 72;
                if ($fila === null && $y + $h - $in > $this->limiteY) {
                    $h = $this->limiteY - $y + $in;
                }
                return '<div class="fig" style="left:' . fb_mm($x + $in - $mlw / 2) . ';top:' . fb_mm($y + $in - $mlw / 2)
                    . ';width:' . fb_mm($w - 2 * $in + $mlw) . ';height:' . fb_mm($h - 2 * $in + $mlw) . ';background:' . $fondo
                    . ($sinBorde ? '' : ';border:' . $lw . 'pt solid ' . fb_color($p['Pen.Color'] ?? 'clBlack')) . '"></div>';

            case 'TppLine':
                $pt = (float)($p['Weight'] ?? 0.75);
                $col = fb_color($p['Pen.Color'] ?? 'clBlack');
                $pos = $p['Position'] ?? 'lpTop';
                $doble = ($p['Style'] ?? '') === 'lsDouble';
                if ($pos === 'lpLeft' || $pos === 'lpRight') {
                    $lx = $pos === 'lpLeft' ? $x : $x + $w;
                    return '<div class="fig" style="left:' . fb_mm($lx) . ';top:' . fb_mm($y) . ';height:' . fb_mm($h)
                        . ';width:0;border-left:' . $pt . 'pt solid ' . $col . '"></div>';
                }
                $ly = $pos === 'lpBottom' ? $y + $h : $y;
                $estilo = $doble
                    ? 'height:0.6mm;border-top:' . $pt . 'pt solid ' . $col . ';border-bottom:' . $pt . 'pt solid ' . $col
                    : 'height:0;border-top:' . $pt . 'pt solid ' . $col;
                return '<div class="fig" style="left:' . fb_mm($x) . ';top:' . fb_mm($ly) . ';width:' . fb_mm($w) . ';' . $estilo . '"></div>';

            case 'TppImage':
            case 'TppDBImage':
                if ($c['clase'] === 'TppDBImage') {
                    $src = 'data:image/svg+xml;base64,' . base64_encode(FbQr::codificar((string)$this->fac['cab']['QR'], 'L')->svg(4));
                } else {
                    $src = FbRtm::imagenDataUri($p);
                }
                if (!$src) {
                    return '';
                }
                if (($p['Stretch'] ?? false) === true) {
                    $ajuste = ($p['MaintainAspectRatio'] ?? true) === false ? 'fill' : 'contain';
                    return '<img class="fig" alt="" src="' . $src . '" style="' . $caja . ';width:' . fb_mm($w) . ';height:' . fb_mm($h)
                        . ';object-fit:' . $ajuste . '">';
                }
                // Sin Stretch, ReportBuilder dibuja la imagen a 96 dpi, centrada en la caja y sin recortar.
                $dim = @getimagesizefromstring(base64_decode(substr($src, strpos($src, ',') + 1)));
                if (!$dim) {
                    return '';
                }
                $px = 25.4 / 96;
                $iw = $dim[0] * $px;
                $ih = $dim[1] * $px;
                $ix = $x + (($p['AlignHorizontal'] ?? '') === 'ahCenter' ? ($w - $iw) / 2 : 0);
                $iy = $y + (($p['AlignVertical'] ?? '') === 'avCenter' ? ($h - $ih) / 2 : 0);
                if ($c['nombre'] === 'ppImage1' && $this->logo !== '' && $dim[0] === FB_LOGO_ORIGINAL[0] && $dim[1] === FB_LOGO_ORIGINAL[1]) {
                    [, , $ox0, $oy0, $ox1, $oy1] = FB_LOGO_ORIGINAL;
                    [$hw, $hh, $hx0, $hy0, $hx1, $hy1] = FB_LOGO_ALTA;
                    $esc = ($ox1 - $ox0 + 1) * $px / ($hx1 - $hx0 + 1);
                    $cy = $iy + ($oy0 + $oy1 + 1) / 2 * $px;
                    return '<img class="fig" alt="" src="' . $this->logo . '" style="left:' . fb_mm($ix + $ox0 * $px - $hx0 * $esc)
                        . ';top:' . fb_mm($cy - ($hy0 + $hy1 + 1) / 2 * $esc) . ';width:' . fb_mm($hw * $esc) . ';height:' . fb_mm($hh * $esc) . '">';
                }
                return '<img class="fig" alt="" src="' . $src . '" style="left:' . fb_mm($ix) . ';top:' . fb_mm($iy)
                    . ';width:' . fb_mm($iw) . ';height:' . fb_mm($ih) . '">';

            case 'TppLabel':
            case 'TppDBText':
            case 'TppVariable':
                return $this->texto($c, $x, $y, $w, $h, $fila);
        }
        return '';
    }

    private function texto(array $c, float $x, float $y, float $w, float $h, ?array $fila): string
    {
        $p = $c['props'];
        $user = (string)($p['UserName'] ?? '');
        if ($c['clase'] === 'TppLabel') {
            $txt = $this->caption[$user] ?? (string)($p['Caption'] ?? '');
        } elseif ($c['clase'] === 'TppVariable') {
            $v = (float)($fila['Precio'] ?? 0) * (float)($fila['Cantidad'] ?? 0);
            $txt = isset($p['DisplayFormat']) ? fb_formato($v, $p['DisplayFormat']) : ($v < 0 ? '-' : '') . '$ ' . number_format(abs($v), 2, '.', ',');
        } else {
            $datos = ($fila !== null && preg_match('/detalle/i', (string)($p['DataPipeline'] ?? ''))) ? $fila : $this->pipe((string)($p['DataPipeline'] ?? ''));
            $v = $datos[$p['DataField'] ?? ''] ?? '';
            if (($p['BlankWhenZero'] ?? false) && is_numeric($v) && (float)$v == 0) {
                $txt = '';
            } elseif (isset($p['DisplayFormat']) && is_numeric($v)) {
                $txt = fb_formato((float)$v, $p['DisplayFormat']);
            } else {
                $txt = fb_texto_valor($v);
            }
        }
        if ($txt === '') {
            return '';
        }
        $estilos = (array)($p['Font.Style'] ?? []);
        $css = 'top:' . fb_mm($y) . ';height:' . fb_mm($h)
            . ';font-size:' . (float)($p['Font.Size'] ?? 10) . 'pt'
            . (in_array('fsBold', $estilos, true) ? ';font-weight:bold' : '')
            . (in_array('fsItalic', $estilos, true) ? ';font-style:italic' : '')
            . (in_array('fsUnderline', $estilos, true) ? ';text-decoration:underline' : '')
            . ';color:' . fb_color($p['Font.Color'] ?? 'clBlack');
        $alin = $p['TextAlignment'] ?? 'taLeftJustified';
        $wrap = ($p['WordWrap'] ?? false) === true;
        // En el PDF del Litoral solo los DBText sin AutoSize se recortan a su caja; labels y variables desbordan.
        $libre = $c['clase'] !== 'TppDBText' || ($p['AutoSize'] ?? false) === true;
        if ($libre && !$wrap) {
            if ($alin === 'taRightJustified') {
                $css .= ';right:calc(210mm - ' . fb_mm($x + $w) . ')';
            } elseif ($alin === 'taCentered') {
                $css .= ';left:' . fb_mm($x + $w / 2) . ';transform:translateX(-50%)';
            } else {
                $css .= ';left:' . fb_mm($x);
            }
            $clase = 'txt auto';
        } else {
            $css .= ';left:' . fb_mm($x) . ';width:' . fb_mm($w);
            if ($alin === 'taRightJustified') {
                $css .= ';text-align:right';
            } elseif ($alin === 'taCentered') {
                $css .= ';text-align:center';
            }
            $clase = $wrap ? 'txt wrap' : 'txt';
        }
        // El exportador PDF del Litoral convierte las URL en link azul subrayado y los correos en mailto sin color.
        $contenido = fb_e($txt);
        if (preg_match('~^(?:https?://|www\.)\S+$~i', trim($txt))) {
            $url = preg_match('~^https?://~i', trim($txt)) ? trim($txt) : 'http://' . trim($txt);
            $contenido = '<a class="url" href="' . fb_e($url) . '">' . $contenido . '</a>';
        } elseif (preg_match('/[\w.+-]+@[\w-]+(?:\.[\w-]+)+/', $txt, $mail)) {
            $contenido = '<a href="mailto:' . fb_e($mail[0]) . '">' . $contenido . '</a>';
        }
        return '<div class="' . $clase . '" style="' . $css . '">' . $contenido . '</div>';
    }
}

function fb_css(): string
{
    return <<<CSS
@page { size: A4; margin: 0; }
.hoja { position: relative; width: 210mm; height: 297mm; overflow: hidden; background: #fff; color: #000;
        font-family: Arial, Helvetica, sans-serif; page-break-after: always; break-after: page; }
.hoja:last-child { page-break-after: auto; break-after: auto; }
.hoja .fig { position: absolute; box-sizing: border-box; display: block; }
.hoja .txt { position: absolute; line-height: 1.117; white-space: pre; overflow: hidden; }
.hoja .txt.auto { overflow: visible; }
.hoja .txt.wrap { white-space: pre-wrap; word-break: break-word; }
.hoja .hojas { font-size: 8pt; font-weight: bold; }
.hoja a { color: inherit; text-decoration: none; }
.hoja a.url { color: #00f; text-decoration: underline; text-decoration-thickness: 0.75pt; text-underline-offset: 0.7mm; }
CSS;
}

/** Documento HTML completo listo para imprimir / guardar como PDF. */
function fb_documento(array $fac): string
{
    $r = new FbRender($fac);
    $titulo = $fac['pdf'];
    return '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8"><title>' . fb_e($titulo) . '</title>'
        . '<style>' . fb_css() . '@media screen { body { background: #6b7280; margin: 0; padding: 16px 0; }'
        . ' .hoja { margin: 0 auto 16px; box-shadow: 0 2px 12px rgba(0,0,0,.4); } }'
        . '@media print { body { margin: 0; } }</style></head><body>' . $r->html() . '</body></html>';
}
