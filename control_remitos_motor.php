<?php
/**
 * Motor de chequeo de remitos / stock del dia.
 * Port de TableroStock\MotorChequeo.vb (app de escritorio) a PHP.
 * Lee SBDABSRL (Bejerman) y SERVICIOTECNICO en el mismo server.
 */

define('CR_NIVEL_OK', 0);
define('CR_NIVEL_DESFASE', 1);
define('CR_NIVEL_ERROR', 2);

class MotorChequeoRemitos
{
    const GRACIA_SEGUNDOS = 20;
    const TOL = 0.001;

    /** @var PDO */
    private $cn;
    /** @var PDO|null */
    private $cnSt = null;

    private $anulsRemito = [];
    private $remitosDeAnul = [];
    private $rtdCubiertos = [];
    private $rtdPorCms = [];
    private $renglonesCms = null;
    private $idsDevueltosIst = [];
    private $movsDelDia = [];

    public function __construct(PDO $cn, $cnSt = null)
    {
        $this->cn = $cn;
        $this->cnSt = $cnSt;
    }

    // ---------------------------------------------------------------- helpers

    private static function ucs($s)
    {
        return strtoupper(trim((string)$s));
    }

    private static function sameCode($a, $b)
    {
        return self::ucs($a) === self::ucs($b);
    }

    private static function clave($sku, $dep)
    {
        return self::ucs($sku) . '|' . self::ucs($dep);
    }

    /** Equivalente a ToString("0.####") de .NET. */
    public static function num($v)
    {
        $s = number_format((float)$v, 4, '.', '');
        $s = rtrim(rtrim($s, '0'), '.');
        if ($s === '' || $s === '-' || $s === '-0') {
            $s = '0';
        }
        return $s;
    }

    private static function esComodin($sku)
    {
        // Solo 1 y 105. No tratar como comodin codigos numericos reales (ej. 042607).
        $s = trim((string)$sku);
        if ($s === '') {
            return false;
        }
        if ($s === '1' || $s === '105') {
            return true;
        }
        $sinCeros = ltrim($s, '0');
        if ($sinCeros === '') {
            return false;
        }
        return ($sinCeros === '1' || $sinCeros === '105') && strlen($s) <= 4;
    }

    private static function esLitoral(array $cab)
    {
        $t = $cab['tipo'];
        if ($t === 'SST' || $t === 'IST' || $t === 'ENT' || $t === 'SAL') {
            return false;
        }
        if ($t === 'RT1') {
            return true;
        }
        if ($cab['letra'] === 'X') {
            return true;
        }
        return $cab['pto'] === '0002' || $cab['pto'] === '0006' || $cab['pto'] === '9000';
    }

    public static function nombreTipo($tipo)
    {
        switch ($tipo) {
            case 'RT':  return 'Remito';
            case 'RT1': return 'Remito interno (efectivo)';
            case 'REN': return 'Remito de entrega';
            case 'RTD': return 'Remito de devolución';
            case 'SST': return 'SST · solicitud técnico';
            case 'IST': return 'IST · devolución técnico';
            case 'ENT': return 'Ingreso ajuste';
            case 'SAL': return 'Salida ajuste';
            default:    return $tipo;
        }
    }

    private static function fecha($v)
    {
        if ($v === null || $v === '') {
            return null;
        }
        if ($v instanceof DateTimeInterface) {
            return new DateTimeImmutable($v->format('Y-m-d H:i:s'));
        }
        try {
            return new DateTimeImmutable((string)$v);
        } catch (Exception $e) {
            return null;
        }
    }

    private static function inInts(array $ids)
    {
        $out = [];
        foreach ($ids as $i) {
            $out[(int)$i] = true;
        }
        if (!$out) {
            return 'NULL';
        }
        return implode(',', array_keys($out));
    }

    private function inStrs(array $vals)
    {
        $out = [];
        foreach ($vals as $v) {
            $v = trim((string)$v);
            if ($v === '') {
                continue;
            }
            $out["'" . str_replace("'", "''", $v) . "'"] = true;
        }
        if (!$out) {
            return "''";
        }
        return implode(',', array_keys($out));
    }

    private function query(PDO $cn, $sql, $timeout = 60)
    {
        $st = $cn->prepare($sql);
        if (defined('PDO::SQLSRV_ATTR_QUERY_TIMEOUT')) {
            $st->setAttribute(PDO::SQLSRV_ATTR_QUERY_TIMEOUT, (int)$timeout);
        }
        $st->execute();
        return $st;
    }

    private static function lotes(array $vals, $tam = 900)
    {
        $u = array_values(array_unique(array_map(function ($v) {
            return is_string($v) ? trim($v) : $v;
        }, $vals), SORT_REGULAR));
        if (!$u) {
            return [];
        }
        return array_chunk($u, $tam);
    }

    private function addCheck(array &$item, $tabla, $ok, $detalle, $esDesfase = false)
    {
        if ($ok) {
            $n = CR_NIVEL_OK;
        } elseif ($esDesfase) {
            $n = CR_NIVEL_DESFASE;
        } else {
            $n = CR_NIVEL_ERROR;
        }
        $item['tablas'][] = ['tabla' => $tabla, 'nivel' => $n, 'detalle' => $detalle];
    }

    // ---------------------------------------------------------------- lectura

    private function leerCabeceras()
    {
        $sql = "SELECT cms_ID, cms_FComp, cms_FecMod, RTRIM(cmstco_Cod) tipo, RTRIM(ISNULL(cms_Letra,' ')) letra, "
            . "RTRIM(ISNULL(cms_CodPvt,' ')) pto, RTRIM(cms_Nro) num, RTRIM(ISNULL(cmsusu_Codigo,' ')) usu, "
            . "RTRIM(ISNULL(cmscli_Cod,' ')) cli "
            . "FROM CabMovS WHERE (CAST(cms_FComp AS date) = CAST(GETDATE() AS date) "
            . "OR CAST(cms_FecMod AS date) = CAST(GETDATE() AS date)) "
            . "AND RTRIM(cmstco_Cod) IN ('RT','RTD','SST','IST','REN','RT1') "
            . "AND ISNULL(cms_Circuito,'') <> 'C' ORDER BY cms_ID DESC";
        $list = [];
        foreach ($this->query($this->cn, $sql, 60) as $r) {
            $f = self::fecha($r['cms_FComp']);
            if ($f === null) {
                $f = self::fecha($r['cms_FecMod']);
            }
            $list[] = [
                'cms_id'  => (int)$r['cms_ID'],
                'fecha'   => $f,
                'tipo'    => trim((string)$r['tipo']),
                'letra'   => trim((string)$r['letra']),
                'pto'     => trim((string)$r['pto']),
                'nro'     => trim((string)$r['num']),
                'usuario' => trim((string)$r['usu']),
                'cliente' => trim((string)$r['cli']),
            ];
        }
        return $list;
    }

    private function leerMovimientos(array $ids)
    {
        $list = [];
        foreach (self::lotes($ids) as $lote) {
            $sql = "SELECT mst_ID, mstcms_ID, RTRIM(mstart_CodGen) sku, CAST(mst_CantUM1 AS float) cant, "
                . "RTRIM(ISNULL(mstdep_Cod,' ')) dep, RTRIM(ISNULL(mststp_Partida,' ')) part "
                . "FROM MovStock WHERE mstcms_ID IN (" . self::inInts($lote) . ")";
            foreach ($this->query($this->cn, $sql, 60) as $r) {
                $list[] = [
                    'mst_id'  => (int)$r['mst_ID'],
                    'cms_id'  => (int)$r['mstcms_ID'],
                    'sku'     => trim((string)$r['sku']),
                    'cant'    => (float)$r['cant'],
                    'dep'     => trim((string)$r['dep']),
                    'partida' => trim((string)$r['part']),
                ];
            }
        }
        return $list;
    }

    private function leerArticulos(array $skus)
    {
        $dic = [];
        foreach (self::lotes($skus) as $lote) {
            $sql = "SELECT RTRIM(art_CodGen) sku, art_DescGen descgen, CAST(ISNULL(art_StockPart,0) AS int) part "
                . "FROM Articulos WHERE RTRIM(art_CodGen) IN (" . $this->inStrs($lote) . ")";
            foreach ($this->query($this->cn, $sql, 60) as $r) {
                $sku = trim((string)$r['sku']);
                $dic[self::ucs($sku)] = [
                    'sku'        => $sku,
                    'desc'       => trim((string)$r['descgen']),
                    'stock_part' => ((int)$r['part']) === 1,
                ];
            }
        }
        return $dic;
    }

    private function leerStock(array $skus)
    {
        $dic = [];
        foreach (self::lotes($skus) as $lote) {
            $sql = "SELECT RTRIM(stkart_CodGen) sku, RTRIM(stkdep_Cod) dep, CAST(ISNULL(stk_CantUM1,0) AS float) cant "
                . "FROM Stock WHERE RTRIM(stkart_CodGen) IN (" . $this->inStrs($lote) . ")";
            foreach ($this->query($this->cn, $sql, 90) as $r) {
                $dic[self::clave($r['sku'], $r['dep'])] = (float)$r['cant'];
            }
        }
        return $dic;
    }

    private function leerKardex(array $skus)
    {
        $dic = [];
        foreach (self::lotes($skus) as $lote) {
            $sql = "SELECT RTRIM(mstart_CodGen) sku, RTRIM(mstdep_Cod) dep, CAST(SUM(ISNULL(mst_CantUM1,0)) AS float) cant "
                . "FROM MovStock WHERE RTRIM(mstart_CodGen) IN (" . $this->inStrs($lote) . ") "
                . "GROUP BY RTRIM(mstart_CodGen), RTRIM(mstdep_Cod)";
            foreach ($this->query($this->cn, $sql, 120) as $r) {
                $dic[self::clave($r['sku'], $r['dep'])] = (float)$r['cant'];
            }
        }
        return $dic;
    }

    private function leerStockPar(array $skus)
    {
        $dic = [];
        foreach (self::lotes($skus) as $lote) {
            $sql = "SELECT RTRIM(stpart_CodGen) sku, RTRIM(stp_Partida) part, CAST(ISNULL(stp_CantUM1,0) AS float) cant "
                . "FROM StockPar WHERE RTRIM(stpart_CodGen) IN (" . $this->inStrs($lote) . ")";
            foreach ($this->query($this->cn, $sql, 60) as $r) {
                $sku = trim((string)$r['sku']);
                $k = self::ucs($sku);
                if (!isset($dic[$k])) {
                    $dic[$k] = [];
                }
                $dic[$k][] = [
                    'sku'     => $sku,
                    'partida' => trim((string)$r['part']),
                    'cant'    => (float)$r['cant'],
                ];
            }
        }
        return $dic;
    }

    private function leerAACabFac()
    {
        $sql = "SELECT NroId, RTRIM(Tipo) tipo, RTRIM(ISNULL(Pto,' ')) pto, RTRIM(Num) num, RTRIM(ISNULL(Cod_Cli,' ')) cli "
            . "FROM AACabFac WHERE CAST(Fecha AS date) = CAST(GETDATE() AS date) "
            . "AND RTRIM(Tipo) IN ('RT','RTD','REN','RT1','FC','FC1')";
        $list = [];
        foreach ($this->query($this->cn, $sql, 60) as $r) {
            $list[] = [
                'nro_id'  => (int)$r['NroId'],
                'tipo'    => trim((string)$r['tipo']),
                'pto'     => trim((string)$r['pto']),
                'num'     => trim((string)$r['num']),
                'cod_cli' => trim((string)$r['cli']),
            ];
        }
        return $list;
    }

    private function leerAADetFac(array $ids)
    {
        $list = [];
        foreach (self::lotes($ids) as $lote) {
            $sql = "SELECT Id, RTRIM(CodArt) sku, CAST(Cant AS float) cant FROM AADetFac WHERE Id IN (" . self::inInts($lote) . ")";
            foreach ($this->query($this->cn, $sql, 60) as $r) {
                $list[] = [
                    'id'      => (int)$r['Id'],
                    'cod_art' => trim((string)$r['sku']),
                    'cant'    => (float)$r['cant'],
                ];
            }
        }
        return $list;
    }

    private function leerDtsMov(array $ids)
    {
        $set = [];
        foreach (self::lotes($ids) as $lote) {
            $sql = "SELECT mst_ID FROM DtsMovStock WHERE mst_ID IN (" . self::inInts($lote) . ")";
            foreach ($this->query($this->cn, $sql, 60) as $r) {
                $set[(int)$r['mst_ID']] = true;
            }
        }
        return $set;
    }

    private function leerAAPartidas(array $aacIds)
    {
        $sql = "SELECT RTRIM(CodArt) sku, RTRIM(Partida) part, NumIdent, RTRIM(ISNULL(Proyecto,'')) proy FROM AAPartidas "
            . "WHERE CAST(Fecha AS date) = CAST(GETDATE() AS date)";
        if ($aacIds) {
            $sql .= " OR NumIdent IN (" . self::inInts($aacIds) . ")";
        }
        $list = [];
        foreach ($this->query($this->cn, $sql, 60) as $r) {
            $list[] = [
                'cod_art'   => trim((string)$r['sku']),
                'partida'   => trim((string)$r['part']),
                'num_ident' => $r['NumIdent'] === null ? 0 : (int)$r['NumIdent'],
                'proyecto'  => trim((string)$r['proy']),
            ];
        }
        return $list;
    }

    private function leerRelRemFc(array $remitoIds)
    {
        $list = [];
        foreach (self::lotes($remitoIds) as $lote) {
            $in = self::inInts($lote);
            $sql = "SELECT IdFactura, IdRemito FROM AARelRemFc WHERE IdRemito IN (" . $in . ") OR IdFactura IN (" . $in . ")";
            foreach ($this->query($this->cn, $sql, 60) as $r) {
                $list[] = ['id_factura' => (int)$r['IdFactura'], 'id_remito' => (int)$r['IdRemito']];
            }
        }
        return $list;
    }

    private function leerAACabFacPorIds(array $ids)
    {
        $dic = [];
        foreach (self::lotes($ids) as $lote) {
            $sql = "SELECT NroId, RTRIM(Tipo) tipo, RTRIM(ISNULL(Pto,' ')) pto, RTRIM(Num) num, RTRIM(ISNULL(Cod_Cli,' ')) cli "
                . "FROM AACabFac WHERE NroId IN (" . self::inInts($lote) . ")";
            foreach ($this->query($this->cn, $sql, 60) as $r) {
                $nro = (int)$r['NroId'];
                $dic[$nro] = [
                    'nro_id'  => $nro,
                    'tipo'    => trim((string)$r['tipo']),
                    'pto'     => trim((string)$r['pto']),
                    'num'     => trim((string)$r['num']),
                    'cod_cli' => trim((string)$r['cli']),
                ];
            }
        }
        return $dic;
    }

    private function leerMarcoCheck(array $facturaIds)
    {
        $dic = [];
        foreach (self::lotes($facturaIds) as $lote) {
            $sql = "SELECT IdComprobante, RTRIM(ISNULL(Marco,' ')) marco FROM AAMarcoCheck WHERE IdComprobante IN (" . self::inInts($lote) . ")";
            foreach ($this->query($this->cn, $sql, 60) as $r) {
                $dic[(int)$r['IdComprobante']] = trim((string)$r['marco']);
            }
        }
        return $dic;
    }

    private function leerAnulRemitos()
    {
        $sql = "SELECT Id, IdRemito, RTRIM(ISNULL(NroRemito,' ')) nro, RTRIM(ISNULL(Usuario,' ')) usu, Fecha, ISNULL(ModificaStock,0) modif "
            . "FROM AAAnulacionRemito WHERE CAST(Fecha AS date) = CAST(GETDATE() AS date)";
        $list = [];
        foreach ($this->query($this->cn, $sql, 60) as $r) {
            $list[] = [
                'id'              => (int)$r['Id'],
                'id_remito'       => (int)$r['IdRemito'],
                'nro_remito'      => trim((string)$r['nro']),
                'usuario'         => trim((string)$r['usu']),
                'fecha'           => self::fecha($r['Fecha']),
                'modifica_stock'  => (int)$r['modif'],
            ];
        }
        return $list;
    }

    private function leerAnulFacturas()
    {
        $sql = "SELECT RTRIM(ISNULL(tipo,' ')) tipo, RTRIM(ISNULL(letra,' ')) letra, RTRIM(ISNULL(pto,' ')) pto, "
            . "RTRIM(ISNULL(num,' ')) num, fechaMod, RTRIM(ISNULL(usuario,' ')) usu "
            . "FROM AAanulacionComprobante WHERE CAST(fechaMod AS date) = CAST(GETDATE() AS date)";
        $list = [];
        foreach ($this->query($this->cn, $sql, 60) as $r) {
            $list[] = [
                'tipo'    => trim((string)$r['tipo']),
                'letra'   => trim((string)$r['letra']),
                'pto'     => trim((string)$r['pto']),
                'num'     => trim((string)$r['num']),
                'fecha'   => self::fecha($r['fechaMod']),
                'usuario' => trim((string)$r['usu']),
            ];
        }
        return $list;
    }

    private function leerNotasSt(array $ids)
    {
        $list = [];
        if ($this->cnSt === null) {
            return $list;
        }
        foreach (self::lotes($ids) as $lote) {
            $sql = "SELECT n.cms_id, n.NroOrden, RTRIM(n.TipoNota) tipo, n.OrdenRepuestoID, RTRIM(ISNULL(r.art_CodGen,' ')) sku, "
                . "CASE WHEN r.OrdenRepuestoID IS NULL THEN 0 ELSE 1 END existe "
                . "FROM OrdenRepuestoNotas n LEFT JOIN OrdenRepuestos r ON r.OrdenRepuestoID = n.OrdenRepuestoID "
                . "WHERE n.cms_id IN (" . self::inInts($lote) . ")";
            foreach ($this->query($this->cnSt, $sql, 60) as $r) {
                $list[] = [
                    'cms_id'             => (int)$r['cms_id'],
                    'nro_orden'          => (int)$r['NroOrden'],
                    'tipo_nota'          => trim((string)$r['tipo']),
                    'orden_repuesto_id'  => $r['OrdenRepuestoID'] === null ? 0 : (int)$r['OrdenRepuestoID'],
                    'cod_art'            => trim((string)$r['sku']),
                    'existe_en_orden'    => $r['existe'] !== null && ((int)$r['existe']) === 1,
                ];
            }
        }
        return $list;
    }

    private function leerMovimientosSt()
    {
        $set = [];
        if ($this->cnSt === null) {
            return $set;
        }
        $sql = "SELECT RTRIM(Tipo) tipo, RTRIM(Nro) nro FROM Movimientos "
            . "WHERE CAST(fecha AS date) = CAST(GETDATE() AS date) AND RTRIM(Tipo) IN ('SST','IST')";
        foreach ($this->query($this->cnSt, $sql, 60) as $r) {
            $set[self::ucs($r['tipo']) . '|' . self::ucs($r['nro'])] = true;
        }
        return $set;
    }

    // ------------------------------------------------------------ datos cache

    private $arts = [];
    private $stocks = [];
    private $kardex = [];
    private $stockPar = [];
    private $aacabs = [];
    private $aadets = [];
    private $dtsIds = [];
    private $partidas = [];
    private $notasPorCms = [];
    private $movsSt = [];
    private $rels = [];
    private $facs = [];
    private $marcos = [];

    // ------------------------------------------------------------- recorrido

    public function recorrerDia()
    {
        $items = [];
        $ahora = new DateTimeImmutable('now');

        $cabs = $this->leerCabeceras();
        $this->anulsRemito = $this->leerAnulRemitos();
        $anulsFc = $this->leerAnulFacturas();
        $this->remitosDeAnul = [];
        $this->rtdCubiertos = [];
        $this->rtdPorCms = [];
        if (!$cabs && !$this->anulsRemito && !$anulsFc) {
            return $items;
        }

        $ids = [];
        foreach ($cabs as $c) {
            $ids[] = $c['cms_id'];
        }
        $movs = $this->leerMovimientos($ids);
        $movsPorCms = [];
        foreach ($movs as $m) {
            $movsPorCms[$m['cms_id']][] = $m;
        }
        $this->aacabs = $this->leerAACabFac();
        $remitoIds = [];
        foreach ($this->aacabs as $a) {
            $remitoIds[] = $a['nro_id'];
        }
        $this->aadets = $this->leerAADetFac($remitoIds);
        $mstIds = [];
        foreach ($movs as $m) {
            $mstIds[] = $m['mst_id'];
        }
        $this->dtsIds = $this->leerDtsMov($mstIds);
        $this->partidas = $this->leerAAPartidas($remitoIds);

        $idsRemAnul = [];
        foreach ($this->anulsRemito as $a) {
            $idsRemAnul[$a['id_remito']] = true;
        }
        $idsRemAnul = array_keys($idsRemAnul);
        $this->remitosDeAnul = $this->leerAACabFacPorIds($idsRemAnul);
        $detsAnul = $this->leerAADetFac($idsRemAnul);
        if ($detsAnul) {
            $idsDetYa = [];
            foreach ($this->aadets as $d) {
                $idsDetYa[$d['id']] = true;
            }
            foreach ($detsAnul as $d) {
                if (!isset($idsDetYa[$d['id']])) {
                    $this->aadets[] = $d;
                }
            }
        }

        $remitoIdsRel = array_values(array_unique(array_merge($remitoIds, $idsRemAnul)));
        $this->rels = $this->leerRelRemFc($remitoIdsRel);
        $remitoSet = [];
        foreach ($remitoIds as $r) {
            $remitoSet[$r] = true;
        }
        $facIds = [];
        foreach ($this->rels as $r) {
            if (!isset($remitoSet[$r['id_factura']])) {
                $facIds[$r['id_factura']] = true;
            }
            if (!isset($remitoSet[$r['id_remito']])) {
                $facIds[$r['id_remito']] = true;
            }
        }
        $facIds = array_keys($facIds);
        $this->facs = $this->leerAACabFacPorIds($facIds);
        $this->marcos = $this->leerMarcoCheck(array_values(array_unique(array_merge($facIds, $remitoIds))));

        $notasSt = [];
        $this->movsSt = [];
        $idsSt = [];
        foreach ($cabs as $c) {
            if ($c['tipo'] === 'SST' || $c['tipo'] === 'IST') {
                $idsSt[] = $c['cms_id'];
            }
        }
        if ($idsSt) {
            try {
                $notasSt = $this->leerNotasSt($idsSt);
                $this->movsSt = $this->leerMovimientosSt();
            } catch (Throwable $e) {
                $notasSt = [];
                $this->movsSt = [];
            }
        }

        $this->movsDelDia = $movs;
        $notasSt = $this->completarSkuNotas($notasSt, $movsPorCms);
        $this->idsDevueltosIst = [];
        foreach ($notasSt as $n) {
            if ($n['tipo_nota'] === 'IST' && $n['orden_repuesto_id'] > 0) {
                $this->idsDevueltosIst[$n['orden_repuesto_id']] = true;
            }
        }
        $this->notasPorCms = [];
        foreach ($notasSt as $n) {
            $this->notasPorCms[$n['cms_id']][] = $n;
        }

        $skus = [];
        foreach ($movs as $m) {
            if ($m['sku'] !== '') {
                $skus[self::ucs($m['sku'])] = $m['sku'];
            }
        }
        foreach ([$this->aadets, $detsAnul] as $lista) {
            foreach ($lista as $d) {
                if ($d['cod_art'] !== '') {
                    $skus[self::ucs($d['cod_art'])] = $d['cod_art'];
                }
            }
        }
        foreach ($notasSt as $n) {
            if ($n['cod_art'] !== '') {
                $skus[self::ucs($n['cod_art'])] = $n['cod_art'];
            }
        }
        $skus = array_values($skus);
        $this->arts = $this->leerArticulos($skus);
        $this->stocks = $this->leerStock($skus);
        $this->kardex = $this->leerKardex($skus);
        $this->stockPar = $this->leerStockPar($skus);

        foreach ($cabs as $cab) {
            $renglones = isset($movsPorCms[$cab['cms_id']]) ? $movsPorCms[$cab['cms_id']] : [];
            $this->renglonesCms = $renglones;

            $skusHechos = [];
            $hubo = false;

            foreach ($renglones as $mov) {
                if (self::esComodin($mov['sku'])) {
                    continue;
                }
                $item = $this->armarItem($cab, $mov);
                $this->evaluar($item, $cab, $mov);
                $this->cerrarItem($item, $ahora);
                if (!$item['en_proceso']) {
                    $items[] = $item;
                }
                if ($mov['sku'] !== '') {
                    $skusHechos[self::ucs($mov['sku'])] = true;
                }
                $hubo = true;
            }

            if (self::esLitoral($cab)) {
                $aac = $this->buscarAacDeCab($cab);
                if ($aac !== null) {
                    foreach ($this->aadets as $det) {
                        if ($det['id'] !== $aac['nro_id']) {
                            continue;
                        }
                        if ($det['cod_art'] === '' || self::esComodin($det['cod_art'])
                            || isset($skusHechos[self::ucs($det['cod_art'])])) {
                            continue;
                        }
                        $signo = ($cab['tipo'] === 'RTD' || $cab['tipo'] === 'IST') ? 1.0 : -1.0;
                        $fake = [
                            'mst_id'  => 0,
                            'cms_id'  => $cab['cms_id'],
                            'sku'     => $det['cod_art'],
                            'cant'    => abs($det['cant']) * $signo,
                            'dep'     => '000',
                            'partida' => '',
                        ];
                        $item = $this->armarItem($cab, $fake);
                        $this->evaluar($item, $cab, $fake);
                        $this->cerrarItem($item, $ahora);
                        if (!$item['en_proceso']) {
                            $items[] = $item;
                        }
                        $skusHechos[self::ucs($det['cod_art'])] = true;
                        $hubo = true;
                    }
                }
            }

            if ($cab['tipo'] === 'SST' || $cab['tipo'] === 'IST') {
                if (isset($this->notasPorCms[$cab['cms_id']])) {
                    foreach ($this->notasPorCms[$cab['cms_id']] as $nota) {
                        if ($nota['cod_art'] === '' || self::esComodin($nota['cod_art'])
                            || isset($skusHechos[self::ucs($nota['cod_art'])])) {
                            continue;
                        }
                        $signo = ($cab['tipo'] === 'IST') ? 1.0 : -1.0;
                        $fake = [
                            'mst_id'  => 0,
                            'cms_id'  => $cab['cms_id'],
                            'sku'     => $nota['cod_art'],
                            'cant'    => $signo,
                            'dep'     => '000',
                            'partida' => '',
                        ];
                        $item = $this->armarItem($cab, $fake);
                        $this->evaluar($item, $cab, $fake);
                        $this->cerrarItem($item, $ahora);
                        if (!$item['en_proceso']) {
                            $items[] = $item;
                        }
                        $skusHechos[self::ucs($nota['cod_art'])] = true;
                        $hubo = true;
                    }
                }
            }

            if (!$hubo) {
                $soloComodin = count($renglones) > 0;
                foreach ($renglones as $m) {
                    if (!self::esComodin($m['sku'])) {
                        $soloComodin = false;
                        break;
                    }
                }
                if ($soloComodin) {
                    continue;
                }
                $item = $this->armarItem($cab, null);
                $this->evaluar($item, $cab, null);
                $this->cerrarItem($item, $ahora);
                if (!$item['en_proceso']) {
                    $items[] = $item;
                }
            }
        }

        $this->controlSeriesSinMovimiento($items, $cabs, $movsPorCms, $ahora);
        $this->completarAnulaciones($items, $ahora, $anulsFc, $detsAnul);

        usort($items, function ($a, $b) {
            $fa = $a['fecha_ts'];
            $fb = $b['fecha_ts'];
            if ($fa !== $fb) {
                return $fb <=> $fa;
            }
            return strcmp($a['key'], $b['key']);
        });
        return $items;
    }

    /**
     * El Litoral descuenta StockPar y graba AAPartidas por cada serie de su grilla, aunque el renglón se haya suprimido,
     * pero MovStock solo graba las series que coinciden con un renglón vivo.
     */
    private function controlSeriesSinMovimiento(array &$items, array $cabs, array $movsPorCms, DateTimeImmutable $ahora)
    {
        foreach ($cabs as $cab) {
            if (!in_array($cab['tipo'], ['RT', 'RT1', 'REN'], true) || !self::esLitoral($cab)) {
                continue;
            }
            $aac = $this->buscarAacDeCab($cab);
            if ($aac === null) {
                continue;
            }
            $serP = [];
            foreach ($this->partidas as $p) {
                if ($p['num_ident'] === $aac['nro_id'] && $p['proyecto'] === '0001' && $p['partida'] !== '') {
                    $serP[self::ucs($p['cod_art'])][] = $p['partida'];
                }
            }
            if (!$serP) {
                continue;
            }
            $serM = [];
            foreach (isset($movsPorCms[$cab['cms_id']]) ? $movsPorCms[$cab['cms_id']] : [] as $m) {
                if (trim((string)$m['partida']) !== '') {
                    $serM[self::ucs($m['sku'])][] = self::ucs($m['partida']);
                }
            }
            $cantD = [];
            foreach ($this->aadets as $d) {
                if ($d['id'] === $aac['nro_id']) {
                    $k = self::ucs($d['cod_art']);
                    $cantD[$k] = (isset($cantD[$k]) ? $cantD[$k] : 0) + abs($d['cant']);
                }
            }
            foreach ($serP as $sku => $series) {
                $movidas = isset($serM[$sku]) ? $serM[$sku] : [];
                $sinMov = [];
                foreach ($series as $s) {
                    if (!in_array(self::ucs($s), $movidas, true)) {
                        $sinMov[] = $s;
                    }
                }
                $unidades = isset($cantD[$sku]) ? $cantD[$sku] : 0.0;
                $sobran = count($series) > $unidades + 0.001;
                if (!$sinMov && !$sobran) {
                    continue;
                }
                $item = $this->armarItem($cab, null);
                $item['key'] = $cab['cms_id'] . '|SERIES|' . $sku;
                $item['tipo_nombre'] = 'Series sin movimiento';
                $item['cod_art'] = $sku;
                $item['desc_art'] = isset($this->arts[$sku]) ? $this->arts[$sku]['desc'] : '';
                $item['cantidad'] = -$unidades;
                $item['partida'] = implode(', ', $sinMov ?: $series);
                $item['tablas'] = [];
                $this->addCheck($item, 'AADetFac', true, $unidades == 0
                    ? $sku . ' no está en el detalle (renglón suprimido)'
                    : $sku . ' x' . (0 + $unidades) . ' en el detalle');
                $this->addCheck($item, 'AAPartidas', !$sobran, count($series) . ' serie(s) grabada(s): ' . implode(', ', $series)
                    . ($sobran ? ' · más series que unidades' : ''));
                $this->addCheck($item, 'MovStock', !$sinMov, $sinMov
                    ? 'no movió ' . implode(', ', $sinMov) . ' · StockPar ya quedó descontada'
                    : 'movió todas las series');
                $this->addCheck($item, 'Qué hacer', false, $sinMov
                    ? 'contar en el físico: si la serie está en el depósito, devolverla a StockPar y borrarla de AAPartidas; si se entregó, falta el movimiento'
                    : 'la serie salió de stock pero no está en el detalle: si el cliente no se la llevó, reingresarla (RTD / ENT); si se la llevó, falta facturarla');
                $this->cerrarItem($item, $ahora);
                $item['en_proceso'] = false;
                $items[] = $item;
            }
        }
    }

    /** aacabs del dia que coincide con la cabecera de stock (tipo + pto + nro). */
    private function buscarAacDeCab(array $cab)
    {
        foreach ($this->aacabs as $x) {
            if ($x['tipo'] === $cab['tipo'] && self::sameCode($x['pto'], $cab['pto']) && self::sameCode($x['num'], $cab['nro'])) {
                return $x;
            }
        }
        return null;
    }

    private function armarItem(array $cab, $mov)
    {
        $fecha = isset($cab['fecha']) ? $cab['fecha'] : null;
        $item = [
            'key'            => '',
            'cms_id'         => (int)$cab['cms_id'],
            'tipo'           => $cab['tipo'],
            'tipo_nombre'    => self::nombreTipo($cab['tipo']),
            'letra'          => $cab['letra'],
            'pto'            => $cab['pto'],
            'nro'            => $cab['nro'],
            'fecha'          => $fecha ? $fecha->format('Y-m-d H:i:s') : '',
            'hora'           => $fecha ? $fecha->format('H:i:s') : '',
            'fecha_ts'       => $fecha ? $fecha->getTimestamp() : 0,
            'usuario'        => $cab['usuario'],
            'cod_art'        => '',
            'desc_art'       => '',
            'cantidad'       => 0.0,
            'partida'        => '',
            'deposito'       => '',
            'mst_id'         => 0,
            'ok'             => false,
            'estado'         => 'ok',
            'requiere_serie' => false,
            'en_proceso'     => false,
            'resumen_falla'  => '',
            'tablas'         => [],
        ];
        $item['comprobante'] = self::comprobanteTxt($cab['tipo'], $cab['letra'], $cab['pto'], $cab['nro']);
        if ($mov !== null) {
            $item['mst_id'] = (int)$mov['mst_id'];
            $item['cod_art'] = $mov['sku'];
            $item['cantidad'] = (float)$mov['cant'];
            $item['partida'] = $mov['partida'];
            $item['deposito'] = $mov['dep'];
            $item['key'] = $cab['cms_id'] . '|' . ((int)$mov['mst_id'] === 0 ? 'FALTA|' . $mov['sku'] : (string)$mov['mst_id']);
            $k = self::ucs($mov['sku']);
            if (isset($this->arts[$k])) {
                $item['desc_art'] = $this->arts[$k]['desc'];
            }
        } else {
            $item['cod_art'] = '';
            $item['desc_art'] = '(sin renglones de stock)';
            $item['key'] = $cab['cms_id'] . '|SINMOV';
        }
        return $item;
    }

    public static function comprobanteTxt($tipo, $letra, $pto, $nro)
    {
        $ptoTxt = trim((string)$pto) === '' ? '' : trim((string)$pto) . '-';
        $letraTxt = trim((string)$letra) === '' ? '' : trim((string)$letra) . ' ';
        return trim((string)$tipo) . ' ' . $letraTxt . $ptoTxt . trim((string)$nro);
    }

    private function cerrarItem(array &$item, DateTimeImmutable $ahora)
    {
        $hayError = false;
        $hayDesfase = false;
        foreach ($item['tablas'] as $t) {
            if ($t['nivel'] === CR_NIVEL_ERROR) {
                $hayError = true;
            } elseif ($t['nivel'] === CR_NIVEL_DESFASE) {
                $hayDesfase = true;
            }
        }
        if ($hayError) {
            $item['estado'] = 'incompleto';
            $item['ok'] = false;
        } elseif ($hayDesfase) {
            $item['estado'] = 'desfase';
            $item['ok'] = true;
        } else {
            $item['estado'] = 'ok';
            $item['ok'] = true;
        }
        $fallas = [];
        foreach ($item['tablas'] as $t) {
            if ($t['nivel'] !== CR_NIVEL_OK) {
                $fallas[] = $t['tabla'] . ': ' . $t['detalle'];
            }
        }
        $item['resumen_falla'] = implode(' · ', $fallas);
        $edad = $item['fecha_ts'] > 0 ? ($ahora->getTimestamp() - $item['fecha_ts']) : PHP_INT_MAX;
        $item['en_proceso'] = ($item['estado'] === 'incompleto') && $edad < self::GRACIA_SEGUNDOS;
    }

    private function completarSkuNotas(array $notas, array $movsPorCms)
    {
        foreach ($notas as $i => $n) {
            if ($n['cod_art'] !== '') {
                continue;
            }
            if ($n['cms_id'] > 0 && isset($movsPorCms[$n['cms_id']]) && count($movsPorCms[$n['cms_id']]) === 1) {
                $notas[$i]['cod_art'] = $movsPorCms[$n['cms_id']][0]['sku'];
            }
        }
        foreach ($notas as $i => $n) {
            if ($notas[$i]['cod_art'] !== '' || $n['tipo_nota'] !== 'SST') {
                continue;
            }
            foreach ($notas as $ist) {
                if ($ist['tipo_nota'] === 'IST' && $ist['orden_repuesto_id'] === $n['orden_repuesto_id'] && $ist['cod_art'] !== '') {
                    $notas[$i]['cod_art'] = $ist['cod_art'];
                    break;
                }
            }
        }
        return $notas;
    }

    private function serieReingresoPosterior($cmsId, $sku, $serie)
    {
        if ($serie === '') {
            return false;
        }
        foreach ($this->movsDelDia as $m) {
            if ($m['cms_id'] > $cmsId && $m['cant'] > self::TOL
                && self::sameCode($m['sku'], $sku) && self::sameCode($m['partida'], $serie)) {
                return true;
            }
        }
        return false;
    }

    private function serieSalidaPosterior($cmsId, $sku, $serie)
    {
        if ($serie === '') {
            return false;
        }
        foreach ($this->movsDelDia as $m) {
            if ($m['cms_id'] > $cmsId && $m['cant'] < -self::TOL
                && self::sameCode($m['sku'], $sku) && self::sameCode($m['partida'], $serie)) {
                return true;
            }
        }
        return false;
    }

    // -------------------------------------------------------------- chequeos

    private function evaluar(array &$item, array $cab, $mov)
    {
        $this->addCheck($item, 'CabMovS', true, 'cms_ID ' . $cab['cms_id']);

        $ventaLitoral = self::esLitoral($cab);
        $esSt = ($cab['tipo'] === 'SST' || $cab['tipo'] === 'IST');
        $tieneSerieArt = false;
        if ($mov !== null) {
            $k = self::ucs($mov['sku']);
            if (isset($this->arts[$k])) {
                $tieneSerieArt = $this->arts[$k]['stock_part'];
            }
            if (!$tieneSerieArt && isset($this->stockPar[$k])) {
                $tieneSerieArt = count($this->stockPar[$k]) > 0;
            }
        }
        $item['requiere_serie'] = $tieneSerieArt;

        if ($mov === null) {
            $this->addCheck($item, 'MovStock', false, 'no se grabó ningún renglón');
        } elseif ((int)$mov['mst_id'] === 0) {
            $this->addCheck($item, 'MovStock', false, 'está en el comprobante y no se grabó en MovStock');
            if ($ventaLitoral && $cab['tipo'] !== 'RTD') {
                $this->addCheck($item, 'DtsMovStock', false, 'sin movimiento de stock');
            }
        } else {
            $this->addCheck($item, 'MovStock', true, 'mst_ID ' . $mov['mst_id'] . '  cant ' . self::num($mov['cant']));
            if ($ventaLitoral && $cab['tipo'] !== 'RTD') {
                $hayDts = isset($this->dtsIds[(int)$mov['mst_id']]);
                $this->addCheck($item, 'DtsMovStock', $hayDts, $hayDts ? 'ok' : 'no se grabó la descripción del movimiento');
            }
            if ($cab['tipo'] === 'RTD' && $mov['cant'] <= 0) {
                $this->addCheck($item, 'RTD reingreso', false, 'cant ' . self::num($mov['cant']) . ' — la anulación tiene que devolver stock (+)');
            }
        }

        if ($ventaLitoral) {
            $aac = $this->buscarAacDeCab($cab);
            if ($aac === null) {
                if ($cab['tipo'] === 'RTD') {
                    $this->addCheck($item, 'AACabFac', true, 'anulación/devolución (solo CabMovS)');
                    $this->chequearAnulacionSobreRtd($item, $cab);
                } else {
                    $this->addCheck($item, 'AACabFac', false, 'no está el comprobante Litoral');
                    $this->addCheck($item, 'AADetFac', false, 'sin cabecera no hay renglón');
                }
            } else {
                $this->addCheck($item, 'AACabFac', true, 'este remito · NroId ' . $aac['nro_id']);
                if ($mov === null) {
                    $cant = 0;
                    foreach ($this->aadets as $d) {
                        if ($d['id'] === $aac['nro_id']) {
                            $cant++;
                        }
                    }
                    if ($cant === 0) {
                        $this->addCheck($item, 'AADetFac', false, 'sin renglones');
                    } else {
                        $this->addCheck($item, 'AADetFac', true, $cant . ' renglón(es) en Litoral, faltan en MovStock');
                    }
                } else {
                    $hayDet = false;
                    $cantLitoral = 0.0;
                    foreach ($this->aadets as $d) {
                        if ($d['id'] === $aac['nro_id'] && self::sameCode($d['cod_art'], $mov['sku'])) {
                            $hayDet = true;
                            $cantLitoral += abs($d['cant']);
                        }
                    }
                    if (!$hayDet) {
                        $this->addCheck($item, 'AADetFac', false, 'el articulo no esta en el detalle Litoral');
                    } else {
                        $cantMov = abs($mov['cant']);
                        if ($this->renglonesCms !== null) {
                            $cantMov = 0.0;
                            foreach ($this->renglonesCms as $m) {
                                if (self::sameCode($m['sku'], $mov['sku'])) {
                                    $cantMov += abs($m['cant']);
                                }
                            }
                        }
                        $okCant = abs($cantLitoral - $cantMov) < self::TOL;
                        if ($tieneSerieArt) {
                            if ($okCant) {
                                $detTxt = 'cant Litoral ' . self::num($cantLitoral) . '  ·  MovStock ' . self::num($cantMov)
                                    . '  (esta serie ' . self::num(abs($mov['cant'])) . ')';
                            } else {
                                $detTxt = 'cant Litoral ' . self::num($cantLitoral) . ' vs suma MovStock ' . self::num($cantMov);
                            }
                        } else {
                            $detTxt = $okCant
                                ? 'cant ' . self::num($cantLitoral)
                                : 'cant Litoral ' . self::num($cantLitoral) . ' vs MovStock ' . self::num($cantMov);
                        }
                        $this->addCheck($item, 'AADetFac', $okCant, $detTxt);
                    }
                    if ($tieneSerieArt) {
                        $partOk = false;
                        foreach ($this->partidas as $p) {
                            if ($p['num_ident'] === $aac['nro_id'] && self::sameCode($p['cod_art'], $mov['sku'])
                                && ($mov['partida'] === '' || self::sameCode($p['partida'], $mov['partida']))) {
                                $partOk = true;
                                break;
                            }
                        }
                        $this->addCheck($item, 'AAPartidas', $partOk, $partOk ? 'serie registrada' : 'no se grabó la serie en AAPartidas');
                    }
                }
                $this->chequearFacturaRemito($item, $cab, $aac);
                if ($cab['tipo'] === 'RTD') {
                    $this->chequearAnulacionSobreRtd($item, $cab);
                }
            }
        }

        if ($cab['tipo'] === 'RTD' && !$ventaLitoral) {
            $this->chequearAnulacionSobreRtd($item, $cab);
        }

        if ($esSt) {
            $notas = isset($this->notasPorCms[$cab['cms_id']]) ? $this->notasPorCms[$cab['cms_id']] : [];
            if (!$notas) {
                $this->addCheck($item, 'OrdenRepuestoNotas', false, 'no está el cms_id en SERVICIOTECNICO');
            } else {
                $nota = null;
                if ($mov !== null && $cab['tipo'] !== 'IST') {
                    foreach ($notas as $n) {
                        if (self::sameCode($n['cod_art'], $mov['sku'])) {
                            $nota = $n;
                            break;
                        }
                    }
                }
                if ($nota === null) {
                    $nota = $notas[0];
                }
                $this->addCheck($item, 'OrdenRepuestoNotas', true, 'orden ' . $nota['nro_orden'] . '  ' . $nota['tipo_nota']);
                if ($cab['tipo'] === 'IST') {
                    $okBaja = $nota['orden_repuesto_id'] > 0 && !$nota['existe_en_orden'];
                    if ($okBaja) {
                        $detIst = 'salió de la orden · ID ' . $nota['orden_repuesto_id'];
                    } elseif ($nota['existe_en_orden']) {
                        $detIst = 'sigue en la orden, no se dio de baja · ID ' . $nota['orden_repuesto_id'];
                    } else {
                        $detIst = 'falta OrdenRepuestoID en la nota';
                    }
                    $this->addCheck($item, 'OrdenRepuestos', $okBaja, $detIst);
                } else {
                    $okSst = $nota['orden_repuesto_id'] > 0 && $nota['existe_en_orden']
                        && ($mov === null || self::sameCode($nota['cod_art'], $mov['sku']));
                    if ($okSst) {
                        $detSst = 'OrdenRepuestoID ' . $nota['orden_repuesto_id'];
                    } elseif ($nota['orden_repuesto_id'] > 0 && !$nota['existe_en_orden']
                        && isset($this->idsDevueltosIst[$nota['orden_repuesto_id']])) {
                        $okSst = true;
                        $detSst = 'devuelto por IST · salió de la orden · ID ' . $nota['orden_repuesto_id'];
                    } elseif ($nota['orden_repuesto_id'] > 0) {
                        $detSst = 'OrdenRepuestoID ' . $nota['orden_repuesto_id'];
                    } else {
                        $detSst = 'falta el repuesto de la orden';
                    }
                    $this->addCheck($item, 'OrdenRepuestos', $okSst, $detSst);
                }
                if ($tieneSerieArt && $mov !== null) {
                    $partOk = false;
                    foreach ($this->partidas as $p) {
                        if ($p['num_ident'] === $nota['nro_orden'] && self::sameCode($p['cod_art'], $mov['sku'])) {
                            $partOk = true;
                            break;
                        }
                    }
                    $this->addCheck($item, 'AAPartidas', $partOk, $partOk ? 'serie de la orden' : 'no se grabó la serie en AAPartidas');
                }
            }
            $claveSt = self::ucs($cab['tipo']) . '|' . self::ucs($cab['nro']);
            $hayMovSt = isset($this->movsSt[$claveSt]);
            $this->addCheck($item, 'Movimientos ST', $hayMovSt, $hayMovSt ? 'ok' : 'no está en SERVICIOTECNICO.Movimientos');
        }

        if ($mov !== null) {
            $kStock = self::clave($mov['sku'], $mov['dep']);
            $stockVal = isset($this->stocks[$kStock]) ? $this->stocks[$kStock] : 0.0;
            if (isset($this->kardex[$kStock])) {
                $kardexVal = $this->kardex[$kStock];
            } else {
                $kSin = self::clave($mov['sku'], '');
                $kardexVal = isset($this->kardex[$kSin]) ? $this->kardex[$kSin] : 0.0;
            }
            $okStock = abs($stockVal - $kardexVal) < self::TOL;
            $this->addCheck($item, 'Stock (saldo)', $okStock, $okStock
                ? 'dep ' . $mov['dep'] . ' = ' . self::num($stockVal)
                : 'stock ' . self::num($stockVal) . '  ·  suma MovStock ' . self::num($kardexVal), true);

            if ($tieneSerieArt) {
                $partidaTxt = trim((string)$mov['partida']);
                $kSku = self::ucs($mov['sku']);
                $pars = isset($this->stockPar[$kSku]) ? $this->stockPar[$kSku] : [];
                if ($partidaTxt === '') {
                    $this->addCheck($item, 'Serie en MovStock', false, 'artículo con serie y no se grabó la partida en este movimiento');
                } else {
                    $this->addCheck($item, 'Serie en MovStock', true, $partidaTxt);
                    $par = null;
                    foreach ($pars as $p) {
                        if (self::sameCode($p['partida'], $partidaTxt)) {
                            $par = $p;
                            break;
                        }
                    }
                    if ($par === null) {
                        $this->addCheck($item, 'StockPar de esta serie', false, 'la serie de este movimiento no está en StockPar');
                    } else {
                        if ($mov['cant'] < 0) {
                            $okPar = abs($par['cant']) < self::TOL;
                            if ($okPar) {
                                $detPar = 'serie en 0 (salió bien)';
                            } elseif ($this->serieReingresoPosterior($cab['cms_id'], $mov['sku'], $partidaTxt)) {
                                $okPar = true;
                                $detPar = 'volvió después · serie otra vez en ' . self::num($par['cant']);
                            } else {
                                $detPar = 'esta serie sigue en ' . self::num($par['cant']) . ' — no se descontó en StockPar';
                            }
                        } else {
                            $okPar = $par['cant'] > self::TOL;
                            if ($okPar) {
                                $detPar = 'serie en ' . self::num($par['cant']);
                            } elseif ($this->serieSalidaPosterior($cab['cms_id'], $mov['sku'], $partidaTxt)) {
                                $okPar = true;
                                $detPar = 'salió después · serie otra vez en ' . self::num($par['cant']);
                            } else {
                                $detPar = 'esta serie quedó en 0 — no reingresó a StockPar';
                            }
                        }
                        $this->addCheck($item, 'StockPar de esta serie', $okPar, $detPar);
                    }
                }
                $totPar = 0.0;
                foreach ($pars as $p) {
                    $totPar += $p['cant'];
                }
                $totStk = 0.0;
                $pref = self::ucs($mov['sku']) . '|';
                foreach ($this->stocks as $kk => $vv) {
                    if (strncmp($kk, $pref, strlen($pref)) === 0) {
                        $totStk += $vv;
                    }
                }
                $okTot = abs($totPar - $totStk) < self::TOL;
                $this->addCheck($item, 'Stock vs StockPar', $okTot, $okTot
                    ? 'coinciden ' . self::num($totStk)
                    : 'desfase arrastrado: stock ' . self::num($totStk) . ' vs partidas ' . self::num($totPar), true);
            }
        }
    }

    private function chequearFacturaRemito(array &$item, array $cab, array $aac)
    {
        $rel = null;
        foreach ($this->rels as $r) {
            if ($r['id_remito'] === $aac['nro_id'] || $r['id_factura'] === $aac['nro_id']) {
                $rel = $r;
                break;
            }
        }
        // RT y RT1 pueden salir solos y facturarse despues. REN sale con la factura (Entrega).
        $exigeRel = ($cab['tipo'] === 'REN');
        $idFactura = 0;
        if ($rel === null) {
            if ($exigeRel) {
                $this->addCheck($item, 'AARelRemFc', false, 'no está la relación factura-remito');
            } else {
                $this->addCheck($item, 'AARelRemFc', true, 'sin factura (remito pendiente)');
            }
        } else {
            $idFactura = ($rel['id_remito'] === $aac['nro_id']) ? $rel['id_factura'] : $rel['id_remito'];
            $this->addCheck($item, 'AARelRemFc', true, 'Rem ' . $rel['id_remito'] . '  ·  Fc ' . $rel['id_factura']);
        }
        $marco = null;
        if ($idFactura > 0 && isset($this->marcos[$idFactura])) {
            $marco = $this->marcos[$idFactura];
        }
        if ($marco === null || $marco === '') {
            $marco = isset($this->marcos[$aac['nro_id']]) ? $this->marcos[$aac['nro_id']] : null;
        }
        if ($marco === null || $marco === '') {
            $this->addCheck($item, 'AAMarcoCheck', true, 'no se grabó');
        } else {
            $v = self::ucs($marco);
            $si = ($v === 'TRUE' || $v === '1' || $v === 'S' || $v === 'SI');
            $this->addCheck($item, 'AAMarcoCheck', true, $si
                ? 'guardó: Entrega de Producto = SÍ'
                : 'guardó: Entrega de Producto = NO');
        }
    }

    private function chequearAnulacionSobreRtd(array &$item, array $cab)
    {
        $anul = $this->buscarAnulRemito($cab);
        if ($anul === null) {
            $this->addCheck($item, 'AAAnulacionRemito', true, 'sin anulación (RTD de Litoral o devolver)');
            return;
        }
        $this->rtdCubiertos[$anul['id_remito']] = true;
        $this->addCheck($item, 'AAAnulacionRemito', true, 'IdRemito ' . $anul['id_remito']
            . '  ·  ModificaStock ' . ($anul['modifica_stock'] === 1 ? 'SÍ' : 'NO'));
        if ($anul['modifica_stock'] !== 1) {
            $this->addCheck($item, 'Modifica Stock', true, 'anuló sin tildar reingreso — este RTD no se esperaba');
        }
    }

    private function buscarAnulRemito(array $cab)
    {
        if (!$this->anulsRemito) {
            return null;
        }
        if ($cab['cms_id'] > 0 && isset($this->rtdPorCms[$cab['cms_id']])) {
            return $this->rtdPorCms[$cab['cms_id']];
        }
        $mejor = null;
        $mejorMin = 9999.0;
        foreach ($this->anulsRemito as $a) {
            if (isset($this->rtdCubiertos[$a['id_remito']])) {
                continue;
            }
            if (self::sameCode($cab['nro'], $a['nro_remito'])) {
                $mejor = $a;
                break;
            }
            $mismoCli = false;
            if (isset($this->remitosDeAnul[$a['id_remito']])) {
                $remArt = $this->remitosDeAnul[$a['id_remito']];
                if ($remArt['cod_cli'] !== '' && self::sameCode($cab['cliente'], $remArt['cod_cli'])) {
                    $mismoCli = true;
                }
            }
            if (!$mismoCli && self::sameCode($cab['usuario'], $a['usuario'])) {
                $mismoCli = true;
            }
            if ($mismoCli) {
                $tsCab = $cab['fecha'] ? $cab['fecha']->getTimestamp() : 0;
                $tsAnul = $a['fecha'] ? $a['fecha']->getTimestamp() : 0;
                $minutos = abs($tsCab - $tsAnul) / 60.0;
                if ($minutos < $mejorMin && $minutos <= 180) {
                    $mejorMin = $minutos;
                    $mejor = $a;
                }
            }
        }
        if ($mejor !== null && $cab['cms_id'] > 0) {
            $this->rtdCubiertos[$mejor['id_remito']] = true;
            $this->rtdPorCms[$cab['cms_id']] = $mejor;
        }
        return $mejor;
    }

    private function cabDesdeAnulRem(array $anul, $cabRem)
    {
        return [
            'cms_id'  => 0,
            'fecha'   => $anul['fecha'],
            'tipo'    => 'RTD',
            'letra'   => 'X',
            'pto'     => $cabRem !== null ? $cabRem['pto'] : '',
            'nro'     => $anul['nro_remito'],
            'usuario' => $anul['usuario'],
            'cliente' => $cabRem !== null ? $cabRem['cod_cli'] : '',
        ];
    }

    // ----------------------------------------------------------- anulaciones

    private function completarAnulaciones(array &$items, DateTimeImmutable $ahora, array $anulsFc, array $detsAnul)
    {
        foreach ($this->anulsRemito as $anul) {
            if (isset($this->rtdCubiertos[$anul['id_remito']])) {
                continue;
            }
            $remArt = isset($this->remitosDeAnul[$anul['id_remito']]) ? $this->remitosDeAnul[$anul['id_remito']] : null;
            $dets = [];
            foreach ($detsAnul as $d) {
                if ($d['id'] === $anul['id_remito'] && !self::esComodin($d['cod_art'])) {
                    $dets[] = $d;
                }
            }
            if (!$dets) {
                $cab = $this->cabDesdeAnulRem($anul, $remArt);
                $item = $this->armarItem($cab, null);
                $item['tipo_nombre'] = 'Anulacion remito';
                $item['key'] = 'ANULREM|' . $anul['id'];
                $this->addCheck($item, 'AAAnulacionRemito', true, 'IdRemito ' . $anul['id_remito'] . '  ·  nro ' . $anul['nro_remito']);
                if ($anul['modifica_stock'] === 1) {
                    $this->addCheck($item, 'RTD reingreso', false, 'tildo Modifica Stock y no hay RTD que devuelva mercaderia');
                } else {
                    $this->addCheck($item, 'Modifica Stock', true, 'no se tildo — stock no se reingresa');
                }
                $this->cerrarItem($item, $ahora);
                if (!$item['en_proceso']) {
                    $items[] = $item;
                }
                continue;
            }
            foreach ($dets as $det) {
                $cab = $this->cabDesdeAnulRem($anul, $remArt);
                $fake = [
                    'mst_id'  => 0,
                    'cms_id'  => 0,
                    'sku'     => $det['cod_art'],
                    'cant'    => abs($det['cant']),
                    'dep'     => '000',
                    'partida' => '',
                ];
                $item = $this->armarItem($cab, $fake);
                $item['tipo_nombre'] = 'Anulacion remito';
                $item['key'] = 'ANULREM|' . $anul['id'] . '|' . $det['cod_art'];
                $item['tablas'] = [];
                $this->addCheck($item, 'AAAnulacionRemito', true, 'IdRemito ' . $anul['id_remito'] . '  ·  nro ' . $anul['nro_remito']);
                if ($anul['modifica_stock'] === 1) {
                    $this->addCheck($item, 'RTD / MovStock', false, 'tildo Modifica Stock y no hay RTD que reingrese ' . $det['cod_art']);
                    $k = self::ucs($det['cod_art']);
                    $tieneSerieArt = isset($this->arts[$k]) ? $this->arts[$k]['stock_part'] : false;
                    if (!$tieneSerieArt && isset($this->stockPar[$k])) {
                        $tieneSerieArt = count($this->stockPar[$k]) > 0;
                    }
                    $item['requiere_serie'] = $tieneSerieArt;
                    if ($tieneSerieArt) {
                        $this->addCheck($item, 'Serie en MovStock', false, 'sin RTD no volvio la serie');
                    }
                } else {
                    $this->addCheck($item, 'Modifica Stock', true, 'no se tildo — stock no se reingresa');
                    $this->addCheck($item, 'MovStock', true, 'no corresponde movimiento');
                }
                $this->cerrarItem($item, $ahora);
                if (!$item['en_proceso']) {
                    $items[] = $item;
                }
            }
        }

        foreach ($anulsFc as $fc) {
            $fecha = $fc['fecha'];
            $item = [
                'key'            => 'ANULFC|' . trim($fc['tipo']) . '|' . trim($fc['pto']) . '|' . trim($fc['num']),
                'cms_id'         => 0,
                'tipo'           => $fc['tipo'],
                'tipo_nombre'    => 'Anulacion ' . trim($fc['tipo']),
                'letra'          => $fc['letra'],
                'pto'            => $fc['pto'],
                'nro'            => $fc['num'],
                'comprobante'    => self::comprobanteTxt($fc['tipo'], $fc['letra'], $fc['pto'], $fc['num']),
                'fecha'          => $fecha ? $fecha->format('Y-m-d H:i:s') : '',
                'hora'           => $fecha ? $fecha->format('H:i:s') : '',
                'fecha_ts'       => $fecha ? $fecha->getTimestamp() : 0,
                'usuario'        => $fc['usuario'],
                'cod_art'        => '',
                'desc_art'       => 'factura anulada',
                'cantidad'       => 0.0,
                'partida'        => '',
                'deposito'       => '',
                'ok'             => false,
                'estado'         => 'ok',
                'requiere_serie' => false,
                'en_proceso'     => false,
                'resumen_falla'  => '',
                'tablas'         => [],
            ];
            $this->addCheck($item, 'AAanulacionComprobante', true, trim($fc['tipo']) . ' ' . trim($fc['letra'])
                . ' ' . trim($fc['pto']) . '-' . trim($fc['num']));
            $aac = null;
            foreach ($this->aacabs as $x) {
                if (self::sameCode($x['tipo'], $fc['tipo']) && self::sameCode($x['pto'], $fc['pto']) && self::sameCode($x['num'], $fc['num'])) {
                    $aac = $x;
                    break;
                }
            }
            if ($aac === null) {
                foreach ($this->facs as $f) {
                    if (self::sameCode($f['tipo'], $fc['tipo']) && self::sameCode($f['pto'], $fc['pto']) && self::sameCode($f['num'], $fc['num'])) {
                        $aac = $f;
                        break;
                    }
                }
            }
            $idFac = $aac === null ? 0 : $aac['nro_id'];
            $rel = null;
            if ($idFac > 0) {
                foreach ($this->rels as $r) {
                    if ($r['id_factura'] === $idFac || $r['id_remito'] === $idFac) {
                        $rel = $r;
                        break;
                    }
                }
            }
            if ($rel === null) {
                $this->addCheck($item, 'AARelRemFc', true, 'sin remito ligado');
            } else {
                $idRem = ($rel['id_factura'] === $idFac) ? $rel['id_remito'] : $rel['id_factura'];
                $this->addCheck($item, 'AARelRemFc', true, 'Rem ' . $rel['id_remito'] . '  ·  Fc ' . $rel['id_factura']);
                $anulRem = null;
                foreach ($this->anulsRemito as $a) {
                    if ($a['id_remito'] === $idRem) {
                        $anulRem = $a;
                        break;
                    }
                }
                if ($anulRem === null) {
                    $this->addCheck($item, 'Anulacion remito', true, 'parcial: el remito volvio a pendiente (stock no se mueve)');
                } elseif ($anulRem['modifica_stock'] === 1 && !isset($this->rtdCubiertos[$idRem])) {
                    $this->addCheck($item, 'RTD reingreso', false, 'anulacion completa con Modifica Stock y no hay RTD');
                } elseif ($anulRem['modifica_stock'] === 1) {
                    $this->addCheck($item, 'RTD reingreso', true, 'hay RTD de reingreso');
                } else {
                    $this->addCheck($item, 'Modifica Stock', true, 'completa sin reingresar stock');
                }
            }
            $marco = null;
            if ($idFac > 0 && isset($this->marcos[$idFac])) {
                $marco = $this->marcos[$idFac];
            }
            if ($marco === null || $marco === '') {
                $this->addCheck($item, 'AAMarcoCheck', true, 'no se grabó');
            } else {
                $v = self::ucs($marco);
                $si = ($v === 'TRUE' || $v === '1' || $v === 'S' || $v === 'SI');
                $this->addCheck($item, 'AAMarcoCheck', true, $si ? 'Entrega de Producto = SÍ' : 'Entrega de Producto = NO');
                if ($si && $rel === null) {
                    $this->addCheck($item, 'RTD reingreso', false, 'la FC movio stock (Entrega) y no hay remito ni RTD de devolucion');
                }
            }
            $this->cerrarItem($item, $ahora);
            if (!$item['en_proceso']) {
                $items[] = $item;
            }
        }
    }
}

/**
 * Abre la conexion a SERVICIOTECNICO reusando host/usuario del patron conexionQr.
 * @return PDO|null
 */
function control_remitos_conexion_st($host, $user, $pass)
{
    try {
        $dsn = "sqlsrv:Server={$host};Database=SERVICIOTECNICO;TrustServerCertificate=yes";
        return new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Corre el chequeo del dia y devuelve el payload listo para JSON.
 */
function control_remitos_payload()
{
    /** @var PDO $conn */
    $conn = require __DIR__ . '/conexionQr.php';
    $hostSt = isset($dbHost) ? $dbHost : 'serversql';
    $userSt = isset($dbUser) ? $dbUser : 'sa';
    $passSt = isset($dbPass) ? $dbPass : '';
    $connSt = control_remitos_conexion_st($hostSt, $userSt, $passSt);

    $motor = new MotorChequeoRemitos($conn, $connSt);
    $items = $motor->recorrerDia();

    $counts = ['todos' => count($items), 'completos' => 0, 'desfase' => 0, 'incompletos' => 0];
    foreach ($items as $it) {
        if ($it['estado'] === 'ok') {
            $counts['completos']++;
        } elseif ($it['estado'] === 'desfase') {
            $counts['desfase']++;
        } else {
            $counts['incompletos']++;
        }
    }

    $ahora = new DateTimeImmutable('now');
    return [
        'ok'            => true,
        'generated_at'  => $ahora->format('Y-m-d H:i:s'),
        'fecha'         => $ahora->format('Y-m-d'),
        'fecha_txt'     => control_remitos_fecha_larga($ahora),
        'st_ok'         => $connSt !== null,
        'counts'        => $counts,
        'items'         => $items,
    ];
}

/** Movimiento + cabecera de stock para el arreglo de series. */
function control_remitos_mov(PDO $cn, int $mstId)
{
    $q = $cn->prepare("
        SELECT m.mst_ID, m.mstcms_ID cms_id, RTRIM(m.mstart_CodGen) sku, CAST(m.mst_CantUM1 AS float) cant,
               RTRIM(ISNULL(m.mstdep_Cod,'')) dep, LTRIM(RTRIM(ISNULL(m.mststp_Partida,''))) part,
               RTRIM(c.cmstco_Cod) tipo, RTRIM(ISNULL(c.cms_Letra,'')) letra, RTRIM(ISNULL(c.cms_CodPvt,'')) pto,
               RTRIM(c.cms_Nro) nro, RTRIM(ISNULL(c.cmsusu_Codigo,'')) usu, c.cms_FComp fcomp,
               CAST(ISNULL(a.art_StockPart,0) AS int) stock_part
        FROM MovStock m
        JOIN CabMovS c ON c.cms_ID = m.mstcms_ID
        LEFT JOIN Articulos a ON RTRIM(a.art_CodGen) = RTRIM(m.mstart_CodGen)
        WHERE m.mst_ID = ?
    ");
    $q->execute([$mstId]);
    return $q->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** Series de StockPar que sirven para ese movimiento (con stock si sale, en 0 si vuelve). */
function control_remitos_series_disponibles(PDO $cn, int $mstId)
{
    $m = control_remitos_mov($cn, $mstId);
    if (!$m) {
        return [];
    }
    $cond = (float)$m['cant'] < 0 ? 'stp_CantUM1 >= 1' : 'stp_CantUM1 <= 0';
    $q = $cn->prepare("
        SELECT TOP 60 RTRIM(stp_Partida) partida, CAST(stp_CantUM1 AS float) cant
        FROM StockPar
        WHERE RTRIM(stpart_CodGen) = ? AND RTRIM(stpdep_Cod) = ? AND $cond
        ORDER BY stp_FecMod DESC
    ");
    $q->execute([$m['sku'], $m['dep']]);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Arregla serie(s) de un renglón: MovStock, StockPar y AAPartidas.
 * $seriesOrSerie: una serie (string) o lista (array). Si el renglón mueve N unidades
 * sin serie, hay que pasar N series distintas: parte el movimiento en N de ±1.
 */
function control_remitos_arreglar_serie(PDO $cn, $cnSt, int $mstId, $seriesOrSerie, string $usuarioWeb)
{
    $m = control_remitos_mov($cn, $mstId);
    if (!$m) {
        return ['ok' => false, 'error' => 'No existe el movimiento ' . $mstId];
    }
    $comp = MotorChequeoRemitos::comprobanteTxt($m['tipo'], $m['letra'], $m['pto'], $m['nro']);
    $sku = $m['sku'];
    $dep = $m['dep'];
    $cant = (float)$m['cant'];
    $sale = $cant < 0;
    $unidades = (int)round(abs($cant));

    $q = $cn->prepare("SELECT COUNT(*) FROM StockPar WHERE RTRIM(stpart_CodGen) = ?");
    $q->execute([$sku]);
    if ((int)$m['stock_part'] !== 1 && (int)$q->fetchColumn() === 0) {
        return ['ok' => false, 'error' => $sku . ' no lleva serie'];
    }
    if ($unidades < 1 || abs(abs($cant) - $unidades) > 0.001) {
        return ['ok' => false, 'error' => 'Cantidad no entera: ' . MotorChequeoRemitos::num($cant)];
    }

    $series = [];
    if (is_array($seriesOrSerie)) {
        foreach ($seriesOrSerie as $s) {
            $t = trim((string)$s);
            if ($t !== '') {
                $series[] = $t;
            }
        }
    } else {
        $t = trim((string)$seriesOrSerie);
        if ($t !== '') {
            $series[] = $t;
        }
    }
    $teniaSerie = $m['part'] !== '';
    if ($teniaSerie) {
        if ($unidades !== 1) {
            return ['ok' => false, 'error' => 'El movimiento ya tiene serie pero mueve ' . $unidades . ' unidades; revisalo a mano'];
        }
        if ($series && strcasecmp($series[0], $m['part']) !== 0) {
            return ['ok' => false, 'error' => 'El movimiento ya tiene la serie ' . $m['part']];
        }
        $series = [$m['part']];
    }
    if (!$series) {
        return ['ok' => false, 'pide_serie' => true, 'unidades' => $unidades,
            'error' => $unidades > 1
                ? "Faltan $unidades series: cargalas y volvé a tocar Arreglar"
                : 'Falta la serie: cargala y volvé a tocar Arreglar'];
    }
    if (count($series) !== $unidades) {
        return ['ok' => false, 'pide_serie' => true, 'unidades' => $unidades,
            'error' => "Este renglón mueve $unidades unidades: hace falta " . ($unidades === 1 ? '1 serie' : "$unidades series distintas")];
    }
    $norm = [];
    foreach ($series as $s) {
        if (strlen($s) > 26) {
            return ['ok' => false, 'error' => "La serie $s no puede tener más de 26 caracteres"];
        }
        $k = strtoupper($s);
        if (isset($norm[$k])) {
            return ['ok' => false, 'error' => "La serie $s está repetida"];
        }
        $norm[$k] = $s;
    }
    $series = array_values($norm);

    if ($unidades > 1) {
        return control_remitos_arreglar_series_multi($cn, $cnSt, $m, $series, $usuarioWeb, $comp);
    }
    return control_remitos_arreglar_serie_una($cn, $cnSt, $m, $series[0], $usuarioWeb, $comp, $teniaSerie);
}

/** @param array{sku:string,dep:string,cant:float,part:string,tipo:string,letra:string,pto:string,nro:string,usu:string,fcomp:mixed,cms_id:int,mst_ID:int} $m */
function control_remitos_arreglar_aa_meta(PDO $cn, $cnSt, array $m): ?array
{
    $sku = $m['sku'];
    $cant = (float)$m['cant'];
    $sale = $cant < 0;
    $tipo = $m['tipo'];
    $esLitoral = $tipo === 'RT1' || strtoupper($m['letra']) === 'X' || in_array($m['pto'], ['0002', '0006', '9000'], true);
    if ($sale && $esLitoral && in_array($tipo, ['RT', 'RT1', 'REN'], true)) {
        $q = $cn->prepare("SELECT TOP 1 NroId, Fecha FROM AACabFac WHERE RTRIM(Tipo) = ? AND RTRIM(Pto) = ? AND RTRIM(Num) = ? ORDER BY NroId DESC");
        $q->execute([$tipo, $m['pto'], $m['nro']]);
        $aac = $q->fetch(PDO::FETCH_ASSOC);
        if ($aac) {
            $q = $cn->prepare("SELECT TOP 1 CodArt, Renglon FROM AADetFac WHERE Id = ? AND RTRIM(CodArt) = ? ORDER BY Renglon");
            $q->execute([(int)$aac['NroId'], $sku]);
            $det = $q->fetch(PDO::FETCH_ASSOC);
            if ($det) {
                return ['cod' => $det['CodArt'], 'reng' => (int)$det['Renglon'], 'fecha' => $aac['Fecha'],
                        'estado' => 'FACTURADO', 'proy' => '0001', 'ident' => (int)$aac['NroId']];
            }
        }
    } elseif ($sale && $tipo === 'SST' && $cnSt instanceof PDO) {
        $q = $cnSt->prepare("SELECT TOP 1 NroOrden FROM OrdenRepuestoNotas WHERE cms_id = ? ORDER BY NroOrden");
        $q->execute([(int)$m['cms_id']]);
        $orden = $q->fetchColumn();
        if ($orden !== false) {
            return ['cod' => $sku, 'reng' => 1, 'fecha' => $m['fcomp'],
                    'estado' => 'NO FACTURADO', 'proy' => '0002', 'ident' => (int)$orden];
        }
    }
    return null;
}

function control_remitos_arreglar_log_tabla(PDO $cn): void
{
    $cn->exec("
        IF OBJECT_ID('dbo._bak_arreglo_control_remitos') IS NULL
        CREATE TABLE dbo._bak_arreglo_control_remitos (
            id int IDENTITY PRIMARY KEY, fecha datetime NOT NULL DEFAULT GETDATE(), usuario varchar(30),
            mst_id int, cms_id int, comprobante varchar(40), paso varchar(200), deshacer varchar(1000))
    ");
}

/** Una unidad (±1). */
function control_remitos_arreglar_serie_una(PDO $cn, $cnSt, array $m, string $serie, string $usuarioWeb, string $comp, bool $teniaSerie)
{
    $mstId = (int)$m['mst_ID'];
    $sku = $m['sku'];
    $dep = $m['dep'];
    $cant = (float)$m['cant'];
    $sale = $cant < 0;

    $q = $cn->prepare("
        SELECT CAST(stp_CantUM1 AS float) FROM StockPar
        WHERE RTRIM(stpart_CodGen) = ? AND RTRIM(stpdep_Cod) = ? AND RTRIM(stp_Partida) = ?
    ");
    $q->execute([$sku, $dep, $serie]);
    $par = $q->fetchColumn();
    if ($par === false) {
        return ['ok' => false, 'error' => "La serie $serie no está en StockPar de $sku (dep $dep). Revisá que esté bien escrita"];
    }
    $par = (float)$par;

    $q = $cn->prepare("
        SELECT COUNT(*) FROM MovStock
        WHERE RTRIM(mstart_CodGen) = ? AND RTRIM(mststp_Partida) = ? AND mstcms_ID > ? AND mst_CantUM1 > 0
    ");
    $q->execute([$sku, $serie, (int)$m['cms_id']]);
    $volvioDespues = (int)$q->fetchColumn() > 0;

    $deltaPar = 0;
    if ($sale && $par >= 1 && !$volvioDespues) {
        $deltaPar = -1;
    } elseif (!$sale && $par <= 0) {
        $deltaPar = 1;
    } elseif (!$teniaSerie) {
        return ['ok' => false, 'error' => $sale
            ? "La serie $serie ya está en 0 en StockPar (salió por otro comprobante)"
            : "La serie $serie ya figura en stock; no puede estar volviendo"];
    }

    $aaPart = control_remitos_arreglar_aa_meta($cn, $cnSt, $m);
    if ($aaPart) {
        $q = $cn->prepare("SELECT COUNT(*) FROM AAPartidas WHERE NumIdent = ? AND RTRIM(CodArt) = ? AND RTRIM(Partida) = ?");
        $q->execute([$aaPart['ident'], $sku, $serie]);
        if ((int)$q->fetchColumn() > 0) {
            $aaPart = null;
        }
    }

    if ($teniaSerie && $deltaPar === 0 && !$aaPart) {
        return ['ok' => true, 'comprobante' => $comp, 'pasos' => [], 'mensaje' => 'No había nada para arreglar'];
    }

    control_remitos_arreglar_log_tabla($cn);
    $log = $cn->prepare("INSERT INTO dbo._bak_arreglo_control_remitos (usuario, mst_id, cms_id, comprobante, paso, deshacer) VALUES (?, ?, ?, ?, ?, ?)");
    $lit = static function ($s) {
        return "'" . str_replace("'", "''", (string)$s) . "'";
    };

    $pasos = [];
    $cn->beginTransaction();
    try {
        if (!$teniaSerie) {
            $st = $cn->prepare("UPDATE MovStock SET mststp_Partida = ? WHERE mst_ID = ? AND LTRIM(RTRIM(ISNULL(mststp_Partida,''))) = ''");
            $st->execute([$serie, $mstId]);
            if ($st->rowCount() !== 1) {
                throw new RuntimeException('MovStock cambió mientras se arreglaba');
            }
            $pasos[] = "MovStock: serie $serie grabada en el movimiento";
            $log->execute([$usuarioWeb, $mstId, (int)$m['cms_id'], $comp, end($pasos),
                "UPDATE MovStock SET mststp_Partida = NULL WHERE mst_ID = $mstId AND RTRIM(mststp_Partida) = " . $lit($serie)]);
        }
        if ($deltaPar !== 0) {
            $st = $cn->prepare("
                UPDATE StockPar SET stp_CantUM1 = stp_CantUM1 + ?, stp_FecMod = GETDATE()
                WHERE RTRIM(stpart_CodGen) = ? AND RTRIM(stpdep_Cod) = ? AND RTRIM(stp_Partida) = ? AND stp_CantUM1 = ?
            ");
            $st->execute([$deltaPar, $sku, $dep, $serie, $par]);
            if ($st->rowCount() !== 1) {
                throw new RuntimeException('StockPar cambió mientras se arreglaba');
            }
            $pasos[] = "StockPar: serie $serie " . MotorChequeoRemitos::num($par) . ' → ' . MotorChequeoRemitos::num($par + $deltaPar);
            $log->execute([$usuarioWeb, $mstId, (int)$m['cms_id'], $comp, end($pasos),
                'UPDATE StockPar SET stp_CantUM1 = stp_CantUM1 - (' . $deltaPar . ') WHERE RTRIM(stpart_CodGen) = ' . $lit($sku) .
                ' AND RTRIM(stpdep_Cod) = ' . $lit($dep) . ' AND RTRIM(stp_Partida) = ' . $lit($serie)]);
        }
        if ($aaPart) {
            $st = $cn->prepare("
                INSERT INTO AAPartidas (CodArt, Partida, Usuario, Fecha, Estado, Renglon, Proyecto, NumIdent)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $st->execute([$aaPart['cod'], $serie, substr($m['usu'] !== '' ? $m['usu'] : $usuarioWeb, 0, 20), $aaPart['fecha'],
                          $aaPart['estado'], $aaPart['reng'], $aaPart['proy'], $aaPart['ident']]);
            $pasos[] = 'AAPartidas: serie registrada (' . ($aaPart['proy'] === '0002' ? 'orden ' : 'NroId ') . $aaPart['ident'] . ')';
            $log->execute([$usuarioWeb, $mstId, (int)$m['cms_id'], $comp, end($pasos),
                'DELETE FROM AAPartidas WHERE NumIdent = ' . $aaPart['ident'] . ' AND RTRIM(CodArt) = ' . $lit($sku) .
                ' AND RTRIM(Partida) = ' . $lit($serie)]);
        }
        $cn->commit();
    } catch (Throwable $e) {
        $cn->rollBack();
        return ['ok' => false, 'error' => 'No se grabó nada: ' . $e->getMessage()];
    }

    return ['ok' => true, 'comprobante' => $comp, 'pasos' => $pasos, 'mensaje' => 'Serie ' . $serie . ' arreglada'];
}

/** N unidades sin serie: parte el renglón en N de ±1, una serie cada uno. */
function control_remitos_arreglar_series_multi(PDO $cn, $cnSt, array $m, array $series, string $usuarioWeb, string $comp)
{
    $mstId = (int)$m['mst_ID'];
    $sku = $m['sku'];
    $dep = $m['dep'];
    $cant = (float)$m['cant'];
    $sale = $cant < 0;
    $signo = $sale ? -1.0 : 1.0;
    $n = count($series);

    if ($m['part'] !== '') {
        return ['ok' => false, 'error' => 'El movimiento ya tiene serie; no se puede partir'];
    }

    $pars = [];
    foreach ($series as $serie) {
        $q = $cn->prepare("
            SELECT CAST(stp_CantUM1 AS float) FROM StockPar
            WHERE RTRIM(stpart_CodGen) = ? AND RTRIM(stpdep_Cod) = ? AND RTRIM(stp_Partida) = ?
        ");
        $q->execute([$sku, $dep, $serie]);
        $par = $q->fetchColumn();
        if ($par === false) {
            return ['ok' => false, 'error' => "La serie $serie no está en StockPar de $sku (dep $dep)"];
        }
        $par = (float)$par;
        if ($sale && $par < 1) {
            return ['ok' => false, 'error' => "La serie $serie ya está en 0 en StockPar"];
        }
        if (!$sale && $par > 0) {
            return ['ok' => false, 'error' => "La serie $serie ya figura en stock; no puede estar volviendo"];
        }
        $pars[$serie] = $par;
    }

    $aaMeta = control_remitos_arreglar_aa_meta($cn, $cnSt, $m);
    control_remitos_arreglar_log_tabla($cn);
    $log = $cn->prepare("INSERT INTO dbo._bak_arreglo_control_remitos (usuario, mst_id, cms_id, comprobante, paso, deshacer) VALUES (?, ?, ?, ?, ?, ?)");
    $lit = static function ($s) {
        return "'" . str_replace("'", "''", (string)$s) . "'";
    };

    $pasos = [];
    $cn->beginTransaction();
    try {
        $st = $cn->prepare("
            UPDATE MovStock SET mst_CantUM1 = ?, mststp_Partida = ?
            WHERE mst_ID = ? AND mst_CantUM1 = ? AND LTRIM(RTRIM(ISNULL(mststp_Partida,''))) = ''
        ");
        $st->execute([$signo, $series[0], $mstId, $cant]);
        if ($st->rowCount() !== 1) {
            throw new RuntimeException('MovStock cambió mientras se arreglaba');
        }
        $pasos[] = 'MovStock: renglón partido en ' . $n . ' × ' . MotorChequeoRemitos::num($signo) . ' · serie ' . $series[0];
        $log->execute([$usuarioWeb, $mstId, (int)$m['cms_id'], $comp, end($pasos),
            'UPDATE MovStock SET mst_CantUM1 = ' . $cant . ', mststp_Partida = \'\' WHERE mst_ID = ' . $mstId]);

        $mstIds = [$mstId];
        for ($i = 1; $i < $n; $i++) {
            $serie = $series[$i];
            $cn->prepare("
                INSERT INTO MovStock (
                    mstemp_Codigo, mstsuc_Cod, mstcms_ID, mstcem_Cod, mstda1_Cod, mstda2_Cod,
                    mstart_Tipo, mstart_CodGen, mstart_CodEle1, mstart_CodEle2, mstart_CodEle3,
                    mstdep_Cod, mst_CantUM1, mst_CantUM2, mst_CantStockUM1, mst_CantStockUM2,
                    mststp_Partida, mststs_Serie, mst_PrCostoT, mst_Kit, mst_PasadoCC,
                    mst_Transferido, mst_PrCostoTME, mstsec_ID, msttpl_Cod
                )
                SELECT
                    mstemp_Codigo, mstsuc_Cod, mstcms_ID, mstcem_Cod, mstda1_Cod, mstda2_Cod,
                    mstart_Tipo, mstart_CodGen, mstart_CodEle1, mstart_CodEle2, mstart_CodEle3,
                    mstdep_Cod, ?, mst_CantUM2, mst_CantStockUM1, mst_CantStockUM2,
                    ?, mststs_Serie, mst_PrCostoT, mst_Kit, mst_PasadoCC,
                    mst_Transferido, mst_PrCostoTME, mstsec_ID, msttpl_Cod
                FROM MovStock WHERE mst_ID = ?
            ")->execute([$signo, $serie, $mstId]);
            $nuevo = (int)$cn->lastInsertId();
            if ($nuevo <= 0) {
                $q = $cn->prepare("SELECT TOP 1 mst_ID FROM MovStock WHERE mstcms_ID = ? AND RTRIM(mstart_CodGen) = ? AND RTRIM(mststp_Partida) = ? ORDER BY mst_ID DESC");
                $q->execute([(int)$m['cms_id'], $sku, $serie]);
                $nuevo = (int)$q->fetchColumn();
            }
            if ($nuevo <= 0) {
                throw new RuntimeException('No se obtuvo mst_ID del renglón nuevo');
            }
            $mstIds[] = $nuevo;
            $cn->prepare("
                INSERT INTO DtsMovStock (Dmst_descr, mst_ID, mstsuc_Cod, mstemp_Codigo)
                SELECT Dmst_descr, ?, mstsuc_Cod, mstemp_Codigo FROM DtsMovStock WHERE mst_ID = ?
            ")->execute([$nuevo, $mstId]);
            $pasos[] = "MovStock: serie $serie en mst_ID $nuevo";
            $log->execute([$usuarioWeb, $nuevo, (int)$m['cms_id'], $comp, end($pasos),
                'DELETE FROM DtsMovStock WHERE mst_ID = ' . $nuevo . '; DELETE FROM MovStock WHERE mst_ID = ' . $nuevo]);
        }

        $deltaPar = $sale ? -1.0 : 1.0;
        foreach ($series as $serie) {
            $par = $pars[$serie];
            $st = $cn->prepare("
                UPDATE StockPar SET stp_CantUM1 = stp_CantUM1 + ?, stp_FecMod = GETDATE()
                WHERE RTRIM(stpart_CodGen) = ? AND RTRIM(stpdep_Cod) = ? AND RTRIM(stp_Partida) = ? AND stp_CantUM1 = ?
            ");
            $st->execute([$deltaPar, $sku, $dep, $serie, $par]);
            if ($st->rowCount() !== 1) {
                throw new RuntimeException("StockPar de $serie cambió mientras se arreglaba");
            }
            $pasos[] = "StockPar: serie $serie " . MotorChequeoRemitos::num($par) . ' → ' . MotorChequeoRemitos::num($par + $deltaPar);
            $log->execute([$usuarioWeb, $mstId, (int)$m['cms_id'], $comp, end($pasos),
                'UPDATE StockPar SET stp_CantUM1 = stp_CantUM1 - (' . $deltaPar . ') WHERE RTRIM(stpart_CodGen) = ' . $lit($sku) .
                ' AND RTRIM(stpdep_Cod) = ' . $lit($dep) . ' AND RTRIM(stp_Partida) = ' . $lit($serie)]);
        }

        if ($aaMeta) {
            foreach ($series as $serie) {
                $q = $cn->prepare("SELECT COUNT(*) FROM AAPartidas WHERE NumIdent = ? AND RTRIM(CodArt) = ? AND RTRIM(Partida) = ?");
                $q->execute([$aaMeta['ident'], $sku, $serie]);
                if ((int)$q->fetchColumn() > 0) {
                    continue;
                }
                $st = $cn->prepare("
                    INSERT INTO AAPartidas (CodArt, Partida, Usuario, Fecha, Estado, Renglon, Proyecto, NumIdent)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $st->execute([$aaMeta['cod'], $serie, substr($m['usu'] !== '' ? $m['usu'] : $usuarioWeb, 0, 20), $aaMeta['fecha'],
                              $aaMeta['estado'], $aaMeta['reng'], $aaMeta['proy'], $aaMeta['ident']]);
                $pasos[] = 'AAPartidas: serie ' . $serie;
                $log->execute([$usuarioWeb, $mstId, (int)$m['cms_id'], $comp, end($pasos),
                    'DELETE FROM AAPartidas WHERE NumIdent = ' . $aaMeta['ident'] . ' AND RTRIM(CodArt) = ' . $lit($sku) .
                    ' AND RTRIM(Partida) = ' . $lit($serie)]);
            }
        }
        $cn->commit();
    } catch (Throwable $e) {
        $cn->rollBack();
        return ['ok' => false, 'error' => 'No se grabó nada: ' . $e->getMessage()];
    }

    return ['ok' => true, 'comprobante' => $comp, 'pasos' => $pasos,
            'mensaje' => $n . ' series arregladas'];
}

function control_remitos_fecha_larga(DateTimeInterface $f)
{
    $dias = ['Sunday' => 'domingo', 'Monday' => 'lunes', 'Tuesday' => 'martes', 'Wednesday' => 'miércoles',
        'Thursday' => 'jueves', 'Friday' => 'viernes', 'Saturday' => 'sábado'];
    $meses = [1 => 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio',
        'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
    $d = $dias[$f->format('l')] ?? $f->format('l');
    $m = $meses[(int)$f->format('n')] ?? $f->format('F');
    return $d . ' ' . (int)$f->format('j') . ' de ' . $m . ' ' . $f->format('Y');
}
