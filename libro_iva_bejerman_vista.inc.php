<?php
/**
 * Informe en el formato del papel de Bejerman (Análisis de operaciones de ventas).
 */
require_once __DIR__ . '/libro_iva_bejerman_motor.php';

function libiva_css_informe(): string
{
    return <<<'CSS'
.papel{background:#fff;color:#000;font-family:Arial,Helvetica,sans-serif;font-size:11px;padding:16px 18px 22px}
.papel .top{display:flex;justify-content:space-between;align-items:flex-start;font-size:12px}
.papel .emp{font-weight:700}
.papel h2{margin:8px 0 2px;text-align:center;font-size:16px;font-weight:700}
.papel .sub{text-align:center;font-size:12px;font-weight:700;margin:0 0 8px}
.papel .meta{display:flex;justify-content:space-between;font-size:12px;margin:0 0 8px;padding:0 8%}
.papel table{width:100%;border-collapse:collapse;font-variant-numeric:tabular-nums}
.papel thead th{border-top:1px solid #000;border-bottom:2px solid #000;padding:4px 6px;text-align:left;font-size:11px;background:#fff}
.papel thead th:first-child{border-left:1px solid #000}
.papel thead th:last-child{border-right:3px solid #000}
.papel th.r,.papel td.r{text-align:right}
.papel th.reint{white-space:normal;width:18%;line-height:1.15}
.papel td{padding:1px 6px;white-space:nowrap}
.papel tr.tasa td{font-weight:700;padding-top:10px}
.papel tr.tasa .noins{display:inline-block;margin-left:36px}
.papel tr.tot td{font-weight:700;border-top:1px solid #000;padding-top:3px}
.papel tr.gen td{font-weight:700;border-top:1px solid #000;border-bottom:1px solid #000;padding:4px 6px}
.papel .vacio{padding:12px 0;font-size:12px}
CSS;
}

function libiva_html_informe(array $vista, string $periodoTxt, string $fechaLarga): string
{
    $h = static function ($s) {
        return libiva_h($s);
    };
    $m = static function ($n) {
        return libiva_money($n);
    };
    $html = '<article class="papel">';
    $html .= '<div class="top"><div class="emp">BSRL - BARRIOS COMPUTACION S.R.L.</div><div>' . $h($fechaLarga) . '</div></div>';
    $html .= '<h2>Análisis de Operaciones de Ventas</h2>';
    $html .= '<p class="sub">' . $h($vista['titulo']) . '</p>';
    $html .= '<div class="meta"><span>Período de DDJJ: ' . $h($periodoTxt) . '</span><span>Bienes de uso: Ambos</span></div>';
    if (!$vista['bloques']) {
        $html .= '<p class="vacio">Sin comprobantes en este período.</p></article>';
        return $html;
    }
    $html .= '<table><thead><tr>';
    $html .= '<th>Situación IVA</th><th class="r">Importe Neto</th><th class="r">IVA Insc.</th>';
    $html .= '<th class="r reint">Reint. IVA Dec.<br>1043/16</th>';
    $html .= '</tr></thead><tbody>';
    foreach ($vista['bloques'] as $b) {
        $html .= '<tr class="tasa"><td colspan="4">Tasa IVA Inscripto : ' . $h($b['tasa_txt'])
            . '<span class="noins">Tasa IVA No Inscripto : 0,00</span></td></tr>';
        foreach ($b['filas'] as $f) {
            $html .= '<tr><td>' . $h($f['nombre']) . '</td><td class="r">' . $m($f['neto'])
                . '</td><td class="r">' . $m($f['iva']) . '</td><td></td></tr>';
        }
        $html .= '<tr class="tot"><td>Total ' . $h($b['tasa_txt']) . ' &nbsp; 0,00 :</td><td class="r">'
            . $m($b['neto']) . '</td><td class="r">' . $m($b['iva']) . '</td><td></td></tr>';
    }
    $html .= '<tr class="gen"><td>Total General:</td><td class="r">' . $m($vista['neto'])
        . '</td><td class="r">' . $m($vista['iva']) . '</td><td></td></tr>';
    $html .= '</tbody></table></article>';
    return $html;
}
