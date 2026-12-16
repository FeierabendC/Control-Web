<?php
/**
 * Generador mínimo de .xlsx (sin librerías, con ZipArchive).
 * Cada hoja: título, encabezado con filtro, fila 3 congelada, formatos de fecha / $ y fila TOTAL con SUBTOTAL.
 *
 * $hojas = [[
 *   'nombre' => 'Detalle', 'titulo' => '...',
 *   'cols' => [['Fecha', 'fecha', 12], ['Cliente', 'texto', 40], ['Total', 'money', 16], ...],  // tipo: texto|fecha|money|entero|num
 *   'filas' => [[...], ...],
 *   'totales' => [indiceCol => true, ...],   // columnas que suman en la fila TOTAL
 * ], ...]
 */

function xlsx_col(int $i): string
{
    $s = '';
    for ($i++; $i > 0; $i = intdiv($i - 1, 26)) {
        $s = chr(65 + ($i - 1) % 26) . $s;
    }
    return $s;
}

function xlsx_esc(string $s): string
{
    $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $s);
    return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

function xlsx_fecha_serial(string $f): ?float
{
    $t = strtotime($f);
    return $t === false ? null : round(($t + (int)date('Z', $t)) / 86400 + 25569, 6);
}

function xlsx_hoja_xml(array $h): string
{
    // Estilos (índices de cellXfs en xlsx_estilos_xml)
    $est = ['texto' => 0, 'fecha' => 2, 'money' => 3, 'entero' => 7, 'num' => 8];
    $cols = $h['cols'];
    $nc = count($cols);
    $ult = xlsx_col($nc - 1);
    $filas = $h['filas'];
    $n = count($filas);

    $x = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<sheetViews><sheetView workbookViewId="0"' . (!empty($h['activa']) ? ' tabSelected="1"' : '') . '>'
        . '<pane ySplit="3" topLeftCell="A4" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
        . '<sheetFormatPr defaultRowHeight="15"/><cols>';
    foreach ($cols as $i => $c) {
        $x .= '<col min="' . ($i + 1) . '" max="' . ($i + 1) . '" width="' . (float)($c[2] ?? 14) . '" customWidth="1"/>';
    }
    $x .= '</cols><sheetData>';

    $x .= '<row r="1" ht="20" customHeight="1"><c r="A1" t="inlineStr" s="6"><is><t>' . xlsx_esc((string)$h['titulo']) . '</t></is></c></row>';
    $x .= '<row r="3">';
    foreach ($cols as $i => $c) {
        $x .= '<c r="' . xlsx_col($i) . '3" t="inlineStr" s="1"><is><t>' . xlsx_esc($c[0]) . '</t></is></c>';
    }
    $x .= '</row>';

    $sumas = [];
    foreach ($filas as $k => $f) {
        $r = $k + 4;
        $x .= '<row r="' . $r . '">';
        foreach ($cols as $i => $c) {
            $v = $f[$i] ?? null;
            if ($v === null || $v === '') {
                continue;
            }
            $ref = xlsx_col($i) . $r;
            $tipo = $c[1];
            if ($tipo === 'fecha') {
                $s = xlsx_fecha_serial((string)$v);
                $x .= $s === null ? '<c r="' . $ref . '" t="inlineStr"><is><t>' . xlsx_esc((string)$v) . '</t></is></c>' : '<c r="' . $ref . '" s="2"><v>' . $s . '</v></c>';
            } elseif ($tipo === 'texto') {
                $x .= '<c r="' . $ref . '" t="inlineStr"><is><t xml:space="preserve">' . xlsx_esc((string)$v) . '</t></is></c>';
            } else {
                $x .= '<c r="' . $ref . '" s="' . $est[$tipo] . '"><v>' . (0 + $v) . '</v></c>';
                $sumas[$i] = ($sumas[$i] ?? 0) + $v;
            }
        }
        $x .= '</row>';
    }

    $rt = $n + 4;
    $x .= '<row r="' . $rt . '">';
    foreach ($cols as $i => $c) {
        $ref = xlsx_col($i) . $rt;
        if ($i === 0) {
            $x .= '<c r="' . $ref . '" t="inlineStr" s="4"><is><t>TOTAL</t></is></c>';
        } elseif (!empty($h['totales'][$i])) {
            $L = xlsx_col($i);
            $s = $c[1] === 'money' ? 5 : 9;
            $x .= '<c r="' . $ref . '" s="' . $s . '"><f>SUBTOTAL(9,' . $L . '4:' . $L . ($rt - 1) . ')</f><v>' . round($sumas[$i] ?? 0, 2) . '</v></c>';
        } else {
            $x .= '<c r="' . $ref . '" s="4"/>';
        }
    }
    $x .= '</row></sheetData>';
    $x .= '<autoFilter ref="A3:' . $ult . max(3, $rt - 1) . '"/>';
    $x .= '<pageMargins left="0.4" right="0.4" top="0.5" bottom="0.5" header="0.3" footer="0.3"/>'
        . '<pageSetup orientation="landscape" fitToHeight="0"/></worksheet>';
    return $x;
}

function xlsx_estilos_xml(): string
{
    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<numFmts count="3"><numFmt numFmtId="164" formatCode="dd/mm/yyyy"/>'
        . '<numFmt numFmtId="165" formatCode="&quot;$&quot; #,##0.00;[Red]&quot;-$&quot; #,##0.00"/>'
        . '<numFmt numFmtId="166" formatCode="#,##0.##"/></numFmts>'
        . '<fonts count="3"><font><sz val="10"/><name val="Calibri"/></font>'
        . '<font><b/><sz val="10"/><name val="Calibri"/></font>'
        . '<font><b/><sz val="13"/><color rgb="FF1F3864"/><name val="Calibri"/></font></fonts>'
        . '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FFDDEBF7"/><bgColor indexed="64"/></patternFill></fill></fills>'
        . '<borders count="3"><border><left/><right/><top/><bottom/><diagonal/></border>'
        . '<border><left/><right/><top/><bottom style="thin"><color rgb="FF8EA9DB"/></bottom><diagonal/></border>'
        . '<border><left/><right/><top style="medium"><color rgb="FF1F3864"/></top><bottom/><diagonal/></border></borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="10">'
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'                                                    // 0 texto
        . '<xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1"><alignment vertical="center"/></xf>' // 1 encabezado
        . '<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"><alignment horizontal="left"/></xf>' // 2 fecha
        . '<xf numFmtId="165" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'                             // 3 $
        . '<xf numFmtId="0" fontId="1" fillId="0" borderId="2" xfId="0" applyFont="1" applyBorder="1"/>'                      // 4 total texto
        . '<xf numFmtId="165" fontId="1" fillId="0" borderId="2" xfId="0" applyNumberFormat="1" applyFont="1" applyBorder="1"/>' // 5 total $
        . '<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1"/>'                                      // 6 título
        . '<xf numFmtId="3" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'                               // 7 entero
        . '<xf numFmtId="166" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'                             // 8 num
        . '<xf numFmtId="3" fontId="1" fillId="0" borderId="2" xfId="0" applyNumberFormat="1" applyFont="1" applyBorder="1"/>' // 9 total entero
        . '</cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
}

/** Devuelve el contenido binario del .xlsx. */
function xlsx_generar(array $hojas): string
{
    $tmp = tempnam(sys_get_temp_dir(), 'xlsx');
    $z = new ZipArchive();
    if ($z->open($tmp, ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('No se pudo crear el archivo Excel');
    }
    $ct = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
    $wbSheets = '';
    $wbRels = '';
    $nombres = '';
    foreach (array_values($hojas) as $i => $h) {
        $id = $i + 1;
        $z->addFromString("xl/worksheets/sheet$id.xml", xlsx_hoja_xml($h));
        $ct .= '<Override PartName="/xl/worksheets/sheet' . $id . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        $nom = mb_substr(preg_replace('/[\\\\\/\?\*\[\]:]/', ' ', (string)$h['nombre']), 0, 31);
        $wbSheets .= '<sheet name="' . xlsx_esc($nom) . '" sheetId="' . $id . '" r:id="rId' . $id . '"/>';
        $wbRels .= '<Relationship Id="rId' . $id . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $id . '.xml"/>';
        $ult = xlsx_col(count($h['cols']) - 1);
        $nombres .= '<definedName name="_xlnm._FilterDatabase" localSheetId="' . $i . '" hidden="1">\'' . xlsx_esc(str_replace("'", "''", $nom)) . '\'!$A$3:$' . $ult . '$' . max(3, count($h['filas']) + 3) . '</definedName>';
    }
    $n = count($hojas);
    $ct .= '</Types>';
    $z->addFromString('[Content_Types].xml', $ct);
    $z->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
    $z->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<bookViews><workbookView activeTab="0"/></bookViews><sheets>' . $wbSheets . '</sheets>'
        . '<definedNames>' . $nombres . '</definedNames><calcPr calcId="191029" fullCalcOnLoad="1"/></workbook>');
    $z->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $wbRels
        . '<Relationship Id="rId' . ($n + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
    $z->addFromString('xl/styles.xml', xlsx_estilos_xml());
    $z->close();
    $bin = file_get_contents($tmp);
    @unlink($tmp);
    return $bin;
}
