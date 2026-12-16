<?php
// Tablas Generales › Certificado ARCA: certificado de la empresa, prueba de conexión y control contra el padrón.
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    http_response_code(403);
    exit('Acceso denegado');
}

function litoral_cert_empresa(PDO $pdo)
{
    $r = $pdo->query('SELECT TOP 1 emp_codigo, emp_razsoc, emp_nomres, emp_cuit, empsiv_Cod, emp_calle, emp_numero, emp_locali, prv_codigo FROM Empresa')->fetch();
    if (!$r) {
        return null;
    }
    $iva = trim((string)$r['empsiv_Cod']);
    $ivaNom = '';
    foreach (litoral_cli_catalogos($pdo)['iva'] as $it) {
        if ((string)$it['id'] === $iva) {
            $ivaNom = (string)$it['nom'];
        }
    }
    $loc = trim((string)$r['emp_locali']);
    return [
        'codigo' => trim((string)$r['emp_codigo']),
        'razon' => trim((string)$r['emp_razsoc']),
        'fantasia' => trim((string)$r['emp_nomres']),
        'cuit' => preg_replace('/\D+/', '', (string)$r['emp_cuit']),
        'iva' => $iva,
        'ivaNom' => $ivaNom,
        'domicilio' => trim(trim((string)$r['emp_calle']) . ' ' . trim((string)$r['emp_numero'])),
        'localidad' => $loc !== '' ? litoral_cli_lookup($pdo, 'SELECT TOP 1 Nombre AS nom FROM Localidad WHERE CAST(Cod AS varchar(20)) = ?', $loc) : '',
    ];
}

function litoral_cert_norm($s)
{
    $s = strtoupper((string)$s);
    $s = strtr($s, ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ñ' => 'N', 'á' => 'A', 'é' => 'E', 'í' => 'I', 'ó' => 'O', 'ú' => 'U', 'ü' => 'U', 'ñ' => 'N']);
    $s = preg_replace('/[^A-Z0-9 ]+/', ' ', $s);
    return trim(preg_replace('/\s+/', ' ', $s));
}

// Compara lo cargado en Datos empresa con la constancia de inscripción de ARCA.
function litoral_cert_padron(PDO $pdo)
{
    $emp = litoral_cert_empresa($pdo);
    if (!$emp || $emp['cuit'] === '') {
        throw new RuntimeException('Falta el CUIT en Datos empresa.');
    }
    $p = litoral_arca_padron($pdo, $emp['cuit']);
    if (!$p['encontrado']) {
        return ['padron' => $p, 'filas' => []];
    }
    // Las razones sociales de personas humanas vienen "APELLIDO NOMBRE"; se compara sin importar el orden.
    $a = explode(' ', litoral_cert_norm($emp['razon']));
    $b = explode(' ', litoral_cert_norm($p['razon']));
    sort($a);
    sort($b);
    $filas = [
        ['dato' => 'CUIT', 'litoral' => $emp['cuit'], 'arca' => $p['cuit'], 'ok' => $emp['cuit'] === $p['cuit']],
        ['dato' => 'Razón social', 'litoral' => $emp['razon'], 'arca' => $p['razon'], 'ok' => $a === $b],
        ['dato' => 'Condición IVA', 'litoral' => $emp['ivaNom'] !== '' ? $emp['ivaNom'] : $emp['iva'],
            'arca' => $p['condicion']['nom'] . ($p['categoria'] !== '' ? ' · ' . $p['categoria'] : ''),
            'ok' => $p['condicion']['id'] !== '' && $p['condicion']['id'] === $emp['iva']],
        ['dato' => 'Domicilio fiscal', 'litoral' => trim($emp['domicilio'] . ' · ' . $emp['localidad'], ' ·'),
            'arca' => trim($p['domicilio'] . ' · ' . $p['localidad'] . ' · ' . $p['provincia'], ' ·'), 'ok' => null],
        ['dato' => 'Estado del CUIT', 'litoral' => '', 'arca' => $p['estado'], 'ok' => strtoupper($p['estado']) === 'ACTIVO'],
    ];
    return ['padron' => $p, 'filas' => $filas];
}

function litoral_cert_ajax()
{
    $ajax = (string)($_GET['ajax'] ?? '');
    $pdo = litoral_db();
    if (!$pdo) {
        litoral_json(['ok' => false, 'error' => 'No se pudo abrir la base.']);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        litoral_json(['ok' => false, 'error' => 'Pedido no válido.']);
    }
    try {
        if ($ajax === 'grabar') {
            $emp = litoral_cert_empresa($pdo);
            if (!$emp) {
                throw new RuntimeException('Primero cargá Datos empresa.');
            }
            $body = litoral_body();
            $pdo->beginTransaction();
            try {
                litoral_arca_cfg_grabar($pdo, $emp['codigo'], $body['values'] ?? [], $emp['cuit']);
                $pdo->commit();
            } catch (Throwable $e) {
                $pdo->rollBack();
                throw $e;
            }
            litoral_json(['ok' => true, 'msg' => 'Certificado grabado en la base.', 'cert' => litoral_arca_estado($pdo, $emp['codigo'])]);
        }
        if ($ajax === 'probar') {
            litoral_json(['ok' => true, 'r' => litoral_arca_probar($pdo)]);
        }
        if ($ajax === 'padron') {
            litoral_json(['ok' => true, 'r' => litoral_cert_padron($pdo)]);
        }
    } catch (Throwable $e) {
        $msg = litoral_err_txt($e);
        if (stripos($msg, 'no autorizado a acceder al servicio') !== false) {
            $msg = 'El certificado no tiene habilitada la consulta de padrón en ARCA. Hay que asociarle el servicio '
                . '"ws_sr_constancia_inscripcion" (en homologación desde WSASS; en producción desde el Administrador de Relaciones).';
        }
        litoral_json(['ok' => false, 'error' => $msg]);
    }
    litoral_json(['ok' => false, 'error' => 'Pedido no válido.']);
}

function litoral_sim_certificado()
{
    $pdo = litoral_db();
    $emp = null;
    $cert = null;
    if ($pdo) {
        try {
            $emp = litoral_cert_empresa($pdo);
            $cert = $emp ? litoral_arca_estado($pdo, $emp['codigo']) : null;
        } catch (Throwable $e) {
            $emp = null;
        }
    }
    echo '<div class="cli-abm">';
    echo '<p class="abm-hint">Un certificado por empresa; es el mismo .pfx que usa el Litoral de escritorio.</p>';
    if (!$emp) {
        echo '<div class="cli-err">Primero cargá <a href="dashboardLitoral.php?item=empresa">Datos empresa</a>.</div></div>';
        return;
    }
    echo '<section class="abm-ficha" id="fichaCert">';
    echo '<p class="socio-modo" id="lblModoCert">Modo: Consulta</p>';

    litoral_cli_sec_open('Empresa');
    echo '<div class="w2"><span class="cert-lbl">CUIT</span><strong class="cert-val">' . coscal_h($emp['cuit']) . '</strong></div>';
    echo '<div class="w4"><span class="cert-lbl">Razón social</span><strong class="cert-val">' . coscal_h($emp['razon']) . '</strong></div>';
    echo '<div class="w3"><span class="cert-lbl">Nombre de fantasía</span><strong class="cert-val">' . coscal_h($emp['fantasia'] !== '' ? $emp['fantasia'] : '—') . '</strong></div>';
    echo '<div class="w3"><span class="cert-lbl">Condición IVA</span><strong class="cert-val">' . coscal_h($emp['ivaNom'] !== '' ? $emp['ivaNom'] : $emp['iva']) . '</strong></div>';
    echo '<p class="abm-hint w12">Estos datos salen de <a href="dashboardLitoral.php?item=empresa">Datos empresa</a>. Con "Consultar en ARCA" se comparan con la constancia de inscripción.</p>';
    litoral_cli_sec_close();

    litoral_cli_sec_open('Certificado');
    echo '<div class="w3"><span class="cert-lbl">CUIT del certificado</span><strong class="cert-val" id="cCuit"></strong></div>';
    echo '<div class="w3"><span class="cert-lbl">Alias (nombre del equipo)</span><strong class="cert-val" id="cCn"></strong></div>';
    echo '<div class="w3"><span class="cert-lbl">Emitido por</span><strong class="cert-val" id="cEmisor"></strong></div>';
    echo '<div class="w3"><span class="cert-lbl">Vence</span><strong class="cert-val" id="cVence"></strong></div>';
    echo '<div class="w3">';
    litoral_cli_lbl('eArcaModo', 'Modo', true);
    echo '<select id="eArcaModo"><option value="H">Homologación (prueba)</option><option value="P">Producción</option></select></div>';
    echo '<div class="w3">';
    litoral_cli_lbl('eArcaClave', 'Clave del certificado', false);
    echo '<input id="eArcaClave" type="password" autocomplete="new-password" placeholder="Solo al cargar uno nuevo"></div>';
    echo '<div class="w6 emp-logo-ctl">';
    echo '<p class="abm-hint" id="eArcaEstado"></p>';
    echo '<input id="eArcaFile" type="file" accept=".pfx,.p12" hidden>';
    echo '<input id="eArcaCrtFile" type="file" accept=".crt,.cer,.pem" hidden>';
    echo '<input id="eArcaKeyFile" type="file" accept=".key,.pem" hidden>';
    echo '<div class="form-actions"><button type="button" class="btn secondary" id="btnArcaElegir">Elegir .pfx…</button>'
        . '<button type="button" class="btn secondary" id="btnArcaCrt">Elegir .crt…</button>'
        . '<button type="button" class="btn secondary" id="btnArcaKey" hidden>Elegir .key…</button>'
        . '<button type="button" class="btn ghost" id="btnArcaQuitar">Quitar certificado</button></div>';
    echo '</div>';
    echo '<p class="abm-hint w12">Tiene que ser del CUIT de la empresa. Los de homologación (emitidos por "Computadores Test") solo sirven en modo Homologación. '
        . 'Con .crt (el que devuelve ARCA) hace falta también el .key con el que se pidió; el sistema arma el .pfx solo. '
        . 'El alias es un nombre libre que se eligió al pedirlo en ARCA; no tiene que coincidir con la razón social. La clave se guarda cifrada.</p>';
    litoral_cli_sec_close();

    litoral_cli_sec_open('Verificar con ARCA');
    echo '<div class="w12 form-actions cert-acc"><button type="button" class="btn secondary" id="btnArcaProbar">Probar conexión</button>'
        . '<button type="button" class="btn secondary" id="btnArcaPadron">Consultar en ARCA</button></div>';
    echo '<div class="w12 arca-probar" id="eArcaOut" hidden></div>';
    litoral_cli_sec_close();

    echo '<div class="form-actions">';
    echo '<button type="button" class="btn" id="btnGrabar" disabled>Grabar</button>';
    echo '<button type="button" class="btn secondary" id="btnModificar">Modificar</button>';
    echo '<button type="button" class="btn ghost" id="btnCancelar" disabled>Cancelar</button>';
    echo '</div></section></div>';
    echo '<script>window.LIT_CERT = ' . json_encode($cert, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) . ';</script>';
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
    timer = setTimeout(function () { toast.classList.remove('show'); }, 2600);
  }
  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c];
    });
  }
  function $(id) { return document.getElementById(id); }
  var orig = window.LIT_CERT || { modo: 'H', tieneCert: false };
  var arca = { accion: 'keep', data: '', nombre: '' };
  var editando = false;
  var lblClave = document.querySelector('label[for="eArcaClave"]');
  var lblClaveTxt = lblClave ? lblClave.textContent : '';

  function diasHasta(dmy) {
    var m = /^(\d{2})\/(\d{2})\/(\d{4})$/.exec(dmy || '');
    if (!m) return null;
    var f = new Date(+m[3], +m[2] - 1, +m[1]);
    return Math.ceil((f - new Date()) / 86400000);
  }
  function pintar() {
    var a = orig;
    $('cCuit').textContent = a.tieneCert ? a.cuit : '—';
    $('cCn').textContent = a.tieneCert ? (a.cn || '—') : '—';
    $('cEmisor').textContent = a.tieneCert ? a.emisor + (/test/i.test(a.emisor) ? ' (homologación)' : ' (producción)') : '—';
    var d = diasHasta(a.vence);
    $('cVence').innerHTML = a.tieneCert
      ? esc(a.vence) + (d !== null && d <= 30 ? ' <span class="arca-bad">· ' + (d < 0 ? 'vencido' : 'faltan ' + d + ' días') + '</span>' : '')
      : '—';
    var est = $('eArcaEstado');
    var esCrt = arca.accion === 'set' && arca.tipo === 'crt';
    if (esCrt && !arca.key) est.textContent = 'Certificado: ' + arca.nombre + '. Ahora elegí su clave privada (.key).';
    else if (esCrt) est.textContent = 'Certificado: ' + arca.nombre + ' · clave privada: ' + arca.keyNom + '. Si el .key tiene clave, escribila; se valida al tocar Grabar.';
    else if (arca.accion === 'set') est.textContent = 'Certificado nuevo: ' + arca.nombre + '. Escribí su clave; se valida al tocar Grabar.';
    else if (arca.accion === 'quitar') est.textContent = 'Se quita al tocar Grabar. Sin certificado no se puede facturar electrónico.';
    else est.textContent = a.tieneCert ? 'Certificado cargado.' : 'Sin certificado: no se puede facturar electrónico.';
    $('eArcaModo').disabled = !editando;
    $('btnArcaElegir').disabled = !editando;
    $('btnArcaCrt').disabled = !editando;
    $('btnArcaKey').hidden = !esCrt;
    $('btnArcaKey').disabled = !editando;
    $('btnArcaKey').classList.toggle('secondary', !!arca.key);
    if (lblClave) lblClave.textContent = esCrt ? 'Clave del .key (si tiene)' : lblClaveTxt;
    $('eArcaClave').placeholder = esCrt ? 'Casi siempre vacía' : 'Solo al cargar uno nuevo';
    $('btnArcaQuitar').disabled = !editando || arca.accion === 'quitar' || (arca.accion === 'keep' && !a.tieneCert);
    $('eArcaClave').disabled = !(editando && arca.accion === 'set');
    $('btnArcaProbar').disabled = editando || !a.tieneCert;
    $('btnArcaPadron').disabled = editando || !a.tieneCert;
    $('btnGrabar').disabled = !editando;
    $('btnModificar').disabled = editando;
    $('btnCancelar').disabled = !editando;
    $('lblModoCert').textContent = editando ? 'Modo: Edición' : 'Modo: Consulta';
  }
  function reset() {
    arca = { accion: 'keep', data: '', nombre: '' };
    $('eArcaClave').value = '';
    $('eArcaModo').value = orig.modo || 'H';
  }
  $('btnModificar').addEventListener('click', function () {
    if (this.disabled) return;
    editando = true;
    pintar();
    $('eArcaModo').focus();
  });
  $('btnCancelar').addEventListener('click', function () {
    if (this.disabled) return;
    editando = false;
    reset();
    pintar();
  });
  $('btnArcaElegir').addEventListener('click', function () {
    if (this.disabled) return;
    $('eArcaFile').click();
  });
  function leer(input, cb) {
    var f = input.files && input.files[0];
    input.value = '';
    if (!f) return;
    if (f.size > 50000) { say('Ese archivo es demasiado grande para ser un certificado.'); return; }
    var rd = new FileReader();
    rd.onload = function () {
      var bytes = new Uint8Array(rd.result), bin = '';
      for (var i = 0; i < bytes.length; i++) bin += String.fromCharCode(bytes[i]);
      cb(btoa(bin), f.name);
    };
    rd.readAsArrayBuffer(f);
  }
  $('eArcaFile').addEventListener('change', function () {
    leer(this, function (b64, nom) {
      arca = { accion: 'set', tipo: 'pfx', data: b64, nombre: nom };
      $('eArcaClave').value = '';
      pintar();
      $('eArcaClave').focus();
    });
  });
  $('btnArcaCrt').addEventListener('click', function () {
    if (this.disabled) return;
    $('eArcaCrtFile').click();
  });
  $('eArcaCrtFile').addEventListener('change', function () {
    leer(this, function (b64, nom) {
      arca = { accion: 'set', tipo: 'crt', crt: b64, nombre: nom, key: '', keyNom: '' };
      $('eArcaClave').value = '';
      pintar();
      $('btnArcaKey').focus();
    });
  });
  $('btnArcaKey').addEventListener('click', function () {
    if (this.disabled) return;
    $('eArcaKeyFile').click();
  });
  $('eArcaKeyFile').addEventListener('change', function () {
    leer(this, function (b64, nom) {
      arca.key = b64;
      arca.keyNom = nom;
      pintar();
      $('btnGrabar').focus();
    });
  });
  $('btnArcaQuitar').addEventListener('click', function () {
    if (this.disabled) return;
    arca = arca.accion === 'set' && !orig.tieneCert ? { accion: 'keep', data: '', nombre: '' } : { accion: 'quitar', data: '', nombre: '' };
    $('eArcaClave').value = '';
    pintar();
  });
  $('btnGrabar').addEventListener('click', function () {
    if (this.disabled) return;
    if (arca.accion === 'set' && arca.tipo === 'crt' && !arca.key) {
      say('Falta elegir la clave privada (.key) del certificado.');
      $('btnArcaKey').focus();
      return;
    }
    var btn = this;
    btn.disabled = true;
    var crt = arca.accion === 'set' && arca.tipo === 'crt';
    fetch('dashboardLitoral.php?item=certificado&ajax=grabar', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ values: {
        eArcaModo: $('eArcaModo').value, eArcaAccion: arca.accion, eArcaPfx: crt ? '' : (arca.data || ''),
        eArcaCrt: crt ? arca.crt : '', eArcaKey: crt ? arca.key : '', eArcaClave: $('eArcaClave').value
      } })
    }).then(function (r) { return r.json(); }).then(function (d) {
      if (!d.ok) { litErr('certErr', d.error || 'No se pudo grabar.'); btn.disabled = false; return; }
      orig = d.cert;
      editando = false;
      reset();
      pintar();
      $('eArcaOut').hidden = true;
      say(d.msg || 'Grabado.');
    }).catch(function () { say('No se pudo grabar.'); btn.disabled = false; });
  });

  function llamar(btn, ajax, txt, render) {
    var out = $('eArcaOut'), label = btn.textContent;
    $('btnArcaProbar').disabled = true;
    $('btnArcaPadron').disabled = true;
    btn.textContent = txt;
    out.hidden = false;
    out.innerHTML = '<p class="abm-hint">Conectando con ARCA…</p>';
    fetch('dashboardLitoral.php?item=certificado&ajax=' + ajax, { method: 'POST', credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) { out.innerHTML = d.ok ? render(d.r) : '<p class="arca-bad">' + esc(d.error || 'No se pudo conectar.') + '</p>'; })
      .catch(function () { out.innerHTML = '<p class="arca-bad">No se pudo conectar.</p>'; })
      .then(function () { btn.textContent = label; pintar(); });
  }
  function okS(v) { return '<span class="' + (v === 'OK' ? 'arca-ok' : 'arca-bad') + '">' + esc(v || '?') + '</span>'; }
  $('btnArcaProbar').addEventListener('click', function () {
    if (this.disabled) return;
    llamar(this, 'probar', 'Probando…', function (r) {
      var s = r.servidores || {};
      var h = '<p><strong>Conexión correcta</strong> · ' + (r.modo === 'P' ? 'Producción' : 'Homologación') + ' · CUIT ' + esc(r.cuit)
        + ' · acceso válido hasta ' + esc(r.accesoHasta) + '</p>'
        + '<p class="abm-hint">Servidores ARCA: aplicación ' + okS(s.app) + ' · base ' + okS(s.db) + ' · autenticación ' + okS(s.auth) + '</p>';
      if (r.talonarios && r.talonarios.length) {
        h += '<table class="arca-tal"><thead><tr><th>Talonario</th><th>Pto. vta.</th><th>Tipo ARCA</th><th>Último autorizado</th></tr></thead><tbody>';
        r.talonarios.forEach(function (t) {
          h += '<tr><td>' + esc(t.tal + ' · ' + t.desc) + '</td><td>' + String(t.pv).padStart(4, '0') + '</td><td>' + t.tipo + '</td><td>'
            + (t.error ? '<span class="arca-bad">' + esc(t.error) + '</span>' : String(t.ultimo).padStart(8, '0')) + '</td></tr>';
        });
        h += '</tbody></table>';
      } else {
        h += '<p class="abm-hint">No hay talonarios electrónicos (con punto de venta y tipo ARCA) para consultar.</p>';
      }
      return h;
    });
  });
  $('btnArcaPadron').addEventListener('click', function () {
    if (this.disabled) return;
    llamar(this, 'padron', 'Consultando…', function (r) {
      var p = r.padron || {};
      if (!p.encontrado) {
        return '<p class="arca-bad">ARCA no devolvió datos del CUIT.' + (p.errores && p.errores.length ? ' ' + esc(p.errores.join(' · ')) : '') + '</p>';
      }
      var mal = r.filas.filter(function (f) { return f.ok === false; }).length;
      var h = '<p><strong>' + (mal ? mal + ' dato(s) no coinciden con ARCA' : 'Los datos coinciden con ARCA') + '</strong></p>'
        + '<table class="arca-tal"><thead><tr><th>Dato</th><th>En Litoral</th><th>En ARCA</th><th></th></tr></thead><tbody>';
      r.filas.forEach(function (f) {
        h += '<tr><td>' + esc(f.dato) + '</td><td>' + esc(f.litoral || '—') + '</td><td>' + esc(f.arca || '—') + '</td><td>'
          + (f.ok === true ? '<span class="arca-ok">Coincide</span>' : f.ok === false ? '<span class="arca-bad">Revisar</span>' : '<span class="abm-hint">Ver</span>')
          + '</td></tr>';
      });
      h += '</tbody></table>';
      if (p.actividades && p.actividades.length) {
        h += '<p class="abm-hint">Actividades: ' + esc(p.actividades.join(' · ')) + '</p>';
      }
      if (p.errores && p.errores.length) {
        h += '<p class="abm-hint">Avisos de ARCA: ' + esc(p.errores.join(' · ')) + '</p>';
      }
      return h;
    });
  });
  reset();
  pintar();
})();
</script>
JS;
}
