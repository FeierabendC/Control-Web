(function () {
  var input = document.getElementById('cli');
  var box = document.getElementById('cliSuggest');
  if (!input || !box) return;
  var suggestUrl = input.getAttribute('data-suggest') || '';
  if (!suggestUrl) return;
  var timer = null;
  var items = [];
  var activo = -1;

  function cerrar() {
    box.hidden = true;
    box.innerHTML = '';
    items = [];
    activo = -1;
  }

  function ir(cli) {
    if (!cli) return;
    var u = new URL(window.location.href);
    u.searchParams.set('cli', cli);
    u.searchParams.delete('suggest');
    u.searchParams.delete('q');
    window.location.href = u.toString();
  }

  function esc(s) {
    return String(s).replace(/[&<>"']/g, function (c) {
      return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c];
    });
  }

  function pintar() {
    if (!items.length) {
      cerrar();
      return;
    }
    box.innerHTML = items.map(function (it, i) {
      var extra = it.fantasia && it.fantasia !== it.nombre ? (' · ' + it.fantasia) : '';
      var doc = it.cuit ? (' · Doc ' + it.cuit) : '';
      return '<a href="#" class="' + (i === activo ? 'activo' : '') + '" data-i="' + i + '" data-cli="' +
        esc(it.cli) + '"><strong>' + esc(it.nombre) + '</strong>' +
        '<span class="meta">N° ' + esc(it.cli) + esc(extra) + esc(doc) + '</span></a>';
    }).join('');
    box.hidden = false;
  }

  function buscar() {
    var q = (input.value || '').trim();
    if (q.length < 2 || !/[A-Za-zÁÉÍÓÚÜÑáéíóúüñ]/.test(q)) {
      cerrar();
      return;
    }
    fetch(suggestUrl + (suggestUrl.indexOf('?') >= 0 ? '&' : '?') + 'q=' + encodeURIComponent(q), {
      credentials: 'same-origin'
    })
      .then(function (r) { return r.json(); })
      .then(function (j) {
        if ((input.value || '').trim() !== q) return;
        items = (j && j.ok && Array.isArray(j.items)) ? j.items : [];
        activo = items.length ? 0 : -1;
        pintar();
      })
      .catch(function () { cerrar(); });
  }

  input.addEventListener('input', function () {
    clearTimeout(timer);
    timer = setTimeout(buscar, 180);
  });
  input.addEventListener('keydown', function (e) {
    if (box.hidden || !items.length) return;
    if (e.key === 'ArrowDown') {
      e.preventDefault();
      activo = (activo + 1) % items.length;
      pintar();
    } else if (e.key === 'ArrowUp') {
      e.preventDefault();
      activo = (activo - 1 + items.length) % items.length;
      pintar();
    } else if (e.key === 'Enter' && activo >= 0) {
      e.preventDefault();
      ir(items[activo].cli);
    } else if (e.key === 'Escape') {
      cerrar();
    }
  });
  box.addEventListener('mousedown', function (e) {
    var a = e.target.closest('a');
    if (!a) return;
    e.preventDefault();
    ir(a.getAttribute('data-cli') || '');
  });
  document.addEventListener('click', function (e) {
    if (e.target !== input && !box.contains(e.target)) cerrar();
  });
})();
