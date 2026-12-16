<?php
require_once __DIR__ . '/litoral_db.php';

function litoral_sim_val($v)
{
    if ($v === null) {
        return '';
    }
    if ($v instanceof DateTimeInterface) {
        return $v->format('d/m/Y');
    }
    return trim((string)$v);
}

function litoral_sim_banner($extra = '')
{
    echo '<p class="abm-hint">Se lee y graba en <strong>' . coscal_h(litoral_db_cfg()['database']) . '</strong>';
    if ($extra !== '') {
        echo ' · ' . $extra;
    }
    echo '</p>';
}

function litoral_sim_field($label, $value, $span = '')
{
    $cls = 'field' . ($span !== '' ? ' ' . $span : '');
    echo '<div class="' . $cls . '"><label>' . coscal_h($label) . '</label>';
    echo '<input type="text" readonly value="' . coscal_h(litoral_sim_val($value)) . '"></div>';
}

function litoral_sim_soon($label)
{
    echo '<div class="dash-empty">';
    echo '<strong>' . coscal_h($label) . '</strong>';
    echo '<span>Todavía no tiene ficha. Lo armamos en el próximo paso.</span>';
    echo '</div>';
}

function litoral_json($data)
{
    if (defined('LITORAL_AJAX')) {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
    }
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

/** Texto para el usuario. Los errores de la base o de PHP no se muestran crudos: se anotan en data/litoral_errores.log. */
function litoral_err_txt(Throwable $e, $prefijo = '')
{
    if (!($e instanceof PDOException) && !($e instanceof Error)) {
        return $prefijo . $e->getMessage();
    }
    $m = $e->getMessage();
    if ($e instanceof PDOException && preg_match('/PRIMARY KEY|UNIQUE KEY|duplicate key/i', $m)) {
        return $prefijo . 'Ya existe un registro con esos datos.';
    }
    $hora = date('H:i:s');
    @file_put_contents(__DIR__ . '/data/litoral_errores.log', date('Y-m-d ') . $hora . ' ' . ($_SERVER['REQUEST_URI'] ?? 'cli') . ' '
        . get_class($e) . ': ' . $m . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . PHP_EOL, FILE_APPEND);
    return $prefijo . 'Error interno de las ' . $hora . '. Quedó anotado en data/litoral_errores.log; si se repite, avisá a sistemas.';
}

function litoral_cli_cod_expr()
{
    return "LTRIM(RTRIM(REPLACE(STR(cli_cod, 18, 0), CHAR(32), '')))";
}

function litoral_cli_id($v)
{
    $v = litoral_sim_val($v);
    if (preg_match('/^(\d+)\.0+$/', $v, $m)) {
        return $m[1];
    }
    if ($v !== '' && preg_match('/^\d+$/', $v)) {
        return (string)((int)$v);
    }
    return $v;
}

function litoral_cli_catalogo(PDO $pdo, $sql)
{
    $out = [];
    try {
        foreach ($pdo->query($sql) as $r) {
            $out[] = [
                'id' => litoral_cli_id($r['id'] ?? ''),
                'nom' => litoral_sim_val($r['nom'] ?? ''),
                'prv' => isset($r['prv']) ? litoral_cli_id($r['prv']) : '',
                'cp' => litoral_sim_val($r['cp'] ?? ''),
            ];
        }
    } catch (Throwable $e) {
        return [];
    }
    return $out;
}

function litoral_cli_catalogos(PDO $pdo)
{
    return [
        'tdoc' => litoral_cli_catalogo($pdo, "SELECT CAST(tdc_Cod AS varchar(20)) AS id, RTRIM(ISNULL(tdc_Desc,'')) AS nom FROM TipoDocum ORDER BY tdc_Cod"),
        'iva' => litoral_cli_catalogo($pdo, "SELECT CAST(siv_Cod AS varchar(20)) AS id, RTRIM(ISNULL(siv_Desc,'')) AS nom FROM SitIVA ORDER BY siv_Cod"),
        'sib' => litoral_cli_catalogo($pdo, "SELECT CAST(sib_Cod AS varchar(20)) AS id, RTRIM(ISNULL(sib_Desc,'')) AS nom FROM SitIB ORDER BY sib_Cod"),
        'condvta' => litoral_cli_catalogo($pdo, "SELECT CAST(codigo AS varchar(20)) AS id, RTRIM(ISNULL(descripcion,'')) AS nom FROM condvta ORDER BY codigo"),
        'listas' => litoral_cli_catalogo($pdo, "SELECT CAST(lista AS varchar(20)) AS id, RTRIM(ISNULL(nombre,'')) AS nom FROM listas ORDER BY lista"),
        'provincias' => litoral_cli_catalogo($pdo, "SELECT CAST(prv_codigo AS varchar(20)) AS id, RTRIM(ISNULL(prv_descrip,'')) AS nom FROM Provincias ORDER BY prv_descrip"),
        'localidades' => litoral_cli_catalogo($pdo, "SELECT CAST(Cod AS varchar(20)) AS id, RTRIM(ISNULL(Nombre,'')) AS nom, CAST(CodProv AS varchar(20)) AS prv, RTRIM(ISNULL(CodPostal,'')) AS cp FROM Localidad ORDER BY Nombre"),
        'vendedores' => litoral_cli_catalogo($pdo, "SELECT CAST(ven_Cod AS varchar(20)) AS id, RTRIM(ISNULL(ven_Desc,'')) AS nom FROM vendedor ORDER BY ven_Cod"),
        'cobradores' => litoral_cli_catalogo($pdo, "SELECT CAST(cob_Cod AS varchar(20)) AS id, RTRIM(ISNULL(cob_Desc,'')) AS nom FROM cobrador ORDER BY cob_Cod"),
        'zonas' => litoral_cli_catalogo($pdo, "SELECT CAST(zon_cod AS varchar(20)) AS id, RTRIM(ISNULL(zon_desc,'')) AS nom FROM Zona ORDER BY zon_cod"),
        'regimenes' => function_exists('litoral_regs_cat') ? litoral_regs_cat($pdo) : [],
    ];
}

function litoral_cli_lookup(PDO $pdo, $sql, $id)
{
    $id = trim((string)$id);
    if ($id === '') {
        return '';
    }
    try {
        $st = $pdo->prepare($sql);
        $st->execute([$id]);
        $r = $st->fetch();
        return $r ? litoral_sim_val($r['nom'] ?? '') : '';
    } catch (Throwable $e) {
        return '';
    }
}

function litoral_cli_ficha_row(PDO $pdo, $cod)
{
    $st = $pdo->prepare('SELECT TOP 1 * FROM clientes WHERE ' . litoral_cli_cod_expr() . ' = ?');
    $st->execute([(string)$cod]);
    $r = $st->fetch();
    if (!$r) {
        return null;
    }
    $loc = litoral_cli_id($r['cli_loc'] ?? '');
    $prv = litoral_cli_id($r['prv_cod'] ?? '');
    $iva = litoral_cli_id($r['clisiv_cod'] ?? '');
    $sib = litoral_cli_id($r['clisib_Cod'] ?? '');
    $tdoc = litoral_cli_id($r['clitdc_Cod'] ?? '');
    $ven = litoral_sim_val($r['ven_cod'] ?? '');
    $cob = litoral_sim_val($r['cob_cod'] ?? '');
    $zona = litoral_sim_val($r['zona'] ?? '');
    $cond = litoral_cli_id($r['condvta'] ?? '');
    $lis = litoral_cli_id($r['lista'] ?? '');
    $codOut = litoral_sim_val($r['cli_cod']);
    if (preg_match('/^(\d+)\.0+$/', $codOut, $m)) {
        $codOut = $m[1];
    }
    return [
        'codigo' => $codOut,
        'razon' => litoral_sim_val($r['cli_razsoc'] ?? ''),
        'direccion' => litoral_sim_val($r['cli_direc'] ?? ''),
        'localidad' => $loc,
        'localidad_nom' => litoral_cli_lookup($pdo, 'SELECT TOP 1 Nombre AS nom FROM Localidad WHERE CAST(Cod AS varchar(20)) = ?', $loc),
        'provincia' => $prv,
        'provincia_nom' => litoral_cli_lookup($pdo, 'SELECT TOP 1 prv_descrip AS nom FROM Provincias WHERE CAST(prv_codigo AS varchar(20)) = ?', $prv),
        'cp' => preg_replace('/\D+/', '', litoral_sim_val($r['cp'] ?? '')),
        'tel' => preg_replace('/\D+/', '', litoral_sim_val($r['cli_tel'] ?? '')),
        'email' => litoral_sim_val($r['email'] ?? ''),
        'iva' => $iva,
        'iva_nom' => litoral_cli_lookup($pdo, 'SELECT TOP 1 siv_Desc AS nom FROM SitIVA WHERE CAST(siv_Cod AS varchar(20)) = ?', $iva),
        'tdoc' => $tdoc,
        'tdoc_nom' => litoral_cli_lookup($pdo, 'SELECT TOP 1 tdc_Desc AS nom FROM TipoDocum WHERE CAST(tdc_Cod AS varchar(20)) = ?', $tdoc),
        'ndoc' => litoral_sim_val($r['cli_cuit'] ?? ''),
        'sib' => $sib,
        'sib_nom' => litoral_cli_lookup($pdo, 'SELECT TOP 1 sib_Desc AS nom FROM SitIB WHERE CAST(sib_Cod AS varchar(20)) = ?', $sib),
        'nroib' => litoral_sim_val($r['cli_NroIB'] ?? ''),
        'rg5003' => (int)($r['rg5003'] ?? 0) ? true : false,
        'contacto' => litoral_sim_val($r['contacto'] ?? ''),
        'comentario' => litoral_sim_val($r['comenta'] ?? ''),
        'ctab' => litoral_sim_val($r['ctb_cod'] ?? ''),
        'cbu' => litoral_sim_val($r['ctb_cbu'] ?? ''),
        'credito' => litoral_sim_val($r['credito_max'] ?? '0'),
        'condvta' => $cond,
        'condvta_nom' => litoral_cli_lookup($pdo, 'SELECT TOP 1 descripcion AS nom FROM condvta WHERE CAST(codigo AS varchar(20)) = ?', $cond),
        'lista' => $lis,
        'lista_nom' => litoral_cli_lookup($pdo, 'SELECT TOP 1 nombre AS nom FROM listas WHERE CAST(lista AS varchar(20)) = ?', $lis),
        'vendedor' => litoral_cli_id($ven),
        'vendedor_nom' => litoral_cli_lookup($pdo, 'SELECT TOP 1 ven_Desc AS nom FROM vendedor WHERE CAST(ven_Cod AS varchar(20)) = ?', $ven),
        'cobrador' => litoral_cli_id($cob),
        'cobrador_nom' => litoral_cli_lookup($pdo, 'SELECT TOP 1 cob_Desc AS nom FROM cobrador WHERE CAST(cob_Cod AS varchar(20)) = ?', $cob),
        'zona' => litoral_cli_id($zona),
        'zona_nom' => litoral_cli_lookup($pdo, 'SELECT TOP 1 zon_desc AS nom FROM Zona WHERE CAST(zon_cod AS varchar(20)) = ?', $zona),
        'ctacte' => ((int)($r['ctacte'] ?? 0)) === 1,
        'ctacte_us' => ((int)($r['ctacte_us'] ?? 0)) === 1,
        'intereses' => strtoupper(litoral_sim_val($r['cob_int'] ?? '')) === 'S' || (int)($r['cob_int'] ?? 0) === 1,
        'inactivo' => strtoupper(litoral_sim_val($r['activo'] ?? 'S')) === 'N',
        'dgr' => in_array(strtoupper(litoral_sim_val($r['dgr'] ?? '')), ['S', '1'], true),
        'exento_dgr' => ((int)($r['exento_dgr'] ?? 0)) === 1,
        'vto_dgr' => litoral_fecha_out($r['vto_ex_dgr'] ?? ''),
        'muni' => in_array(strtoupper(litoral_sim_val($r['muni'] ?? '')), ['S', '1'], true),
        'exento_mun' => ((int)($r['exento_mun'] ?? 0)) === 1,
        'vto_mun' => litoral_fecha_out($r['vto_ex_mun'] ?? ''),
        'perc_iva' => strtoupper(litoral_sim_val($r['perc_iva'] ?? '')) === 'S' || ((int)($r['perc_iva'] ?? 0)) === 1,
        'dgr_sn' => ((int)($r['dgr'] ?? 0) === 1) || strtoupper(litoral_sim_val($r['dgr'] ?? '')) === 'S',
        'mun_sn' => true,
        'regs' => function_exists('litoral_cli_regs') ? litoral_cli_regs($pdo, $codOut) : [],
        'usuario' => litoral_sim_val($r['usuario'] ?? ''),
    ];
}

function litoral_cli_ajax()
{
    $ajax = (string)($_GET['ajax'] ?? '');
    $pdo = litoral_db();
    if (!$pdo) {
        litoral_json(['ok' => false, 'error' => 'No se pudo abrir la base.']);
    }
    if ($ajax === 'buscar') {
        $q = trim((string)($_GET['q'] ?? ''));
        $sql = "
            SELECT TOP 40
                " . litoral_cli_cod_expr() . " AS codigo,
                cli_razsoc AS nombre,
                cli_direc AS direccion,
                cli_cuit AS cuit
            FROM clientes";
        $args = [];
        if ($q !== '') {
            $sql .= "
            WHERE cli_razsoc LIKE ?
               OR cli_direc LIKE ?
               OR cli_cuit LIKE ?
               OR " . litoral_cli_cod_expr() . " LIKE ?";
            $like = '%' . $q . '%';
            $args = [$like, $like, $like, $like];
        }
        $sql .= ' ORDER BY cli_cod';
        $st = $pdo->prepare($sql);
        $st->execute($args);
        $items = [];
        foreach ($st->fetchAll() as $r) {
            $items[] = [
                'codigo' => litoral_sim_val($r['codigo']),
                'nombre' => litoral_sim_val($r['nombre']),
                'direccion' => litoral_sim_val($r['direccion']),
                'cuit' => litoral_sim_val($r['cuit']),
            ];
        }
        litoral_json(['ok' => true, 'items' => $items]);
    }
    if ($ajax === 'ficha') {
        $cod = trim((string)($_GET['id'] ?? ''));
        if ($cod === '') {
            litoral_json(['ok' => false, 'error' => 'Falta el código.']);
        }
        $row = litoral_cli_ficha_row($pdo, $cod);
        if (!$row) {
            litoral_json(['ok' => false, 'error' => 'No se encontró el cliente.']);
        }
        litoral_json(['ok' => true, 'cli' => $row]);
    }
    if ($ajax === 'next-cod') {
        litoral_json(['ok' => true, 'cod' => litoral_par_next_cli($pdo)]);
    }
    if ($ajax === 'grabar' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $body = litoral_body();
        litoral_grabar_try(static function () use ($pdo, $body) {
            litoral_cli_grabar($pdo, $body['values'] ?? [], !empty($body['baja']), !empty($body['alta']));
        });
    }
    litoral_json(['ok' => false, 'error' => 'Pedido no válido.']);
}

function litoral_cli_lbl($id, $label, $req = false)
{
    echo '<label for="' . $id . '">' . coscal_h($label);
    if ($req) {
        echo ' <span class="req" title="Obligatorio">*</span>';
    }
    echo '</label>';
}

function litoral_cli_inp($id, $label, $w, $type = 'text', $req = false, $ph = '')
{
    echo '<div class="' . $w . '">';
    litoral_cli_lbl($id, $label, $req);
    echo '<input id="' . $id . '" type="' . $type . '"';
    if ($ph !== '') {
        echo ' placeholder="' . coscal_h($ph) . '"';
    }
    echo '></div>';
}

function litoral_cli_num($id, $label, $w, $max = 20, $req = false, $ph = '')
{
    echo '<div class="' . $w . '">';
    litoral_cli_lbl($id, $label, $req);
    echo '<input id="' . $id . '" type="text" inputmode="numeric" pattern="[0-9]*" maxlength="' . (int)$max . '" class="cli-num" autocomplete="off"';
    if ($ph !== '') {
        echo ' placeholder="' . coscal_h($ph) . '"';
    }
    echo '></div>';
}

function litoral_cli_code_name($id, $label, $w, $wNom)
{
    echo '<div class="' . $w . '"><label for="' . $id . '">' . coscal_h($label) . '</label>';
    echo '<input id="' . $id . '" type="text"></div>';
    echo '<div class="' . $wNom . '"><label for="' . $id . 'Nom">Nombre</label>';
    echo '<input id="' . $id . 'Nom" type="text" readonly></div>';
}

function litoral_cli_select($id, $label, $w, array $items, $req = false)
{
    echo '<div class="' . $w . '">';
    litoral_cli_lbl($id, $label, $req);
    echo '<select id="' . $id . '"><option value="">Elegí…</option>';
    foreach ($items as $it) {
        $opt = (string)($it['id'] ?? '');
        $nom = (string)($it['nom'] ?? '');
        $extra = '';
        if (($it['prv'] ?? '') !== '') {
            $extra .= ' data-prv="' . coscal_h($it['prv']) . '"';
        }
        if (($it['cp'] ?? '') !== '') {
            $extra .= ' data-cp="' . coscal_h($it['cp']) . '"';
        }
        echo '<option value="' . coscal_h($opt) . '"' . $extra . '>' . coscal_h($opt !== '' ? ($opt . ' · ' . $nom) : $nom) . '</option>';
    }
    echo '</select></div>';
}

function litoral_cli_sec_open($title, $id = '')
{
    echo '<fieldset class="abm-sec"' . ($id !== '' ? ' id="' . $id . '"' : '') . '>';
    echo '<legend>' . coscal_h($title) . '</legend>';
    echo '<div class="cli-grid">';
}

function litoral_cli_sec_close()
{
    echo '</div></fieldset>';
}

function litoral_sim_clientes($sel)
{
    unset($sel);
    $pdo = litoral_db();
    $cats = [
        'tdoc' => [],
        'iva' => [],
        'sib' => [],
        'condvta' => [],
        'listas' => [],
        'provincias' => [],
        'localidades' => [],
        'vendedores' => [],
        'cobradores' => [],
        'zonas' => [],
    ];
    if ($pdo) {
        $cats = litoral_cli_catalogos($pdo);
    }
    echo '<div class="cli-abm ven-off cob-off ib-off dgr-off mun-off">';
    echo '<p class="abm-hint">Buscá un cliente o presioná Agregar.</p>';
    echo '<div class="panel search-panel">';
    echo '<label for="qCli">Cliente</label>';
    echo '<div class="live-search">';
    echo '<input id="qCli" type="text" autocomplete="off" maxlength="80" placeholder="Código, razón, CUIT… Enter lista todo">';
    echo '<div id="suggestCli" class="suggest" hidden></div>';
    echo '</div></div>';

    $cliAut = $pdo && litoral_par_get($pdo)['cli_aut'];
    echo '<section class="abm-ficha" id="fichaCli" data-aut="' . ($cliAut ? '1' : '0') . '">';
    echo '<p class="socio-modo" id="lblModoCli">Modo: Solo lectura</p>';
    echo '<p class="abm-hint abm-req-hint"><span class="req">*</span> obligatorio · el resto se puede dejar vacío, pero no a medias</p>';

    litoral_cli_sec_open('Datos del cliente');
    litoral_cli_inp('fCod', 'Código', 'w2', 'text', true, 'Numérico');
    litoral_cli_inp('fRazon', 'Apellido y nombres / Razón social', 'w7', 'text', true);
    litoral_cli_inp('fContacto', 'Encargado / Contacto', 'w3');
    echo '<div class="w12 chk-row">';
    echo '<label class="check"><input id="fInact" type="checkbox"> Cliente inactivo</label>';
    echo '</div>';
    echo '<div class="w12"><label for="fCome">Comentario</label><textarea id="fCome" placeholder="Opcional"></textarea></div>';
    litoral_cli_sec_close();

    litoral_cli_sec_open('Datos fiscales');
    litoral_cli_select('fIva', 'Condición IVA', 'w3', $cats['iva']);
    litoral_cli_select('fTdoc', 'Tipo de documento', 'w3', $cats['tdoc'], true);
    litoral_cli_num('fNdoc', 'CUIT / Nro. doc.', 'w3', 13, false, '11 dígitos sin guiones');
    echo '<div class="w3 chk-row"><label class="check"><input id="fRg5003" type="checkbox"> RG 5003</label></div>';
    litoral_cli_select('fSib', 'Perc. Ing. Brutos', 'w6', $cats['sib']);
    litoral_cli_num('fNroIb', 'Nro. Ing. Brutos', 'w6 ib-fld', 15);
    litoral_cli_sec_close();

    litoral_cli_sec_open('Domicilio');
    litoral_cli_select('fPrv', 'Provincia', 'w3', $cats['provincias'], true);
    litoral_cli_select('fLoc', 'Localidad', 'w5', [], true);
    litoral_cli_num('fCp', 'C.P.', 'w2', 4, false, '4 dígitos');
    litoral_cli_inp('fDir', 'Calle / Dirección', 'w12');
    litoral_cli_sec_close();

    litoral_cli_sec_open('Contacto y cuenta');
    litoral_cli_num('fTel', 'Teléfono', 'w3', 20);
    litoral_cli_inp('fMail', 'E-mail', 'w5');
    litoral_cli_inp('fCtaB', 'Cta bancaria', 'w4');
    litoral_cli_num('fCbu', 'CBU', 'w4', 22, false, '22 dígitos');
    litoral_cli_select('fCond', 'Cond. de venta', 'w4', $cats['condvta'], true);
    litoral_cli_select('fLis', 'Lista de precios', 'w4', $cats['listas'], true);
    litoral_cli_inp('fCred', 'Crédito máx.', 'w2');
    litoral_cli_select('fZona', 'Zona', 'w2', $cats['zonas']);
    echo '<div class="w12 chk-end">';
    echo '<label class="check"><input id="fVenInact" type="checkbox" checked> Vendedor inactivo</label>';
    echo '<label class="check"><input id="fCobInact" type="checkbox" checked> Cobrador inactivo</label>';
    echo '</div>';
    litoral_cli_select('fVen', 'Vendedor', 'w6 ven-fld', $cats['vendedores'], true);
    litoral_cli_select('fCob', 'Cobrador', 'w6 cob-fld', $cats['cobradores'], true);
    echo '<div class="w12 chk-row">';
    echo '<label class="check"><input id="fCc" type="checkbox"> Cta cte</label>';
    echo '<label class="check"><input id="fCcUs" type="checkbox"> Cta cte U$S</label>';
    echo '<label class="check"><input id="fInt" type="checkbox"> Intereses</label>';
    echo '</div>';
    litoral_cli_sec_close();

    litoral_cli_sec_open('Retenciones', 'sec-imp');
    echo '<div class="w6"><span class="mini-lbl">DGR</span><label class="check"><input type="radio" name="dgrSiNo" id="fDgrSi" value="S"> DGR (Sí)</label>';
    echo '<label class="check"><input type="radio" name="dgrSiNo" id="fDgrNo" value="N"> DGR (No)</label></div>';
    echo '<div class="w6"><span class="mini-lbl">Municipalidad</span><label class="check"><input type="radio" name="munSiNo" id="fMunSi" value="S"> Municipalidad (Sí)</label>';
    echo '<label class="check"><input type="radio" name="munSiNo" id="fMunNo" value="N"> Municipalidad (No)</label></div>';
    echo '<div class="w4"><label class="check"><input id="fExDgr" type="checkbox"> Exento DGR</label></div>';
    litoral_cli_inp('fVtoDgr', 'Vto. DGR (fin de exención)', 'w4 dgr-vto', 'text', false, 'dd/mm/aaaa');
    echo '<div class="w4"><label class="check"><input id="fExMun" type="checkbox"> Exento ret. municipal</label></div>';
    litoral_cli_inp('fVtoMun', 'Vto. municipal (fin de exención)', 'w4 mun-vto', 'text', false, 'dd/mm/aaaa');
    echo '<div class="w4"><label class="check"><input id="fPercIva" type="checkbox"> Percepción IVA</label></div>';
    echo '<div class="w8"><label for="fRegSel">Regímenes especiales</label><select id="fRegSel"><option value="">Elegí un régimen de percepción…</option>';
    foreach ($cats['regimenes'] ?? [] as $r) {
        echo '<option value="' . coscal_h($r['cod'] . '|' . $r['art']) . '">' . coscal_h($r['cod'] . ($r['art'] !== '' ? ' art. ' . $r['art'] : '') . ' · ' . $r['des']
            . ' · ' . rtrim(rtrim(number_format($r['pct'], 2, ',', ''), '0'), ',') . ' %') . '</option>';
    }
    echo '</select><input type="hidden" id="fRegs"></div>';
    echo '<div class="w4 cli-reg-add"><button type="button" class="btn secondary" id="btnRegAdd" disabled>Agregar régimen</button></div>';
    echo '<div class="w12"><table class="tbl cli-regs" id="tblRegs"><thead><tr><th>Régimen</th><th>Art.</th><th>Descripción</th><th>%</th><th>Mínimo</th><th></th></tr></thead>'
        . '<tbody></tbody></table>'
        . '<p class="abm-hint">Al facturar (Responsable Inscripto o Monotributista): DGR (Sí) sin exento ni vencimiento vigente usa PIBB; Municipalidad (Sí) en Posadas usa RG16. '
        . 'Percibe el % sobre el neto gravado si supera el mínimo. Sin el régimen asignado no deja facturar.</p></div>';
    litoral_cli_sec_close();

    echo '<div id="cliErr" class="cli-err" hidden></div>';
    echo '<div class="form-actions">';
    echo '<button type="button" class="btn" id="btnGrabar" disabled>Grabar</button>';
    echo '<button type="button" class="btn secondary" id="btnAgregar">Agregar</button>';
    echo '<button type="button" class="btn secondary" id="btnModificar" disabled>Modificar</button>';
    echo '<button type="button" class="btn danger" id="btnBorrar" disabled title="Los clientes no se borran: se inhabilitan">Inhabilitar</button>';
    echo '<button type="button" class="btn ghost" id="btnCancelar" disabled>Cancelar</button>';
    echo '</div>';
    echo '<p class="abm-hint" id="cliUsu"></p>';
    echo '</section></div>';
    echo '<script>window.LIT_CATS = ' . json_encode($cats, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) . ';</script>';
    echo <<<'JS'
<script>
(function () {
  var toast = document.getElementById('toast');
  if (!toast) {
    toast = document.createElement('div');
    toast.id = 'toast';
    toast.className = 'toast';
    document.body.appendChild(toast);
  }
  var timer;
  function say(t) {
    toast.textContent = t;
    toast.classList.add('show');
    clearTimeout(timer);
    timer = setTimeout(function () { toast.classList.remove('show'); }, 2200);
  }
  function esc(s) {
    return String(s || '').replace(/[&<>"']/g, function (c) {
      return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c];
    });
  }
  function setVal(id, v) {
    var el = document.getElementById(id);
    if (el) el.value = v == null ? '' : String(v);
  }
  function setChk(id, on) {
    var el = document.getElementById(id);
    if (el) el.checked = !!on;
  }
  function digitsOnly(el) {
    if (!el) return;
    function clean() {
      var v = (el.value || '').replace(/\D+/g, '');
      if (el.maxLength > 0) v = v.slice(0, el.maxLength);
      if (el.value !== v) el.value = v;
    }
    el.addEventListener('keydown', function (ev) {
      if (ev.ctrlKey || ev.metaKey || ev.altKey) return;
      var allow = ['Backspace', 'Delete', 'Tab', 'Escape', 'Enter', 'ArrowLeft', 'ArrowRight', 'Home', 'End'];
      if (allow.indexOf(ev.key) !== -1) return;
      if (!/^\d$/.test(ev.key)) ev.preventDefault();
    });
    el.addEventListener('input', clean);
    el.addEventListener('paste', function (ev) {
      ev.preventDefault();
      var t = ((ev.clipboardData || window.clipboardData).getData('text') || '').replace(/\D+/g, '');
      var start = el.selectionStart || 0;
      var end = el.selectionEnd || 0;
      var next = ((el.value || '').slice(0, start) + t + (el.value || '').slice(end)).replace(/\D+/g, '');
      if (el.maxLength > 0) next = next.slice(0, el.maxLength);
      el.value = next;
    });
    el.addEventListener('drop', function (ev) { ev.preventDefault(); });
  }
  function fillLocs(prv, selected) {
    var sel = document.getElementById('fLoc');
    if (!sel) return;
    var list = (window.LIT_CATS && LIT_CATS.localidades) ? LIT_CATS.localidades : [];
    if (prv) {
      list = list.filter(function (x) { return String(x.prv) === String(prv); });
    } else {
      list = [];
    }
    var html = prv
      ? '<option value="">Elegí…</option>'
      : '<option value="">Elegí la localidad primero</option>';
    list.forEach(function (x) {
      html += '<option value="' + esc(x.id) + '" data-cp="' + esc(x.cp || '') + '" data-prv="' + esc(x.prv || '') + '">'
        + esc((x.id ? (x.id + ' · ') : '') + (x.nom || '')) + '</option>';
    });
    sel.innerHTML = html;
    if (selected) {
      sel.value = String(selected);
      if (sel.value !== String(selected)) {
        sel.insertAdjacentHTML('beforeend', '<option value="' + esc(selected) + '">' + esc(selected) + '</option>');
        sel.value = String(selected);
      }
    }
  }
  function syncVenCob() {
    var wrap = document.querySelector('.cli-abm');
    var venOff = document.getElementById('fVenInact') && document.getElementById('fVenInact').checked;
    var cobOff = document.getElementById('fCobInact') && document.getElementById('fCobInact').checked;
    if (wrap) {
      wrap.classList.toggle('ven-off', !!venOff);
      wrap.classList.toggle('cob-off', !!cobOff);
    }
    if (venOff) setVal('fVen', '');
    if (cobOff) setVal('fCob', '');
  }
  /* Vencimiento de exención DGR/municipal: solo cuando el tributo aplica (Sí) y no está exento de forma permanente. */
  function syncDgrMun() {
    var wrap = document.querySelector('.cli-abm');
    var dgrSi = document.getElementById('fDgrSi') && document.getElementById('fDgrSi').checked;
    var exDgr = document.getElementById('fExDgr') && document.getElementById('fExDgr').checked;
    var munSi = document.getElementById('fMunSi') && document.getElementById('fMunSi').checked;
    var exMun = document.getElementById('fExMun') && document.getElementById('fExMun').checked;
    if (wrap) {
      wrap.classList.toggle('dgr-off', !(dgrSi && !exDgr));
      wrap.classList.toggle('mun-off', !(munSi && !exMun));
    }
  }
  function syncIibb() {
    var ivaEl = document.getElementById('fIva');
    var iva = ivaEl ? String(ivaEl.value || '').trim() : '';
    var sib = document.getElementById('fSib');
    var nro = document.getElementById('fNroIb');
    var wrap = document.querySelector('.cli-abm');
    if (iva === '3' && sib) sib.value = '6';
    var aplica = sib && (sib.value === '1' || sib.value === '2');
    if (wrap) wrap.classList.toggle('ib-off', !aplica);
    if (nro && !aplica) nro.value = '';
    if (sib) sib.disabled = (iva === '3');
  }
  function clearErr() {
    var box = document.getElementById('cliErr');
    if (box) { box.hidden = true; box.innerHTML = ''; }
    document.querySelectorAll('#fichaCli .is-bad').forEach(function (el) { el.classList.remove('is-bad'); });
  }
  function jumpables() {
    return Array.prototype.filter.call(document.querySelectorAll('#fichaCli input, #fichaCli select, #fichaCli textarea'), function (el) {
      if (el.disabled || el.type === 'hidden') return false;
      if (el.closest('[hidden]')) return false;
      if (el.closest('.ven-fld') && document.querySelector('.cli-abm.ven-off')) return false;
      if (el.closest('.cob-fld') && document.querySelector('.cli-abm.cob-off')) return false;
      if (el.closest('.ib-fld') && document.querySelector('.cli-abm.ib-off')) return false;
      var st = window.getComputedStyle(el);
      if (st.display === 'none' || st.visibility === 'hidden') return false;
      return true;
    });
  }
  function nextField(el) {
    var list = jumpables();
    var i = list.indexOf(el);
    if (i < 0) return;
    if (i < list.length - 1) {
      list[i + 1].focus();
      if (list[i + 1].select) try { list[i + 1].select(); } catch (e) {}
      return;
    }
    var g = document.getElementById('btnGrabar');
    if (g && !g.disabled) g.focus();
  }
  function cliAut() { return document.getElementById('fichaCli').getAttribute('data-aut') === '1'; }
  function validar() {
    clearErr();
    var req = [
      ['fCod', 'Código'],
      ['fRazon', 'Razón social'],
      ['fPrv', 'Provincia'],
      ['fLoc', 'Localidad'],
      ['fTdoc', 'Tipo de documento'],
      ['fCond', 'Cond. venta'],
      ['fLis', 'Lista']
    ];
    if (modo === 'alta' && cliAut()) req.shift();
    if (document.getElementById('fVenInact') && !document.getElementById('fVenInact').checked) {
      req.push(['fVen', 'Vendedor']);
    }
    if (document.getElementById('fCobInact') && !document.getElementById('fCobInact').checked) {
      req.push(['fCob', 'Cobrador']);
    }
    var msgs = [];
    var bad = [];
    function val(id) {
      var el = document.getElementById(id);
      return el ? String(el.value || '').trim() : '';
    }
    function fail(id, msg) {
      msgs.push(msg);
      var el = document.getElementById(id);
      if (el) { el.classList.add('is-bad'); bad.push(el); }
    }
    req.forEach(function (p) {
      if (!val(p[0])) fail(p[0], 'El campo ' + p[1] + ' no puede estar vacío.');
    });
    if (modo === 'alta' && val('fCod') && (!/^\d{1,15}$/.test(val('fCod')) || Number(val('fCod')) <= 0)) fail('fCod', 'El código de cliente tiene que ser numérico (hasta 15 dígitos).');
    var cp = val('fCp');
    if (cp && !/^\d{4}$/.test(cp)) fail('fCp', 'El CP, si se carga, debe tener 4 dígitos.');
    var tel = val('fTel');
    if (tel && !/^\d{6,20}$/.test(tel)) fail('fTel', 'El teléfono, si se carga, debe tener al menos 6 dígitos.');
    var mail = val('fMail');
    if (mail && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(mail)) fail('fMail', 'El e-mail, si se carga, tiene que estar completo (ej. nombre@correo.com).');
    var ndoc = val('fNdoc').replace(/\D+/g, '');
    var tdoc = val('fTdoc');
    var tieneReg = function (c) { return regs.some(function (r) { return r.cod === c; }); };
    if (val('fIva') === '1' || val('fIva') === '6') {
      if (document.getElementById('fDgrSi').checked && !document.getElementById('fExDgr').checked && !tieneReg('PIBB'))
        fail('fRegSel', 'DGR (Sí) sin exento: asigná el régimen PIBB en Regímenes especiales (sin él no deja facturar).');
      if (document.getElementById('fMunSi').checked && !document.getElementById('fExMun').checked && val('fLoc') === '228' && !tieneReg('RG16'))
        fail('fRegSel', 'Municipalidad (Sí) en Posadas sin exento: asigná el régimen RG16 en Regímenes especiales.');
    }
    if (val('fIva') === '1' || val('fIva') === '6') {
      if (tdoc !== '1') fail('fTdoc', 'Responsable Inscripto o Monotributista: el tipo de documento tiene que ser C.U.I.T. (ARCA lo exige para facturar).');
      else if (ndoc.length !== 11) fail('fNdoc', 'Responsable Inscripto o Monotributista: cargá el CUIT de 11 dígitos.');
    }
    if (ndoc) {
      if (tdoc === '1' || tdoc === '9') {
        if (ndoc.length !== 11) fail('fNdoc', 'El CUIT/CUIL, si se carga, debe tener 11 dígitos.');
        else if (!litCuitOk(ndoc)) fail('fNdoc', 'El CUIT/CUIL no es válido (no cierra el dígito verificador). Revisá que esté bien escrito.');
      } else if (tdoc === '5') {
        if (ndoc.length < 7 || ndoc.length > 8) fail('fNdoc', 'El DNI, si se carga, debe tener 7 u 8 dígitos.');
      } else if (ndoc.length < 6) {
        fail('fNdoc', 'El número de documento, si se carga, está incompleto.');
      }
    }
    var sib = val('fSib');
    var nroib = val('fNroIb');
    if (sib === '1' || sib === '2') {
      if (nroib && !/^\d{5,15}$/.test(nroib)) fail('fNroIb', 'El nro. de IIBB, si se carga, debe tener entre 5 y 15 dígitos.');
    }
    var cbu = val('fCbu');
    if (cbu && !/^\d{22}$/.test(cbu)) fail('fCbu', 'El CBU, si se carga, debe tener 22 dígitos. No puede ir a medias.');
    var box = document.getElementById('cliErr');
    if (msgs.length) {
      box.innerHTML = '<strong>Revisá estos datos</strong><ul>' + msgs.map(function (m) { return '<li>' + esc(m) + '</li>'; }).join('') + '</ul>';
      box.hidden = false;
      var first = bad[0];
      if (first) {
        var fs = first.closest('fieldset');
        if (fs && fs.scrollIntoView) fs.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
        first.focus();
      }
      say('Hay campos incompletos o mal cargados.');
      return false;
    }
    return true;
  }
  function fill(d) {
    clearErr();
    setVal('fCod', d.codigo);
    setVal('fRazon', d.razon);
    setVal('fDir', d.direccion);
    setVal('fPrv', d.provincia);
    fillLocs(d.provincia, d.localidad);
    setVal('fCp', d.cp);
    setVal('fTel', d.tel);
    setVal('fMail', d.email);
    setVal('fIva', d.iva);
    setVal('fTdoc', d.tdoc);
    setVal('fNdoc', d.ndoc);
    setVal('fSib', d.sib);
    setVal('fNroIb', d.nroib);
    setChk('fRg5003', d.rg5003);
    setVal('fContacto', d.contacto);
    setVal('fCome', d.comentario);
    setVal('fCtaB', d.ctab);
    setVal('fCbu', d.cbu);
    setVal('fCred', d.credito);
    setVal('fCond', d.condvta);
    setVal('fLis', d.lista);
    setChk('fVenInact', !d.vendedor);
    setChk('fCobInact', !d.cobrador);
    syncVenCob();
    setVal('fVen', d.vendedor);
    setVal('fCob', d.cobrador);
    setVal('fZona', d.zona);
    setChk('fCc', d.ctacte);
    setChk('fCcUs', d.ctacte_us);
    setChk('fInt', d.intereses);
    setChk('fInact', d.inactivo);
    setChk('fDgrSn', d.dgr_sn);
    setChk('fMunSn', d.mun_sn);
    setChk('fExDgr', d.exento_dgr);
    setVal('fVtoDgr', d.vto_dgr);
    setChk('fExMun', d.exento_mun);
    setVal('fVtoMun', d.vto_mun);
    setChk('fPercIva', d.perc_iva);
    document.getElementById(d.dgr ? 'fDgrSi' : 'fDgrNo').checked = true;
    document.getElementById(d.muni ? 'fMunSi' : 'fMunNo').checked = true;
    syncIibb();
    syncDgrMun();
    regs = (d.regs || []).slice();
    renderRegs();
    document.getElementById('cliUsu').textContent = d.usuario ? ('Último usuario: ' + d.usuario) : '';
  }
  var regs = [];
  function numAr(n) {
    return n == null ? '—' : Number(n).toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  }
  function renderRegs() {
    var ed = modo === 'alta' || modo === 'edicion';
    document.querySelector('#tblRegs tbody').innerHTML = regs.length ? regs.map(function (r, i) {
      return '<tr data-i="' + i + '"><td>' + esc(r.cod) + '</td><td>' + esc(r.art) + '</td><td>' + esc(r.des || 'No existe en Regímenes especiales') + '</td><td>'
        + (r.pct == null ? '—' : esc(String(r.pct).replace('.', ','))) + '</td><td>' + numAr(r.min) + '</td><td>'
        + (ed ? '<button type="button" class="btn ghost btnRegDel">Quitar</button>' : '') + '</td></tr>';
    }).join('') : '<tr><td colspan="6" class="abm-hint">Sin regímenes asignados.</td></tr>';
    setVal('fRegs', JSON.stringify(regs.map(function (r) { return { cod: r.cod, art: r.art }; })));
  }
  function limpiar() {
    clearErr();
    regs = [];
    renderRegs();
    document.getElementById('fCod').placeholder = 'Numérico';
    document.querySelectorAll('#fichaCli input[type="text"], #fichaCli textarea').forEach(function (el) { el.value = ''; });
    document.querySelectorAll('#fichaCli input[type="checkbox"], #fichaCli input[type="radio"]').forEach(function (el) { el.checked = false; });
    document.querySelectorAll('#fichaCli select').forEach(function (el) { el.selectedIndex = 0; });
    setChk('fVenInact', true);
    setChk('fCobInact', true);
    syncVenCob();
    syncIibb();
    fillLocs('', '');
    document.getElementById('cliUsu').textContent = '';
  }
  var modo = 'idle';
  function setFichaEdit(on) {
    document.querySelectorAll('#fichaCli input, #fichaCli select, #fichaCli textarea').forEach(function (el) {
      el.disabled = !on;
    });
    document.getElementById('fCod').disabled = !on || modo === 'edicion' || (modo === 'alta' && cliAut());
    document.getElementById('btnRegAdd').disabled = !on;
    if (on) {
      syncVenCob();
      syncIibb();
    }
  }
  function setModo(m) {
    modo = m;
    var on = {
      idle:     { g: false, a: true,  mo: false, b: false, c: false, edit: false, lbl: 'Modo: Solo lectura' },
      alta:     { g: true,  a: false, mo: false, b: false, c: true,  edit: true,  lbl: 'Modo: Alta' },
      consulta: { g: false, a: true,  mo: true,  b: true,  c: true,  edit: false, lbl: 'Modo: Consulta' },
      edicion:  { g: true,  a: false, mo: false, b: false, c: true,  edit: true,  lbl: 'Modo: Edición' }
    }[m] || { g: false, a: true, mo: false, b: false, c: false, edit: false, lbl: 'Modo: Solo lectura' };
    document.getElementById('btnGrabar').disabled = !on.g;
    document.getElementById('btnAgregar').disabled = !on.a;
    document.getElementById('btnModificar').disabled = !on.mo;
    document.getElementById('btnBorrar').disabled = !on.b;
    document.getElementById('btnCancelar').disabled = !on.c;
    setFichaEdit(on.edit);
    renderRegs();
    var extra = valOfSafe('fCod');
    document.getElementById('lblModoCli').textContent = on.lbl + (((m === 'consulta' || m === 'edicion') && extra) ? (' · ' + extra) : '');
  }
  var q = document.getElementById('qCli');
  var box = document.getElementById('suggestCli');
  var t = null;
  function elegir(cod) {
    if (!cod) return;
    q.value = cod;
    box.hidden = true;
    fetch('dashboardLitoral.php?menu=tablas&item=clientes&ajax=ficha&id=' + encodeURIComponent(cod), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d.ok) { say(d.error || 'No se pudo abrir el cliente.'); return; }
        fill(d.cli);
        setModo('consulta');
      })
      .catch(function () { say('Error al abrir el cliente.'); });
  }
  function buscar(term) {
    fetch('dashboardLitoral.php?menu=tablas&item=clientes&ajax=buscar&q=' + encodeURIComponent(term), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d.ok || !d.items.length) { box.hidden = true; box.innerHTML = ''; return; }
        box.innerHTML = d.items.map(function (it) {
          return '<button type="button" class="suggest-item" data-cli="' + esc(it.codigo) + '">'
            + '<strong>' + esc(it.codigo) + ' · ' + esc(it.nombre) + '</strong>'
            + '<span>' + esc(it.direccion || '') + (it.cuit ? ' · ' + esc(it.cuit) : '') + '</span></button>';
        }).join('');
        box.hidden = false;
      });
  }
  q.addEventListener('input', function () {
    clearTimeout(t);
    var term = (q.value || '').trim();
    if (!term) { box.hidden = true; box.innerHTML = ''; return; }
    t = setTimeout(function () { buscar(term); }, 220);
  });
  q.addEventListener('keydown', function (ev) {
    if (ev.key !== 'Enter') return;
    ev.preventDefault();
    var term = (q.value || '').trim();
    if (!term) { buscar(''); return; }
    var first = box.querySelector('.suggest-item');
    if (first) elegir(first.getAttribute('data-cli'));
    else buscar(term);
  });
  box.addEventListener('click', function (e) {
    var b = e.target.closest('.suggest-item');
    if (b) elegir(b.getAttribute('data-cli'));
  });
  document.addEventListener('click', function (e) {
    if (!e.target.closest('.live-search')) box.hidden = true;
  });
  function collectFicha() {
    var values = {};
    document.querySelectorAll('#fichaCli input, #fichaCli select, #fichaCli textarea').forEach(function (n) {
      if (!n.id) return;
      if (n.type === 'radio') { if (n.checked) values[n.id] = true; }
      else if (n.type === 'checkbox') values[n.id] = !!n.checked;
      else values[n.id] = n.value;
    });
    return values;
  }
  function postGrabar(extra, done) {
    extra = extra || {};
    var btn = document.getElementById('btnGrabar');
    if (btn) btn.disabled = true;
    fetch('dashboardLitoral.php?item=clientes&ajax=grabar', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ values: collectFicha(), baja: !!extra.baja, alta: modo === 'alta' })
    }).then(function (r) { return r.json(); }).then(function (d) {
      if (!d.ok) { litErr('cliErr', d.error || 'No se pudo grabar.'); if (btn) btn.disabled = false; return; }
      say(d.msg || 'Grabado en la base.');
      if (done) done(d);
    }).catch(function () { say('No se pudo grabar.'); if (btn) btn.disabled = false; });
  }
  document.getElementById('btnGrabar').addEventListener('click', function () {
    if (this.disabled) return;
    if (!validar()) return;
    postGrabar({}, cerrar);
  });
  document.getElementById('btnModificar').addEventListener('click', function () {
    if (this.disabled) return;
    if (!valOfSafe('fCod')) { say('Elegí un cliente para modificarlo.'); return; }
    setModo('edicion');
    var first = document.getElementById('fRazon');
    if (first) first.focus();
  });
  document.getElementById('btnBorrar').addEventListener('click', function () {
    if (this.disabled) return;
    if (!valOfSafe('fCod')) { say('Elegí un cliente para inhabilitarlo.'); return; }
    if (!window.confirm('¿Inhabilitar el cliente ' + valOfSafe('fCod') + '?')) return;
    setChk('fInact', true);
    postGrabar({ baja: true }, cerrar);
  });
  document.getElementById('btnRegAdd').addEventListener('click', function () {
    if (this.disabled) return;
    var v = document.getElementById('fRegSel').value;
    if (!v) { say('Elegí el régimen a agregar.'); return; }
    var p = v.split('|');
    var r = ((window.LIT_CATS && LIT_CATS.regimenes) || []).filter(function (x) { return x.cod === p[0] && x.art === (p[1] || ''); })[0];
    if (!r) return;
    if (regs.some(function (x) { return x.cod === r.cod; })) { say('El régimen ' + r.cod + ' ya está asignado: quitalo para cambiar el artículo.'); return; }
    regs.push({ cod: r.cod, art: r.art, des: r.des, pct: r.pct, min: r.min });
    document.getElementById('fRegSel').value = '';
    renderRegs();
  });
  document.getElementById('tblRegs').addEventListener('click', function (e) {
    var b = e.target.closest('.btnRegDel');
    if (!b || !(modo === 'alta' || modo === 'edicion')) return;
    regs.splice(Number(b.closest('tr').getAttribute('data-i')), 1);
    renderRegs();
  });
  function cerrar() {
    limpiar();
    q.value = '';
    setModo('idle');
    q.focus();
  }
  document.getElementById('btnAgregar').addEventListener('click', function () {
    if (this.disabled) return;
    limpiar();
    q.value = '';
    setModo('alta');
    var c = document.getElementById('fCod');
    c.placeholder = 'Numérico';
    if (!cliAut()) {
      c.focus();
      say('Alta: cargá el cliente. Solo Grabar y Cancelar quedan activos.');
      return;
    }
    c.placeholder = 'Automático';
    document.getElementById('fRazon').focus();
    say('Alta: cargá el cliente. El código se asigna solo al grabar.');
    fetch('dashboardLitoral.php?menu=tablas&item=clientes&ajax=next-cod', { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (d.ok && modo === 'alta') c.placeholder = 'Automático · ' + d.cod;
      });
  });
  document.getElementById('btnCancelar').addEventListener('click', function () {
    if (this.disabled) return;
    limpiar();
    q.value = '';
    setModo('idle');
    q.focus();
  });
  function valOfSafe(id) {
    var el = document.getElementById(id);
    return el ? String(el.value || '').trim() : '';
  }
  digitsOnly(document.getElementById('fCp'));
  digitsOnly(document.getElementById('fTel'));
  digitsOnly(document.getElementById('fNdoc'));
  digitsOnly(document.getElementById('fNroIb'));
  digitsOnly(document.getElementById('fCbu'));
  [['fCp', '4 dígitos'], ['fNdoc', '11 dígitos sin guiones'], ['fCbu', '22 dígitos']].forEach(function (p) {
    var el = document.getElementById(p[0]);
    if (el) el.placeholder = p[1];
  });
  document.getElementById('fVenInact').addEventListener('change', function () {
    syncVenCob();
    if (!this.checked) {
      var el = document.getElementById('fVen');
      if (el) el.focus();
    }
  });
  document.getElementById('fCobInact').addEventListener('change', function () {
    syncVenCob();
    if (!this.checked) {
      var el = document.getElementById('fCob');
      if (el) el.focus();
    }
  });
  document.getElementById('fIva').addEventListener('change', syncIibb);
  document.getElementById('fSib').addEventListener('change', syncIibb);
  ['fDgrSi', 'fDgrNo', 'fExDgr', 'fMunSi', 'fMunNo', 'fExMun'].forEach(function (id) {
    var el = document.getElementById(id);
    if (el) el.addEventListener('change', syncDgrMun);
  });
  document.getElementById('fPrv').addEventListener('change', function () {
    fillLocs(this.value, '');
    setVal('fCp', '');
  });
  document.getElementById('fLoc').addEventListener('change', function () {
    var opt = this.options[this.selectedIndex];
    var cp = opt ? (opt.getAttribute('data-cp') || '') : '';
    if (cp) setVal('fCp', String(cp).replace(/\D+/g, ''));
  });
  var ficha = document.getElementById('fichaCli');
  ficha.addEventListener('keydown', function (ev) {
    if (ev.key !== 'Enter') return;
    var el = ev.target;
    if (!el || el.tagName === 'BUTTON') return;
    if (el.tagName === 'TEXTAREA' && ev.shiftKey) return;
    ev.preventDefault();
    nextField(el);
  });
  ficha.addEventListener('change', function (ev) {
    var el = ev.target;
    if (!el) return;
    if (el.tagName === 'SELECT' && el.value) nextField(el);
  });
  fillLocs('', '');
  syncVenCob();
  syncIibb();
  syncDgrMun();
  setModo('idle');
  q.focus();
})();
</script>
JS;
}

function litoral_prv_cod_expr()
{
    return "LTRIM(RTRIM(REPLACE(STR(pro_Cod, 18, 0), CHAR(32), '')))";
}

function litoral_prv_ficha_row(PDO $pdo, $cod)
{
    $st = $pdo->prepare('SELECT TOP 1 * FROM proveedor WHERE ' . litoral_prv_cod_expr() . ' = ?');
    $st->execute([(string)$cod]);
    $r = $st->fetch();
    if (!$r) {
        return null;
    }
    $loc = litoral_cli_id($r['pro_Loc'] ?? '');
    $prv = litoral_cli_id($r['proprv_Codigo'] ?? '');
    $jur = litoral_cli_id($r['jurisd'] ?? '');
    $iva = litoral_cli_id($r['prosiv_Cod'] ?? '');
    $sib = litoral_cli_id($r['prosib_Cod'] ?? '');
    $codOut = litoral_cli_id($r['pro_Cod'] ?? '');
    return [
        'codigo' => $codOut,
        'razon' => litoral_sim_val($r['pro_RazSoc'] ?? ''),
        'nombre' => litoral_sim_val($r['pro_nom'] ?? ''),
        'direccion' => litoral_sim_val($r['pro_Direc'] ?? ''),
        'localidad' => $loc,
        'provincia' => $prv,
        'jurisd' => $jur,
        'cp' => preg_replace('/\D+/', '', litoral_sim_val($r['pro_CodPos'] ?? '')),
        'tel' => preg_replace('/\D+/', '', litoral_sim_val($r['pro_Tel'] ?? '')),
        'tel2' => preg_replace('/\D+/', '', litoral_sim_val($r['pro_tel2'] ?? '')),
        'email' => litoral_sim_val($r['pro_EMail'] ?? ''),
        'ctab' => litoral_sim_val($r['ctb_cod'] ?? ''),
        'cbu' => litoral_sim_val($r['ctb_cbu'] ?? ''),
        'iva' => $iva,
        'ndoc' => litoral_sim_val($r['pro_CUIT'] ?? ''),
        'sib' => $sib,
        'nroib' => litoral_sim_val($r['pro_NroIB'] ?? ''),
        'contacto' => litoral_sim_val($r['pro_Contacto'] ?? ''),
        'nota' => litoral_sim_val($r['pro_Nota'] ?? ''),
        'dgr' => ((int)($r['dgr'] ?? 0)) === 1,
        'exento_dgr' => ((int)($r['ret_dgr'] ?? 0)) === 1,
        'vto_dgr' => litoral_fecha_out($r['vto_dgr'] ?? ''),
        'muni' => ((int)($r['muni'] ?? 0)) === 1,
        'exento_mun' => ((int)($r['ret_mun'] ?? 0)) === 1,
        'vto_mun' => litoral_fecha_out($r['vto_muni'] ?? ''),
        'ganan' => ((int)($r['ganancias'] ?? 0)) === 1,
        'exento_ganan' => ((int)($r['ret_ganan'] ?? 0)) === 1,
        'vto_ganan' => litoral_fecha_out($r['vto_ganan'] ?? ''),
    ];
}

function litoral_prv_ajax()
{
    $ajax = (string)($_GET['ajax'] ?? '');
    $pdo = litoral_db();
    if (!$pdo) {
        litoral_json(['ok' => false, 'error' => 'No se pudo abrir la base.']);
    }
    if ($ajax === 'buscar') {
        $q = trim((string)($_GET['q'] ?? ''));
        $sql = "
            SELECT TOP 40
                " . litoral_prv_cod_expr() . " AS codigo,
                pro_RazSoc AS nombre,
                pro_Direc AS direccion,
                pro_CUIT AS cuit
            FROM proveedor";
        $args = [];
        if ($q !== '') {
            $sql .= "
            WHERE pro_RazSoc LIKE ?
               OR pro_nom LIKE ?
               OR pro_Direc LIKE ?
               OR pro_CUIT LIKE ?
               OR " . litoral_prv_cod_expr() . " LIKE ?";
            $like = '%' . $q . '%';
            $args = [$like, $like, $like, $like, $like];
        }
        $sql .= ' ORDER BY pro_Cod';
        $st = $pdo->prepare($sql);
        $st->execute($args);
        $items = [];
        foreach ($st->fetchAll() as $r) {
            $items[] = [
                'codigo' => litoral_sim_val($r['codigo']),
                'nombre' => litoral_sim_val($r['nombre']),
                'direccion' => litoral_sim_val($r['direccion']),
                'cuit' => litoral_sim_val($r['cuit']),
            ];
        }
        litoral_json(['ok' => true, 'items' => $items]);
    }
    if ($ajax === 'ficha') {
        $cod = trim((string)($_GET['id'] ?? ''));
        if ($cod === '') {
            litoral_json(['ok' => false, 'error' => 'Falta el código.']);
        }
        $row = litoral_prv_ficha_row($pdo, $cod);
        if (!$row) {
            litoral_json(['ok' => false, 'error' => 'No se encontró el proveedor.']);
        }
        litoral_json(['ok' => true, 'prv' => $row]);
    }
    if ($ajax === 'grabar' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $body = litoral_body();
        litoral_grabar_try(static function () use ($pdo, $body) {
            litoral_prv_grabar($pdo, $body['values'] ?? [], !empty($body['baja']), !empty($body['alta']));
        });
    }
    litoral_json(['ok' => false, 'error' => 'Pedido no válido.']);
}

function litoral_sim_proveedores($sel)
{
    unset($sel);
    $pdo = litoral_db();
    $cats = [
        'iva' => [],
        'sib' => [],
        'provincias' => [],
        'localidades' => [],
    ];
    if ($pdo) {
        $all = litoral_cli_catalogos($pdo);
        $cats['iva'] = $all['iva'];
        $cats['sib'] = $all['sib'];
        $cats['provincias'] = $all['provincias'];
        $cats['localidades'] = $all['localidades'];
    }
    echo '<div class="cli-abm ib-off">';
    echo '<p class="abm-hint">Buscá un proveedor o presioná Agregar.</p>';
    echo '<div class="panel search-panel">';
    echo '<label for="qPrv">Proveedor</label>';
    echo '<div class="live-search">';
    echo '<input id="qPrv" type="text" autocomplete="off" maxlength="80" placeholder="Código, razón, CUIT… Enter lista todo">';
    echo '<div id="suggestPrv" class="suggest" hidden></div>';
    echo '</div></div>';

    echo '<section class="abm-ficha" id="fichaPrv">';
    echo '<p class="socio-modo" id="lblModoPrv">Modo: Solo lectura</p>';
    echo '<p class="abm-hint abm-req-hint"><span class="req">*</span> obligatorio · el resto se puede dejar vacío, pero no a medias</p>';

    litoral_cli_sec_open('Datos del proveedor');
    litoral_cli_inp('pCod', 'Código', 'w2', 'text', true);
    litoral_cli_inp('pRazon', 'Apellido y nombres / Razón social', 'w6', 'text', true);
    litoral_cli_inp('pNom', 'Nombre de fantasía', 'w4');
    litoral_cli_inp('pContacto', 'Contacto', 'w12');
    litoral_cli_sec_close();

    litoral_cli_sec_open('Datos fiscales');
    litoral_cli_select('pIva', 'Condición IVA', 'w4', $cats['iva']);
    litoral_cli_num('pNdoc', 'CUIT', 'w4', 13, false, '11 dígitos sin guiones');
    litoral_cli_select('pSib', 'Perc. Ing. Brutos', 'w4', $cats['sib']);
    litoral_cli_num('pNroIb', 'Nro. Ing. Brutos', 'w6 ib-fld', 15);
    litoral_cli_sec_close();

    litoral_cli_sec_open('Domicilio');
    litoral_cli_select('pPrv', 'Provincia', 'w3', $cats['provincias'], true);
    litoral_cli_select('pLoc', 'Localidad', 'w5', [], true);
    litoral_cli_num('pCp', 'C.P.', 'w2', 4, false, '4 dígitos');
    litoral_cli_select('pJur', 'Cod. Jurisdicción', 'w2', []);
    litoral_cli_inp('pDir', 'Calle / Dirección', 'w12');
    litoral_cli_sec_close();

    litoral_cli_sec_open('Contacto y cuenta');
    litoral_cli_num('pTel', 'Teléfono', 'w3', 20);
    litoral_cli_num('pTel2', 'Teléfono 2', 'w3', 20);
    litoral_cli_inp('pMail', 'E-mail', 'w6');
    litoral_cli_inp('pCtaB', 'Cta bancaria', 'w4');
    litoral_cli_num('pCbu', 'CBU', 'w4', 22, false, '22 dígitos');
    echo '<div class="w4"><label for="pNota">Notas</label><textarea id="pNota" placeholder="Opcional"></textarea></div>';
    litoral_cli_sec_close();

    litoral_cli_sec_open('Retenciones', 'sec-imp');
    echo '<div class="w6"><span class="mini-lbl">DGR</span><label class="check"><input type="radio" name="pDgrSiNo" id="pDgrSi" value="S"> DGR (Sí)</label>';
    echo '<label class="check"><input type="radio" name="pDgrSiNo" id="pDgrNo" value="N"> DGR (No)</label></div>';
    echo '<div class="w6"><span class="mini-lbl">Municipalidad</span><label class="check"><input type="radio" name="pMunSiNo" id="pMunSi" value="S"> Municipalidad (Sí)</label>';
    echo '<label class="check"><input type="radio" name="pMunSiNo" id="pMunNo" value="N"> Municipalidad (No)</label></div>';
    echo '<div class="w4"><label class="check"><input id="pExDgr" type="checkbox"> Exento DGR</label></div>';
    litoral_cli_inp('pVtoDgr', 'Vto. DGR', 'w4', 'text', false, 'dd/mm/aaaa');
    echo '<div class="w4"></div>';
    echo '<div class="w4"><label class="check"><input id="pExMun" type="checkbox"> Exento ret. municipal</label></div>';
    litoral_cli_inp('pVtoMun', 'Vto. municipal', 'w4', 'text', false, 'dd/mm/aaaa');
    echo '<div class="w4"></div>';
    echo '<div class="w6"><span class="mini-lbl">Ganancias</span><label class="check"><input type="radio" name="pGanSiNo" id="pGanSi" value="S"> Ganancias (Sí)</label>';
    echo '<label class="check"><input type="radio" name="pGanSiNo" id="pGanNo" value="N"> Ganancias (No)</label></div>';
    echo '<div class="w4"><label class="check"><input id="pExGan" type="checkbox"> Exento ret. ganancias</label></div>';
    litoral_cli_inp('pVtoGan', 'Vto. ganancias', 'w4', 'text', false, 'dd/mm/aaaa');
    echo '<div class="w12"><p class="abm-hint">Regímenes especiales: todavía no está en esta simulación.</p></div>';
    litoral_cli_sec_close();

    echo '<div id="prvErr" class="cli-err" hidden></div>';
    echo '<div class="form-actions">';
    echo '<button type="button" class="btn" id="btnGrabar" disabled>Grabar</button>';
    echo '<button type="button" class="btn secondary" id="btnAgregar">Agregar</button>';
    echo '<button type="button" class="btn secondary" id="btnModificar" disabled>Modificar</button>';
    echo '<button type="button" class="btn danger" id="btnBorrar" disabled title="Los proveedores no se borran: se inhabilitan">Inhabilitar</button>';
    echo '<button type="button" class="btn ghost" id="btnCancelar" disabled>Cancelar</button>';
    echo '</div>';
    echo '</section></div>';
    echo '<script>window.LIT_CATS = ' . json_encode($cats, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) . ';</script>';
    echo <<<'JS'
<script>
(function () {
  var toast = document.getElementById('toast');
  if (!toast) {
    toast = document.createElement('div');
    toast.id = 'toast';
    toast.className = 'toast';
    document.body.appendChild(toast);
  }
  var timer;
  function say(t) {
    toast.textContent = t;
    toast.classList.add('show');
    clearTimeout(timer);
    timer = setTimeout(function () { toast.classList.remove('show'); }, 2200);
  }
  function esc(s) {
    return String(s || '').replace(/[&<>"']/g, function (c) {
      return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c];
    });
  }
  function setVal(id, v) {
    var el = document.getElementById(id);
    if (el) el.value = v == null ? '' : String(v);
  }
  function setChk(id, on) {
    var el = document.getElementById(id);
    if (el) el.checked = !!on;
  }
  function digitsOnly(el) {
    if (!el) return;
    function clean() {
      var v = (el.value || '').replace(/\D+/g, '');
      if (el.maxLength > 0) v = v.slice(0, el.maxLength);
      if (el.value !== v) el.value = v;
    }
    el.addEventListener('keydown', function (ev) {
      if (ev.ctrlKey || ev.metaKey || ev.altKey) return;
      var allow = ['Backspace', 'Delete', 'Tab', 'Escape', 'Enter', 'ArrowLeft', 'ArrowRight', 'Home', 'End'];
      if (allow.indexOf(ev.key) !== -1) return;
      if (!/^\d$/.test(ev.key)) ev.preventDefault();
    });
    el.addEventListener('input', clean);
    el.addEventListener('paste', function (ev) {
      ev.preventDefault();
      var t = ((ev.clipboardData || window.clipboardData).getData('text') || '').replace(/\D+/g, '');
      var start = el.selectionStart || 0;
      var end = el.selectionEnd || 0;
      var next = ((el.value || '').slice(0, start) + t + (el.value || '').slice(end)).replace(/\D+/g, '');
      if (el.maxLength > 0) next = next.slice(0, el.maxLength);
      el.value = next;
    });
    el.addEventListener('drop', function (ev) { ev.preventDefault(); });
  }
  function fillLocs(selId, prv, selected) {
    var sel = document.getElementById(selId);
    if (!sel) return;
    var list = (window.LIT_CATS && LIT_CATS.localidades) ? LIT_CATS.localidades : [];
    if (prv) {
      list = list.filter(function (x) { return String(x.prv) === String(prv); });
    } else {
      list = [];
    }
    var html = prv
      ? '<option value="">Elegí…</option>'
      : (selId === 'pJur'
        ? '<option value="">Elegí provincia primero</option>'
        : '<option value="">Elegí la localidad primero</option>');
    list.forEach(function (x) {
      html += '<option value="' + esc(x.id) + '" data-cp="' + esc(x.cp || '') + '" data-prv="' + esc(x.prv || '') + '">'
        + esc((x.id ? (x.id + ' · ') : '') + (x.nom || '')) + '</option>';
    });
    sel.innerHTML = html;
    if (selected) {
      sel.value = String(selected);
      if (sel.value !== String(selected)) {
        sel.insertAdjacentHTML('beforeend', '<option value="' + esc(selected) + '">' + esc(selected) + '</option>');
        sel.value = String(selected);
      }
    }
  }
  function valOfSafe(id) {
    var el = document.getElementById(id);
    return el ? String(el.value || '').trim() : '';
  }
  function clearErr() {
    var box = document.getElementById('prvErr');
    if (box) { box.hidden = true; box.innerHTML = ''; }
    document.querySelectorAll('#fichaPrv .is-bad').forEach(function (el) { el.classList.remove('is-bad'); });
  }
  function jumpables() {
    return Array.prototype.filter.call(document.querySelectorAll('#fichaPrv input, #fichaPrv select, #fichaPrv textarea'), function (el) {
      if (el.disabled || el.type === 'hidden') return false;
      if (el.closest('[hidden]')) return false;
      if (el.closest('.ib-fld') && document.querySelector('.cli-abm.ib-off')) return false;
      var st = window.getComputedStyle(el);
      if (st.display === 'none' || st.visibility === 'hidden') return false;
      return true;
    });
  }
  function nextField(el) {
    var list = jumpables();
    var i = list.indexOf(el);
    if (i < 0) return;
    if (i < list.length - 1) {
      list[i + 1].focus();
      if (list[i + 1].select) try { list[i + 1].select(); } catch (e) {}
      return;
    }
    var g = document.getElementById('btnGrabar');
    if (g && !g.disabled) g.focus();
  }
  function validar() {
    clearErr();
    var req = [
      ['pCod', 'Código'],
      ['pRazon', 'Razón social'],
      ['pPrv', 'Provincia'],
      ['pLoc', 'Localidad']
    ];
    var msgs = [];
    var bad = [];
    function val(id) {
      var el = document.getElementById(id);
      return el ? String(el.value || '').trim() : '';
    }
    function fail(id, msg) {
      msgs.push(msg);
      var el = document.getElementById(id);
      if (el) { el.classList.add('is-bad'); bad.push(el); }
    }
    req.forEach(function (p) {
      if (!val(p[0])) fail(p[0], 'El campo ' + p[1] + ' no puede estar vacío.');
    });
    var cp = val('pCp');
    if (cp && !/^\d{4}$/.test(cp)) fail('pCp', 'El CP, si se carga, debe tener 4 dígitos.');
    var tel = val('pTel');
    if (tel && !/^\d{6,20}$/.test(tel)) fail('pTel', 'El teléfono, si se carga, debe tener al menos 6 dígitos.');
    var tel2 = val('pTel2');
    if (tel2 && !/^\d{6,20}$/.test(tel2)) fail('pTel2', 'El teléfono 2, si se carga, debe tener al menos 6 dígitos.');
    var mail = val('pMail');
    if (mail && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(mail)) fail('pMail', 'El e-mail, si se carga, tiene que estar completo (ej. nombre@correo.com).');
    var ndoc = val('pNdoc').replace(/\D+/g, '');
    if (ndoc && ndoc.length !== 11) fail('pNdoc', 'El CUIT, si se carga, debe tener 11 dígitos.');
    else if (ndoc && !litCuitOk(ndoc)) fail('pNdoc', 'El CUIT no es válido (no cierra el dígito verificador). Revisá que esté bien escrito.');
    var sib = val('pSib');
    var nroib = val('pNroIb');
    if (sib === '1' || sib === '2') {
      if (nroib && !/^\d{5,15}$/.test(nroib)) fail('pNroIb', 'El nro. de IIBB, si se carga, debe tener entre 5 y 15 dígitos.');
    }
    var cbu = val('pCbu');
    if (cbu && !/^\d{22}$/.test(cbu)) fail('pCbu', 'El CBU, si se carga, debe tener 22 dígitos. No puede ir a medias.');
    var box = document.getElementById('prvErr');
    if (msgs.length) {
      box.innerHTML = '<strong>Revisá estos datos</strong><ul>' + msgs.map(function (m) { return '<li>' + esc(m) + '</li>'; }).join('') + '</ul>';
      box.hidden = false;
      var first = bad[0];
      if (first) {
        var fs = first.closest('fieldset');
        if (fs && fs.scrollIntoView) fs.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
        first.focus();
      }
      say('Hay campos incompletos o mal cargados.');
      return false;
    }
    return true;
  }
  function fill(d) {
    clearErr();
    setVal('pCod', d.codigo);
    setVal('pRazon', d.razon);
    setVal('pNom', d.nombre);
    setVal('pDir', d.direccion);
    setVal('pPrv', d.provincia);
    fillLocs('pLoc', d.provincia, d.localidad);
    fillLocs('pJur', d.provincia, d.jurisd);
    setVal('pCp', d.cp);
    setVal('pTel', d.tel);
    setVal('pTel2', d.tel2);
    setVal('pMail', d.email);
    setVal('pIva', d.iva);
    setVal('pNdoc', d.ndoc);
    setVal('pSib', d.sib);
    setVal('pNroIb', d.nroib);
    setVal('pContacto', d.contacto);
    setVal('pNota', d.nota);
    setVal('pCtaB', d.ctab);
    setVal('pCbu', d.cbu);
    setChk('pExDgr', d.exento_dgr);
    setVal('pVtoDgr', d.vto_dgr);
    setChk('pExMun', d.exento_mun);
    setVal('pVtoMun', d.vto_mun);
    setChk('pExGan', d.exento_ganan);
    setVal('pVtoGan', d.vto_ganan);
    document.getElementById(d.dgr ? 'pDgrSi' : 'pDgrNo').checked = true;
    document.getElementById(d.muni ? 'pMunSi' : 'pMunNo').checked = true;
    document.getElementById(d.ganan ? 'pGanSi' : 'pGanNo').checked = true;
    syncIibbPrv();
  }
  function limpiar() {
    clearErr();
    document.querySelectorAll('#fichaPrv input[type="text"], #fichaPrv textarea').forEach(function (el) { el.value = ''; });
    document.querySelectorAll('#fichaPrv input[type="checkbox"], #fichaPrv input[type="radio"]').forEach(function (el) { el.checked = false; });
    document.querySelectorAll('#fichaPrv select').forEach(function (el) { el.selectedIndex = 0; });
    fillLocs('pLoc', '', '');
    fillLocs('pJur', '', '');
    syncIibbPrv();
  }
  function syncIibbPrv() {
    var ivaEl = document.getElementById('pIva');
    var iva = ivaEl ? String(ivaEl.value || '').trim() : '';
    var sib = document.getElementById('pSib');
    var nro = document.getElementById('pNroIb');
    var wrap = document.querySelector('.cli-abm');
    if (iva === '3' && sib) sib.value = '6';
    var aplica = sib && (sib.value === '1' || sib.value === '2');
    if (wrap) wrap.classList.toggle('ib-off', !aplica);
    if (nro && !aplica) nro.value = '';
    if (sib) sib.disabled = (iva === '3');
  }
  var modo = 'idle';
  function setFichaEdit(on) {
    document.querySelectorAll('#fichaPrv input, #fichaPrv select, #fichaPrv textarea').forEach(function (el) {
      el.disabled = !on || (el.id === 'pCod' && modo === 'edicion');
    });
    if (on) syncIibbPrv();
  }
  function setModo(m) {
    modo = m;
    var on = {
      idle:     { g: false, a: true,  mo: false, b: false, c: false, edit: false, lbl: 'Modo: Solo lectura' },
      alta:     { g: true,  a: false, mo: false, b: false, c: true,  edit: true,  lbl: 'Modo: Alta' },
      consulta: { g: false, a: true,  mo: true,  b: true,  c: true,  edit: false, lbl: 'Modo: Consulta' },
      edicion:  { g: true,  a: false, mo: false, b: false, c: true,  edit: true,  lbl: 'Modo: Edición' }
    }[m] || { g: false, a: true, mo: false, b: false, c: false, edit: false, lbl: 'Modo: Solo lectura' };
    document.getElementById('btnGrabar').disabled = !on.g;
    document.getElementById('btnAgregar').disabled = !on.a;
    document.getElementById('btnModificar').disabled = !on.mo;
    document.getElementById('btnBorrar').disabled = !on.b;
    document.getElementById('btnCancelar').disabled = !on.c;
    setFichaEdit(on.edit);
    var extra = valOfSafe('pCod');
    document.getElementById('lblModoPrv').textContent = on.lbl + (((m === 'consulta' || m === 'edicion') && extra) ? (' · ' + extra) : '');
  }
  var q = document.getElementById('qPrv');
  var box = document.getElementById('suggestPrv');
  var t = null;
  function elegir(cod) {
    if (!cod) return;
    q.value = cod;
    box.hidden = true;
    fetch('dashboardLitoral.php?menu=tablas&item=proveedores&ajax=ficha&id=' + encodeURIComponent(cod), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d.ok) { say(d.error || 'No se pudo abrir el proveedor.'); return; }
        fill(d.prv);
        setModo('consulta');
      })
      .catch(function () { say('Error al abrir el proveedor.'); });
  }
  function buscar(term) {
    fetch('dashboardLitoral.php?menu=tablas&item=proveedores&ajax=buscar&q=' + encodeURIComponent(term), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d.ok || !d.items.length) { box.hidden = true; box.innerHTML = ''; return; }
        box.innerHTML = d.items.map(function (it) {
          return '<button type="button" class="suggest-item" data-prv="' + esc(it.codigo) + '">'
            + '<strong>' + esc(it.codigo) + ' · ' + esc(it.nombre) + '</strong>'
            + '<span>' + esc(it.direccion || '') + (it.cuit ? ' · ' + esc(it.cuit) : '') + '</span></button>';
        }).join('');
        box.hidden = false;
      });
  }
  q.addEventListener('input', function () {
    clearTimeout(t);
    var term = (q.value || '').trim();
    if (!term) { box.hidden = true; box.innerHTML = ''; return; }
    t = setTimeout(function () { buscar(term); }, 220);
  });
  q.addEventListener('keydown', function (ev) {
    if (ev.key !== 'Enter') return;
    ev.preventDefault();
    var term = (q.value || '').trim();
    if (!term) { buscar(''); return; }
    var first = box.querySelector('.suggest-item');
    if (first) elegir(first.getAttribute('data-prv'));
    else buscar(term);
  });
  box.addEventListener('click', function (e) {
    var b = e.target.closest('.suggest-item');
    if (b) elegir(b.getAttribute('data-prv'));
  });
  document.addEventListener('click', function (e) {
    if (!e.target.closest('.live-search')) box.hidden = true;
  });
  function collectFicha() {
    var values = {};
    document.querySelectorAll('#fichaPrv input, #fichaPrv select, #fichaPrv textarea').forEach(function (n) {
      if (!n.id) return;
      if (n.type === 'radio') { if (n.checked) values[n.id] = true; }
      else if (n.type === 'checkbox') values[n.id] = !!n.checked;
      else values[n.id] = n.value;
    });
    return values;
  }
  function postGrabar(extra, done) {
    extra = extra || {};
    var btn = document.getElementById('btnGrabar');
    if (btn) btn.disabled = true;
    fetch('dashboardLitoral.php?item=proveedores&ajax=grabar', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ values: collectFicha(), baja: !!extra.baja, alta: modo === 'alta' })
    }).then(function (r) { return r.json(); }).then(function (d) {
      if (!d.ok) { litErr('prvErr', d.error || 'No se pudo grabar.'); if (btn) btn.disabled = false; return; }
      say(d.msg || 'Grabado en la base.');
      if (done) done(d);
    }).catch(function () { say('No se pudo grabar.'); if (btn) btn.disabled = false; });
  }
  document.getElementById('btnGrabar').addEventListener('click', function () {
    if (this.disabled) return;
    if (!validar()) return;
    postGrabar({}, cerrar);
  });
  document.getElementById('btnModificar').addEventListener('click', function () {
    if (this.disabled) return;
    if (!valOfSafe('pCod')) { say('Elegí un proveedor para modificarlo.'); return; }
    setModo('edicion');
    var first = document.getElementById('pRazon');
    if (first) first.focus();
  });
  document.getElementById('btnBorrar').addEventListener('click', function () {
    if (this.disabled) return;
    if (!valOfSafe('pCod')) { say('Elegí un proveedor para inhabilitarlo.'); return; }
    if (!window.confirm('¿Inhabilitar el proveedor ' + valOfSafe('pCod') + '?')) return;
    postGrabar({ baja: true }, cerrar);
  });
  function cerrar() {
    limpiar();
    q.value = '';
    setModo('idle');
    q.focus();
  }
  document.getElementById('btnAgregar').addEventListener('click', function () {
    if (this.disabled) return;
    limpiar();
    q.value = '';
    setModo('alta');
    var c = document.getElementById('pCod');
    if (c) c.focus();
    say('Alta: cargá el proveedor. Solo Grabar y Cancelar quedan activos.');
  });
  document.getElementById('btnCancelar').addEventListener('click', function () {
    if (this.disabled) return;
    limpiar();
    q.value = '';
    setModo('idle');
    q.focus();
  });
  digitsOnly(document.getElementById('pCp'));
  digitsOnly(document.getElementById('pTel'));
  digitsOnly(document.getElementById('pTel2'));
  digitsOnly(document.getElementById('pNdoc'));
  digitsOnly(document.getElementById('pNroIb'));
  digitsOnly(document.getElementById('pCbu'));
  [['pCp', '4 dígitos'], ['pNdoc', '11 dígitos sin guiones'], ['pCbu', '22 dígitos']].forEach(function (p) {
    var el = document.getElementById(p[0]);
    if (el) el.placeholder = p[1];
  });
  document.getElementById('pIva').addEventListener('change', syncIibbPrv);
  document.getElementById('pSib').addEventListener('change', syncIibbPrv);
  document.getElementById('pPrv').addEventListener('change', function () {
    fillLocs('pLoc', this.value, '');
    fillLocs('pJur', this.value, '');
    setVal('pCp', '');
  });
  document.getElementById('pLoc').addEventListener('change', function () {
    var opt = this.options[this.selectedIndex];
    var cp = opt ? (opt.getAttribute('data-cp') || '') : '';
    if (cp) setVal('pCp', String(cp).replace(/\D+/g, ''));
  });
  var ficha = document.getElementById('fichaPrv');
  ficha.addEventListener('keydown', function (ev) {
    if (ev.key !== 'Enter') return;
    var el = ev.target;
    if (!el || el.tagName === 'BUTTON') return;
    if (el.tagName === 'TEXTAREA' && ev.shiftKey) return;
    ev.preventDefault();
    nextField(el);
  });
  ficha.addEventListener('change', function (ev) {
    var el = ev.target;
    if (!el) return;
    if (el.tagName === 'SELECT' && el.value) nextField(el);
  });
  fillLocs('pLoc', '', '');
  fillLocs('pJur', '', '');
  syncIibbPrv();
  setModo('idle');
  q.focus();
})();
</script>
JS;
}
