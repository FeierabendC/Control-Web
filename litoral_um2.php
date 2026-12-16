<?php
// 2da unidad de medida: el stock va siempre en la unidad 1 del artículo; la 2 es otra forma de vender
// (1 unidad 2 = equiv unidades 1). Cada renglón vendido en unidad 2 guarda su equivalencia en lit_ventas_um,
// así una NC o un remito facturado después devuelven lo mismo aunque cambie la equivalencia del artículo.

function litoral_um2_ensure(PDO $pdo)
{
    static $ok = false;
    if ($ok) {
        return;
    }
    $pdo->exec("IF OBJECT_ID('lit_art_um2', 'U') IS NULL CREATE TABLE lit_art_um2 (
        art_cod varchar(40) NOT NULL PRIMARY KEY, um2 varchar(10) NOT NULL, equiv float NOT NULL)");
    $pdo->exec("IF OBJECT_ID('lit_ventas_um', 'U') IS NULL CREATE TABLE lit_ventas_um (
        id_det int NOT NULL PRIMARY KEY, equiv float NOT NULL)");
    $ok = true;
}

/** Configuración guardada del artículo: ['um2' => código UniMed, 'equiv' => float] o null. */
function litoral_um2_art(PDO $pdo, $cod)
{
    litoral_um2_ensure($pdo);
    $st = $pdo->prepare('SELECT RTRIM(um2) AS um2, equiv FROM lit_art_um2 WHERE art_cod = ?');
    $st->execute([trim((string)$cod)]);
    $r = $st->fetch();
    $st->closeCursor();
    return $r && (float)$r['equiv'] > 0 ? ['um2' => (string)$r['um2'], 'equiv' => (float)$r['equiv']] : null;
}

function litoral_um2_set(PDO $pdo, $cod, $um2, $equiv)
{
    litoral_um2_ensure($pdo);
    $cod = trim((string)$cod);
    $pdo->prepare('DELETE FROM lit_art_um2 WHERE art_cod = ?')->execute([$cod]);
    if ($um2 !== null) {
        $pdo->prepare('INSERT INTO lit_art_um2 (art_cod, um2, equiv) VALUES (?, ?, ?)')->execute([$cod, (string)$um2, (float)$equiv]);
    }
}

/** ¿Algún artículo usa esa unidad como 2da? (para no borrarla de Unidades de medida). */
function litoral_um2_en_uso(PDO $pdo, $umCod)
{
    litoral_um2_ensure($pdo);
    $st = $pdo->prepare('SELECT COUNT(*) FROM lit_art_um2 WHERE RTRIM(um2) = ?');
    $st->execute([(string)$umCod]);
    return (int)$st->fetchColumn() > 0;
}

/** Texto corto de una unidad (como litoral_stm_umed: 3 letras de la descripción). */
function litoral_um2_label(PDO $pdo, $umCod)
{
    $st = $pdo->prepare('SELECT TOP 1 RTRIM(ISNULL(ume_Desc, \'\')) FROM UniMed WHERE RTRIM(ume_Cod) = ?');
    $st->execute([(string)$umCod]);
    $des = litoral_tab_str($st->fetchColumn() ?: '');
    $st->closeCursor();
    return $des !== '' ? strtoupper(substr($des, 0, 3)) : substr((string)$umCod, 0, 6);
}

/**
 * Para vender: null si Parámetros generales no trabaja con 2 unidades o el artículo no la tiene.
 * aj = Articulos.Coef: ajuste % del precio de la unidad 2 (+ recargo, - descuento) sobre precio 1 × equivalencia.
 */
function litoral_um2_venta(PDO $pdo, $cod, array $conf)
{
    if (empty($conf['art_2_um'])) {
        return null;
    }
    $u = litoral_um2_art($pdo, $cod);
    if (!$u) {
        return null;
    }
    $st = $pdo->prepare('SELECT TOP 1 ISNULL(Coef, 0) FROM Articulos WHERE LTRIM(RTRIM(CAST(Codigo AS varchar(40)))) = ?');
    $st->execute([trim((string)$cod)]);
    $aj = (float)$st->fetchColumn();
    $st->closeCursor();
    return ['umed' => litoral_um2_label($pdo, $u['um2']), 'equiv' => $u['equiv'], 'aj' => $aj > -100 ? $aj : 0.0];
}

/** Equivalencia de renglones ya grabados: [id VentasDet => equiv]; los que no están son 1. */
function litoral_um2_dets(PDO $pdo, array $ids)
{
    $ids = array_values(array_filter(array_map('intval', $ids)));
    if (!$ids) {
        return [];
    }
    litoral_um2_ensure($pdo);
    $out = [];
    foreach (array_chunk($ids, 500) as $ch) {
        foreach ($pdo->query('SELECT id_det, equiv FROM lit_ventas_um WHERE id_det IN (' . implode(',', $ch) . ')') as $r) {
            $out[(int)$r['id_det']] = (float)$r['equiv'];
        }
    }
    return $out;
}

/** Guarda la equivalencia del último renglón insertado del comprobante (solo si no es 1). */
function litoral_um2_det_guardar(PDO $pdo, $idPed, $equiv)
{
    if (abs((float)$equiv - 1) < 0.000000001) {
        return;
    }
    litoral_um2_ensure($pdo);
    $st = $pdo->prepare('SELECT MAX(id) FROM VentasDet WHERE id_ped = ?');
    $st->execute([(int)$idPed]);
    $idDet = (int)$st->fetchColumn();
    $st->closeCursor();
    if ($idDet > 0) {
        $pdo->prepare('INSERT INTO lit_ventas_um (id_det, equiv) VALUES (?, ?)')->execute([$idDet, (float)$equiv]);
    }
}
