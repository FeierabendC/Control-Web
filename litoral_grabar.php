<?php
require_once __DIR__ . '/litoral_um2.php';

function litoral_ident($name)
{
    $name = (string)$name;
    if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name)) {
        throw new InvalidArgumentException('Nombre SQL no válido.');
    }
    return '[' . $name . ']';
}

function litoral_body()
{
    $raw = json_decode((string)file_get_contents('php://input'), true);
    return is_array($raw) ? $raw : [];
}

function litoral_sql_exists(PDO $pdo, $table, array $where)
{
    $parts = [];
    $args = [];
    foreach ($where as $col => $val) {
        $parts[] = litoral_ident($col) . ' = ?';
        $args[] = $val;
    }
    $st = $pdo->prepare('SELECT 1 FROM ' . litoral_ident($table) . ' WHERE ' . implode(' AND ', $parts));
    $st->execute($args);
    return (bool)$st->fetchColumn();
}

function litoral_sql_upsert(PDO $pdo, $table, array $pk, array $data)
{
    $exists = litoral_sql_exists($pdo, $table, $pk);
    if ($exists) {
        $sets = [];
        $args = [];
        foreach ($data as $col => $val) {
            if (array_key_exists($col, $pk)) {
                continue;
            }
            $sets[] = litoral_ident($col) . ' = ?';
            $args[] = $val;
        }
        if (!$sets) {
            return true;
        }
        foreach ($pk as $val) {
            $args[] = $val;
        }
        $where = [];
        foreach (array_keys($pk) as $col) {
            $where[] = litoral_ident($col) . ' = ?';
        }
        $sql = 'UPDATE ' . litoral_ident($table) . ' SET ' . implode(', ', $sets) . ' WHERE ' . implode(' AND ', $where);
        $pdo->prepare($sql)->execute($args);
        return true;
    }
    $cols = array_keys($data);
    $ph = implode(', ', array_fill(0, count($cols), '?'));
    $sql = 'INSERT INTO ' . litoral_ident($table) . ' (' . implode(', ', array_map('litoral_ident', $cols)) . ') VALUES (' . $ph . ')';
    $pdo->prepare($sql)->execute(array_values($data));
    return false;
}

function litoral_grabar_ok($msg, array $extra = [])
{
    litoral_json(array_merge(['ok' => true, 'msg' => $msg], $extra));
}

function litoral_grabar_fail($msg)
{
    litoral_json(['ok' => false, 'error' => $msg]);
}

/** Fecha escrita por el usuario (dd/mm/aaaa o aaaa-mm-dd) a Ymd, que SQL Server lee igual con cualquier idioma. Vacía = null. */
function litoral_fecha_in($s, $campo)
{
    $s = trim((string)$s);
    if ($s === '') {
        return null;
    }
    if (preg_match('/^(\d{1,2})[\/.-](\d{1,2})[\/.-](\d{4})$/', $s, $m)) {
        [$d, $mes, $a] = [(int)$m[1], (int)$m[2], (int)$m[3]];
    } elseif (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $s, $m)) {
        [$a, $mes, $d] = [(int)$m[1], (int)$m[2], (int)$m[3]];
    } else {
        litoral_grabar_fail($campo . ': escribí la fecha como dd/mm/aaaa.');
    }
    if (!checkdate($mes, $d, $a) || $a < 1900) {
        litoral_grabar_fail($campo . ': ' . $s . ' no es una fecha válida (dd/mm/aaaa).');
    }
    return sprintf('%04d%02d%02d', $a, $mes, $d);
}

/** Fecha de la base para mostrar en un campo de texto: dd/mm/aaaa. */
function litoral_fecha_out($v)
{
    $s = litoral_sim_val($v);
    return preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $s, $m) ? $m[3] . '/' . $m[2] . '/' . $m[1] : $s;
}

function litoral_alta_libre(PDO $pdo, $table, array $pk, $alta, $txt)
{
    if ($alta && litoral_sql_exists($pdo, $table, $pk)) {
        litoral_grabar_fail('Ya existe ' . $txt . '. Buscalo y usá Modificar.');
    }
}

function litoral_grabar_try(callable $fn)
{
    try {
        $fn();
    } catch (Throwable $e) {
        litoral_grabar_fail(litoral_err_txt($e, 'No se pudo grabar: '));
    }
}

function litoral_overlay_path()
{
    return litoral_data_dir() . DIRECTORY_SEPARATOR . 'litoral_overlay.json';
}

function litoral_overlay_load()
{
    $f = litoral_overlay_path();
    if (!is_file($f)) {
        return [];
    }
    $d = json_decode((string)file_get_contents($f), true);
    return is_array($d) ? $d : [];
}

function litoral_overlay_save(array $d)
{
    $dir = dirname(litoral_overlay_path());
    if (!is_dir($dir)) {
        mkdir($dir, 0777, true);
    }
    file_put_contents(litoral_overlay_path(), json_encode($d, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
}

function litoral_overlay_bag($bag)
{
    $d = litoral_overlay_load();
    return (isset($d[$bag]) && is_array($d[$bag])) ? $d[$bag] : [];
}

function litoral_overlay_put($bag, $key, array $row)
{
    $d = litoral_overlay_load();
    if (!isset($d[$bag]) || !is_array($d[$bag])) {
        $d[$bag] = [];
    }
    $d[$bag][(string)$key] = $row;
    litoral_overlay_save($d);
}

function litoral_overlay_del($bag, $key)
{
    $d = litoral_overlay_load();
    if (isset($d[$bag]) && is_array($d[$bag])) {
        unset($d[$bag][(string)$key]);
        litoral_overlay_save($d);
    }
}

function litoral_overlay_cat_items(array $d, $q)
{
    $bag = litoral_overlay_bag('cat:' . ($d['table'] ?? ''));
    $q = mb_strtolower(trim((string)$q));
    $items = [];
    foreach ($bag as $key => $r) {
        if (!is_array($r)) {
            continue;
        }
        $mapped = litoral_cat_map_row($d, $r);
        $hay = mb_strtolower(($mapped['mCod'] ?? '') . ' ' . ($mapped['mNom'] ?? '') . ' ' . (string)$key);
        if ($q !== '' && mb_strpos($hay, $q) === false) {
            continue;
        }
        $items[] = [
            'codigo' => (string)($mapped['_id'] ?? $key),
            'nombre' => (string)($mapped['mNom'] ?? ''),
            'extra' => '',
        ];
        if (count($items) >= 40) {
            break;
        }
    }
    return $items;
}

function litoral_overlay_cat_row(array $d, $id)
{
    $id = trim((string)$id);
    $bag = litoral_overlay_bag('cat:' . ($d['table'] ?? ''));
    if ($id === '' || !isset($bag[$id]) || !is_array($bag[$id])) {
        return null;
    }
    return litoral_cat_map_row($d, $bag[$id]);
}

function litoral_pv_grabar(array $v)
{
    $cod = trim((string)($v['mCod'] ?? ''));
    $nom = trim((string)($v['mNom'] ?? ''));
    if ($cod === '' || $nom === '') {
        litoral_grabar_fail('Código y nombre son obligatorios.');
    }
    litoral_overlay_put('pv', $cod, ['codigo' => $cod, 'nombre' => $nom]);
    litoral_grabar_ok('Nombre de punto de venta guardado (archivo local; no hay tabla PuntosVenta en la base).');
}

function litoral_arca_grabar(array $v)
{
    $val = str_replace(',', '.', trim((string)($v['mCod'] ?? '')));
    if ($val === '' || !is_numeric($val)) {
        litoral_grabar_fail('Ingresá un importe numérico.');
    }
    litoral_overlay_put('param', 'imp-arca', ['mCod' => $val]);
    litoral_grabar_ok('Importe mínimo ARCA guardado (archivo local; no hay tabla en la base).');
}

const LITORAL_CAT_FLAGS = ['tiv_habili', 'perfil_activo', 'habilitado', 'bco_habili'];

function litoral_cat_grabar(PDO $pdo, array $d, array $vals, $baja = false, $alta = false)
{
    $data = [];
    foreach (litoral_cat_fields($d) as $f) {
        $col = $f['col'] ?? '';
        if ($col === '') {
            continue;
        }
        $id = $f['id'];
        $type = $f['type'] ?? 'text';
        $v = $vals[$id] ?? '';
        if ($type === 'check') {
            $data[$col] = !empty($v) ? 1 : 0;
        } elseif ($v === '' || $v === null) {
            $data[$col] = null;
        } elseif ($type === 'dec') {
            $data[$col] = str_replace(',', '.', (string)$v);
        } else {
            $data[$col] = is_bool($v) ? ($v ? 1 : 0) : (string)$v;
            if (!empty($f['pad']) && preg_match('/^\d+$/', $data[$col])) {
                $data[$col] = str_pad($data[$col], (int)$f['pad'], '0', STR_PAD_LEFT);
            }
        }
    }
    foreach ($d['defaults'] ?? [] as $col => $val) {
        if (!array_key_exists($col, $data)) {
            $data[$col] = $val;
        }
    }
    if ($baja && empty($d['hardDelete'])) {
        $marca = false;
        foreach (LITORAL_CAT_FLAGS as $c) {
            if (array_key_exists($c, $data)) {
                $data[$c] = 0;
                $marca = true;
            }
        }
        if (!$marca && empty($d['optional'])) {
            litoral_grabar_fail('Esta tabla no tiene marca de habilitado: no se puede inhabilitar.');
        }
    }
    $pkCols = $d['pk'] ?? [$d['codeCol']];
    $pk = [];
    foreach ($pkCols as $c) {
        if (in_array($c, $d['pkEmpty'] ?? [], true) && ($data[$c] ?? null) === null) {
            $data[$c] = '';
            $pk[$c] = '';
            continue;
        }
        if (!array_key_exists($c, $data) || $data[$c] === '' || $data[$c] === null) {
            litoral_grabar_fail('Falta la clave para grabar.');
        }
        $pk[$c] = $data[$c];
    }
    if (($d['table'] ?? '') === 'Bancos') {
        if (!preg_match('/^\d{3}$/', (string)$data['bco_codigo'])) {
            litoral_grabar_fail('El código del banco son hasta 3 dígitos.');
        }
        if (trim((string)($data['bco_descrip'] ?? '')) === '') {
            litoral_grabar_fail('Falta el nombre del banco.');
        }
    }
    if ($alta && !$baja && litoral_tab_exists($pdo, $d['table'])) {
        $where = [];
        foreach (array_keys($pk) as $col) {
            $where[] = litoral_ident($col) . ' = ?';
        }
        $st = $pdo->prepare('SELECT COUNT(*) FROM ' . litoral_ident($d['table']) . ' WHERE ' . implode(' AND ', $where));
        $st->execute(array_values($pk));
        if ((int)$st->fetchColumn() > 0) {
            litoral_grabar_fail('Ya existe ' . ($d['art'] ?? 'un') . ' ' . ($d['noun'] ?? 'registro') . ' con ese código.');
        }
    }
    if (!empty($d['optional']) && !litoral_tab_exists($pdo, $d['table'])) {
        $key = implode('|', array_map('strval', array_values($pk)));
        litoral_overlay_put('cat:' . ($d['table'] ?? 'x'), $key, $data);
        litoral_grabar_ok($baja ? 'Inhabilitado (archivo local; esa tabla no está en la base).' : 'Guardado local: esa tabla no está en la base.');
    }
    if ($baja && !empty($d['hardDelete'])) {
        $cod = litoral_tab_str(reset($pk));
        $protect = array_map('strval', $d['protect'] ?? []);
        if (in_array($cod, $protect, true)) {
            litoral_grabar_fail('unidad y litros no se pueden borrar.');
        }
        if (($d['table'] ?? '') === 'UniMed' && litoral_ume_en_uso($pdo, $cod)) {
            litoral_grabar_fail('No se puede borrar: hay artículos que usan esa unidad.');
        }
        $where = [];
        $args = [];
        foreach ($pk as $col => $val) {
            $where[] = litoral_ident($col) . ' = ?';
            $args[] = $val;
        }
        $pdo->prepare('DELETE FROM ' . litoral_ident($d['table']) . ' WHERE ' . implode(' AND ', $where))->execute($args);
        litoral_grabar_ok('Unidad eliminada de la base.');
    }
    $was = litoral_sql_upsert($pdo, $d['table'], $pk, $data);
    litoral_grabar_ok($was ? 'Cambios grabados en la base.' : 'Alta grabada en la base.');
}

function litoral_ume_en_uso(PDO $pdo, $cod)
{
    $cod = litoral_tab_str($cod);
    if ($cod === '') {
        return false;
    }
    try {
        $st = $pdo->prepare('SELECT COUNT(*) FROM Articulos WHERE LTRIM(RTRIM(CAST(UnidadMedida AS varchar(40)))) = ?');
        $st->execute([$cod]);
        if ((int)$st->fetchColumn() > 0) {
            return true;
        }
    } catch (Throwable $e) {
        // si no se puede chequear, no bloquea el borrado
    }
    return litoral_um2_en_uso($pdo, $cod);
}

function litoral_cli_grabar(PDO $pdo, array $v, $baja = false, $alta = false)
{
    $auto = $alta && litoral_par_get($pdo)['cli_aut'];
    $cod = $auto ? '' : trim((string)($v['fCod'] ?? ''));
    if (!$auto && $cod === '') {
        litoral_grabar_fail('El código es obligatorio.');
    }
    if ($alta && !$auto) {
        litoral_par_check_cli_cod($cod);
        $st = $pdo->prepare('SELECT COUNT(*) FROM clientes WHERE cli_cod = ?');
        $st->execute([(int)$cod]);
        if ((int)$st->fetchColumn() > 0) {
            litoral_grabar_fail('Ya existe un cliente con el código ' . $cod . '.');
        }
    }
    $ndoc = preg_replace('/\D+/', '', (string)($v['fNdoc'] ?? ''));
    if (!$baja && $ndoc !== '' && in_array((string)($v['fTdoc'] ?? ''), ['1', '9'], true) && function_exists('litoral_fe_cuit_ok') && !litoral_fe_cuit_ok($ndoc)) {
        litoral_grabar_fail('El CUIT/CUIL no es válido (no cierra el dígito verificador).');
    }
    $sn = static function ($on) {
        return $on ? 'S' : 'N';
    };
    $bit = static function ($on) {
        return $on ? 1 : 0;
    };
    $data = [
        'cli_cod' => $cod,
        'cli_razsoc' => (string)($v['fRazon'] ?? ''),
        'cli_direc' => (string)($v['fDir'] ?? ''),
        'cli_loc' => (string)($v['fLoc'] ?? ''),
        'prv_cod' => (string)($v['fPrv'] ?? ''),
        'cp' => (string)($v['fCp'] ?? ''),
        'cli_tel' => (string)($v['fTel'] ?? ''),
        'email' => (string)($v['fMail'] ?? ''),
        'clisiv_cod' => (string)($v['fIva'] ?? ''),
        'clitdc_Cod' => (string)($v['fTdoc'] ?? ''),
        'cli_cuit' => (string)($v['fNdoc'] ?? ''),
        'clisib_Cod' => (string)($v['fSib'] ?? ''),
        'cli_NroIB' => (string)($v['fNroIb'] ?? ''),
        'rg5003' => $bit(!empty($v['fRg5003'])),
        'contacto' => (string)($v['fContacto'] ?? ''),
        'comenta' => (string)($v['fCome'] ?? ''),
        'ctb_cod' => (string)($v['fCtaB'] ?? ''),
        'ctb_cbu' => (string)($v['fCbu'] ?? ''),
        'credito_max' => (string)($v['fCred'] ?? '0'),
        'condvta' => (string)($v['fCond'] ?? ''),
        'lista' => (string)($v['fLis'] ?? ''),
        'ven_cod' => (string)($v['fVen'] ?? ''),
        'cob_cod' => (string)($v['fCob'] ?? ''),
        'zona' => (string)($v['fZona'] ?? ''),
        'ctacte' => $bit(!empty($v['fCc'])),
        'ctacte_us' => $bit(!empty($v['fCcUs'])),
        'cob_int' => $sn(!empty($v['fInt'])),
        'activo' => $sn(empty($v['fInact']) && !$baja),
        'dgr' => $sn(!empty($v['fDgrSi'])),
        'exento_dgr' => $bit(!empty($v['fExDgr'])),
        'vto_ex_dgr' => litoral_fecha_in($v['fVtoDgr'] ?? '', 'Vto. DGR'),
        'alic_dgr' => '', // campo sin uso: la alícuota sale del régimen PIBB/RG16
        'muni' => $sn(!empty($v['fMunSi'])),
        'exento_mun' => $bit(!empty($v['fExMun'])),
        'vto_ex_mun' => litoral_fecha_in($v['fVtoMun'] ?? '', 'Vto. municipal'),
        'perc_iva' => $sn(!empty($v['fPercIva'])),
    ];
    if ($baja) {
        $data['activo'] = 'N';
    }
    $regs = json_decode((string)($v['fRegs'] ?? ''), true);
    $pdo->beginTransaction();
    try {
        if ($auto) {
            $cod = litoral_par_next_cli($pdo, true);
            $data['cli_cod'] = $cod;
        }
        $was = litoral_sql_upsert($pdo, 'clientes', ['cli_cod' => $cod], $data);
        if (is_array($regs) && function_exists('litoral_cli_regs_grabar')) {
            litoral_cli_regs_grabar($pdo, $cod, $regs);
        }
        $pdo->commit();
    } catch (DomainException $e) {
        $pdo->rollBack();
        litoral_grabar_fail($e->getMessage());
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    litoral_grabar_ok($baja ? 'Cliente inhabilitado en la base.' : ($was ? 'Cliente actualizado en la base.' : 'Cliente ' . $cod . ' dado de alta en la base.'), ['codigo' => $cod]);
}

function litoral_prv_grabar(PDO $pdo, array $v, $baja = false, $alta = false)
{
    $cod = trim((string)($v['pCod'] ?? ''));
    if ($cod === '') {
        litoral_grabar_fail('El código es obligatorio.');
    }
    $bit = static function ($on) {
        return $on ? 1 : 0;
    };
    $data = [
        'pro_Cod' => $cod,
        'pro_RazSoc' => (string)($v['pRazon'] ?? ''),
        'pro_nom' => (string)($v['pNom'] ?? ''),
        'pro_Direc' => (string)($v['pDir'] ?? ''),
        'pro_Loc' => (string)($v['pLoc'] ?? ''),
        'proprv_Codigo' => (string)($v['pPrv'] ?? ''),
        'jurisd' => (string)($v['pJur'] ?? ''),
        'pro_CodPos' => (string)($v['pCp'] ?? ''),
        'pro_Tel' => (string)($v['pTel'] ?? ''),
        'pro_tel2' => (string)($v['pTel2'] ?? ''),
        'pro_EMail' => (string)($v['pMail'] ?? ''),
        'ctb_cod' => (string)($v['pCtaB'] ?? ''),
        'ctb_cbu' => (string)($v['pCbu'] ?? ''),
        'prosiv_Cod' => (string)($v['pIva'] ?? ''),
        'pro_CUIT' => (string)($v['pNdoc'] ?? ''),
        'prosib_Cod' => (string)($v['pSib'] ?? ''),
        'pro_NroIB' => (string)($v['pNroIb'] ?? ''),
        'pro_Contacto' => (string)($v['pContacto'] ?? ''),
        'pro_Nota' => (string)($v['pNota'] ?? ''),
        'dgr' => $bit(!empty($v['pDgrSi'])),
        'ret_dgr' => $bit(!empty($v['pExDgr'])),
        'vto_dgr' => litoral_fecha_in($v['pVtoDgr'] ?? '', 'Vto. DGR'),
        'muni' => $bit(!empty($v['pMunSi'])),
        'ret_mun' => $bit(!empty($v['pExMun'])),
        'vto_muni' => litoral_fecha_in($v['pVtoMun'] ?? '', 'Vto. municipal'),
        'ganancias' => $bit(!empty($v['pGanSi'])),
        'ret_ganan' => $bit(!empty($v['pExGan'])),
        'vto_ganan' => litoral_fecha_in($v['pVtoGan'] ?? '', 'Vto. ganancias'),
    ];
    litoral_alta_libre($pdo, 'proveedor', ['pro_Cod' => $cod], $alta, 'un proveedor con el código ' . $cod);
    $ndoc = preg_replace('/\D+/', '', (string)($v['pNdoc'] ?? ''));
    if (!$baja && $ndoc !== '' && function_exists('litoral_fe_cuit_ok') && !litoral_fe_cuit_ok($ndoc)) {
        litoral_grabar_fail('El CUIT del proveedor no es válido (no cierra el dígito verificador).');
    }
    $was = litoral_sql_upsert($pdo, 'proveedor', ['pro_Cod' => $cod], $data);
    litoral_grabar_ok($baja ? 'Proveedor actualizado en la base.' : ($was ? 'Proveedor actualizado en la base.' : 'Proveedor dado de alta en la base.'));
}

function litoral_mae_grabar(PDO $pdo, array $d, array $v, $baja = false, $alta = false)
{
    $cod = trim((string)($v['mCod'] ?? ''));
    if ($cod === '') {
        litoral_grabar_fail('El código es obligatorio.');
    }
    $loc = (string)($v['mLoc'] ?? '');
    if (($d['locMode'] ?? 'id') === 'name' && $loc !== '') {
        $st = $pdo->prepare('SELECT TOP 1 Nombre FROM Localidad WHERE CAST(Cod AS varchar(20)) = ?');
        $st->execute([$loc]);
        $nom = $st->fetchColumn();
        if ($nom) {
            $loc = (string)$nom;
        }
    }
    $data = [
        $d['codeCol'] => $cod,
        $d['nameCol'] => (string)($v['mNom'] ?? ''),
        $d['dirCol'] => (string)($v['mDir'] ?? ''),
        $d['locCol'] => $loc,
        $d['prvCol'] => (string)($v['mPrv'] ?? ''),
        $d['telCol'] => (string)($v['mTel'] ?? ''),
    ];
    if (!empty($d['hasCp'])) {
        $data[$d['cpCol']] = (string)($v['mCp'] ?? '');
    }
    if (!empty($d['hasFax'])) {
        $data[$d['faxCol']] = (string)($v['mFax'] ?? '');
    }
    if (!empty($d['hasMail'])) {
        $data[$d['mailCol']] = (string)($v['mMail'] ?? '');
    }
    if (!empty($d['hasComi'])) {
        $data[$d['comiCol']] = (string)($v['mComi'] ?? '');
    }
    if (!empty($d['hasResp'])) {
        $data[$d['respCol']] = (string)($v['mResp'] ?? '');
    }
    litoral_alta_libre($pdo, $d['table'], [$d['codeCol'] => $cod], $alta, 'un registro con el código ' . $cod);
    $was = litoral_sql_upsert($pdo, $d['table'], [$d['codeCol'] => $cod], $data);
    litoral_grabar_ok($was ? 'Cambios grabados en la base.' : 'Alta grabada en la base.');
}

function litoral_emp_grabar(PDO $pdo, array $v)
{
    $cod = trim((string)($v['eCod'] ?? ''));
    if ($cod === '') {
        litoral_grabar_fail('El código es obligatorio.');
    }
    $data = [
        'emp_codigo' => $cod,
        'emp_razsoc' => (string)($v['eRazon'] ?? ''),
        'emp_nomres' => (string)($v['eFant'] ?? ''),
        'emp_cuit' => (string)($v['eCuit'] ?? ''),
        'empsiv_Cod' => (string)($v['eIva'] ?? ''),
        'empsib_Cod' => (string)($v['eSib'] ?? ''),
        'emp_NroIB' => (string)($v['eNroIb'] ?? ''),
        'emp_insdnrp' => (string)($v['eMun'] ?? ''),
        'prv_codigo' => (string)($v['ePrv'] ?? ''),
        'emp_locali' => (string)($v['eLoc'] ?? ''),
        'emp_codpos' => (string)($v['eCp'] ?? ''),
        'emp_calle' => (string)($v['eCalle'] ?? ''),
        'emp_numero' => (string)($v['eNro'] ?? ''),
        'emp_piso' => (string)($v['ePiso'] ?? ''),
        'emp_depto' => (string)($v['eDepto'] ?? ''),
        'emp_telefono' => (string)($v['eTel'] ?? ''),
        'emp_fax' => (string)($v['eFax'] ?? ''),
        'emp_email' => (string)($v['eMail'] ?? ''),
        'emp_carres' => (string)($v['eCargo'] ?? ''),
    ];
    $accion = (string)($v['eLogoAccion'] ?? 'keep');
    $forma = litoral_emp_logo_forma_norm($v['eLogoForma'] ?? 'C');
    $logo = null;
    if ($accion === 'set') {
        $logo = litoral_emp_logo_decode((string)($v['eLogoData'] ?? ''));
    }
    litoral_emp_logo_forma_ensure($pdo);
    $pdo->beginTransaction();
    try {
        $was = litoral_sql_upsert($pdo, 'Empresa', ['emp_codigo' => $cod], $data);
        if ($accion === 'set') {
            $st = $pdo->prepare('UPDATE Empresa SET logo = ?, logo_forma = ? WHERE emp_codigo = ?');
            $st->bindParam(1, $logo, PDO::PARAM_LOB, 0, PDO::SQLSRV_ENCODING_BINARY);
            $st->bindValue(2, $forma);
            $st->bindValue(3, $cod);
            $st->execute();
        } elseif ($accion === 'quitar') {
            $pdo->prepare('UPDATE Empresa SET logo = NULL, logo_forma = ? WHERE emp_codigo = ?')->execute([$forma, $cod]);
        } else {
            $pdo->prepare('UPDATE Empresa SET logo_forma = ? WHERE emp_codigo = ?')->execute([$forma, $cod]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        litoral_grabar_fail(litoral_err_txt($e));
    }
    litoral_grabar_ok($was ? 'Empresa actualizada en la base.' : 'Empresa grabada en la base.', [
        'logoUrl' => litoral_emp_logo_url($pdo),
        'logoPropio' => litoral_emp_logo_bytes($pdo) !== null,
        'logoForma' => litoral_emp_logo_forma($pdo),
    ]);
}

/** C círculo (el de ahora), Q cuadrado con puntas redondeadas, H horizontal. */
function litoral_emp_logo_forma_norm($v)
{
    $v = strtoupper(substr(trim((string)$v), 0, 1));
    return in_array($v, ['C', 'Q', 'H'], true) ? $v : 'C';
}

function litoral_emp_logo_forma_ensure(PDO $pdo)
{
    static $ok = [];
    $id = spl_object_id($pdo);
    if (!empty($ok[$id])) {
        return;
    }
    if ($pdo->query("SELECT COL_LENGTH('Empresa', 'logo_forma')")->fetchColumn() === null) {
        $pdo->exec("ALTER TABLE Empresa ADD logo_forma char(1) NOT NULL CONSTRAINT DF_Empresa_logo_forma DEFAULT 'C'");
    }
    $ok[$id] = true;
}

function litoral_emp_logo_forma(PDO $pdo)
{
    litoral_emp_logo_forma_ensure($pdo);
    $v = $pdo->query('SELECT TOP 1 logo_forma FROM Empresa')->fetchColumn();
    return litoral_emp_logo_forma_norm($v);
}

// Logo de la empresa: PNG/JPG en Empresa.logo (mismo campo que usa el Visual).
function litoral_emp_logo_decode($dataUrl)
{
    if (!preg_match('#^data:image/(png|jpeg);base64,([A-Za-z0-9+/=]+)$#', $dataUrl, $m)) {
        litoral_grabar_fail('El logo tiene que ser una imagen PNG o JPG.');
    }
    $bytes = base64_decode($m[2], true);
    if ($bytes === false || strlen($bytes) > 1536000) {
        litoral_grabar_fail('El logo no puede pesar más de 1,5 MB.');
    }
    $info = @getimagesizefromstring($bytes);
    if (!$info || !in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG], true)) {
        litoral_grabar_fail('El archivo del logo no es una imagen válida.');
    }
    return $bytes;
}

function litoral_emp_logo_bytes(PDO $pdo)
{
    static $cache = [];
    $key = spl_object_id($pdo);
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    $st = $pdo->query('SELECT TOP 1 logo FROM Empresa WHERE logo IS NOT NULL');
    $st->bindColumn(1, $data, PDO::PARAM_LOB, 0, PDO::SQLSRV_ENCODING_BINARY);
    $bytes = null;
    if ($st->fetch(PDO::FETCH_BOUND)) {
        $bytes = is_resource($data) ? stream_get_contents($data) : (string)$data;
        if ($bytes === '' || !@getimagesizefromstring($bytes)) {
            $bytes = null;
        }
    }
    $st->closeCursor();
    return $cache[$key] = $bytes;
}

// URL del logo para informes; sin logo cargado se usa el de Litoral.
function litoral_emp_logo_url(PDO $pdo = null)
{
    $bytes = $pdo ? litoral_emp_logo_bytes($pdo) : null;
    if ($bytes === null) {
        return 'litoral-logo.png?v=7';
    }
    return 'dashboardLitoral.php?item=empresa&ajax=logo&v=' . substr(md5($bytes), 0, 10);
}

function litoral_emp_logo_send(PDO $pdo)
{
    $bytes = litoral_emp_logo_bytes($pdo);
    if ($bytes === null) {
        header('Location: litoral-logo.png?v=7');
        exit;
    }
    $info = getimagesizefromstring($bytes);
    header('Content-Type: ' . ($info['mime'] ?? 'image/png'));
    header('Content-Length: ' . strlen($bytes));
    header('Cache-Control: private, max-age=86400');
    echo $bytes;
    exit;
}

/** Comodín: en la venta se editan descripción y precio, y no mueve stock. */
function litoral_art_comodin_ensure(PDO $pdo)
{
    static $ok = [];
    $id = spl_object_id($pdo);
    if (!empty($ok[$id])) {
        return;
    }
    $pdo->exec("IF COL_LENGTH('articulos', 'Comodin') IS NULL
        ALTER TABLE articulos ADD Comodin char(1) NOT NULL CONSTRAINT DF_articulos_Comodin DEFAULT 'N'");
    $ok[$id] = true;
}

function litoral_art_grabar(PDO $pdo, array $v, $baja = false, $alta = false)
{
    $par = litoral_par_get($pdo);
    litoral_art_comodin_ensure($pdo);
    $comodin = !empty($v['aComodin']);
    // Código automático: lo asigna el servidor al grabar, salvo en un comodín (el código lo escribe el usuario).
    $auto = $alta && $par['art_aut'] && !$comodin;
    $cod = $auto ? '' : trim((string)($v['aCod'] ?? ''));
    if (!$auto && $cod === '') {
        litoral_grabar_fail('El código es obligatorio.');
    }
    if ($alta && !$auto) {
        litoral_par_check_art_cod($pdo, $cod);
        $st = $pdo->prepare('SELECT COUNT(*) FROM articulos WHERE LTRIM(RTRIM(CAST(Codigo AS varchar(40)))) = ?');
        $st->execute([$cod]);
        if ((int)$st->fetchColumn() > 0) {
            litoral_grabar_fail('Ya existe un artículo con el código ' . $cod . '.');
        }
    }
    $sn = static function ($on) {
        return $on ? 'S' : 'N';
    };
    if ($comodin && (!empty($v['aKit']) || ($v['aTipo'] ?? '') === 'Servicio')) {
        litoral_grabar_fail('Un comodín no puede ser kit ni servicio.');
    }
    $data = [
        'Codigo' => $cod,
        'CodigoB' => (string)($v['aBar'] ?? ''),
        'Descripcion' => (string)($v['aNom'] ?? ''),
        'UnidadMedida' => (string)($v['aUm'] ?? ''),
        'UxB' => ($v['aUxb'] ?? '') === '' ? '0' : (string)$v['aUxb'],
        'Coef' => '0',
        'TaIva' => (string)($v['aIva'] ?? ''),
        'CodP' => (string)($v['aPrv'] ?? ''),
        'Costo' => ($v['aCosto'] ?? '') === '' ? '0' : (string)$v['aCosto'],
        'PLi1' => ($v['aMargen'] ?? '') === '' ? '0' : (string)$v['aMargen'],
        'SMin' => !empty($v['aNoStock']) || ($v['aSmin'] ?? '') === '' ? '0' : (string)$v['aSmin'],
        'nota' => (string)($v['aNotas'] ?? ''),
        'Kit' => $sn(!empty($v['aKit'])),
        'PDolar' => $sn(!empty($v['aDolar'])),
        'ContStock' => $sn(empty($v['aNoStock']) && !$comodin),
        'Comodin' => $sn($comodin),
        'Activo' => $sn(empty($v['aBaja']) && !$baja),
    ];
    if ($comodin) {
        $data['Kit'] = 'N';
        $data['SMin'] = '0';
    }
    if (array_key_exists('aNoGrav', $v)) {
        $ngCod = empty($v['aNoGrav']) ? 0 : (int)($v['aNoGravCod'] ?? 0);
        if (!empty($v['aNoGrav']) && !isset(litoral_nograv_lista($pdo, true)[$ngCod])) {
            litoral_grabar_fail('Tildaste No gravado: elegí el concepto de la lista (o destildalo si no tiene).');
        }
        litoral_nograv_ensure($pdo);
        $data['noGrav_Cod'] = $ngCod > 0 ? $ngCod : null;
    }
    if ($baja) {
        $data['Activo'] = 'N';
    }
    $serieYa = !$alta && function_exists('litoral_serie_usa') && litoral_serie_usa($pdo, $cod);
    $serieOn = $baja || !array_key_exists('aSerie', $v) ? $serieYa : !empty($v['aSerie']);
    if ($serieOn && ($data['Kit'] === 'S' || $data['ContStock'] === 'N' || ($v['aTipo'] ?? '') === 'Servicio')) {
        litoral_grabar_fail('Con número de serie el artículo tiene que controlar stock y no puede ser kit ni servicio.');
    }
    $seriePorSuc = [];
    if ($serieOn && !$serieYa && !$alta) {
        $p = litoral_serie_apto($pdo, $cod);
        if ($p !== '') {
            litoral_grabar_fail('No se puede activar el número de serie: ' . $p);
        }
        $seriePorSuc = (array)($v['aSeriePorSuc'] ?? []);
        try {
            foreach (litoral_serie_stock_sucs($pdo, $cod) as $suc => $q) {
                $n = count(litoral_serie_parse($seriePorSuc[$suc] ?? []));
                if ($q < -0.000001 || abs($q - round($q)) > 0.000001 || $n !== (int)round($q)) {
                    litoral_grabar_fail('Sucursal ' . $suc . ': hay ' . litoral_num_corto($q) . ' en stock y se cargaron ' . $n
                        . ' serie(s). Tienen que estar todas las unidades (stock entero y no negativo).');
                }
            }
        } catch (DomainException $e) {
            litoral_grabar_fail($e->getMessage());
        }
    }
    if (!$serieOn && $serieYa) {
        foreach (litoral_serie_stock_sucs($pdo, $cod) as $suc => $q) {
            if (abs($q) > 0.000001) {
                litoral_grabar_fail('Para dejar de usar número de serie el stock tiene que estar en 0 en todas las sucursales (sucursal ' . $suc . ': ' . litoral_num_corto($q) . ').');
            }
        }
    }
    // Sin 2 unidades en Parámetros generales los campos no se ven: no se pisa lo que ya tenga el artículo.
    $um2Graba = $par['art_2_um'] && !$baja;
    $um2 = null;
    $um2Eq = 0.0;
    if ($um2Graba && !empty($v['aUm2On'])) {
        $um2 = trim((string)($v['aUm2'] ?? ''));
        $um2Eq = (float)str_replace(',', '.', trim((string)($v['aEq'] ?? '')));
        $aj = str_replace(',', '.', trim((string)($v['aCoef'] ?? '')));
        if ($um2 === '') {
            litoral_grabar_fail('Elegí la 2da unidad de medida.');
        }
        if ($um2 === trim((string)($v['aUm'] ?? ''))) {
            litoral_grabar_fail('La 2da unidad tiene que ser distinta de la primera.');
        }
        if (!($um2Eq > 0) || $um2Eq > 1000000) {
            litoral_grabar_fail('La equivalencia de la 2da unidad tiene que ser un número mayor a cero (1 unidad 2 = cuántas unidades 1).');
        }
        if ($aj !== '' && (!is_numeric($aj) || (float)$aj <= -100 || (float)$aj > 1000)) {
            litoral_grabar_fail('El ajuste de precio de la 2da unidad va de -99,99 a 1000 %.');
        }
        if ($serieOn || $data['Kit'] === 'S') {
            litoral_grabar_fail('Un artículo con número de serie o un kit no puede tener 2da unidad de medida.');
        }
        $data['Coef'] = $aj === '' ? '0' : (string)(float)$aj;
    } elseif (!$um2Graba) {
        unset($data['Coef']);
    }
    $leaf = '';
    for ($i = 4; $i >= 1; $i--) {
        $id = trim((string)($v['aCl' . $i] ?? ''));
        if ($id !== '') {
            $leaf = $id;
            break;
        }
    }
    if ($auto) {
        $pdo->beginTransaction();
        try {
            $cod = litoral_par_next_art($pdo, $v['aCl1'] ?? '', true);
            $data['Codigo'] = $cod;
            $was = litoral_sql_upsert($pdo, 'articulos', ['Codigo' => $cod], $data);
            $pdo->commit();
        } catch (DomainException $e) {
            $pdo->rollBack();
            litoral_grabar_fail($e->getMessage());
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    } else {
        $was = litoral_sql_upsert($pdo, 'articulos', ['Codigo' => $cod], $data);
    }
    litoral_clasif_art_set($cod, $leaf);
    if ($um2Graba) {
        litoral_um2_set($pdo, $cod, $um2, $um2Eq);
    }
    $kitNuevo = false;
    if (!empty($v['aKit'])) {
        litoral_kit_ensure($pdo);
        if (!litoral_sql_exists($pdo, 'kit_cab', ['kit_cod' => $cod])) {
            litoral_sql_upsert($pdo, 'kit_cab', ['kit_cod' => $cod], [
                'kit_cod' => $cod,
                'kit_des' => (string)($v['aNom'] ?? ''),
                'kit_activo' => 0,
                'kit_descuento' => 0,
            ]);
            $kitNuevo = true;
        }
    }
    $msg = $baja ? 'Artículo inhabilitado en la base.' : ($was ? 'Artículo actualizado en la base.' : 'Artículo ' . $cod . ' dado de alta en la base.');
    if ($kitNuevo) {
        $msg .= ' El kit queda inactivo: armá la composición en Kits y habilitalo.';
    }
    if ($serieOn !== $serieYa) {
        try {
            $msg .= ' ' . ($serieOn ? litoral_serie_activar($pdo, $cod, $seriePorSuc) : litoral_serie_desactivar($pdo, $cod));
        } catch (DomainException $e) {
            $msg .= ' Pero el número de serie no se cambió: ' . $e->getMessage();
        }
    }
    litoral_grabar_ok($msg, ['codigo' => $cod]);
}

function litoral_kit_ensure(PDO $pdo)
{
    static $ok = false;
    if ($ok) {
        return;
    }
    if (!litoral_tab_exists($pdo, 'kit_cab')) {
        $pdo->exec("CREATE TABLE kit_cab (
            kit_cod nvarchar(40) NOT NULL PRIMARY KEY,
            kit_des nvarchar(80) NULL,
            kit_activo bit NOT NULL CONSTRAINT DF_kit_cab_activo DEFAULT 1,
            kit_descuento decimal(18,4) NOT NULL CONSTRAINT DF_kit_cab_dto DEFAULT 0
        )");
    }
    if (!litoral_tab_exists($pdo, 'kit_det')) {
        $pdo->exec("CREATE TABLE kit_det (
            kit_cod nvarchar(40) NOT NULL,
            art_cod nvarchar(40) NOT NULL,
            art_des nvarchar(80) NULL,
            cant decimal(18,4) NOT NULL CONSTRAINT DF_kit_det_cant DEFAULT 0,
            precio decimal(18,4) NOT NULL CONSTRAINT DF_kit_det_precio DEFAULT 0,
            CONSTRAINT PK_kit_det PRIMARY KEY (kit_cod, art_cod)
        )");
    }
    $ok = true;
}

function litoral_stock_ensure(PDO $pdo)
{
    static $ok = false;
    if ($ok) {
        return;
    }
    if (!litoral_tab_exists($pdo, 'stock_art')) {
        $pdo->exec("CREATE TABLE stock_art (
            suc_cod int NOT NULL,
            art_cod nvarchar(40) NOT NULL,
            stock_min float NOT NULL CONSTRAINT DF_stock_art_min DEFAULT 0,
            stock_comp float NOT NULL CONSTRAINT DF_stock_art_comp DEFAULT 0,
            stock_actual float NOT NULL CONSTRAINT DF_stock_art_act DEFAULT 0,
            fecha_mod datetime NULL,
            usuario varchar(30) NULL,
            CONSTRAINT PK_stock_art PRIMARY KEY (suc_cod, art_cod)
        )");
    }
    $ok = true;
}

function litoral_stock_get(PDO $pdo, $cod, $suc = 1, $lock = false)
{
    $st = $pdo->prepare('SELECT stock_actual, stock_comp FROM stock_art' . ($lock ? ' WITH (UPDLOCK, HOLDLOCK)' : '')
        . ' WHERE suc_cod = ? AND art_cod = ?');
    $st->execute([(int)$suc, (string)$cod]);
    $r = $st->fetch();
    if (!$r) {
        return null;
    }
    return ['actual' => (float)$r['stock_actual'], 'comp' => (float)$r['stock_comp']];
}

function litoral_stock_row(PDO $pdo, $cod, $suc = 1)
{
    $pdo->prepare('IF NOT EXISTS (SELECT 1 FROM stock_art WHERE suc_cod = ? AND art_cod = ?)
        INSERT INTO stock_art (suc_cod, art_cod, stock_min, stock_comp, stock_actual, fecha_mod, usuario)
        VALUES (?, ?, 0, 0, 0, GETDATE(), ?)')
        ->execute([(int)$suc, (string)$cod, (int)$suc, (string)$cod, litoral_usuario()]);
}

function litoral_num_corto($v)
{
    $s = number_format((float)$v, 4, '.', '');
    $s = rtrim(rtrim($s, '0'), '.');
    return $s === '-0' ? '0' : $s;
}

function litoral_usuario()
{
    return substr((string)($_SESSION['coscal_user'] ?? ''), 0, 30);
}

function litoral_kit_art(PDO $pdo, $cod)
{
    $cod = litoral_tab_str($cod);
    if ($cod === '') {
        return null;
    }
    litoral_stock_ensure($pdo);
    $st = $pdo->prepare('SELECT TOP 1 Codigo AS raw,
            LTRIM(RTRIM(CAST(Codigo AS varchar(40)))) AS codigo,
            RTRIM(ISNULL(Descripcion,\'\')) AS nombre,
            Costo, Kit, Activo, ContStock,
            (SELECT TOP 1 s.stock_actual FROM stock_art s WHERE s.suc_cod = 1 AND s.art_cod = LTRIM(RTRIM(CAST(Codigo AS varchar(40))))) AS stock_actual,
            CASE WHEN EXISTS (SELECT 1 FROM kit_cab k WHERE LTRIM(RTRIM(k.kit_cod)) = LTRIM(RTRIM(CAST(Codigo AS varchar(40))))) THEN 1 ELSE 0 END AS en_kit_cab
        FROM Articulos WHERE LTRIM(RTRIM(CAST(Codigo AS varchar(40)))) = ?');
    $st->execute([$cod]);
    $r = $st->fetch();
    if (!$r) {
        return null;
    }
    return [
        'raw' => $r['raw'],
        'codigo' => litoral_tab_str($r['codigo'] ?? ''),
        'nombre' => litoral_tab_str($r['nombre'] ?? ''),
        'costo' => litoral_tab_dec($r['Costo'] ?? '', 2),
        'kit' => litoral_art_sn($r['Kit'] ?? '') || !empty($r['en_kit_cab']),
        'baja' => !litoral_art_sn($r['Activo'] ?? 'S'),
        'nostock' => strtoupper(trim((string)($r['ContStock'] ?? 'S'))) === 'N',
        'stock' => litoral_num_corto($r['stock_actual'] ?? 0),
    ];
}

function litoral_kit_grabar(PDO $pdo, array $v, $baja = false, $alta = false)
{
    $cod = litoral_tab_str($v['kCod'] ?? '');
    if ($cod === '') {
        litoral_grabar_fail('El código del kit es obligatorio.');
    }
    if ($alta && litoral_tab_exists($pdo, 'kit_det') && litoral_sql_exists($pdo, 'kit_det', ['kit_cod' => $cod])) {
        litoral_grabar_fail('El kit ' . $cod . ' ya tiene composición. Buscalo y usá Modificar.');
    }
    $art = litoral_kit_art($pdo, $cod);
    if (!$art) {
        litoral_grabar_fail('Ese código no existe en artículos. Dalo de alta y marcá KIT.');
    }
    $dets = is_array($v['dets'] ?? null) ? $v['dets'] : [];
    $inact = !empty($v['kInact']) || $baja;
    if (!$inact && !$dets) {
        litoral_grabar_fail('Agregá al menos un artículo a la composición.');
    }
    $clean = [];
    foreach ($dets as $row) {
        if (!is_array($row)) {
            continue;
        }
        $ac = litoral_tab_str($row['codigo'] ?? '');
        $cant = str_replace(',', '.', (string)($row['cant'] ?? '0'));
        if ($ac === '') {
            continue;
        }
        if (!is_numeric($cant) || (float)$cant <= 0) {
            litoral_grabar_fail('La cantidad del componente ' . $ac . ' tiene que ser mayor a cero.');
        }
        if ($ac === $cod) {
            litoral_grabar_fail('El kit no puede incluirse a sí mismo.');
        }
        $comp = litoral_kit_art($pdo, $ac);
        if (!$comp) {
            litoral_grabar_fail('El componente ' . $ac . ' no existe.');
        }
        if ($comp['kit']) {
            litoral_grabar_fail('El componente ' . $ac . ' es un kit. Un kit no puede llevar otro kit adentro.');
        }
        if (abs((float)$cant - round((float)$cant)) > 0.000001 && function_exists('litoral_serie_usa') && litoral_serie_usa($pdo, $ac)) {
            litoral_grabar_fail('El componente ' . $ac . ' usa número de serie: su cantidad en el kit tiene que ser entera.');
        }
        $precio = str_replace(',', '.', (string)($row['precio'] ?? $comp['costo']));
        if ($precio === '' || !is_numeric($precio)) {
            $precio = $comp['costo'] !== '' ? $comp['costo'] : '0';
        }
        if (isset($clean[$ac])) {
            $clean[$ac]['cant'] = (string)((float)$clean[$ac]['cant'] + (float)$cant);
            continue;
        }
        $clean[$ac] = [
            'codigo' => $ac,
            'nombre' => $comp['nombre'],
            'cant' => (string)(float)$cant,
            'precio' => (string)(float)$precio,
        ];
    }
    if (!$inact && !$clean) {
        litoral_grabar_fail('Agregá al menos un artículo a la composición.');
    }
    $dto = str_replace(',', '.', (string)($v['kDto'] ?? '0'));
    if ($dto === '' || !is_numeric($dto)) {
        $dto = '0';
    }
    $tipo = ((string)($v['kDtoTipo'] ?? '%') === '$') ? '$' : '%';
    if ((float)$dto < 0 || ($tipo === '%' && (float)$dto > 100)) {
        litoral_grabar_fail('El descuento del kit va de 0 a 100 %.');
    }
    $costo = 0.0;
    foreach ($clean as $row) {
        $costo += (float)$row['cant'] * (float)$row['precio'];
    }
    if ((float)$dto > 0) {
        if ($tipo === '$') {
            $costo -= (float)$dto;
        } else {
            $costo -= $costo * ((float)$dto / 100);
        }
    }
    if ($costo < 0) {
        $costo = 0;
    }
    $des = litoral_tab_str($v['kNom'] ?? '');
    if ($des === '') {
        $des = $art['nombre'];
    }
    $cantRaw = trim(str_replace(',', '.', (string)($v['kCant'] ?? '')));
    if ($inact) {
        $cantNueva = 0;
    } elseif ($cantRaw === '' || !ctype_digit($cantRaw)) {
        litoral_grabar_fail('Ingresá cuántos kits hay armados (entero, 0 si todavía no armaste).');
    } else {
        $cantNueva = (int)$cantRaw;
    }
    litoral_kit_ensure($pdo);
    litoral_stock_ensure($pdo);
    $suc = 1;
    $pdo->beginTransaction();
    try {
        $kitStock = litoral_stock_get($pdo, $cod, $suc, true);
        $cantAnterior = $kitStock ? (int)round($kitStock['actual']) : 0;
        $old = [];
        $st = $pdo->prepare('SELECT LTRIM(RTRIM(art_cod)) AS art_cod, cant FROM kit_det WHERE LTRIM(RTRIM(kit_cod)) = ?');
        $st->execute([$cod]);
        foreach ($st->fetchAll() as $r) {
            $old[litoral_tab_str($r['art_cod'])] = (float)$r['cant'];
        }
        $impacto = [];
        foreach (array_unique(array_merge(array_keys($old), array_keys($clean))) as $ac) {
            $nuevo = isset($clean[$ac]) ? (float)$clean[$ac]['cant'] : 0.0;
            $mov = $nuevo * $cantNueva - ($old[$ac] ?? 0.0) * $cantAnterior;
            if (abs($mov) > 0.00001) {
                $impacto[$ac] = $mov;
            }
        }
        $faltan = [];
        foreach ($impacto as $ac => $mov) {
            if ($mov <= 0) {
                continue;
            }
            $comp = litoral_kit_art($pdo, $ac);
            $s = litoral_stock_get($pdo, $ac, $suc, true);
            $disp = $s ? $s['actual'] : 0.0;
            if ($disp + 0.00001 < $mov) {
                $faltan[] = $ac . ' (' . ($comp['nombre'] ?? '') . '): hay ' . litoral_num_corto($disp)
                    . ', hacen falta ' . litoral_num_corto($mov);
            }
        }
        if ($faltan) {
            throw new DomainException('No hay stock suficiente para armar ' . $cantNueva . ' kit(s): ' . implode(' · ', $faltan));
        }
        $usu = litoral_usuario();
        $upd = $pdo->prepare('UPDATE stock_art SET stock_comp = stock_comp + ?, stock_actual = stock_actual - ?, fecha_mod = GETDATE(), usuario = ?
            WHERE suc_cod = ? AND art_cod = ?');
        foreach ($impacto as $ac => $mov) {
            litoral_stock_row($pdo, $ac, $suc);
            $upd->execute([$mov, $mov, $usu, $suc, $ac]);
        }
        litoral_stock_row($pdo, $cod, $suc);
        $pdo->prepare('UPDATE stock_art SET stock_actual = ?, fecha_mod = GETDATE(), usuario = ? WHERE suc_cod = ? AND art_cod = ?')
            ->execute([$cantNueva, $usu, $suc, $cod]);
        // Movimientos de stock: armar saca los componentes del disponible y entra el kit; desarmar, al revés.
        $movKit = $impacto;
        foreach ($movKit as $ac => $mv) {
            $movKit[$ac] = -$mv;
        }
        if ($cantNueva !== $cantAnterior) {
            $movKit[$cod] = $cantNueva - $cantAnterior;
        }
        $insMov = $pdo->prepare("INSERT INTO mov_stock (suc_cod, art_cod, fecha, tal_Cod, tal_nro, nombre, pro_cod, ingresos, egresos, umed, usuario, id_ingreso, id_egreso, cli_cod, ven_cod)
            VALUES (?, ?, CAST(GETDATE() AS date), 'KIT', ?, ?, ISNULL((SELECT TOP 1 CodP FROM Articulos WHERE LTRIM(RTRIM(CAST(Codigo AS varchar(40)))) = ?), 0), ?, ?, ?, ?, 0, 0, 0, 0)");
        foreach ($movKit as $ac => $mv) {
            $insMov->execute([$suc, $ac, mb_substr($cod, 0, 14), mb_substr(($cantNueva > $cantAnterior ? 'Armado de kit ' : ($cantNueva < $cantAnterior ? 'Desarmado de kit ' : 'Cambio de composición del kit ')) . $cod, 0, 50), $ac,
                max(0, $mv), max(0, -$mv), litoral_stm_umed($pdo, $ac), $usu]);
        }
        litoral_sql_upsert($pdo, 'kit_cab', ['kit_cod' => $cod], [
            'kit_cod' => $cod,
            'kit_des' => $des,
            'kit_activo' => $inact ? 0 : 1,
            'kit_descuento' => $dto,
        ]);
        $pdo->prepare('DELETE FROM kit_det WHERE kit_cod = ?')->execute([$cod]);
        $ins = $pdo->prepare('INSERT INTO kit_det (kit_cod, art_cod, art_des, cant, precio) VALUES (?,?,?,?,?)');
        foreach ($clean as $row) {
            $ins->execute([$cod, $row['codigo'], $row['nombre'], $row['cant'], $row['precio']]);
        }
        litoral_sql_upsert($pdo, 'Articulos', ['Codigo' => $art['raw']], [
            'Codigo' => $art['raw'],
            'Kit' => 'S',
            'Costo' => number_format($costo, 2, '.', ''),
            'Activo' => $inact ? 'N' : 'S',
        ]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($e instanceof DomainException) {
            litoral_grabar_fail($e->getMessage());
        }
        throw $e;
    }
    litoral_overlay_put('kit_meta', $cod, ['dto_tipo' => $tipo]);
    litoral_grabar_ok($inact
        ? 'Kit inhabilitado en la base. Se liberó el stock comprometido de los componentes.'
        : ($cantNueva > 0
            ? 'Kit grabado en la base: ' . $cantNueva . ' armado(s), componentes comprometidos.'
            : 'Kit grabado en la base sin armados: no se comprometió stock.'));
}

function litoral_tarj_grabar(PDO $pdo, array $v, $alta = false)
{
    $cod = trim((string)($v['mCod'] ?? ''));
    if ($cod === '') {
        litoral_grabar_fail('El código es obligatorio.');
    }
    litoral_alta_libre($pdo, 'ttarjetas', ['tar_cod' => $cod], $alta, 'una tarjeta con el código ' . $cod);
    $data = [
        'tar_cod' => $cod,
        'tar_desc' => (string)($v['mNom'] ?? ''),
        'especial' => !empty($v['mEsp']) ? 1 : 0,
    ];
    $planes = [];
    foreach ((array)($v['planes'] ?? []) as $i => $p) {
        $cuotas = trim((string)($p['cuotas'] ?? ''));
        if ($cuotas === '') {
            continue;
        }
        $nums = [$cuotas, (string)($p['interes'] ?? '0'), (string)($p['lim_porc'] ?? '0'), (string)($p['lim_mon'] ?? '0')];
        foreach ($nums as $k => $x) {
            $x = str_replace(',', '.', trim($x));
            $nums[$k] = $x === '' ? '0' : $x;
            if (!is_numeric($nums[$k]) || (float)$nums[$k] < 0) {
                litoral_grabar_fail('Plan ' . ($i + 1) . ': cuotas, interés y límites tienen que ser números no negativos.');
            }
        }
        if ((int)$nums[0] < 1) {
            litoral_grabar_fail('Plan ' . ($i + 1) . ': las cuotas van de 1 en adelante.');
        }
        $planes[] = $nums;
    }
    $pdo->beginTransaction();
    try {
        litoral_sql_upsert($pdo, 'ttarjetas', ['tar_cod' => $cod], $data);
        if (litoral_tab_exists($pdo, 'tarj_planes')) {
            $pdo->prepare('DELETE FROM tarj_planes WHERE ' . litoral_tab_cast('tar_cod') . ' = ?')->execute([$cod]);
            $ins = $pdo->prepare('INSERT INTO tarj_planes (tar_cod, cuotas, interes, limite_dto_porc, limite_dto_mon) VALUES (?,?,?,?,?)');
            foreach ($planes as $p) {
                $ins->execute(array_merge([$cod], $p));
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    litoral_grabar_ok('Tarjeta grabada en la base.');
}

function litoral_tal_grabar(PDO $pdo, array $v, $alta = false)
{
    $suc = trim((string)($v['mSuc'] ?? ''));
    $cod = trim((string)($v['mCod'] ?? ''));
    if ($suc === '' || $cod === '') {
        litoral_grabar_fail('Sucursal y código son obligatorios.');
    }
    litoral_alta_libre($pdo, 'Talonarios', ['suc_cod' => $suc, 'tal_Cod' => $cod], $alta, 'el talonario ' . $cod . ' en la sucursal ' . $suc);
    $data = [
        'suc_cod' => $suc,
        'tal_Cod' => $cod,
        'tal_Desc' => (string)($v['mNom'] ?? ''),
        'tal_Letra' => (string)($v['mLet'] ?? ''),
        'tal_PVta' => (string)($v['mPv'] ?? ''),
        'tal_DesdeNro' => (string)($v['mDes'] ?? ''),
        'tal_HastaNro' => (string)($v['mHas'] ?? ''),
        'tal_ActualNro' => (string)($v['mAct'] ?? ''),
        'tal_DatosEmpresa' => !empty($v['mEmp']) ? 1 : 0,
        'tal_Fiscal' => !empty($v['mFis']) ? 1 : 0,
        'tal_caja' => (string)($v['mCaj'] ?? ''),
        'tal_abrev' => (string)($v['mAbr'] ?? ''),
        'cod_tipo_afip' => (string)($v['mAfi'] ?? ''),
    ];
    litoral_sql_upsert($pdo, 'Talonarios', ['suc_cod' => $suc, 'tal_Cod' => $cod], $data);
    litoral_grabar_ok('Talonario grabado en la base.');
}

function litoral_usu_grabar(PDO $pdo, array $v, $alta = false)
{
    $cod = trim((string)($v['mCod'] ?? ''));
    if ($cod === '') {
        litoral_grabar_fail('El código es obligatorio.');
    }
    litoral_alta_libre($pdo, 'UsuCab', ['usu_Id' => $cod], $alta, 'un usuario con el código ' . $cod);
    $data = [
        'usu_Id' => $cod,
        'usu_nombre' => (string)($v['mNom'] ?? ''),
        'ven_cod' => (string)($v['mVen'] ?? ''),
        'usu_monto_tope' => ($v['mTope'] ?? '') === '' ? '0' : (string)$v['mTope'],
        'ver_pendientes' => !empty($v['mPend']) ? 1 : 0,
        'perfil_id' => (string)($v['mPerf'] ?? ''),
    ];
    $clave = (string)($v['mClave'] ?? '');
    $exists = litoral_sql_exists($pdo, 'UsuCab', ['usu_Id' => $cod]);
    if ($clave !== '') {
        $data['usu_clave'] = $clave;
    } elseif (!$exists) {
        litoral_grabar_fail('La clave es obligatoria en el alta.');
    }
    $nom = trim($data['usu_nombre']);
    if ($nom === '') {
        litoral_grabar_fail('Falta el nombre de usuario.');
    }
    $dup = $pdo->prepare('SELECT COUNT(*) FROM UsuCab WHERE RTRIM(usu_nombre) = ? AND usu_Id <> ?');
    $dup->execute([$nom, $cod]);
    if ((int)$dup->fetchColumn() > 0) {
        litoral_grabar_fail('Ya existe otro usuario llamado ' . $nom . '.');
    }
    if ((string)$data['perfil_id'] === '') {
        litoral_grabar_fail('Elegí el perfil del usuario.');
    }
    $data['usu_nombre'] = $nom;
    if (!$exists) {
        $data['usu_nivel'] = 0;
    }
    $ident = !$exists && (int)$pdo->query("SELECT COLUMNPROPERTY(OBJECT_ID('UsuCab'), 'usu_Id', 'IsIdentity')")->fetchColumn() === 1;
    if ($ident) {
        $pdo->exec('SET IDENTITY_INSERT UsuCab ON');
    }
    try {
        litoral_sql_upsert($pdo, 'UsuCab', ['usu_Id' => $cod], $data);
    } finally {
        if ($ident) {
            $pdo->exec('SET IDENTITY_INSERT UsuCab OFF');
        }
    }
    litoral_overlay_put('usu_pv', $cod, [
        'todos' => !empty($v['mTodos']),
        'pvs' => array_values((array)($v['mPvs'] ?? [])),
        'emp' => (string)($v['mEmp'] ?? ''),
        'perfil' => (string)($v['mPerf'] ?? ''),
    ]);
    litoral_grabar_ok('Usuario grabado en la base.');
}

function litoral_dolar_grabar(PDO $pdo, array $v)
{
    $val = str_replace(',', '.', trim((string)($v['mCod'] ?? '')));
    if ($val === '' || !is_numeric($val)) {
        litoral_grabar_fail('Ingresá una cotización numérica.');
    }
    $pdo->prepare('INSERT INTO cotizacion (dol_cot, fecha) VALUES (?, GETDATE())')->execute([$val]);
    litoral_grabar_ok('Cotización grabada en la base.');
}

function litoral_tasas_grabar(PDO $pdo, array $v)
{
    $emp = trim((string)($v['mCod'] ?? '0001'));
    $data = [
        'empr' => $emp,
        'tasa_int' => str_replace(',', '.', (string)($v['mNom'] ?? '0')),
        'tasa_fin' => str_replace(',', '.', (string)($v['mFin'] ?? '0')),
    ];
    litoral_sql_upsert($pdo, 'tas_int', ['empr' => $emp], $data);
    litoral_grabar_ok('Tasas grabadas en la base.');
}
