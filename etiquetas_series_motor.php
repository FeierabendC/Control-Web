<?php
/**
 * Actualizar Series (réplica web de ABMStockSeries.vb del proyecto Visual).
 * Ingreso de series por RTI: Talonar RTI → CabMovS → MovStock + StockPar → Stock → SegCabC + SegTiposC.
 * Parseo de series igual al Visual (LimpiarPartida / LimpiarPartidaAnterior).
 */
if (!defined('ETIQUETAS_SERIES_MOTOR')) {
    define('ETIQUETAS_SERIES_MOTOR', 1);
}

require_once __DIR__ . '/etiquetas_print.inc.php';

const SERIES_PROV_DEFAULT = 'OSCAR BARRIOS';
const SERIES_MAX_LARGO = 14;

function series_pdo(?string $server = null): PDO
{
    $server = $server ?: 'serversql';
    $dsn = 'sqlsrv:Server=' . $server . ';Database=SBDABSRL;TrustServerCertificate=yes;LoginTimeout=12';
    $pdo = new PDO($dsn, 'sa', '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->setAttribute(PDO::SQLSRV_ATTR_QUERY_TIMEOUT, 60);
    return $pdo;
}

/** Al grabar: saca comillas simples; corta a los últimos 14 solo si se imprime etiqueta. */
function series_limpiar_grabar(string $serie, bool $imprime): string
{
    $s = str_replace("'", '', trim($serie));
    if ($imprime && strlen($s) > SERIES_MAX_LARGO) {
        $s = substr($s, -SERIES_MAX_LARGO);
    }
    return $s;
}

/** Al reimprimir: saca comillas simples y siempre corta a los últimos 14. */
function series_limpiar_reimpresion(string $serie): string
{
    $s = str_replace("'", '', trim($serie));
    if (strlen($s) > SERIES_MAX_LARGO) {
        $s = substr($s, -SERIES_MAX_LARGO);
    }
    return $s;
}

/**
 * Usuario Litoral (tabla Usuarios) del login web: Nombre se graba como usuario, CodigoPuestoTrabajo como puesto.
 * @return array{codigo:string,nombre:string,puesto:string}
 */
function series_usuario(PDO $pdo, string $codigoWeb): array
{
    $q = $pdo->prepare("SELECT RTRIM(Codigo) c, RTRIM(ISNULL(Nombre,'')) n, RTRIM(ISNULL(CodigoPuestoTrabajo,'')) p FROM Usuarios WHERE RTRIM(Codigo) = ?");
    $q->execute([trim($codigoWeb)]);
    $r = $q->fetch(PDO::FETCH_ASSOC);
    if (!$r || $r['p'] === '') {
        throw new RuntimeException('El usuario ' . $codigoWeb . ' no tiene puesto de trabajo en la tabla Usuarios.');
    }
    return ['codigo' => $r['c'], 'nombre' => $r['n'] !== '' ? $r['n'] : $r['c'], 'puesto' => $r['p']];
}

/** Busca por art_CodGen o art_CodBarras. */
function series_articulo(PDO $pdo, string $cod): ?array
{
    $cod = trim($cod);
    if ($cod === '') {
        return null;
    }
    $q = $pdo->prepare("
        SELECT TOP 1 RTRIM(art_CodGen) cod, RTRIM(ISNULL(art_DescGen,'')) descr,
               CAST(ISNULL(art_StockPart,0) AS int) stock_part,
               RTRIM(ISNULL(artda1_Cod,'')) da1, RTRIM(ISNULL(artda2_Cod,'')) da2
        FROM Articulos WHERE art_CodGen = ? OR art_CodBarras = ?
    ");
    $q->execute([$cod, $cod]);
    $r = $q->fetch(PDO::FETCH_ASSOC);
    if (!$r) {
        return null;
    }
    return [
        'cod' => $r['cod'],
        'desc' => $r['descr'],
        'stock_part' => (int)$r['stock_part'] === 1,
        'da1' => $r['da1'],
        'da2' => $r['da2'],
        'series' => series_en_stock($pdo, $r['cod']),
    ];
}

/** Series en stock (StockPar cantidad 1) del artículo. @return string[] */
function series_en_stock(PDO $pdo, string $codGen): array
{
    $q = $pdo->prepare("SELECT RTRIM(stp_Partida) p FROM StockPar WHERE stp_CantUM1 = 1 AND stpart_CodGen = ? ORDER BY stp_FecMod DESC, stp_Partida");
    $q->execute([$codGen]);
    return array_map('strval', $q->fetchAll(PDO::FETCH_COLUMN));
}

function series_activar(PDO $pdo, string $codGen): void
{
    $q = $pdo->prepare("UPDATE Articulos SET art_StockPart = 1 WHERE art_CodGen = ?");
    $q->execute([$codGen]);
}

function series_existe(PDO $pdo, string $codGen, string $serie): bool
{
    $q = $pdo->prepare("SELECT COUNT(*) FROM StockPar WHERE stpart_CodGen = ? AND stp_Partida = ?");
    $q->execute([$codGen, $serie]);
    return (int)$q->fetchColumn() > 0;
}

/** @return list<array{cod:string,razon:string}> */
function series_proveedores(PDO $pdo, string $texto): array
{
    $texto = trim($texto);
    if (mb_strlen($texto) < 2) {
        return [];
    }
    $q = $pdo->prepare("SELECT TOP 20 RTRIM(pro_Cod) cod, RTRIM(pro_RazSoc) razon FROM Proveed WHERE pro_RazSoc LIKE ? OR pro_Cod = ? ORDER BY pro_RazSoc");
    $q->execute(['%' . $texto . '%', $texto]);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

function series_scope_id(PDOStatement $st): int
{
    do {
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row && isset($row['id'])) {
            return (int)$row['id'];
        }
    } while ($st->nextRowset());
    throw new RuntimeException('No se obtuvo el ID insertado');
}

/**
 * Graba el ingreso RTI de series. Todo en una transacción.
 * @param string[] $series
 * @return array{nro:string,cms_id:int,series:string[]}
 */
function series_grabar(PDO $pdo, string $codWeb, string $codArt, string $proveedor, array $series, bool $imprime): array
{
    $usu = series_usuario($pdo, $codWeb);
    $art = series_articulo($pdo, $codArt);
    if (!$art) {
        throw new RuntimeException('El artículo no existe');
    }
    $codGen = $art['cod'];

    $limpias = [];
    foreach ($series as $s) {
        $l = series_limpiar_grabar((string)$s, $imprime);
        if ($l === '') {
            continue;
        }
        if (in_array($l, $limpias, true)) {
            throw new RuntimeException('La serie ' . $l . ' está repetida en la lista');
        }
        $limpias[] = $l;
    }
    if (!$limpias) {
        throw new RuntimeException('No hay series para grabar');
    }

    $q = $pdo->prepare("SELECT TOP 1 RTRIM(pro_Cod) cod, RTRIM(pro_RazSoc) raz, RTRIM(ISNULL(pro_Direc,'')) dir, RTRIM(ISNULL(pro_Loc,'')) loc,
                               RTRIM(ISNULL(pro_CUIT,'')) cuit, RTRIM(ISNULL(pro_NroIB,'')) ib
                        FROM Proveed WHERE pro_RazSoc = ?");
    $q->execute([trim($proveedor)]);
    $prov = $q->fetch(PDO::FETCH_ASSOC);
    if (!$prov) {
        throw new RuntimeException('Proveedor NO encontrado: ' . $proveedor);
    }

    $ahora = date('Y-m-d H:i:s');
    $primerDiaMes = date('Y-m-01 00:00:00');

    $pdo->beginTransaction();
    try {
        foreach ($limpias as $l) {
            if (series_existe($pdo, $codGen, $l)) {
                throw new RuntimeException('La serie ' . $l . ' ya existe en la base de datos');
            }
        }

        // 1. Talonario RTI (bloqueado hasta el commit)
        $q = $pdo->query("SELECT tal_ActualNro FROM Talonar WITH (UPDLOCK, HOLDLOCK) WHERE tal_Cod = 'RTI'");
        $actual = $q->fetchColumn();
        if ($actual === false) {
            throw new RuntimeException('No existe el talonario RTI');
        }
        $nuevo = (int)$actual + 1;
        $pdo->prepare("UPDATE Talonar SET tal_ActualNro = ? WHERE tal_Cod = 'RTI'")->execute([$nuevo]);
        $nro = str_pad((string)$nuevo, 8, '0', STR_PAD_LEFT);

        // 2. Cabecera CabMovS
        $st = $pdo->prepare("
            SET NOCOUNT ON;
            INSERT INTO CabMovs (cmsemp_Codigo, cmssuc_Cod, cms_FComp, cms_circuito, cmstco_Cod, cmsptr_Cod, cms_CodPvt, cms_Letra,
                                 cms_Nro, cmspro_Cod, cms_CodApe, cms_FecMod, cmsusu_Codigo, cms_convert, cms_FContab, cms_PasadoCG)
            VALUES ('BSRL', ' ', ?, 'C', 'RTI', ?, '00002', 'X', ?, ?, ' ', ?, ?, ' ', ?, 'C');
            SELECT CAST(SCOPE_IDENTITY() AS int) AS id;
        ");
        $st->execute([$ahora, $usu['puesto'], $nro, $prov['cod'], $ahora, $usu['nombre'], $ahora]);
        $cmsId = series_scope_id($st);

        // 3. Detalle MovStock + StockPar por serie
        $insMov = $pdo->prepare("
            INSERT INTO MovStock (mstemp_Codigo, mstsuc_Cod, mstcms_ID, mstda1_cod, mstda2_cod, mstart_tipo, mstart_codGen,
                                  mstart_CodEle1, mstart_CodEle2, mstart_CodEle3, mstdep_cod, mst_CantUM1, mst_CantUM2,
                                  mst_CantStockUM1, mst_CantStockUM2, mststp_Partida, mststs_Serie, mst_PrCostoT, mst_Kit,
                                  mst_PasadoCC, mst_PrCostoTME)
            VALUES ('BSRL', ' ', ?, ?, ?, '1', ?, ' ', ' ', ' ', '000', 1, 0, 0, 0, ?, ' ', 0, ' ', 'N', 0)
        ");
        $insPar = $pdo->prepare("
            INSERT INTO StockPar (stpart_CodGen, stpart_CodEle1, stpart_CodEle2, stpart_CodEle3, stpdep_Cod, stp_Partida,
                                  stp_CantUM1, stp_CantUM2, stp_CantCompUM1, stp_CantCompUM2, stp_FechVtoIng, stp_Obs,
                                  stp_OtrosDatos, stp_FecMod, stpusu_Codigo)
            VALUES (?, '', '', '', '000', ?, 1, 0, 0, 0, ?, ?, 'X', ?, ?)
        ");
        foreach ($limpias as $l) {
            $insMov->execute([$cmsId, $art['da1'], $art['da2'], $codGen, $l]);
            $insPar->execute([$codGen, $l, $ahora, $prov['raz'], $ahora, $usu['nombre']]);
        }

        // 4. Stock del depósito 000
        $q = $pdo->prepare("SELECT stk_CantUM1 FROM Stock WITH (UPDLOCK) WHERE stkart_CodGen = ? AND stkdep_Cod = '000'");
        $q->execute([$codGen]);
        $stk = $q->fetchColumn();
        $cuenta = count($limpias);
        if ($stk === false) {
            $pdo->prepare("
                INSERT INTO Stock (stkart_CodGen, stkart_CodEle1, stkart_CodEle2, stkart_CodEle3, stkdep_Cod, stk_CantUM1,
                                   stk_CantUM2, stk_CantCompUM1, stk_CantCompUM2, stk_FecMod, stkusu_Codigo)
                VALUES (?, '', '', '', '000', ?, 0, 0, 0, ?, ?)
            ")->execute([$codGen, $cuenta, $ahora, $usu['nombre']]);
        } else {
            $pdo->prepare("UPDATE Stock SET stk_CantUM1 = ?, stkusu_Codigo = ?, stk_FecMod = ? WHERE stkart_CodGen = ? AND stkdep_Cod = '000'")
                ->execute([(float)$stk + $cuenta, $usu['nombre'], $ahora, $codGen]);
        }

        // 5. Seguimiento SegCabC + SegTiposC (mismo scc_ID)
        $st = $pdo->prepare("
            SET NOCOUNT ON;
            INSERT INTO SegCabC (
                sccemp_Codigo, sccsuc_Cod, sccptr_Cod, sccpre_Cod, scc_OrigenComp, scc_FContab,
                scc_FDDJJ, scc_IncluDDJJ, scctop_Cod, scc_Estado, scc_FIngreso, scc_FEmision,
                scc_FRecep, sccpro_Cod, sccpro_RazSoc, sccpro_Direc, sccpro_Loc, sccprv_Codigo,
                sccpro_CodPos, scctdc_Cod, sccpro_CUIT, sccpro_NroIB, sccsiv_Cod, sccprv_CodigoIB,
                sccmon_codigo, sccmtca_codigo, sccmcot_cotiza, scc_TipoDlp, scc_DtoComTasa1,
                scc_DtoComTasa2, scc_DtoComTasa3, scccpg_Cod, scc_DtoFinTasa, scc_ImpDtoCom,
                scc_ImpDtoFin, scc_Mens, scc_ActStock, scc_Remite, scc_Fact, scc_GenPendRt,
                scc_GenPendFc, scc_TransfStk, scc_SgnStk, sccdep_Cod, scc_Anticipo, scc_CumpXPgm,
                scc_CoefFinImpl, scc_Dias, scctxa_Cod, scctxa_Texto, scc_CodApe, scc_PasadoACC,
                scc_Convert, sccemp_CodigoMs, scccms_ID, scc_ModVenc, scc_FecMod, sccusu_Codigo,
                scc_CotizaClausula, scc_CantidadHojas, sccpai_Cod)
            VALUES (
                'BSRL', '', ?, '0001', 'R', ?,
                ?, 255, '', 'S', ?, ?,
                ?, ?, ?, ?, ?, '014',
                '3300', '1', ?, ?, '1', '002',
                '1', 'UNI', 1, '1', 0,
                0, 0, '0', 0, 0,
                0, '', 1, 1, 0, 0,
                1, 0, '1', '000', 0, 0,
                0, 0, '', '', '', 0,
                '', 'BSRL', ?, 0, ?, 'CNV',
                0, 0, '1');
            SELECT CAST(SCOPE_IDENTITY() AS int) AS id;
        ");
        $st->execute([
            $usu['puesto'], $ahora,
            $primerDiaMes, $ahora, $ahora,
            $ahora, $prov['cod'], $prov['raz'], $prov['dir'], $prov['loc'],
            $prov['cuit'], $prov['ib'],
            $cmsId, $ahora,
        ]);
        $sccId = series_scope_id($st);

        $pdo->prepare("
            INSERT INTO SegTiposC (spcemp_Codigo, spcsuc_Cod, spcscc_ID, spctco_Circuito, spctco_Cod, spctco_TipoFijo, spc_Orig,
                                   spc_Letra, spc_CodPvt, spc_Nro, spctco_Remite, spctco_Fact, spctco_GenPendRt, spctco_GenPendFc,
                                   spctco_TransfStk, spctco_AcStk, spctco_SgnStk, spc_OrdenLis, spc_BPM)
            VALUES ('BSRL', ' ', ?, 'C', 'RTI', 'RT', 'O', 'X', '00002', ?, 1, 0, 0, 1, 0, 1, '1', 1, 'N')
        ")->execute([$sccId, $nro]);

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return ['nro' => $nro, 'cms_id' => $cmsId, 'scc_id' => $sccId, 'series' => $limpias, 'articulo' => $codGen];
}

/**
 * Reimpresión: limpia a 14 y, si la serie cambió, la renombra en StockPar / MovStock / SegDetC del artículo.
 * @param string[] $series
 * @return list<array{original:string,serie:string,renombrada:bool}>
 */
function series_preparar_reimpresion(PDO $pdo, string $codGen, array $series): array
{
    $out = [];
    $pdo->beginTransaction();
    try {
        foreach ($series as $orig) {
            $orig = (string)$orig;
            $nueva = series_limpiar_reimpresion($orig);
            $ren = $nueva !== $orig && $nueva !== '';
            if ($ren) {
                $pdo->prepare("UPDATE StockPar SET stp_Partida = ? WHERE stpart_CodGen = ? AND stp_Partida = ?")->execute([$nueva, $codGen, $orig]);
                $pdo->prepare("UPDATE MovStock SET mststp_Partida = ? WHERE mstart_codGen = ? AND mststp_Partida = ?")->execute([$nueva, $codGen, $orig]);
                $pdo->prepare("UPDATE SegDetC SET sdcstp_Partida = ? WHERE sdcart_codGen = ? AND sdcstp_Partida = ?")->execute([$nueva, $codGen, $orig]);
            }
            $out[] = ['original' => $orig, 'serie' => $nueva, 'renombrada' => $ren];
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return $out;
}

/**
 * Imprime una etiqueta por serie en la Zebra de la web.
 * @param string[] $series
 * @return array{ok:bool,impresas:int,error:string}
 */
function series_imprimir(array $series, string $modo): array
{
    $estado = etiquetas_printer_status();
    if (empty($estado['ok'])) {
        return ['ok' => false, 'impresas' => 0, 'error' => 'Impresora no disponible: ' . ($estado['detail'] ?? '')];
    }
    $n = 0;
    foreach ($series as $s) {
        $res = etiquetas_print_raw(etiquetas_build_payload((string)$s, $modo === 'qr' ? 'qr' : 'barcode'));
        if (empty($res['ok'])) {
            return ['ok' => false, 'impresas' => $n, 'error' => $res['error'] ?? 'Error al imprimir'];
        }
        $n++;
    }
    return ['ok' => true, 'impresas' => $n, 'error' => ''];
}
