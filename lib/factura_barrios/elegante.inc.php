<?php
/**
 * Diseño propio de la factura (A4): mismos datos, mismas condiciones de la plantilla del Litoral
 * (formas de pago, leyendas, CUIT/DNI) y el logo vigente a la fecha, con tipografía Montserrat + Inter.
 * No reemplaza al comprobante del Litoral: es una presentación alternativa.
 */
require_once __DIR__ . '/render.inc.php';

/** Renglones por hoja: la última lleva pie (pagos, totales, CAE), las anteriores solo detalle. */
const FB_EL_FILAS_ULTIMA = 26;
const FB_EL_FILAS_HOJA = 44;

function fb_el_fuentes(): string
{
    static $css = null;
    if ($css !== null) {
        return $css;
    }
    $css = '';
    foreach (['inter' => 'Inter', 'montserrat' => 'Montserrat'] as $archivo => $familia) {
        foreach ([400, 500, 600, 700] as $peso) {
            $f = __DIR__ . "/recursos/fuentes/$archivo-$peso.woff2";
            if (is_file($f)) {
                $css .= "@font-face{font-family:'$familia';font-weight:$peso;font-style:normal;"
                    . "src:url(data:font/woff2;base64," . base64_encode(file_get_contents($f)) . ") format('woff2')}\n";
            }
        }
    }
    return $css;
}

/** Reparte el detalle en hojas dejando al menos un renglón en la última (la que lleva el pie). */
function fb_el_hojas(array $det): array
{
    $hojas = [];
    while (count($det) > FB_EL_FILAS_ULTIMA) {
        $n = min(FB_EL_FILAS_HOJA, count($det) - 1);
        $hojas[] = array_splice($det, 0, $n);
    }
    $hojas[] = $det;
    return $hojas;
}

function fb_el_css(): string
{
    return fb_el_fuentes() . <<<CSS
@page { size: A4; margin: 0; }
.hoja { --ink:#111827; --sub:#4b5563; --muted:#8a94a3; --line:#e3e7ec; --soft:#f4f6f9; --accent:#1ba1dc;
        position: relative; width: 210mm; height: 297mm; box-sizing: border-box; padding: 11mm 12mm 9mm;
        display: flex; flex-direction: column; overflow: hidden; background: #fff; color: var(--ink);
        font-family: 'Inter', Arial, sans-serif; font-size: 8.4pt; line-height: 1.35;
        page-break-after: always; break-after: page; }
.hoja:last-child { page-break-after: auto; break-after: auto; }
.hoja * { box-sizing: border-box; }
.hoja a { color: inherit; text-decoration: none; }
.num { font-variant-numeric: tabular-nums; white-space: nowrap; }
.mont { font-family: 'Montserrat', 'Inter', Arial, sans-serif; }

.cab { display: grid; grid-template-columns: 1fr 19mm 1fr; column-gap: 6mm; }
.marca .logo { display: block; width: 76mm; margin: 1mm 0 4mm; }
.marca-vieja { display: flex; align-items: center; gap: 3mm; margin-bottom: 3mm; }
.marca-vieja img { width: 21mm; height: 21mm; }
.marca-vieja .n { font-family: 'Montserrat'; font-weight: 700; font-size: 16pt; letter-spacing: .01em; line-height: 1.1; }
.marca-vieja .s { font-family: 'Montserrat'; font-weight: 600; font-size: 6.3pt; letter-spacing: .22em; color: var(--accent); margin-top: .8mm; }
.emisor { display: grid; grid-template-columns: auto 1fr; gap: .7mm 2.5mm; font-size: 7.8pt; }
.emisor dt { color: var(--muted); font-size: 6.6pt; text-transform: uppercase; letter-spacing: .05em; padding-top: .35mm; }
.emisor dd { margin: 0; font-weight: 500; }
.emisor .razon { font-weight: 700; white-space: nowrap; }
.contacto { margin-top: 2.2mm; font-size: 7.6pt; color: var(--sub); display: flex; flex-wrap: wrap; align-items: center; gap: .6mm 2.4mm; }
.contacto img { width: 3.6mm; height: 3.6mm; vertical-align: -0.9mm; margin-right: .6mm; }
.contacto .web { color: var(--accent); font-weight: 600; }

.letra { display: flex; flex-direction: column; align-items: center; }
.letra .caja { width: 19mm; height: 19mm; border: .55mm solid var(--ink); border-radius: 2mm; display: flex;
               align-items: center; justify-content: center; font-family: 'Montserrat'; font-weight: 700; font-size: 34pt; line-height: 1; }
.letra .cod { margin-top: 1.4mm; font-family: 'Montserrat'; font-weight: 600; font-size: 6.4pt; letter-spacing: .12em; text-transform: uppercase; }
.letra .eje { flex: 1; width: 0; border-left: .25mm solid var(--line); margin-top: 1.5mm; }

.comp .tipo { font-family: 'Montserrat'; font-weight: 700; font-size: 19pt; letter-spacing: .1em; line-height: 1.05; margin-top: .5mm; }
.comp .nro { font-family: 'Montserrat'; font-weight: 600; font-size: 12.5pt; margin-top: 1.2mm; }
.comp .orig { font-size: 6.6pt; color: var(--muted); text-transform: uppercase; letter-spacing: .12em; margin-top: .8mm; }
.comp .fila { display: flex; gap: 4mm; align-items: flex-end; margin-top: 3.5mm; }
.comp dl { margin: 0; display: grid; grid-template-columns: auto 1fr; gap: .7mm 2.5mm; font-size: 7.8pt; flex: 1; }
.comp dt { color: var(--muted); font-size: 6.6pt; text-transform: uppercase; letter-spacing: .05em; padding-top: .35mm; white-space: nowrap; }
.comp dd { margin: 0; font-weight: 600; }
.comp .qrfijo { width: 21mm; height: 21mm; image-rendering: pixelated; }

.sep { height: .6mm; margin: 4.5mm 0 4mm; background: linear-gradient(90deg, var(--ink) 0 78%, var(--accent) 78% 100%); border-radius: .3mm; }

.cliente { background: var(--soft); border-radius: 2.5mm; padding: 3.4mm 4.5mm; display: grid;
           grid-template-columns: 1.7fr 1fr; gap: 2mm 8mm; }
.campo span { display: block; color: var(--muted); font-size: 6.3pt; text-transform: uppercase; letter-spacing: .07em; }
.campo b { display: block; font-weight: 600; font-size: 8.6pt; margin-top: .2mm; }
.campo b.normal { font-weight: 500; }
.campo.full { grid-column: 1 / -1; }
.campo .info2 { font-weight: 500; font-style: italic; font-size: 7.6pt; color: var(--sub); }

.det { flex: 1; margin-top: 4.5mm; min-height: 0; display: flex; flex-direction: column; }
.det table { width: 100%; border-collapse: collapse; table-layout: fixed; }
.det th { font-family: 'Montserrat'; font-weight: 600; font-size: 6.4pt; text-transform: uppercase; letter-spacing: .08em;
          color: var(--sub); text-align: left; padding: 0 1.6mm 1.6mm; border-bottom: .4mm solid var(--ink); }
.det td { height: 4.6mm; padding: 0 1.6mm; border-bottom: .2mm solid var(--line); white-space: nowrap; overflow: hidden;
          text-overflow: ellipsis; font-size: 7.9pt; }
.det tbody tr:nth-child(even) td { background: #fafbfc; }
.det .r { text-align: right; }
.det .cod { color: var(--sub); font-size: 7pt; text-overflow: clip; }
.det .imp { font-weight: 600; }
.hojas { margin-top: 2mm; text-align: right; font-size: 7pt; color: var(--muted); }

.pie { margin-top: auto; display: grid; grid-template-columns: 1fr 72mm; gap: 9mm; padding-top: 4mm; border-top: .3mm solid var(--line); }
.titulo { font-family: 'Montserrat'; font-weight: 700; font-size: 6.8pt; text-transform: uppercase; letter-spacing: .12em; color: var(--sub); margin-bottom: 1.6mm; }
.pago { display: flex; justify-content: space-between; gap: 4mm; padding: 1.1mm 0; border-bottom: .2mm dashed var(--line); font-size: 8.2pt; }
.pago span { color: var(--sub); }
.pago b { font-weight: 600; }
.pago-det { white-space: pre-wrap; font-size: 6.9pt; color: var(--sub); padding: .8mm 0 1mm; line-height: 1.35; }
.leyenda { display: inline-block; margin-top: 3.2mm; border: .3mm solid var(--ink); border-radius: 1.5mm; padding: 1.4mm 3mm;
           font-family: 'Montserrat'; font-weight: 700; font-size: 6.9pt; letter-spacing: .06em; }
.transp { margin-top: 3.2mm; background: var(--soft); border-radius: 2mm; padding: 2.2mm 3mm; font-size: 7.4pt; }
.transp b { font-weight: 600; }
.tot .t { display: flex; justify-content: space-between; padding: .75mm 0; font-size: 8.1pt; }
.tot .t span { color: var(--sub); }
.tot .total { margin-top: 2.2mm; background: var(--ink); color: #fff; border-radius: 2mm; padding: 2.6mm 3.5mm;
              display: flex; justify-content: space-between; align-items: baseline; }
.tot .total span { font-family: 'Montserrat'; font-weight: 600; font-size: 8pt; letter-spacing: .14em; }
.tot .total b { font-family: 'Montserrat'; font-weight: 700; font-size: 14pt; }

.afip { display: flex; align-items: center; gap: 5mm; margin-top: 4.5mm; padding-top: 3.5mm; border-top: .3mm solid var(--line); }
.afip .qr { width: 27mm; height: 27mm; flex: none; }
.afip dl { margin: 0; display: grid; grid-template-columns: auto auto; gap: 1mm 3mm; align-content: center; font-size: 8pt; }
.afip dt { color: var(--muted); font-size: 6.6pt; text-transform: uppercase; letter-spacing: .06em; padding-top: .4mm; }
.afip dd { margin: 0; font-weight: 600; }
.afip .cae { font-family: 'Montserrat'; font-weight: 700; font-size: 10pt; letter-spacing: .03em; }
.nota { margin-top: 3mm; text-align: center; font-size: 7.4pt; color: var(--sub); }
.nota a { color: var(--ink); font-weight: 600; }
CSS;
}

final class FbElegante
{
    private array $fac;
    private array $textos;
    private array $imagenes;

    public function __construct(array $fac)
    {
        $this->fac = $fac;
        $el = (new FbRender($fac))->elementos();
        $this->textos = $el['textos'];
        $this->imagenes = $el['imagenes'];
    }

    private function t(string $nombre): string
    {
        return trim($this->textos[$nombre]['texto'] ?? '');
    }

    /** Texto de la primera etiqueta visible que contiene $aguja (o null si la plantilla no la muestra). */
    private function buscar(string $aguja): ?string
    {
        foreach ($this->textos as $t) {
            if ($t['visible'] && stripos($t['texto'], $aguja) !== false) {
                return trim(preg_replace('/\s+/', ' ', $t['texto']));
            }
        }
        return null;
    }

    private static function plata(float $v, string $fmt = '$#,0.00;($#,0.00)'): string
    {
        return fb_formato($v, $fmt);
    }

    private function marca(): string
    {
        $img = (string)($this->imagenes['ppImage1'] ?? '');
        $dim = $img !== '' ? @getimagesizefromstring(base64_decode(substr($img, strpos($img, ',') + 1))) : false;
        $alta = __DIR__ . '/recursos/logo_barrios.png';
        if ($dim && $dim[0] === FB_LOGO_ORIGINAL[0] && $dim[1] === FB_LOGO_ORIGINAL[1] && is_file($alta)) {
            return '<img class="logo" alt="Barrios Computación" src="data:image/png;base64,' . base64_encode(file_get_contents($alta)) . '">';
        }
        $lema = $this->buscar('SOLUCIONES') ?? '';
        return '<div class="marca-vieja">' . ($img !== '' ? '<img alt="" src="' . $img . '">' : '')
            . '<div><div class="n">Barrios Computación</div>' . ($lema !== '' ? '<div class="s">' . fb_e($lema) . '</div>' : '') . '</div></div>';
    }

    private function cabecera(): string
    {
        $c = $this->fac['cab'];
        $v = $this->fac['vend'];
        $tipo = rtrim($this->t('ppLabel37'), ': ');
        $tipo = preg_replace('/\s+Nro$/i', '', $tipo);
        $wa = (string)($this->imagenes['ppImage2'] ?? '');
        $qrFijo = (string)($this->imagenes['ppImage3'] ?? '');
        $web = $this->buscar('www.') ?? '';

        $h = '<header class="cab"><div class="marca">' . $this->marca()
            . '<dl class="emisor">'
            . '<dt>Razón social</dt><dd class="razon">' . fb_e($this->t('ppLabel3')) . '</dd>'
            . '<dt>Domicilio comercial</dt><dd>' . fb_e($v['Direccion']) . '<br>' . fb_e($this->t('ppLabel40')) . '</dd>'
            . '<dt>Condición IVA</dt><dd>' . fb_e($this->t('ppLabel8')) . '</dd>'
            . '</dl><div class="contacto">'
            . '<span>Tel. ' . fb_e($this->t('ppLabel7')) . '</span>'
            . '<span>' . ($wa !== '' ? '<img alt="" src="' . $wa . '">' : '') . fb_e($this->t('ppLabel46')) . ' · ' . fb_e($this->t('ppLabel44')) . '</span>'
            . ($web !== '' ? '<a class="web" href="http://' . fb_e($web) . '">' . fb_e($web) . '</a>' : '')
            . '</div></div>'
            . '<div class="letra"><div class="caja">' . fb_e($this->fac['letra']) . '</div>'
            . '<div class="cod">' . fb_e($this->t('ppLabel30')) . '</div><div class="eje"></div></div>'
            . '<div class="comp"><div class="tipo">' . fb_e(mb_strtoupper($tipo !== '' ? $tipo : 'Factura')) . '</div>'
            . '<div class="nro num">Nº ' . fb_e(fb_formato((float)$c['Ptovta'], '0000') . '-' . fb_formato((float)$c['Nro'], '00000000')) . '</div>'
            . '<div class="orig">' . fb_e($this->t('ppLabel15')) . '</div>'
            . '<div class="fila"><dl>'
            . '<dt>Fecha de emisión</dt><dd class="num">' . fb_e($c['FechaComp']) . '</dd>'
            . '<dt>CUIT</dt><dd class="num">' . fb_e($v['CUIT']) . '</dd>'
            . '<dt>Ingresos Brutos</dt><dd class="num">' . fb_e($v['IngresosBrutos']) . '</dd>'
            . '<dt>Inicio de actividades</dt><dd class="num">' . fb_e($this->t('ppLabel13')) . '</dd>'
            . '</dl>' . ($qrFijo !== '' ? '<img class="qrfijo" alt="" src="' . $qrFijo . '">' : '') . '</div></div>'
            . '</header><div class="sep"></div>';

        $doc = rtrim($this->t('ppLabel18'), ': ');
        $h .= '<section class="cliente">'
            . '<div class="campo"><span>Apellido y nombre / Razón social</span><b>' . fb_e($c['RazonSocial']) . '</b></div>'
            . '<div class="campo"><span>Remito</span><b class="normal num">' . fb_e(trim(preg_replace('/\s+/', ' ', (string)$c['Info4'])) ?: '—') . '</b></div>'
            . '<div class="campo"><span>Domicilio</span><b class="normal">' . fb_e($c['Direccion']) . '</b></div>'
            . '<div class="campo"><span>' . fb_e($doc !== '' ? $doc : 'CUIT') . '</span><b class="normal num">' . fb_e($c['Documento']) . '</b></div>'
            . '<div class="campo"><span>Condición frente al IVA</span><b class="normal">' . fb_e($c['CondIVA']) . '</b></div>'
            . '<div class="campo"><span>Localidad - Provincia</span><b class="normal">' . fb_e($c['Info5']) . '</b></div>'
            . (trim((string)$c['Info2']) !== '' ? '<div class="campo full"><b class="info2">' . fb_e(trim($c['Info2'])) . '</b></div>' : '')
            . '</section>';
        return $h;
    }

    private function detalle(array $filas): string
    {
        $esA = $this->fac['letra'] === 'A';
        $cols = $esA
            ? ['<col style="width:26mm"><col><col style="width:12mm"><col style="width:22mm"><col style="width:13mm"><col style="width:27mm">',
               '<th>Código</th><th>Descripción</th><th class="r">Cant.</th><th class="r">Precio unit.</th><th class="r">IVA %</th><th class="r">Importe</th>']
            : ['<col style="width:26mm"><col><col style="width:12mm"><col style="width:24mm"><col style="width:29mm">',
               '<th>Código</th><th>Descripción</th><th class="r">Cant.</th><th class="r">Precio unit.</th><th class="r">Total</th>'];
        $h = '<div class="det"><table><colgroup>' . $cols[0] . '</colgroup><thead><tr>' . $cols[1] . '</tr></thead><tbody>';
        foreach ($filas as $f) {
            $imp = (float)$f['Precio'] * (float)$f['Cantidad'];
            $h .= '<tr><td class="cod">' . fb_e($f['CodigoArt']) . '</td><td>' . fb_e($f['DescripcionArt']) . '</td>'
                . '<td class="r num">' . fb_e(fb_texto_valor($f['Cantidad'])) . '</td>'
                . '<td class="r num">' . fb_e(fb_formato((float)$f['Precio'], $esA ? '#,0.00;-#,0.00' : '#,0;-#,0')) . '</td>'
                . ($esA ? '<td class="r num">' . fb_e(fb_formato((float)$f['IVA'], '#,0.00;-#,0.00')) . '</td>' : '')
                . '<td class="r num imp">' . ($imp < 0 ? '-' : '') . '$ ' . number_format(abs($imp), 2, '.', ',') . '</td></tr>';
        }
        return $h . '</tbody></table>';
    }

    private function pie(): string
    {
        $c = $this->fac['cab'];
        $v = $this->fac['vend'];
        $esA = $this->fac['letra'] === 'A';

        $pagos = '';
        if ((float)$c['Num7'] > 0) {
            $pagos .= '<div class="pago"><span>' . fb_e($v['Info3']) . '</span><b class="num">' . self::plata((float)$c['Num7']) . '</b></div>';
        }
        if ((float)$c['Num4'] > 0) {
            $pagos .= '<div class="pago"><span>Transferencia</span><b class="num">' . self::plata((float)$c['Num4']) . '</b></div>';
        }
        if ((float)$c['Cotizacion'] > 0) {
            $pagos .= '<div class="pago"><span>Tarjeta</span><b class="num">' . self::plata((float)$c['Cotizacion'], '$#,0.00;-$#,0.00') . '</b></div>'
                . (trim((string)$v['Info5']) !== '' ? '<div class="pago-det">' . fb_e(trim($v['Info5'])) . '</div>' : '');
        }
        if ((float)$c['Num8'] > 0) {
            $pagos .= '<div class="pago"><span>Cheque</span><b class="num">' . self::plata((float)$c['Num8'], '$#,0.00;-$#,0.00') . '</b></div>'
                . (trim((string)$v['Info4']) !== '' ? '<div class="pago-det">' . fb_e(trim($v['Info4'])) . '</div>' : '');
        }
        $izq = '<div><div class="titulo">Forma de pago</div>' . $pagos;
        if (!$esA && ($tr = $this->buscar('Transparencia')) !== null) {
            $izq .= '<div class="transp">' . fb_e($tr) . '<br><span>IVA contenido:</span> <b class="num">' . self::plata((float)$c['Num3']) . '</b></div>';
        }
        if (($ley = $this->buscar('MERCADERIA')) !== null) {
            $izq .= '<div class="leyenda">' . fb_e($ley) . '</div>';
        }
        $izq .= '</div>';

        $t = static fn(string $lbl, string $val) => '<div class="t"><span>' . fb_e($lbl) . '</span><b class="num">' . $val . '</b></div>';
        $tot = '<div class="tot">';
        if ($esA) {
            $pct = (float)($this->fac['det'][0]['Num1'] ?? 0);
            $tot .= $t('Subtotal', self::plata((float)$c['Num9']))
                . $t('Descuento general' . ($pct != 0 ? ' ' . fb_texto_valor($pct) . ' %' : ''), self::plata((float)$c['Num10'], '$#,0.00;-$#,0.00'))
                . $t('Importe neto gravado', self::plata((float)$c['Num1']))
                . $t('IVA 10,5 %', self::plata((float)$c['Num2']))
                . $t('IVA 21 %', self::plata((float)$c['Num3']));
        } else {
            $tot .= $t('Descuento general', self::plata((float)$c['Num10'], '$#,0.00;-$#,0.00'));
        }
        $tot .= $t('Percepción municipal', self::plata((float)$c['Num6']))
            . $t('Impuesto DGR', self::plata((float)$c['Num5']))
            . '<div class="total"><span>TOTAL</span><b class="num">' . self::plata((float)$c['Total']) . '</b></div></div>';

        $qr = 'data:image/svg+xml;base64,' . base64_encode(FbQr::codificar((string)$c['QR'], 'L')->svg(4));
        $mail = $this->buscar('@') ?? '';
        $mailHtml = fb_e($mail);
        if (preg_match('/[\w.+-]+@[\w-]+(?:\.[\w-]+)+/', $mail, $m)) {
            $mailHtml = str_replace(fb_e($m[0]), '<a href="mailto:' . fb_e($m[0]) . '">' . fb_e($m[0]) . '</a>', $mailHtml);
        }
        return '<section class="pie">' . $izq . $tot . '</section>'
            . '<section class="afip"><img class="qr" alt="QR ARCA" src="' . $qr . '"><dl>'
            . '<dt>Atendido por</dt><dd>' . fb_e($v['Info1']) . '</dd>'
            . '<dt>CAE Nº</dt><dd class="cae num">' . fb_e($c['CAE']) . '</dd>'
            . '<dt>Vto. CAE</dt><dd class="num">' . fb_e($c['Vencimiento']) . '</dd>'
            . '</dl></section>'
            . ($mail !== '' ? '<div class="nota">' . $mailHtml . '</div>' : '');
    }

    public function html(): string
    {
        $hojas = fb_el_hojas($this->fac['det']);
        $total = count($hojas);
        $cab = $this->cabecera();
        $out = '';
        foreach ($hojas as $n => $filas) {
            $ultima = $n === $total - 1;
            $out .= '<div class="hoja">' . $cab . $this->detalle($filas)
                . ($total > 1 ? '<div class="hojas">Hoja ' . ($n + 1) . ' de ' . $total . ($ultima ? '' : ' — continúa en la hoja siguiente') . '</div>' : '')
                . '</div>' . ($ultima ? $this->pie() : '') . '</div>';
        }
        return $out;
    }
}

function fb_documento_elegante(array $fac): string
{
    $r = new FbElegante($fac);
    return '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8"><title>' . fb_e($fac['pdf']) . '</title>'
        . '<style>' . fb_el_css() . '@media screen { body { background: #6b7280; margin: 0; padding: 16px 0; }'
        . ' .hoja { margin: 0 auto 16px; box-shadow: 0 2px 12px rgba(0,0,0,.4); } }'
        . '@media print { body { margin: 0; } }</style></head><body>' . $r->html() . '</body></html>';
}
