/* Cobro — app móvil (PWA, offline-first). jQuery + SweetAlert2. Todo dato dinámico pasa por esc() antes de ir a HTML.
 *
 * Offline-first: cada lectura buena se guarda en el teléfono; sin internet o con el servidor caído se muestran esos datos.
 * Las escrituras que fallan por red/servidor van a una cola local (con id único "cid", el servidor ignora repetidos)
 * y se sincronizan solas al volver la conexión. El aviso superior distingue "sin internet" de "servidor no responde". */
(function ($) {
  'use strict';

  var API = 'api/index.php';
  var $view = $('#view');
  var S = {
    summary: null, persons: [], loans: [], rem: [], accounts: [], filter: 'all', q: '', loaded: false, deferred: null,
    loginOpen: false, openNew: false, cob: 'pend', month: new Date().toLocaleDateString('sv-SE').slice(0, 7), lastSrc: '', lastDst: ''
  };

  // ---------- Utilidades ----------
  var ESC = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' };
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return ESC[c]; }); }
  function num(n) { return Number(n || 0).toLocaleString('es-CO'); }
  function money(n) { n = Number(n || 0); return (n < 0 ? '-$' : '$') + num(Math.abs(n)); }
  function digits(s) { return parseInt(String(s == null ? '' : s).replace(/\D/g, ''), 10) || 0; }
  function today() { return new Date().toLocaleDateString('sv-SE'); }
  function norm(s) { return String(s || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase(); }
  function ic(name, cls) { return '<svg class="ic ' + (cls || '') + '" aria-hidden="true"><use href="#i-' + name + '"/></svg>'; }
  function initials(n) { var p = String(n).trim().split(/\s+/); return ((p[0] || '?')[0] + (p[1] ? p[1][0] : '')).toUpperCase(); }
  function hue(n) { var h = 0, i; for (i = 0; i < n.length; i++) { h = (h * 31 + n.charCodeAt(i)) % 360; } return h; }
  function av(n, cls) { var h = hue(String(n)); return '<span class="avatar ' + (cls || '') + '" style="background:linear-gradient(145deg,hsl(' + h + ' 62% 46%),hsl(' + ((h + 40) % 360) + ' 58% 36%))">' + esc(initials(n)) + '</span>'; }
  function p2(n) { return (n < 10 ? '0' : '') + n; }
  function dayDiff(d) { var a = d.split('-'); var t = new Date(); return Math.round((Date.UTC(+a[0], a[1] - 1, +a[2]) - Date.UTC(t.getFullYear(), t.getMonth(), t.getDate())) / 864e5); }
  function shortDate(d) { var a = String(d).slice(0, 10).split('-'); return new Date(+a[0], a[1] - 1, +a[2]).toLocaleDateString('es-CO', { day: 'numeric', month: 'short' }).replace('.', ''); }
  function monthLabel(m) { var a = m.split('-'); var s = new Date(+a[0], a[1] - 1, 1).toLocaleDateString('es-CO', { month: 'long', year: 'numeric' }); return s.charAt(0).toUpperCase() + s.slice(1); }
  function shiftMonth(m, k) { var a = m.split('-'), t = (+a[0]) * 12 + (+a[1] - 1) + k; return Math.floor(t / 12) + '-' + p2(t % 12 + 1); }
  function dueInfo(d) {
    var n = dayDiff(d), txt, cls = '';
    if (n < 0) { txt = 'venció hace ' + (-n) + ' d'; cls = 'bad'; }
    else if (n === 0) { txt = 'vence hoy'; cls = 'warn'; }
    else { txt = 'vence en ' + n + ' d'; cls = n <= 7 ? 'warn' : ''; }
    return { txt: shortDate(d) + ' · ' + txt, cls: cls };
  }
  // Próximo vencimiento de un préstamo: la siguiente cuota sin pagar, o su fecha final si no tiene plan
  function nextDue(l) {
    var c = l.calculo, q = c.proxima_cuota;
    if (q) { var d = dueInfo(q.fecha); return { date: q.fecha, txt: 'Cuota ' + q.n + '/' + c.cuotas_total + ' · ' + money(q.restante) + ' · ' + d.txt, cls: q.estado === 'vencida' ? 'bad' : d.cls }; }
    if (l.due_date) { var e = dueInfo(l.due_date); return { date: l.due_date, txt: e.txt, cls: e.cls }; }
    return null;
  }
  // Fechas de cuotas (igual que el servidor) para mostrar el vencimiento mientras se llena el formulario
  function addMonths(d, n) { var a = d.split('-'), t = (+a[0]) * 12 + (+a[1] - 1) + n, y = Math.floor(t / 12), m = t % 12 + 1, dim = new Date(y, m, 0).getDate(); return y + '-' + p2(m) + '-' + p2(Math.min(+a[2], dim)); }
  function addDays(d, n) { var a = d.split('-'); return new Date(Date.UTC(+a[0], a[1] - 1, +a[2] + n)).toISOString().slice(0, 10); }
  function planEnd(start, n, per) { if (!start || !n) { return ''; } return per === 'semanal' ? addDays(start, 7 * n) : per === 'quincenal' ? addDays(start, 15 * n) : addMonths(start, n); }
  var DEF_N = { mensual: 2, quincenal: 4, semanal: 8 };

  function countUp($el, to) {
    if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) { $el.text(money(to)); return; }
    var t0 = null;
    function f(t) {
      if (t0 === null) { t0 = t; }
      var p = Math.min(1, (t - t0) / 700), e = 1 - Math.pow(1 - p, 3);
      $el.text(money(Math.round(to * e)));
      if (p < 1) { requestAnimationFrame(f); }
    }
    requestAnimationFrame(f);
  }

  // ---------- Almacenamiento local, estado de red y cola de cambios ----------
  // Cada espacio guarda su caché y su cola por separado (el principal conserva el prefijo de siempre)
  var SPACE_KEY = 'cobro.space';
  function nsFor(sp) { return sp ? 'cobro.v1.s-' + sp + '.' : 'cobro.v1.'; }
  var curSpace = (function () { try { return localStorage.getItem(SPACE_KEY) || ''; } catch (e) { return ''; } })();
  var NS = nsFor(curSpace);
  var Store = {
    get: function (k) { try { var s = localStorage.getItem(NS + k); return s ? JSON.parse(s) : null; } catch (e) { return null; } },
    set: function (k, val) { try { localStorage.setItem(NS + k, JSON.stringify(val)); return true; } catch (e) { return false; } },
    clear: function () { try { Object.keys(localStorage).forEach(function (k) { if (k.indexOf(NS) === 0 && (curSpace || k.indexOf('cobro.v1.s-') !== 0)) { localStorage.removeItem(k); } }); } catch (e) { /* sin almacenamiento */ } }
  };
  // Cambia de espacio: otra caché, otra cola, datos recargados
  function setSpace(sp, name, admin) {
    sp = sp || '';
    if (sp !== curSpace) {
      curSpace = sp; NS = nsFor(sp); S.loaded = false; cacheAt = 0;
      try { if (sp) { localStorage.setItem(SPACE_KEY, sp); } else { localStorage.removeItem(SPACE_KEY); } } catch (e) { /* sin almacenamiento */ }
    }
    if (name !== undefined) { S.spaceName = sp ? name : ''; }
    if (admin !== undefined) { S.isAdmin = !!admin; }
  }
  var net = 'ok';          // ok | offline (sin internet) | server (el servidor no responde)
  var syncing = false;
  var cacheAt = 0;         // cuándo se guardaron los datos que se están mostrando
  var QUEUEABLE = /^(loans|payments|movements|persons|accounts|reminders)(\/\d+)?$/;

  function outbox() { return Store.get('outbox') || []; }
  function saveOutbox(q) { Store.set('outbox', q); renderBanner(); }
  function isNetFail(xhr) { return xhr.status === 0 || xhr.status >= 500; }
  function newCid() { return 'c' + Date.now().toString(36) + Math.random().toString(36).slice(2, 10); }
  function setNet(state) { net = state; renderBanner(); }
  var lastFail = '';       // qué falló por última vez (código HTTP y ruta), para diagnosticar
  function failState() { return navigator.onLine === false ? 'offline' : 'server'; }
  function noteFail(xhr, route) { lastFail = (xhr.status ? 'error ' + xhr.status : 'sin respuesta') + ' en ' + String(route).split('&')[0]; }

  function renderBanner() {
    var n = outbox().length, msg = '', cls = '';
    if (net === 'offline') { msg = 'Sin internet · usando los datos guardados'; cls = 'off'; }
    else if (net === 'server') { msg = 'El servidor no responde' + (lastFail ? ' (' + lastFail + ')' : '') + ' · usando datos guardados'; cls = 'srv'; }
    if (net !== 'ok' && cacheAt) { msg += ' · ' + new Date(cacheAt).toLocaleString('es-CO', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }); }
    if (n) { msg += (msg ? ' · ' : '') + (syncing ? 'sincronizando…' : n + (n === 1 ? ' cambio por sincronizar' : ' cambios por sincronizar')); cls = cls || 'pend'; }
    var $b = $('#offline');
    $('body').toggleClass('hasbanner', !!msg);
    if (!msg) { $b.prop('hidden', true); return; }
    $b.attr('class', 'banner ' + cls).prop('hidden', false);
    $('#netmsg').text(msg);
    $('#syncbtn').prop('hidden', !n).text('Ver');
    document.body.style.setProperty('--bh', $b.outerHeight() + 'px');
  }

  function opLabel(op) {
    var d = op.data || {}, r = op.route.split('/')[0], who = d.person_name ? ' · ' + d.person_name : '';
    if (op.method === 'POST' && r === 'loans') { return 'Préstamo ' + money(digits(d.principal)) + who; }
    if (op.method === 'POST' && r === 'payments') { return 'Abono ' + money(digits(d.amount)) + (d.loan_id ? ' (préstamo #' + d.loan_id + ')' : who); }
    if (op.method === 'POST' && r === 'movements') { return ({ ingreso: 'Ingreso', gasto: 'Gasto', transferencia: 'Transferencia' }[d.kind] || 'Movimiento') + ' ' + money(digits(d.amount)); }
    if (op.method === 'POST' && r === 'reminders') { return 'Marcar recordatorio'; }
    if (op.method === 'POST' && r === 'accounts') { return 'Nueva cuenta' + who; }
    if (op.method === 'DELETE') { return 'Quitar ' + ({ loans: 'préstamo', payments: 'abono', movements: 'movimiento', persons: 'persona', accounts: 'cuenta', reminders: 'recordatorio' }[r] || 'registro'); }
    return 'Cambio en ' + r;
  }
  function enqueue(method, route, payload) {
    var q = outbox(), op = { id: newCid(), method: method, route: route, data: payload || null, at: Date.now() };
    q.push(op);
    saveOutbox(q);
    return op;
  }

  // Los cambios pendientes se superponen a los datos guardados: el saldo ya refleja lo que acabas de registrar
  function applyOutbox() {
    outbox().forEach(function (op) {
      var d = op.data || {}, seg = op.route.split('/'), r = seg[0];
      if (op.method === 'POST' && r === 'payments') {
        var l = S.loans.filter(function (x) { return x.id === parseInt(d.loan_id, 10); })[0];
        if (!l) { return; }
        var amt = Math.min(digits(d.amount), l.calculo.total_adeudado), cut = d.saldar ? l.calculo.total_adeudado : amt;
        l.calculo.total_adeudado -= cut; l.calculo.total_pagado += amt; l.pend = (l.pend || 0) + amt;
        if (l.calculo.total_adeudado <= 0) { l.calculo.estado = 'pagado'; }
        S.summary.total_por_cobrar -= cut; S.summary.total_cobrado += amt;
        S.persons.forEach(function (p) { if (p.id === l.person_id) { p.totales.total_adeudado -= cut; } });
        S.rem.forEach(function (x) { if (x.person_id === l.person_id) { x.total_adeudado -= cut; x.abono_mes += amt; x.sin_abono_mes = false; } });
      } else if (op.method === 'POST' && r === 'reminders') {
        S.rem.forEach(function (x) { if (x.person_id === parseInt(d.person_id, 10)) { x.enviado = { id: 0, sent_at: new Date(op.at).toISOString() }; } });
      } else if (op.method === 'DELETE' && r === 'reminders') {
        S.rem.forEach(function (x) { if (x.person_id === parseInt(seg[1], 10)) { x.enviado = null; } });
      } else if (op.method === 'PUT' && r === 'persons') {
        S.persons.forEach(function (p) { if (p.id === parseInt(seg[1], 10)) { if (d.person_name) { p.name = d.person_name; } if ('phone' in d) { p.phone = d.phone; } if ('notes' in d) { p.notes = d.notes; } } });
      }
    });
  }
  function pendingTag(l) { return l.pend ? ' <span class="pendtag">⏳ abono pendiente ' + money(l.pend) + '</span>' : ''; }

  // ---------- Versión de la interfaz ----------
  // El servidor envía su build en cada respuesta (X-App-Build). Si es mayor que el de esta página,
  // se limpian las cachés locales del shell y se recarga con ?v=<build> para traer los archivos nuevos.
  var APP_BUILD = parseInt($('meta[name="app-build"]').attr('content'), 10) || 0;
  var APP_VERSION = $('meta[name="app-version"]').attr('content') || '';
  var pendingBuild = 0, updating = false;
  function applyUpdate(b) {
    if (updating) { return; }
    updating = true;
    try { sessionStorage.setItem('cobro.upd', String(b)); } catch (e) { /* sin sessionStorage */ }
    var jobs = [];
    if (navigator.serviceWorker && navigator.serviceWorker.getRegistrations) {
      jobs.push(navigator.serviceWorker.getRegistrations().then(function (rs) { return Promise.all(rs.map(function (r) { return r.unregister(); })); }));
    }
    if (window.caches) { jobs.push(caches.keys().then(function (ks) { return Promise.all(ks.map(function (k) { return caches.delete(k); })); })); }
    Promise.all(jobs).catch(function () { /* se recarga igual */ }).then(function () {
      location.replace(location.pathname + '?v=' + b + location.hash);
    });
  }
  function newBuild(b) {
    b = parseInt(b, 10) || 0;
    if (!b || b <= APP_BUILD || updating) { return; }
    var tried = '';
    try { tried = sessionStorage.getItem('cobro.upd') || ''; } catch (e) { /* nada */ }
    if (tried === String(b)) { return; }           // ya se intentó con este build: evita bucles de recarga
    if (Swal.isVisible()) { pendingBuild = b; $('#upd').prop('hidden', false); verTag(); return; } // no interrumpir un formulario
    applyUpdate(b);
  }
  $(document).ajaxComplete(function (e, xhr) { newBuild(xhr.getResponseHeader('X-App-Build')); });
  $('#updbtn').on('click', function () { applyUpdate(pendingBuild); });
  window.addEventListener('hashchange', function () { if (pendingBuild && !Swal.isVisible()) { applyUpdate(pendingBuild); } });
  if (navigator.serviceWorker) {
    navigator.serviceWorker.addEventListener('message', function (e) { if (e.data && e.data.type === 'sw-updated') { newBuild(e.data.build); } });
  }

  // ---------- API ----------
  // Algunos PHP/SQLite devuelven ids y montos como texto ("2"); se pasan a número para comparar y sumar bien
  var NUMK = /^(id|person_id|loan_id|account_id|payment_id|transfer_id|principal|amount|installments|opening|credit_limit|saldo|deuda|cupo_disponible)$/;
  function numify(o) {
    if (Array.isArray(o)) { o.forEach(numify); }
    else if (o && typeof o === 'object') {
      Object.keys(o).forEach(function (k) { var x = o[k]; if (typeof x === 'string' && NUMK.test(k) && /^-?\d+$/.test(x)) { o[k] = parseInt(x, 10); } else if (x && typeof x === 'object') { numify(x); } });
    }
    return o;
  }
  function api(method, route, data) {
    var dfd = $.Deferred(), isGet = method === 'GET', payload = data;
    if (method === 'POST' && QUEUEABLE.test(route)) { payload = $.extend({ cid: newCid() }, data); }
    $.ajax({
      url: API + '?r=' + route, method: method, data: payload ? JSON.stringify(payload) : undefined, timeout: 12000,
      contentType: 'application/json', dataType: 'json', headers: { 'X-Requested-With': 'XMLHttpRequest' }
    }).done(function (d, st, xhr) {
      numify(d);
      if (net !== 'ok') { net = 'ok'; renderBanner(); }
      if (isGet && route !== 'me' && route.indexOf('passkey') !== 0) { cacheAt = Date.now(); Store.set('c:' + route, { at: cacheAt, d: d }); }
      dfd.resolve(d, st, xhr);
    }).fail(function (xhr) {
      if (isNetFail(xhr)) {
        noteFail(xhr, route);
        setNet(failState());
        if (isGet) {
          var c = (route === 'me' || route.indexOf('passkey') === 0) ? null : Store.get('c:' + route);
          if (c) { cacheAt = c.at; renderBanner(); dfd.resolve(numify(c.d), 'cache', xhr); return; }
        } else if (QUEUEABLE.test(route)) {
          enqueue(method, route, payload);
          dfd.resolve({ ok: true, pendiente: true, texto: 'Guardado en el teléfono. Se sincronizará cuando haya conexión.' }, 'queued', xhr);
          return;
        }
      } else if (xhr.status === 401 && route !== 'login' && route.indexOf('passkey') !== 0) { login(); }
      dfd.reject(xhr);
    });
    return dfd.promise();
  }
  function errText(xhr) {
    if (xhr.responseJSON && xhr.responseJSON.error) { return xhr.responseJSON.error; }
    if (xhr.status === 0) { return navigator.onLine === false ? 'Sin internet y sin datos guardados' : 'El servidor no responde'; }
    return xhr.status >= 500 ? 'Error del servidor' : 'Error inesperado';
  }

  // Envía la cola en orden. Si falla la red se detiene (se reintenta sola); si el servidor rechaza un cambio, queda marcado.
  function sync() {
    var q0 = outbox();
    if (syncing || !q0.length) { return; }
    syncing = true; renderBanner();
    var done = 0;
    function finish() {
      syncing = false; renderBanner();
      if (done) { toast(done + (done === 1 ? ' cambio sincronizado' : ' cambios sincronizados')); reload(); }
    }
    (function next() {
      var item = outbox().filter(function (x) { return !x.err; })[0];
      if (!item) { finish(); return; }
      $.ajax({
        url: API + '?r=' + item.route, method: item.method, data: item.data ? JSON.stringify(item.data) : undefined, timeout: 15000,
        contentType: 'application/json', dataType: 'json', headers: { 'X-Requested-With': 'XMLHttpRequest' }
      }).done(function () {
        saveOutbox(outbox().filter(function (x) { return x.id !== item.id; })); done++; setNet('ok'); next();
      }).fail(function (xhr) {
        if (isNetFail(xhr)) { noteFail(xhr, item.route); setNet(failState()); finish(); }
        else if (xhr.status === 401) { finish(); login(); }
        else if (xhr.status === 404 && item.method === 'DELETE') { saveOutbox(outbox().filter(function (x) { return x.id !== item.id; })); next(); }
        else { saveOutbox(outbox().map(function (x) { if (x.id === item.id) { x.err = errText(xhr); } return x; })); next(); }
      });
    })();
  }
  function showOutbox() {
    var q = outbox(), h = '<div class="card">';
    if (!q.length) { h += '<div class="empty" style="padding:18px">' + ic('check') + '<p>Todo sincronizado</p></div>'; }
    q.forEach(function (op) {
      h += '<div class="item" style="cursor:default"><div class="main"><div class="t">' + esc(opLabel(op)) + '</div><div class="s ' + (op.err ? 'bad' : '') + '">' + esc(op.err || ('Guardado ' + new Date(op.at).toLocaleString('es-CO', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }))) + '</div></div><a href="#" data-act="dropop" data-id="' + esc(op.id) + '" style="color:var(--danger);font-size:var(--fs-sm)">descartar</a></div>';
    });
    h += '</div><p class="hint">' + (net === 'ok' ? 'Hay conexión: se envían solos.' : (net === 'offline' ? 'Sin internet: se enviarán al volver la conexión.' : 'El servidor no responde: se reintenta cada 20 s.')) + '</p>';
    Sheet.fire({ title: 'Por sincronizar', html: h, showCancelButton: true, confirmButtonText: 'Sincronizar ahora', cancelButtonText: 'Cerrar', showConfirmButton: q.length > 0 })
      .then(function (r) { if (r.isConfirmed) { saveOutbox(outbox().map(function (x) { delete x.err; return x; })); sync(); } });
  }
  // Reintento automático: cada 20 s mientras haya cambios pendientes o no haya conexión
  setInterval(function () {
    if (net === 'ok' && !outbox().length) { return; }
    $.ajax({ url: API + '?r=me', method: 'GET', timeout: 8000, dataType: 'json', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
      .done(function (d) { var was = net; setNet('ok'); if (d.autenticado) { sync(); if (was !== 'ok' && S.loaded && !outbox().length) { reload(); } } })
      .fail(function (xhr) { if (isNetFail(xhr)) { setNet(failState()); } });
  }, 20000);

  // ---------- Hojas (SweetAlert2) ----------
  var CLS = { popup: 'sheet', title: 'sheet-title', htmlContainer: 'sheet-body', confirmButton: 'btn primary', cancelButton: 'btn', denyButton: 'btn danger', input: 'sheet-input' };
  var Sheet = Swal.mixin({
    buttonsStyling: false, reverseButtons: true, customClass: CLS,
    position: window.matchMedia('(max-width: 640px)').matches ? 'bottom' : 'center',
    showClass: { popup: 'sheet-in' }, hideClass: { popup: 'sheet-out' }
  });
  function toast(msg, icon) { Swal.fire({ toast: true, position: 'top', icon: icon || 'success', titleText: msg, showConfirmButton: false, timer: 2600 }); }
  function fail(xhr) { if (xhr.status !== 401) { toast(errText(xhr), 'error'); } }
  function danger(title, text, btn) {
    return Sheet.fire({ title: title, text: text, showCancelButton: true, confirmButtonText: btn || 'Sí, eliminar', cancelButtonText: 'Cancelar', customClass: $.extend({}, CLS, { confirmButton: 'btn danger' }) });
  }

  var loginCb = null;
  function loginErr(msg) {
    var $e = $('#loginerr');
    $e.text(msg).prop('hidden', false).removeClass('shake');
    void $e[0].offsetWidth; // reinicia la animación
    $e.addClass('shake');
  }
  function loginDone() {
    S.loginOpen = false;
    $('#login').prop('hidden', true);
    $('#pw').val('').attr('type', 'password');
    $('#pwtoggle').text('Ver');
    S.loaded = false;
    var cb = loginCb; loginCb = null;
    if (typeof cb === 'function') { cb(); }
    if (curSpace) { S.termsPending = true; checkTerms(); }
    route(); sync();
  }
  // ---------- Términos (solo espacios): se aceptan una vez por versión del texto ----------
  function checkTerms() {
    api('GET', 'me').done(function (d) {
      if (d.terminos_pendientes) { S.termsPending = true; termsSheet(); return; }
      var was = S.termsPending; S.termsPending = false;
      if (was && S.loaded) { route(); }
    }).fail(function () { S.termsPending = false; });
  }
  function termsSheet() {
    Sheet.fire({
      title: 'Antes de seguir', allowOutsideClick: false, allowEscapeKey: false, showCancelButton: true, confirmButtonText: 'Aceptar', cancelButtonText: 'Cerrar sesión',
      html: '<p>Lee los <a href="legal.php?p=terminos" target="_blank" rel="noopener">términos</a> y la <a href="legal.php?p=privacidad" target="_blank" rel="noopener">política de tratamiento de datos</a>.</p><label class="wacheck"><input type="checkbox" id="t_ok"> <span>Soy mayor de 18 años y acepto los términos y la política de datos</span></label>',
      showLoaderOnConfirm: true,
      preConfirm: function () {
        if (!$('#t_ok').is(':checked')) { Swal.showValidationMessage('Marca la casilla para aceptar'); return false; }
        return api('POST', 'terms/accept', { acepta: true }).then(null, function (xhr) { Swal.showValidationMessage(errText(xhr)); });
      }
    }).then(function (r) {
      if (r.isConfirmed) { S.termsPending = false; route(); }
      else if (r.dismiss === Swal.DismissReason.cancel) { actions.logout(); }
    });
  }
  // Pantalla de entrada (a pantalla completa). onOk se ejecuta al entrar bien.
  function login(onOk) {
    if (S.loginOpen) { return; }
    S.loginOpen = true;
    loginCb = onOk || null;
    Swal.close();
    $('#loginerr').prop('hidden', true);
    $('#loginpk').prop('hidden', !pkReady());
    $('#space').val(curSpace);
    adminMode(false);
    $('#login').prop('hidden', false);
    setTimeout(function () { $('#pw').trigger('focus'); }, 120);
  }
  // "Panel administrativo" desde la entrada: solo con la contraseña del dueño (espacio principal)
  var wantAdmin = false;
  function adminMode(on) {
    wantAdmin = on;
    $('#spacewrap').prop('hidden', on);
    $('#adminlink').text(on ? 'Volver a entrar a un espacio' : 'Panel administrativo');
    $('#loginbtn').text(on ? 'Entrar al panel' : 'Entrar');
    $('.loginsub').text(on ? 'Administración de espacios' : 'Tus préstamos, siempre al día');
  }
  $('#adminlink').on('click', function () { adminMode(!wantAdmin); $('#pw').trigger('focus'); });
  $('#forgotlink').on('click', function () {
    Sheet.fire({
      title: 'Recuperar contraseña', input: 'text', inputValue: $.trim($('#space').val()), inputPlaceholder: 'Tu usuario (espacio)', inputAttributes: { autocapitalize: 'none', spellcheck: 'false' },
      html: '<p class="hint" style="margin:0">Te enviamos un enlace al correo registrado en tu espacio. Si eres el administrador, tu contraseña se cambia en el servidor (config.php).</p>',
      showCancelButton: true, confirmButtonText: 'Enviar enlace', cancelButtonText: 'Cancelar', showLoaderOnConfirm: true,
      preConfirm: function (u) {
        if (!$.trim(u)) { Swal.showValidationMessage('Escribe tu usuario'); return false; }
        return api('POST', 'recover', { espacio: $.trim(u) }).then(null, function (xhr) { Swal.showValidationMessage(errText(xhr)); });
      }
    }).then(function (r) { if (r.isConfirmed && r.value) { Sheet.fire({ title: 'Revisa tu correo', text: r.value.texto, confirmButtonText: 'Listo' }); } });
  });
  // Enlace del correo (?t=...): crear la contraseña y entrar
  var setToken = null;
  function tokenMode(info) {
    S.loginOpen = true;
    $('#spacewrap, #loginpk, #adminlink, #forgotlink').prop('hidden', true);
    $('#pw2wrap').prop('hidden', false);
    $('#termswrap').prop('hidden', !info.pide_terminos); $('#terms').prop('checked', false);
    $('#loginform h1').text('Hola, ' + String(info.nombre).split(' ')[0]);
    $('.loginsub').text((info.tipo === 'invite' ? 'Crea tu contraseña para tu espacio ' : 'Crea una contraseña nueva para tu espacio ') + info.usuario);
    $('#pw').attr({ placeholder: 'Contraseña nueva (mín. 6)', autocomplete: 'new-password' });
    $('#loginbtn').text('Guardar y entrar');
    $('#loginerr').prop('hidden', true);
    $('#login').prop('hidden', false);
    setTimeout(function () { $('#pw').trigger('focus'); }, 120);
  }
  function startFromToken(t) {
    setToken = t;
    history.replaceState(null, '', location.pathname + '#/inicio'); // el enlace no queda en el historial ni en la barra
    $('#login').prop('hidden', false);
    api('POST', 'token', { token: t }).done(tokenMode).fail(function (xhr) {
      setToken = null; S.loginOpen = false; login(); loginErr(errText(xhr));
    });
  }
  $('#loginform').on('submit', function (e) {
    e.preventDefault();
    var pw = $('#pw').val();
    if (setToken) {
      if (String(pw).length < 6) { loginErr('La contraseña debe tener al menos 6 caracteres'); return; }
      if (pw !== $('#pw2').val()) { loginErr('Las contraseñas no coinciden'); return; }
      var ask = !$('#termswrap').prop('hidden');
      if (ask && !$('#terms').is(':checked')) { loginErr('Marca la casilla para aceptar los términos y la política de datos'); return; }
      var $s = $('#loginbtn').addClass('loginbtn-load').text('Guardando…');
      api('POST', 'token/password', { token: setToken, password: pw, acepta: ask }).done(function (r) {
        setToken = null; $('#pw2').val(''); $('#pw2wrap, #termswrap').prop('hidden', true);
        $('#loginform h1').text('Cobro'); $('#pw').attr({ placeholder: 'Contraseña', autocomplete: 'current-password' }); $('#forgotlink, #adminlink').prop('hidden', false);
        setSpace(r.espacio.slug, r.espacio.name, false);
        toast('Contraseña creada. ¡Bienvenido!');
        loginDone();
      }).fail(function (xhr) { loginErr(errText(xhr)); }).always(function () { $s.removeClass('loginbtn-load').text(setToken ? 'Guardar y entrar' : 'Entrar'); });
      return;
    }
    if (!pw) { loginErr('Escribe tu contraseña'); return; }
    var $b = $('#loginbtn').addClass('loginbtn-load').text('Entrando…');
    $('#loginerr').prop('hidden', true);
    var sp = wantAdmin ? '' : $.trim($('#space').val());
    var goAdmin = wantAdmin;
    api('POST', 'login', { password: pw, espacio: sp }).done(function (r) {
      setSpace(r.espacio ? r.espacio.slug : '', r.espacio ? r.espacio.name : '', !r.espacio);
      if (goAdmin) { history.replaceState(null, '', location.pathname + location.search + '#/admin'); }
      loginDone();
    }).fail(function (xhr) {
      loginErr(errText(xhr));
      $('#pw').trigger('select');
    }).always(function () { $b.removeClass('loginbtn-load').text(wantAdmin ? 'Entrar al panel' : 'Entrar'); });
  });
  $('#pwtoggle').on('click', function () {
    var show = $('#pw').attr('type') === 'password';
    $('#pw').attr('type', show ? 'text' : 'password');
    $(this).text(show ? 'Ocultar' : 'Ver').attr('aria-label', show ? 'Ocultar contraseña' : 'Mostrar contraseña');
  });
  $('#loginpk').on('click', function () {
    pkUnlock().done(loginDone).fail(function (e) { if (e !== 'cancel') { loginErr(e); } });
  });

  // ---------- Face ID (WebAuthn) ----------
  // El identificador de la credencial se guarda fuera del prefijo de caché: es público y sobrevive al cierre de sesión.
  var PK_KEY = 'cobro.pk';
  function pkId() { try { return localStorage.getItem(PK_KEY) || ''; } catch (e) { return ''; } }
  function pkSet(id) {
    try {
      if (id) { localStorage.setItem(PK_KEY, id); localStorage.setItem(PK_KEY + 'space', curSpace); } else { localStorage.removeItem(PK_KEY); localStorage.removeItem(PK_KEY + 'space'); }
    } catch (e) { /* sin almacenamiento */ }
  }
  function pkSpace() { try { return localStorage.getItem(PK_KEY + 'space') || ''; } catch (e) { return ''; } }
  function pkSupported() { return !!(window.PublicKeyCredential && navigator.credentials && window.isSecureContext); }
  function pkReady() { return pkSupported() && !!pkId(); }
  function b64uEnc(buf) { var b = new Uint8Array(buf), s = '', i; for (i = 0; i < b.length; i++) { s += String.fromCharCode(b[i]); } return btoa(s).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, ''); }
  function b64uDec(s) { s = String(s).replace(/-/g, '+').replace(/_/g, '/'); while (s.length % 4) { s += '='; } var r = atob(s), a = new Uint8Array(r.length), i; for (i = 0; i < r.length; i++) { a[i] = r.charCodeAt(i); } return a.buffer; }
  function pkErr(e) {
    if (e && (e.name === 'NotAllowedError' || e.name === 'AbortError')) { return 'cancel'; }
    return (e && e.message) || 'No se pudo usar Face ID';
  }

  // Activa Face ID en este dispositivo (requiere sesión iniciada)
  function pkEnable() {
    var d = $.Deferred();
    api('GET', 'passkey/register-options').done(function (o) {
      navigator.credentials.create({ publicKey: {
        challenge: b64uDec(o.challenge), rp: o.rp, user: { id: b64uDec(o.user.id), name: o.user.name, displayName: o.user.displayName },
        pubKeyCredParams: [{ type: 'public-key', alg: -7 }], timeout: o.timeout, attestation: 'none',
        authenticatorSelection: { authenticatorAttachment: 'platform', residentKey: 'preferred', userVerification: 'required' },
        excludeCredentials: (o.exclude || []).map(function (id) { return { type: 'public-key', id: b64uDec(id) }; })
      } }).then(function (c) {
        return api('POST', 'passkey/register', { id: b64uEnc(c.rawId), clientDataJSON: b64uEnc(c.response.clientDataJSON), attestationObject: b64uEnc(c.response.attestationObject) })
          .done(function (r) { pkSet(r.id); d.resolve(); }).fail(function (xhr) { d.reject(errText(xhr)); });
      }, function (e) { d.reject(pkErr(e)); });
    }).fail(function (xhr) { d.reject(errText(xhr)); });
    return d.promise();
  }

  // Pide Face ID. Con servidor: valida la firma y abre sesión. Sin servidor/internet: solo desbloquea la app con los datos guardados.
  function pkUnlock() {
    var d = $.Deferred(), id = pkId();
    function ask(challenge, rpId) {
      var pub = { challenge: challenge, timeout: 60000, userVerification: 'required', allowCredentials: [{ type: 'public-key', id: b64uDec(id) }] };
      if (rpId) { pub.rpId = rpId; }
      return navigator.credentials.get({ publicKey: pub });
    }
    function localOnly() {
      ask(crypto.getRandomValues(new Uint8Array(32)).buffer).then(function () { setSpace(sp); d.resolve({ local: true }); }, function (e) { d.reject(pkErr(e)); });
    }
    if (!id || !pkSupported()) { return d.reject('Face ID no disponible').promise(); }
    var sp = pkSpace();
    api('GET', 'passkey/options&espacio=' + encodeURIComponent(sp)).done(function (o) {
      if (!o.allow || o.allow.indexOf(id) === -1) { pkSet(''); d.reject('Face ID ya no está activo en el servidor; entra con la contraseña'); return; }
      ask(b64uDec(o.challenge), o.rpId).then(function (a) {
        api('POST', 'passkey/login', { espacio: sp, id: b64uEnc(a.rawId), clientDataJSON: b64uEnc(a.response.clientDataJSON), authenticatorData: b64uEnc(a.response.authenticatorData), signature: b64uEnc(a.response.signature) })
          .done(function () { setSpace(sp); d.resolve({ local: false }); })
          .fail(function (xhr) { if (isNetFail(xhr)) { setSpace(sp); d.resolve({ local: true }); } else { d.reject(errText(xhr)); } });
      }, function (e) { d.reject(pkErr(e)); });
    }).fail(function (xhr) { if (isNetFail(xhr)) { localOnly(); } else { d.reject(errText(xhr)); } });
    return d.promise();
  }

  // Pantalla de bloqueo
  var locked = false, hiddenAt = 0, booted = false;
  function lockUI(on, msg) {
    locked = on;
    $('#lock').prop('hidden', !on);
    $('body').toggleClass('islocked', on);
    if (on) { $('#lockmsg').text(msg || 'Desbloquea para ver tus cobros'); }
  }
  function tryUnlock(silent) {
    pkUnlock().done(function () { lockUI(false); if (!booted) { booted = true; boot(); } else if (net === 'ok') { reload(); } })
      .fail(function (e) { if (e === 'cancel') { if (!silent) { $('#lockmsg').text('Cancelado. Toca para intentar de nuevo'); } } else { $('#lockmsg').text(e); } });
  }

  // ---------- Datos ----------
  var PREFS0 = { default_rate: 10, default_periodicity: 'mensual', default_installments: 2, default_account_id: null, last_periodicity: null, last_installments: null, last_account_id: null };
  function optional(p) { var d = $.Deferred(); p.done(function (x) { d.resolve(x); }).fail(function () { d.resolve(null); }); return d.promise(); }
  function load() {
    return $.when(api('GET', 'summary'), api('GET', 'persons'), api('GET', 'loans'), api('GET', 'reminders'), api('GET', 'accounts'), optional(api('GET', 'settings'))).done(function (a, b, c, d, e, f) {
      S.summary = a[0].resumen; S.persons = b[0].personas; S.loans = c[0].prestamos; S.rem = d[0].recordatorios; S.accounts = e[0].cuentas; S.loaded = true;
      S.prefs = $.extend({}, PREFS0, f && f.ajustes ? f.ajustes : {});
      applyOutbox();
    });
  }
  // Valores para un préstamo nuevo: la última opción usada; si nunca se usó, la configurada
  function loanDefaults() {
    var p = S.prefs || PREFS0;
    var per = p.last_periodicity != null ? p.last_periodicity : p.default_periodicity;
    var n = p.last_installments != null ? p.last_installments : p.default_installments;
    var acc = p.last_account_id != null ? p.last_account_id : p.default_account_id;
    return { rate: p.default_rate, per: per || 'mensual', n: per === '0' ? '' : (n || DEF_N[per] || 2), acc: acc == null ? '' : acc };
  }
  function reload() { return load().done(route).fail(fail); }
  function openLoans() { return S.loans.filter(function (l) { return l.calculo.estado !== 'pagado'; }); }
  function remOf(pid) { return S.rem.filter(function (r) { return r.person_id === pid; })[0]; }
  function accOptions(selected, none) {
    var h = none ? '<option value="">' + esc(none) + '</option>' : '';
    S.accounts.forEach(function (a) { h += '<option value="' + a.id + '"' + (String(a.id) === String(selected) ? ' selected' : '') + '>' + esc(a.name) + '</option>'; });
    return h;
  }

  // ---------- Router ----------
  function setTab(t) { $('#tabbar a').removeClass('on').filter('[data-tab="' + t + '"]').addClass('on'); }
  function skeleton() {
    $view.html('<div class="sk" style="height:46px;width:60%;margin:6px 0 16px"></div><div class="sk" style="height:178px"></div><div class="kpis"><div class="sk" style="height:64px"></div><div class="sk" style="height:64px"></div></div>');
  }
  function noData(xhr) {
    $view.html('<div class="card empty" style="margin-top:40px">' + ic('alert') + '<p><b>' + esc(errText(xhr)) + '</b><br>Aún no hay datos guardados en este teléfono.</p><button class="btn primary" data-act="refresh">Reintentar</button></div>');
  }
  function route() {
    var parts = (location.hash || '#/inicio').replace(/^#\/?/, '').split('/'), name = parts[0] || 'inicio';
    if (name === 'nuevo') { S.openNew = true; history.replaceState(null, '', location.pathname + location.search + '#/inicio'); name = 'inicio'; }
    setTab(name === 'persona' ? 'personas' : name === 'cuenta' ? 'yo' : name);
    window.scrollTo(0, 0);
    if (!S.loaded) { skeleton(); load().done(function () { render(name, parts); }).fail(noData); } else { render(name, parts); }
  }
  function render(name, parts) {
    if (name === 'personas') { people(); }
    else if (name === 'cobros') { cobros(); }
    else if (name === 'yo') { yo(); }
    else if (name === 'persona') { personView(parseInt(parts[1], 10)); }
    else if (name === 'cuenta') { accountView(parseInt(parts[1], 10)); }
    else if (name === 'mas') { more(); }
    else if (name === 'admin') { adminView(); }
    else { home(); }
    if (S.openNew) { S.openNew = false; setTimeout(function () { newLoan(''); }, 250); }
    // Guía de bienvenida: sola para quien empieza (espacio sin personas) y una sola vez por espacio
    if (!tourAsked && !S.termsPending && !tourDone() && S.persons && !S.persons.length && !S.openNew) {
      tourAsked = true;
      setTimeout(function () { if (!Swal.isVisible() && !locked && !S.loginOpen) { startTour(); } }, 900);
    }
  }

  // ---------- Guía de bienvenida ----------
  var tourAsked = false, tourAt = 0, TOUR = [];
  function tourKey() { return 'cobro.tour.' + (curSpace || 'main'); }
  function tourDone() { try { return localStorage.getItem(tourKey()) === '1'; } catch (e) { return true; } }
  function tourSteps() {
    var first = S.spaceName ? String(S.spaceName).split(' ')[0] : '';
    var st = [
      { title: 'Hola' + (first ? ', ' + first : '') + ' 👋', text: 'Te muestro en un minuto todo lo que hay en Cobro: dónde registrar préstamos, cómo cobrar y cómo llevar tu dinero. Puedes saltar la guía cuando quieras.', icon: 'coins' },
      { route: 'inicio', sel: '#fab', title: 'El botón +', text: 'Desde aquí registras todo: un préstamo nuevo (con cuotas y de dónde salió el dinero), un abono que te hicieron, un gasto, un ingreso o una transferencia entre tus cuentas.' },
      { route: 'inicio', sel: '#tabbar [data-tab="inicio"]', title: 'Inicio', text: 'Tu tablero: cuánto te deben (capital e intereses), el % que ya recuperaste, la gráfica de lo prestado y cobrado por día, semana o mes, los próximos vencimientos y quién te debe más.' },
      { route: 'personas', sel: '#tabbar [data-tab="personas"]', title: 'Personas', text: 'Todas las personas a las que les prestas. Búscalas y fíltralas; al tocar una ves sus préstamos, el plan de cuotas, los abonos y puedes escribirle o llamarla.' },
      { route: 'cobros', sel: '#tabbar [data-tab="cobros"]', title: 'Cobros', text: 'Lo pendiente, quién no ha abonado este mes y la lista para recordar. El mensaje de WhatsApp sale listo: lo revisas, lo cambias si quieres y hasta puedes incluir el historial mes a mes.' },
      { route: 'yo', sel: '#tabbar [data-tab="yo"]', title: 'Yo', text: 'Tu dinero: cuentas, tarjetas, gastos e ingresos del mes y tu patrimonio. Aquí también eliges los valores por defecto del préstamo (interés, cuotas y fuente) y los datos para que te paguen.' },
      { route: 'inicio', sel: '#view a[href="#/mas"]', title: 'Más', text: 'Tema claro u oscuro, Face ID para entrar, sincronización, importar préstamos, copia de seguridad, instalar la app en tu teléfono y cerrar sesión.' }
    ];
    if (S.isAdmin) { st.push({ route: 'inicio', sel: '#view a[href="#/admin"]', title: 'Panel administrativo', text: 'Solo tú lo ves: crea espacios para otras personas, envíales el enlace para su contraseña y adminístralos.' }); }
    st.push({ title: 'Funciona hasta sin internet', text: 'Si te quedas sin señal, la app sigue abierta con tus datos y guarda lo que registres para enviarlo después. ¡Empieza registrando tu primer préstamo con el botón +!', icon: 'check', last: true });
    return st;
  }
  function startTour() {
    TOUR = tourSteps(); tourAt = 0;
    if (!$('#tour').length) {
      $('body').append('<div id="tour" class="tour" role="dialog" aria-modal="true" aria-live="polite"><div class="tourblock"></div><div class="tourspot"></div>' +
        '<div class="tourcard"><div class="tourhead"><span class="tourico"></span><span class="tourstep"></span></div><h3 class="tourtitle"></h3><p class="tourtext"></p>' +
        '<div class="tourdots"></div><div class="tourbtns"><button type="button" class="lnk" data-tour="skip">Saltar</button><span style="flex:1"></span>' +
        '<button type="button" class="btn sm" data-tour="prev">Atrás</button><button type="button" class="btn sm primary" data-tour="next">Siguiente</button></div></div></div>');
    }
    $('#tour').prop('hidden', false);
    showTourStep();
  }
  function endTour() {
    try { localStorage.setItem(tourKey(), '1'); } catch (e) { /* sin almacenamiento */ }
    $('#tour').prop('hidden', true);
    if (location.hash !== '#/inicio') { location.hash = '#/inicio'; }
  }
  function placeTour(el) {
    var $c = $('#tour .tourcard'), $s = $('#tour .tourspot'), vh = window.innerHeight;
    if (!el) { $s.addClass('none'); $c.css({ top: '', bottom: '' }).addClass('center'); return; }
    var r = el.getBoundingClientRect(), pad = 8;
    $s.removeClass('none').css({ top: r.top - pad, left: r.left - pad, width: r.width + pad * 2, height: r.height + pad * 2 });
    $c.removeClass('center');
    if (r.top + r.height / 2 > vh / 2) { $c.css({ top: '', bottom: Math.max(12, vh - r.top + 18) }); } else { $c.css({ bottom: '', top: r.bottom + 18 }); }
  }
  function showTourStep() {
    var s = TOUR[tourAt], n = TOUR.length;
    $('#tour .tourstep').text((tourAt + 1) + ' de ' + n);
    $('#tour .tourtitle').text(s.title);
    $('#tour .tourtext').text(s.text);
    $('#tour .tourico').html(s.icon ? ic(s.icon) : '').toggle(!!s.icon);
    $('#tour .tourdots').html(TOUR.map(function (x, i) { return '<i class="' + (i === tourAt ? 'on' : '') + '"></i>'; }).join(''));
    $('#tour [data-tour="prev"]').prop('hidden', tourAt === 0);
    $('#tour [data-tour="next"]').text(s.last ? '¡Empezar!' : 'Siguiente');
    $('#tour [data-tour="skip"]').prop('hidden', !!s.last);
    function go() { placeTour(s.sel ? document.querySelector(s.sel) : null); }
    if (s.route && location.hash !== '#/' + s.route) { location.hash = '#/' + s.route; setTimeout(go, 450); } else { go(); }
  }
  $(document).on('click', '[data-tour]', function () {
    var a = $(this).data('tour');
    if (a === 'skip') { endTour(); return; }
    if (a === 'prev' && tourAt > 0) { tourAt--; showTourStep(); return; }
    if (a === 'next') { if (tourAt >= TOUR.length - 1) { endTour(); } else { tourAt++; showTourStep(); } }
  });
  $(document).on('keydown', function (e) { if (e.key === 'Escape' && $('#tour').length && !$('#tour').prop('hidden')) { endTour(); } });
  $(window).on('resize', function () { if ($('#tour').length && !$('#tour').prop('hidden')) { var s = TOUR[tourAt]; placeTour(s && s.sel ? document.querySelector(s.sel) : null); } });

  // ---------- Piezas ----------
  function kpi(icon, cls, v, k, extra) { return '<div class="kpi"><span class="chip ' + cls + '">' + ic(icon, 'sm') + '</span><div style="min-width:0"><div class="v num">' + esc(v) + '</div><div class="k">' + esc(k) + (extra || '') + '</div></div></div>'; }
  function appbar(title, sub, right) { return '<header class="appbar"><div><h1>' + esc(title) + '</h1>' + (sub ? '<div class="sub">' + esc(sub) + '</div>' : '') + '</div><div class="row" style="display:flex;gap:8px">' + (right || '') + '</div></header>'; }
  function delta(cur, prev) {
    if (!cur && !prev) { return '<span class="delta flat">—</span>'; }
    if (!prev) { return '<span class="delta up">▲ nuevo</span>'; }
    var p = Math.round((cur - prev) / prev * 100);
    if (p === 0) { return '<span class="delta flat">= 0%</span>'; }
    return '<span class="delta ' + (p > 0 ? 'up' : 'down') + '">' + (p > 0 ? '▲ +' : '▼ ') + p + '%</span>';
  }
  function smooth(pts) {
    var d = 'M' + pts[0][0].toFixed(1) + ',' + pts[0][1].toFixed(1), i, a, b, cx;
    for (i = 1; i < pts.length; i++) { a = pts[i - 1]; b = pts[i]; cx = (a[0] + b[0]) / 2; d += ' C' + cx.toFixed(1) + ',' + a[1].toFixed(1) + ' ' + cx.toFixed(1) + ',' + b[1].toFixed(1) + ' ' + b[0].toFixed(1) + ',' + b[1].toFixed(1); }
    return d;
  }
  function areaChart(m) {
    if (m.length === 1) { m = [$.extend({}, m[0], { label: '' }), m[0]]; }
    var W = 320, H = 132, pl = 8, pr = 8, pt = 12, pb = 22, n = m.length, i, max = 1, step = Math.max(1, Math.ceil(n / 7));
    m.forEach(function (x) { max = Math.max(max, x.cobrado, x.prestado); });
    function X(k) { return pl + k * (W - pl - pr) / (n - 1); }
    function Y(v) { return pt + (1 - v / max) * (H - pt - pb); }
    var pc = m.map(function (x, k) { return [X(k), Y(x.cobrado)]; }), pp = m.map(function (x, k) { return [X(k), Y(x.prestado)]; });
    var base = H - pb, line = smooth(pc);
    var area = line + ' L' + pc[n - 1][0].toFixed(1) + ',' + base + ' L' + pc[0][0].toFixed(1) + ',' + base + ' Z';
    var s = '<svg viewBox="0 0 ' + W + ' ' + H + '" role="img" aria-label="Prestado y cobrado de los últimos meses"><defs><linearGradient id="gA" x1="0" y1="0" x2="0" y2="1"><stop offset="0" style="stop-color:var(--brand);stop-opacity:.38"/><stop offset="1" style="stop-color:var(--brand);stop-opacity:0"/></linearGradient></defs><g class="grid">';
    for (i = 0; i < 4; i++) { var gy = pt + i * (base - pt) / 3; s += '<line x1="' + pl + '" x2="' + (W - pr) + '" y1="' + gy.toFixed(1) + '" y2="' + gy.toFixed(1) + '"/>'; }
    s += '</g><path class="area" d="' + area + '" fill="url(#gA)"/><path class="ln b" d="' + smooth(pp) + '"/><path class="ln a" style="--len:1000" d="' + line + '"/>';
    s += '<circle class="dot" cx="' + pc[n - 1][0].toFixed(1) + '" cy="' + pc[n - 1][1].toFixed(1) + '" r="4.5"/>';
    m.forEach(function (x, k) {
      if (k % step !== 0 && k !== n - 1) { return; }
      if (k !== n - 1 && n - 1 - k <= step / 2) { return; } // no pisar la última etiqueta
      s += '<text class="mon" x="' + X(k).toFixed(1) + '" y="' + (H - 5) + '">' + esc(x.label) + '</text>';
    });
    return s + '</svg>';
  }
  // Métricas por periodo: Día · Semana · Mes y últimos 1 · 3 · 6 meses (se recuerda la elección)
  function statPref(k, def, ok) { try { var v = localStorage.getItem('cobro.' + k); return ok.indexOf(v) !== -1 ? v : def; } catch (e) { return def; } }
  S.gran = statPref('gran', 'mes', ['dia', 'semana', 'mes']);
  S.meses = statPref('meses', '6', ['1', '3', '6']);
  function statsShell() {
    function seg(act, v, l, cur) { return '<button data-act="' + act + '" data-val="' + v + '" class="' + (cur === v ? 'on' : '') + '">' + l + '</button>'; }
    return '<div class="sec"><h2>Movimiento</h2></div><div class="card chart"><div class="statctl"><div class="seg">' +
      seg('gran', 'dia', 'Día', S.gran) + seg('gran', 'semana', 'Semana', S.gran) + seg('gran', 'mes', 'Mes', S.gran) + '</div><div class="seg">' +
      seg('rango', '1', '1M', S.meses) + seg('rango', '3', '3M', S.meses) + seg('rango', '6', '6M', S.meses) + '</div></div><div id="statbody"><div class="sk" style="height:170px;margin-top:10px"></div></div></div>';
  }
  function statLabel(k) {
    var a = k.split('-');
    if (S.gran === 'mes') { return new Date(+a[0], a[1] - 1, 1).toLocaleDateString('es-CO', { month: 'short' }).replace('.', ''); }
    if (S.gran === 'semana') { return +a[2] + ' ' + new Date(+a[0], a[1] - 1, 1).toLocaleDateString('es-CO', { month: 'short' }).replace('.', ''); }
    return String(+a[2]);
  }
  function loadStats() {
    var gran = S.gran, meses = S.meses;
    api('GET', 'stats&gran=' + gran + '&meses=' + meses).done(function (d) {
      if (gran !== S.gran || meses !== S.meses || !$('#statbody').length) { return; }
      var pts = d.serie.map(function (x) { return { label: statLabel(x.k), cobrado: x.cobrado, prestado: x.prestado }; });
      var per = meses === '1' ? 'último mes' : 'últimos ' + meses + ' meses';
      $('#statbody').html('<div class="head"><div><b class="num">' + money(d.total.cobrado) + '</b>' + delta(d.total.cobrado, d.previo.cobrado) + '<small>cobrado · ' + per + '</small></div>' +
        '<div style="text-align:right"><b class="num" style="font-size:var(--fs-lg)">' + money(d.total.prestado) + '</b>' + delta(d.total.prestado, d.previo.prestado) + '<small>prestado</small></div></div>' +
        areaChart(pts) + '<div class="legend" style="justify-content:center;margin-top:4px"><span><i style="background:var(--brand)"></i>Cobrado</span><span><i style="background:var(--amber)"></i>Prestado</span><span style="color:var(--muted)">vs. periodo anterior</span></div>');
    }).fail(function () { $('#statbody').html('<p class="hint" style="text-align:center">Sin datos guardados para este periodo.</p>'); });
  }
  function chipIcon(icon, cls) { return '<span class="kpi chip ' + cls + '" style="width:40px;height:40px;border-radius:12px;display:grid;place-items:center;background:var(--surface-2);flex:none">' + ic(icon, 'sm') + '</span>'; }

  // ---------- Inicio ----------
  function home() {
    var r = S.summary, C = 213.63;
    var total = r.total_cobrado + r.total_por_cobrar, rec = total > 0 ? Math.round(r.total_cobrado / total * 100) : 0;
    var pm = r.por_mes || [], cur = pm.length ? pm[pm.length - 1] : { cobrado: 0, prestado: 0 }, prev = pm.length > 1 ? pm[pm.length - 2] : { cobrado: 0, prestado: 0 };
    var date = new Date().toLocaleDateString('es-CO', { weekday: 'long', day: 'numeric', month: 'long' });
    date = date.charAt(0).toUpperCase() + date.slice(1);
    var h = appbar('Resumen', (S.spaceName ? S.spaceName + ' · ' : '') + date, (S.isAdmin ? '<a class="iconbtn" href="#/admin" aria-label="Panel administrativo">' + ic('users') + '</a>' : '') + '<button class="iconbtn" data-act="refresh" aria-label="Actualizar">' + ic('refresh') + '</button><a class="iconbtn" href="#/mas" aria-label="Más">' + ic('grid') + '</a>');

    if (!S.persons.length) {
      $view.html(h + '<div class="card empty">' + ic('coins') + '<p><b>Aún no hay préstamos</b><br>Registra el primero y aquí verás tu tablero.</p><button class="btn primary" data-act="newloan" data-name="">Crear préstamo</button></div>');
      return;
    }

    h += '<section class="hero"><div class="lbl">Por cobrar</div><div class="big num" id="heroAmt">' + money(0) + '</div><div class="row">' +
      '<div class="pills"><span class="pill">Capital <b class="num">' + money(r.capital_pendiente) + '</b></span><span class="pill">Intereses <b class="num">' + money(r.interes_pendiente) + '</b></span></div>' +
      '<div class="ring"><svg viewBox="0 0 80 80"><circle class="bg" cx="40" cy="40" r="34" fill="none" stroke-width="8"/><circle class="fg" id="ringFg" cx="40" cy="40" r="34" fill="none" stroke-width="8" stroke-linecap="round" stroke-dasharray="' + C + '" stroke-dashoffset="' + C + '" data-off="' + (C * (1 - rec / 100)).toFixed(2) + '"/></svg><span>' + rec + '%</span><small>recuperado</small></div></div></section>';

    var pend = S.rem.filter(function (x) { return (x.atrasado || x.sin_abono_mes) && !x.enviado; }).length;
    if (pend > 0) {
      h += '<div class="card"><button class="item" data-act="gorec"><span class="kpi chip bad" style="width:40px;height:40px;border-radius:12px;display:grid;place-items:center;background:var(--danger-soft);color:var(--danger)">' + ic('bell', 'sm') + '</span><div class="main"><div class="t">' + pend + (pend === 1 ? ' persona por recordar' : ' personas por recordar') + '</div><div class="s">Atrasados o sin abono este mes</div></div>' + ic('chevron', 'sm') + '</button></div>';
    }

    h += '<div class="kpis">' + kpi('check', 'ok', money(r.total_cobrado), 'Cobrado total') + kpi('alert', r.vencidos ? 'bad' : 'brand', r.vencidos, 'Vencidos') +
      kpi('wallet', 'amb', money(cur.prestado), 'Prestado/mes', delta(cur.prestado, prev.prestado)) + kpi('users', 'brand', r.personas, 'Personas') + '</div>';
    h += '<div class="quick"><button class="btn primary" data-act="newloan" data-name="">' + ic('plus', 'sm') + ' Préstamo</button><button class="btn" data-act="quickpay">' + ic('coins', 'sm') + ' Abono</button></div>';

    h += statsShell();

    var due = openLoans().map(function (l) { return { l: l, d: nextDue(l) }; }).filter(function (x) { return x.d; }).sort(function (a, b) { return a.d.date < b.d.date ? -1 : 1; }).slice(0, 5);
    if (due.length) {
      h += '<div class="sec"><h2>Próximos vencimientos</h2><a href="#/cobros">Ver todo</a></div><div class="card">';
      due.forEach(function (x) {
        h += '<button class="item" data-act="person" data-id="' + x.l.person_id + '">' + av(x.l.person_name) + '<div class="main"><div class="t">' + esc(x.l.person_name) + '</div><div class="s ' + x.d.cls + '">' + esc(x.d.txt) + '</div></div><div class="amt num">' + money(x.l.calculo.total_adeudado) + '<small>#' + x.l.id + '</small></div></button>';
      });
      h += '</div>';
    }
    var top = r.mayores_deudores || [];
    if (top.length) {
      var max = top[0].debe || 1;
      h += '<div class="sec"><h2>Quién más debe</h2></div><div class="card bars">';
      top.forEach(function (t) { h += '<div class="bar"><span class="n">' + esc(t.persona) + '</span><span class="track"><span class="fill" style="display:block;width:0" data-w="' + Math.max(4, Math.round(t.debe / max * 100)) + '"></span></span><b class="num">' + money(t.debe) + '</b></div>'; });
      h += '</div>';
    }
    $view.html(h);
    loadStats();
    countUp($('#heroAmt'), r.total_por_cobrar);
    requestAnimationFrame(function () {
      requestAnimationFrame(function () {
        var fg = document.getElementById('ringFg'); if (fg) { fg.setAttribute('stroke-dashoffset', fg.getAttribute('data-off')); }
        $('.fill[data-w]').each(function () { this.style.width = this.getAttribute('data-w') + '%'; });
      });
    });
  }

  // ---------- Personas ----------
  function personRow(p) {
    var t = p.totales, sub = p.phone ? p.phone : (t.prestamos + (t.prestamos === 1 ? ' préstamo' : ' préstamos'));
    var amt = t.total_adeudado > 0 ? '<div class="amt num">' + money(t.total_adeudado) + (t.vencidos ? '<small style="color:var(--danger)">vencido</small>' : '<small>debe</small>') + '</div>' : '<span class="tag pagado">Al día</span>';
    return '<button class="item" data-act="person" data-id="' + p.id + '">' + av(p.name) + '<div class="main"><div class="t">' + esc(p.name) + '</div><div class="s">' + esc(sub) + '</div></div>' + amt + '</button>';
  }
  function filtered() {
    var q = norm(S.q);
    return S.persons.filter(function (p) {
      var t = p.totales;
      if (q && norm(p.name).indexOf(q) === -1 && String(p.phone || '').indexOf(q) === -1) { return false; }
      if (S.filter === 'deuda') { return t.total_adeudado > 0; }
      if (S.filter === 'vencidos') { return t.vencidos > 0; }
      if (S.filter === 'aldia') { return t.total_adeudado === 0; }
      return true;
    }).sort(function (a, b) { return b.totales.total_adeudado - a.totales.total_adeudado || a.name.localeCompare(b.name); });
  }
  function renderPeopleList() {
    var l = filtered();
    $('#plist').html(l.length ? '<div class="card">' + l.map(personRow).join('') + '</div>' : '<div class="empty">' + ic('search') + '<p>Sin resultados</p></div>');
    $('.fchip').each(function () { $(this).toggleClass('on', $(this).data('val') === S.filter); });
  }
  function people() {
    var c = { all: S.persons.length, deuda: 0, vencidos: 0, aldia: 0 };
    S.persons.forEach(function (p) { if (p.totales.total_adeudado > 0) { c.deuda++; } else { c.aldia++; } if (p.totales.vencidos > 0) { c.vencidos++; } });
    function chip(v, l) { return '<button class="fchip" data-act="filter" data-val="' + v + '">' + l + ' · ' + c[v] + '</button>'; }
    $view.html(appbar('Personas', S.persons.length + ' registradas', '<button class="iconbtn" data-act="newloan" data-name="" aria-label="Nuevo">' + ic('plus') + '</button>') +
      '<div class="search">' + ic('search') + '<input id="q" type="search" placeholder="Buscar nombre o teléfono" autocomplete="off" value="' + esc(S.q) + '"></div>' +
      '<div class="filters">' + chip('all', 'Todos') + chip('deuda', 'Con deuda') + chip('vencidos', 'Vencidos') + chip('aldia', 'Al día') + '</div><div id="plist"></div>');
    renderPeopleList();
  }

  // ---------- Cobros (pendientes · atrasados · recordatorios) ----------
  function loanProgress(l) { var c = l.calculo; return Math.min(100, Math.round(c.capital_pagado / l.principal * 100)); }
  function waUrl(phone, text) {
    var d = String(phone || '').replace(/\D/g, '');
    if (d.length < 7) { return ''; }
    if (d.length === 10) { d = '57' + d; }
    return 'https://wa.me/' + d + '?text=' + encodeURIComponent(text);
  }
  function remCard(r) {
    var tags = '';
    if (r.atrasado) { tags += '<span class="tag vencido">Atrasado ' + (r.dias_atraso ? r.dias_atraso + ' d' : '') + '</span> '; }
    tags += r.sin_abono_mes ? '<span class="tag activo">Sin abono este mes</span>' : '<span class="tag pagado">Abonó ' + money(r.abono_mes) + '</span>';
    var loans = '';
    r.prestamos.forEach(function (p) {
      var q = p.proxima_cuota, extra = q ? 'Cuota ' + q.n + '/' + p.cuotas_total + ' · ' + money(q.restante) + ' · ' + shortDate(q.fecha) : (p.due_date ? 'Vence ' + shortDate(p.due_date) : '');
      loans += '<div class="lrow rl"><span>' + (r.prestamos.length > 1 && p.start_date ? 'Del ' + esc(shortDate(p.start_date)) : 'Préstamo') + (extra ? ' <small>' + esc(extra) + '</small>' : '') + '</span><b class="num ' + (p.estado === 'vencido' ? 'bad' : '') + '">' + money(p.saldo) + '</b></div>';
    });
    var sent = r.enviado ? '<button class="check on" data-act="unsent" data-id="' + r.person_id + '" aria-label="Quitar check">' + ic('check', 'sm') + '</button>' : '<button class="check" data-act="sent" data-id="' + r.person_id + '" aria-label="Marcar como recordado">' + ic('check', 'sm') + '</button>';
    var wa = r.phone ? '<button class="btn sm primary" data-act="wa" data-id="' + r.person_id + '">' + ic('chat', 'sm') + (r.enviado ? ' Reenviar' : ' WhatsApp') + '</button>' : '<button class="btn sm" data-act="editperson" data-id="' + r.person_id + '">' + ic('phone', 'sm') + ' Agregar teléfono</button>';
    return '<div class="card loan rem' + (r.enviado ? ' done' : '') + '"><div class="top" data-act="person" data-id="' + r.person_id + '" style="cursor:pointer"><div style="display:flex;gap:10px;align-items:center;min-width:0">' + av(r.name) +
      '<div style="min-width:0"><h3>' + esc(r.name) + '</h3><div class="meta">' + tags + '</div></div></div><b class="num" style="font-size:var(--fs-lg)">' + money(r.total_adeudado) + '</b></div>' + loans +
      '<div class="lrow" style="justify-content:space-between;align-items:center">' + wa + '<span class="sentl">' + (r.enviado ? 'Recordado ' + esc(shortDate(r.enviado.sent_at)) : 'Sin recordar') + '</span>' + sent + '</div></div>';
  }
  function cobros() {
    var open = openLoans().sort(function (a, b) {
      var x = a.calculo.estado === 'vencido' ? 0 : 1, y = b.calculo.estado === 'vencido' ? 0 : 1;
      return x - y || b.calculo.total_adeudado - a.calculo.total_adeudado;
    });
    var late = S.rem.filter(function (r) { return r.sin_abono_mes; }), done = S.rem.filter(function (r) { return r.enviado; }).length;
    var total = open.reduce(function (s, l) { return s + l.calculo.total_adeudado; }, 0);
    function seg(v, l, n) { return '<button data-act="cobmode" data-val="' + v + '" class="' + (S.cob === v ? 'on' : '') + '">' + l + ' · ' + n + '</button>'; }
    var h = appbar('Cobros', open.length + ' abiertos · ' + money(total)) + '<div class="seg full">' + seg('pend', 'Pendientes', open.length) + seg('atr', 'Atrasados', late.length) + seg('rec', 'Recordar', S.rem.length) + '</div>';

    if (S.cob === 'pend') {
      if (!open.length) { h += '<div class="card empty">' + ic('check') + '<p><b>Todo cobrado</b><br>No hay préstamos pendientes.</p></div>'; }
      open.forEach(function (l) {
        var c = l.calculo, d = nextDue(l);
        h += '<div class="card loan"><div class="top" style="cursor:pointer" data-act="person" data-id="' + l.person_id + '"><div style="display:flex;gap:10px;align-items:center;min-width:0">' + av(l.person_name) +
          '<div style="min-width:0"><h3>' + esc(l.person_name) + '</h3><div class="meta">#' + l.id + ' · ' + esc(l.rate) + '% mensual' + (d ? ' · <span class="' + d.cls + '">' + esc(d.txt) + '</span>' : '') + '</div></div></div><span class="tag ' + esc(c.estado) + '">' + esc(c.estado) + '</span></div>' +
          '<div class="prog"><i style="width:' + loanProgress(l) + '%"></i></div><div class="meta">Capital pagado ' + loanProgress(l) + '% · ' + money(c.capital_pagado) + ' de ' + money(l.principal) + pendingTag(l) + '</div>' +
          '<div class="lrow" style="justify-content:space-between;align-items:center"><b class="num" style="font-size:var(--fs-lg)">' + money(c.total_adeudado) + '</b><button class="btn sm primary" data-act="pay" data-id="' + l.id + '">Abonar</button></div></div>';
      });
    } else if (S.cob === 'atr') {
      h += '<p class="hint">Personas con deuda que <b>no han abonado este mes</b>. Primero los atrasados.</p>';
      h += late.length ? late.map(remCard).join('') : '<div class="card empty">' + ic('check') + '<p><b>Nadie sin abono</b><br>Todos los deudores abonaron este mes.</p></div>';
    } else {
      var pct = S.rem.length ? Math.round(done / S.rem.length * 100) : 0;
      h += '<div class="card" style="padding:12px 14px;margin:10px 0"><div style="display:flex;justify-content:space-between;font-size:var(--fs-base)"><b>Recordados este mes</b><span class="num">' + done + ' de ' + S.rem.length + '</span></div><div class="prog" style="margin-top:8px"><i style="width:' + pct + '%"></i></div></div>';
      h += S.rem.length ? S.rem.map(remCard).join('') : '<div class="card empty">' + ic('check') + '<p><b>Nadie te debe</b></p></div>';
    }
    $view.html(h);
  }

  // ---------- Detalle de persona ----------
  function personActions(p) {
    return waUrl(p.phone, 'x') ? '<button class="btn sm" data-act="wa" data-id="' + p.id + '">' + ic('chat', 'sm') + ' WhatsApp</button><a class="btn sm" href="tel:' + esc(String(p.phone).replace(/\D/g, '')) + '">' + ic('phone', 'sm') + ' Llamar</a>' : '';
  }
  function loanCard(l) {
    var c = l.calculo, d = nextDue(l);
    var h = '<div class="card loan"><div class="top"><div><h3>' + money(l.principal) + ' · ' + esc(l.rate) + '% mensual</h3><div class="meta">#' + l.id + ' · desde ' + esc(shortDate(l.start_date)) + (d ? ' · <span class="' + d.cls + '">' + esc(d.txt) + '</span>' : '') + pendingTag(l) + '</div></div><span class="tag ' + esc(c.estado) + '">' + esc(c.estado) + '</span></div>' +
      '<div class="prog"><i style="width:' + loanProgress(l) + '%"></i></div><div class="meta">Capital pagado ' + loanProgress(l) + '%</div>' +
      '<div class="grid3"><div><small>Capital</small><b class="num">' + money(c.capital_pendiente) + '</b></div><div><small>Intereses</small><b class="num">' + money(c.interes_pendiente) + '</b></div><div><small>' + (c.proximo_cobro ? 'Interés ' + esc(shortDate(c.proximo_cobro)) : 'Interés mes') + '</small><b class="num">' + money(c.interes_mes) + '</b></div></div>' +
      (l.notes ? '<div class="meta">' + esc(l.notes) + '</div>' : '');
    if (c.cuotas_total > 0) {
      h += '<details class="plan"' + (c.cuota_vencida ? ' open' : '') + '><summary>Plan de cuotas · ' + c.cuotas_pagadas + ' de ' + c.cuotas_total + ' pagadas</summary>';
      c.cuotas.forEach(function (q) {
        h += '<div class="cuota ' + esc(q.estado) + '"><span class="n">' + q.n + '</span><span class="f">' + esc(shortDate(q.fecha)) + '</span><b class="num">' + money(q.monto) + '</b><span class="tag ' + (q.estado === 'vencida' ? 'vencido' : q.estado === 'pagada' ? 'pagado' : 'activo') + '">' + esc(q.estado) + '</span></div>';
      });
      h += '<div class="meta">Cada cuota = capital + interés del mes completo. Es un estimado: cambia si abonas distinto.</div></details>';
    }
    h += abonosTl(l);
    return h + '<div class="lrow"><button class="btn sm primary" data-act="pay" data-id="' + l.id + '">' + ic('plus', 'sm') + ' Abono</button><button class="btn sm" data-act="editloan" data-id="' + l.id + '">' + ic('edit', 'sm') + ' Editar</button><button class="btn sm danger" data-act="delloan" data-id="' + l.id + '">' + ic('trash', 'sm') + '</button></div></div>';
  }
  function abonosTl(l) {
    if (!(l.abonos || []).length) { return ''; }
    var h = '<div class="tl">';
    l.abonos.forEach(function (a) {
      var dsc = a.kind === 'descuento';
      h += '<div class="ev' + (dsc ? ' disc' : '') + '"><div>' + (dsc ? '<span class="dsc">Descuento</span> ' : '') + '<b class="num">' + money(a.amount) + '</b> <span>' + esc(shortDate(a.paid_at)) + (a.note && !dsc ? ' · ' + esc(a.note) : '') + '</span></div><a href="#" data-act="delpay" data-id="' + a.id + '">quitar</a></div>';
    });
    return h + '</div>';
  }
  // Préstamo ya pagado: una sola línea plegada; al tocarla se ve el resumen y sus abonos
  function closedCard(l) {
    var c = l.calculo;
    return '<details class="card loan closed"><summary><span class="ct"><b class="num">' + money(l.principal) + '</b> · ' + esc(l.rate) + '% · desde ' + esc(shortDate(l.start_date)) + '</span><span class="tag pagado">pagado</span></summary>' +
      '<div class="cbody"><div class="meta">Pagó <b class="num">' + money(c.total_pagado) + '</b>' + (c.interes_pagado ? ' · intereses ' + money(c.interes_pagado) : '') + (c.descontado ? ' · descuento ' + money(c.descontado) : '') + (l.notes ? ' · ' + esc(l.notes) : '') + '</div>' +
      abonosTl(l) + '<div class="lrow"><button class="btn sm" data-act="editloan" data-id="' + l.id + '">' + ic('edit', 'sm') + ' Editar</button><button class="btn sm danger" data-act="delloan" data-id="' + l.id + '">' + ic('trash', 'sm') + '</button></div></div></details>';
  }
  function drawPerson(p, loans) {
    var t = p.totales;
    var h = '<div class="appbar"><button class="iconbtn" data-act="back" aria-label="Volver">' + ic('back') + '</button><button class="iconbtn" data-act="editperson" data-id="' + p.id + '" aria-label="Editar">' + ic('edit') + '</button></div>' +
      '<div class="phead">' + av(p.name, 'lg') + '<h1>' + esc(p.name) + '</h1><div class="meta" style="color:var(--muted)">' + esc(p.phone || 'Sin teléfono') + '</div>' +
      '<div class="debt num ' + (t.total_adeudado > 0 ? '' : 'zero') + '">' + (t.total_adeudado > 0 ? money(t.total_adeudado) : 'Al día') + '</div>' +
      '<div class="meta" style="color:var(--muted)">Capital ' + money(t.capital_pendiente) + ' · Intereses ' + money(t.interes_pendiente) + ' · Pagado ' + money(t.total_pagado) + '</div></div>' +
      '<div class="actions">' + personActions(p) + '<button class="btn sm primary" data-act="newloan" data-name="' + esc(p.name) + '">' + ic('plus', 'sm') + ' Préstamo</button></div>';
    if (p.notes) { h += '<div class="card" style="padding:12px 14px;margin:12px 0;color:var(--muted)">' + esc(p.notes) + '</div>'; }
    h += '<div class="sec"><h2>Préstamos</h2></div>';
    var open = loans.filter(function (l) { return l.calculo.estado !== 'pagado'; }), closed = loans.filter(function (l) { return l.calculo.estado === 'pagado'; });
    if (!loans.length) { h += '<div class="card empty">' + ic('coins') + '<p>Sin préstamos</p><button class="btn danger sm" data-act="delperson" data-id="' + p.id + '">Eliminar persona</button></div>'; }
    else {
      h += open.length ? open.map(loanCard).join('') : '<div class="card empty" style="padding:16px">' + ic('check') + '<p>Sin préstamos abiertos</p></div>';
      if (closed.length) { h += '<div class="sec"><h2>Pagados · ' + closed.length + '</h2></div>' + closed.map(closedCard).join(''); }
    }
    $view.html(h);
  }
  function personView(id) {
    skeleton();
    api('GET', 'persons/' + id).done(function (d) {
      var p = d.persona, ovl = {};
      S.loans.forEach(function (l) { ovl[l.id] = l; });
      p.prestamos.forEach(function (l) { if (ovl[l.id] && ovl[l.id].pend) { l.pend = ovl[l.id].pend; l.calculo.total_adeudado = ovl[l.id].calculo.total_adeudado; } });
      var sp = S.persons.filter(function (x) { return x.id === id; })[0];
      if (sp) { p.totales.total_adeudado = sp.totales.total_adeudado; p.phone = sp.phone; p.name = sp.name; }
      drawPerson(p, p.prestamos);
    }).fail(function (xhr) {
      // Sin detalle guardado: se arma con la lista general (sin historial de abonos)
      var sp = S.persons.filter(function (x) { return x.id === id; })[0];
      if (isNetFail(xhr) && sp) {
        var ls = S.loans.filter(function (l) { return l.person_id === id; }), t = { capital_pendiente: 0, interes_pendiente: 0, total_adeudado: 0, total_pagado: 0 };
        ls.forEach(function (l) { t.capital_pendiente += l.calculo.capital_pendiente; t.interes_pendiente += l.calculo.interes_pendiente; t.total_adeudado += l.calculo.total_adeudado; t.total_pagado += l.calculo.total_pagado; });
        drawPerson($.extend({}, sp, { totales: t }), ls);
      } else { fail(xhr); location.hash = '#/personas'; }
    });
  }

  // ---------- Yo (dinero propio) ----------
  var MV_ICON = { ingreso: ['arrow-down', 'ok'], gasto: ['arrow-up', 'bad'], transferencia: ['swap', 'brand'], prestamo: ['coins', 'amb'], abono: ['check', 'ok'] };
  var MV_LABEL = { ingreso: 'Ingreso', gasto: 'Gasto', transferencia: 'Transferencia', prestamo: 'Préstamo', abono: 'Abono' };

  // Superpone movimientos guardados sin conexión: aparecen con ⏳ y ya mueven saldos y totales del mes
  function overlayYo(y, mv, accounts) {
    var byId = {}, m = y.mes_resumen;
    accounts.forEach(function (a) { byId[a.id] = a; });
    var gone = {};
    outbox().forEach(function (op) {
      var d = op.data || {}, seg = op.route.split('/');
      if (op.method === 'DELETE' && seg[0] === 'movements') { gone[seg[1]] = true; return; }
      if (op.method !== 'POST' || seg[0] !== 'movements') { return; }
      var amt = digits(d.amount), date = d.moved_at || today();
      function leg(accId, dir, kind) {
        var a = byId[accId]; if (!a) { return; }
        a.saldo += dir === 'in' ? amt : -amt;
        if (date.slice(0, 7) === S.month) { mv.unshift({ id: 'p' + op.id, pend: true, dir: dir, kind: kind, amount: amt, category: d.category || null, note: d.note || null, account_name: a.name, moved_at: date }); }
      }
      if (d.kind === 'transferencia') { leg(parseInt(d.from_account_id, 10), 'out', 'transferencia'); leg(parseInt(d.to_account_id, 10), 'in', 'transferencia'); var fee = digits(d.fee); if (fee && byId[d.from_account_id]) { byId[d.from_account_id].saldo -= fee; m.gastos += fee; } }
      else { leg(parseInt(d.account_id, 10), d.kind === 'ingreso' ? 'in' : 'out', d.kind); if (date.slice(0, 7) === S.month) { if (d.kind === 'ingreso') { m.ingresos += amt; } else { m.gastos += amt; } } }
    });
    var out = mv.filter(function (x) { return !gone[x.id]; });
    m.neto = m.ingresos + m.cobrado - m.gastos - m.prestado;
    var cash = 0, debt = 0;
    accounts.forEach(function (a) { if (a.kind === 'tarjeta' && a.saldo < 0) { debt += -a.saldo; a.deuda = -a.saldo; } else { cash += a.saldo; if (a.kind === 'tarjeta') { a.deuda = 0; } } });
    y.disponible = cash; y.deuda_tarjetas = debt; y.patrimonio = cash - debt + y.por_cobrar;
    return out;
  }
  // Un movimiento. Si nace de un préstamo o abono, al tocarlo abre la persona y muestra si ese préstamo ya está pagado.
  function mvItem(x, inAcc) {
    var i = MV_ICON[x.kind] || ['coins', 'brand'], inn = x.dir === 'in', del = !x.pend && (x.kind === 'ingreso' || x.kind === 'gasto' || x.kind === 'transferencia');
    var lid = x.loan_id ? parseInt(x.loan_id, 10) : 0, ln = lid ? S.loans.filter(function (l) { return l.id === lid; })[0] : null;
    var tag = ln && x.kind === 'prestamo' ? '<span class="tag ' + esc(ln.calculo.estado) + '">' + esc(ln.calculo.estado) + '</span> ' : '';
    var body = chipIcon(i[0], i[1]) + '<div class="main"><div class="t">' + esc(x.note || x.category || MV_LABEL[x.kind]) + (x.pend ? '<span class="pendtag">⏳ por sincronizar</span>' : '') + '</div><div class="s">' + tag + (inAcc ? '' : esc(x.account_name) + ' · ') + esc(shortDate(x.moved_at)) + (x.category ? ' · ' + esc(x.category) : '') + '</div></div>' +
      '<div class="amt num" style="color:' + (inn ? 'var(--ok)' : 'var(--ink)') + '">' + (inn ? '+' : '-') + money(x.amount) + (del ? '<small><a href="#" data-act="delmv" data-id="' + x.id + '" style="color:var(--danger)">quitar</a></small>' : '<small>' + esc(MV_LABEL[x.kind]) + '</small>') + '</div>';
    return ln ? '<button class="item" data-act="person" data-id="' + ln.person_id + '">' + body + '</button>' : '<div class="item" style="cursor:default">' + body + '</div>';
  }
  var KIND_LABEL = { efectivo: 'Efectivo', banco: 'Banco', tarjeta: 'Tarjeta de crédito', otro: 'Otro' };
  // Detalle de una cuenta o fuente: saldo, todo lo que entró y salió (préstamos, abonos, avances, gastos…) y editar
  function accountView(id) {
    skeleton();
    $.when(api('GET', 'accounts'), api('GET', 'movements&month=all&account_id=' + id)).done(function (a, b) {
      var accounts = a[0].cuentas, ac = accounts.filter(function (x) { return x.id === id; })[0];
      if (!ac) { location.hash = '#/yo'; return; }
      S.accounts = accounts;
      var mv = b[0].movimientos || [], tin = 0, tout = 0, byM = {}, order = [], tc = ac.kind === 'tarjeta';
      mv.forEach(function (x) {
        if (x.dir === 'in') { tin += x.amount; } else { tout += x.amount; }
        var k = String(x.moved_at).slice(0, 7);
        if (!byM[k]) { byM[k] = []; order.push(k); }
        byM[k].push(x);
      });
      var h = '<div class="appbar"><button class="iconbtn" data-act="back" aria-label="Volver">' + ic('back') + '</button><button class="iconbtn" data-act="editacc" data-id="' + ac.id + '" aria-label="Editar cuenta">' + ic('edit') + '</button></div>';
      h += '<section class="hero"><div class="lbl">' + esc(ac.name) + ' · ' + esc(KIND_LABEL[ac.kind] || ac.kind) + '</div><div class="big num">' + (tc && ac.deuda > 0 ? '-' + money(ac.deuda) : money(ac.saldo)) + '</div><div class="row"><div class="pills">' +
        '<span class="pill">Entró <b class="num">' + money(tin) + '</b></span><span class="pill">Salió <b class="num">' + money(tout) + '</b></span>' +
        (tc && ac.cupo_disponible != null ? '<span class="pill">Cupo <b class="num">' + money(ac.cupo_disponible) + '</b></span>' : '') + '</div></div></section>';
      if (ac.pay_info || ac.notes) { h += '<div class="card" style="padding:12px 14px;margin-top:12px;color:var(--muted);font-size:var(--fs-base)">' + (ac.pay_info ? 'Para que te paguen: ' + esc(ac.pay_info) : '') + (ac.pay_info && ac.notes ? '<br>' : '') + (ac.notes ? esc(ac.notes) : '') + '</div>'; }
      if (!mv.length) { h += '<div class="sec"><h2>Movimientos</h2></div><div class="card empty">' + ic('wallet') + '<p>Esta cuenta aún no tiene movimientos</p></div>'; }
      order.forEach(function (k) {
        h += '<div class="sec"><h2>' + esc(monthLabel(k)) + '</h2></div><div class="card">';
        byM[k].forEach(function (x) { h += mvItem(x, true); });
        h += '</div>';
      });
      if (mv.length >= 300) { h += '<p class="hint" style="text-align:center">Se muestran los últimos 300 movimientos.</p>'; }
      $view.html(h);
    }).fail(function (xhr) { noData(xhr); });
  }
  function refreshMoney() { var m = /^#\/cuenta\/(\d+)/.exec(location.hash); if (m) { accountView(parseInt(m[1], 10)); } else { yo(); } }
  function yo() {
    skeleton();
    $.when(api('GET', 'finance&month=' + S.month), api('GET', 'movements&month=' + S.month), api('GET', 'accounts')).done(function (a, b, c) {
      var y = a[0].yo, m = y.mes_resumen, accounts = c[0].cuentas;
      var mv = overlayYo(y, b[0].movimientos.slice(), accounts);
      S.accounts = accounts;
      var h = appbar('Yo', 'Control de tu dinero', '<button class="iconbtn" data-act="newacc" aria-label="Nueva cuenta">' + ic('plus') + '</button><a class="iconbtn" href="#/mas" aria-label="Más">' + ic('grid') + '</a>');
      h += '<section class="hero"><div class="lbl">Patrimonio neto</div><div class="big num" id="heroAmt">' + money(0) + '</div><div class="row"><div class="pills"><span class="pill">Disponible <b class="num">' + money(y.disponible) + '</b></span><span class="pill">Por cobrar <b class="num">' + money(y.por_cobrar) + '</b></span>' + (y.deuda_tarjetas ? '<span class="pill">Deuda TC <b class="num">' + money(y.deuda_tarjetas) + '</b></span>' : '') + '</div></div></section>';
      h += '<div class="quick three"><button class="btn" data-act="mv" data-kind="gasto">' + ic('arrow-up', 'sm') + ' Gasto</button><button class="btn" data-act="mv" data-kind="ingreso">' + ic('arrow-down', 'sm') + ' Ingreso</button><button class="btn" data-act="transfer">' + ic('swap', 'sm') + ' Transferir</button></div>';

      h += '<div class="card"><button class="item" data-act="prefs">' + chipIcon('edit', 'brand') + '<div class="main"><div class="t">Valores por defecto del préstamo</div><div class="s">Interés ' + esc((S.prefs || PREFS0).default_rate) + '% · cuotas · fuente</div></div>' + ic('chevron', 'sm') + '</button></div>';
      h += '<div class="sec"><h2>Cuentas</h2><button class="lnk" data-act="newacc">+ Nueva</button></div><div class="card">';
      accounts.forEach(function (ac) {
        var tc = ac.kind === 'tarjeta', sub = tc ? (ac.cupo_disponible != null ? 'Cupo disponible ' + money(ac.cupo_disponible) : 'Tarjeta') : (ac.pay_info ? 'Cobro: ' + ac.pay_info : ac.kind);
        var amt = tc && ac.deuda > 0 ? '<div class="amt num" style="color:var(--danger)">-' + money(ac.deuda) + '<small>debes</small></div>' : '<div class="amt num">' + money(ac.saldo) + '<small>saldo</small></div>';
        h += '<button class="item" data-act="acc" data-id="' + ac.id + '">' + chipIcon(tc ? 'card' : 'wallet', tc ? 'amb' : 'brand') + '<div class="main"><div class="t">' + esc(ac.name) + '</div><div class="s">' + esc(sub) + '</div></div>' + amt + '</button>';
      });
      h += '</div>';

      h += '<div class="sec"><h2>' + esc(monthLabel(S.month)) + '</h2><span><button class="iconbtn sm" data-act="mprev" aria-label="Mes anterior">' + ic('back', 'sm') + '</button> <button class="iconbtn sm" data-act="mnext" aria-label="Mes siguiente" style="transform:scaleX(-1)">' + ic('back', 'sm') + '</button></span></div>';
      h += '<div class="kpis">' + kpi('arrow-down', 'ok', money(m.ingresos), 'Ingresos') + kpi('arrow-up', 'bad', money(m.gastos), 'Gastos') + kpi('coins', 'amb', money(m.prestado), 'Prestado') + kpi('check', 'brand', money(m.cobrado), 'Cobrado') + '</div>';
      h += '<div class="card" style="padding:12px 14px;display:flex;justify-content:space-between;align-items:center"><span style="color:var(--muted)">Flujo neto del mes</span><b class="num" style="font-size:var(--fs-lg);color:' + (m.neto >= 0 ? 'var(--ok)' : 'var(--danger)') + '">' + money(m.neto) + '</b></div>';

      var cats = y.gastos_por_categoria || [];
      if (cats.length) {
        var max = cats[0].total || 1;
        h += '<div class="sec"><h2>Gastos por categoría</h2></div><div class="card bars">';
        cats.forEach(function (t) { h += '<div class="bar"><span class="n">' + esc(t.categoria) + '</span><span class="track"><span class="fill" style="display:block;width:0" data-w="' + Math.max(4, Math.round(t.total / max * 100)) + '"></span></span><b class="num">' + money(t.total) + '</b></div>'; });
        h += '</div>';
      }
      h += '<div class="sec"><h2>Movimientos</h2></div>';
      if (!mv.length) { h += '<div class="card empty">' + ic('wallet') + '<p>Sin movimientos este mes</p></div>'; }
      else {
        h += '<div class="card">';
        mv.forEach(function (x) { h += mvItem(x, false); });
        h += '</div>';
      }
      $view.html(h);
      countUp($('#heroAmt'), y.patrimonio);
      requestAnimationFrame(function () { requestAnimationFrame(function () { $('.fill[data-w]').each(function () { this.style.width = this.getAttribute('data-w') + '%'; }); }); });
    }).fail(function (xhr) { noData(xhr); });
  }

  // ---------- Más ----------
  function theme() { try { return localStorage.getItem('cobro.theme') || 'auto'; } catch (e) { return 'auto'; } }
  function setTheme(t) {
    try { localStorage.setItem('cobro.theme', t); } catch (e) { /* sin almacenamiento */ }
    if (t === 'auto') { document.documentElement.removeAttribute('data-theme'); } else { document.documentElement.setAttribute('data-theme', t); }
  }
  function standalone() { return window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true; }
  function row(icon, t, s, act) { return '<button class="item" data-act="' + act + '">' + chipIcon(icon, '') + '<div class="main"><div class="t">' + t + '</div><div class="s">' + s + '</div></div>' + ic('chevron', 'sm') + '</button>'; }
  function legalRow(p, t) { return '<a class="item" href="legal.php?p=' + p + '" target="_blank" rel="noopener">' + chipIcon('shield', '') + '<div class="main"><div class="t">' + t + '</div></div>' + ic('chevron', 'sm') + '</a>'; }
  function more() {
    var t = theme(), n = outbox().length;
    function seg(v, l) { return '<button data-act="theme" data-val="' + v + '" class="' + (t === v ? 'on' : '') + '">' + l + '</button>'; }
    var h = appbar('Más', S.spaceName ? 'Espacio: ' + S.spaceName : 'Ajustes y herramientas') + '<div class="card">' +
      (S.isAdmin ? row('users', 'Panel administrativo', 'Crear y gestionar espacios para otras personas', 'goadmin') : '') +
      '<div class="item" style="cursor:default">' + chipIcon('moon', '') + '<div class="main"><div class="t">Tema</div></div><div class="seg">' + seg('auto', 'Auto') + seg('light', 'Claro') + seg('dark', 'Oscuro') + '</div></div>' +
      (pkSupported() ? (pkId() ? row('shield', 'Face ID activado', 'Se pide al abrir la app. Toca para desactivarlo', 'pkoff') : row('shield', 'Activar Face ID', 'Pídelo cada vez que abras la app', 'pkon')) : '') +
      row('grid', 'Ver guía de la app', 'Un recorrido rápido por todo lo que puedes hacer', 'tour') +
      row('refresh', 'Sincronización', n ? n + ' cambio(s) por sincronizar' : 'Todo al día', 'outbox') +
      row('upload', 'Importar préstamos', 'Pega un JSON (WhatsApp u otros sistemas)', 'import') +
      row('shield', 'Backup ahora', 'Comprimido y cifrado → correo / Drive', 'backup');
    if (!standalone()) {
      if (S.deferred) { h += row('download', 'Instalar app', 'Ábrela como una app en tu pantalla de inicio', 'install'); }
      else if (/iphone|ipad|ipod/i.test(navigator.userAgent)) { h += row('download', 'Instalar app', 'En Safari: Compartir → Añadir a pantalla de inicio', 'iosinstall'); }
    }
    h += row('logout', 'Cerrar sesión', 'Salir y borrar los datos guardados de este teléfono', 'logout') +
      (curSpace ? row('trash', 'Eliminar mi cuenta', 'Borra tu espacio y todos sus datos', 'delaccount') : '') + '</div>' +
      '<div class="card">' + legalRow('terminos', 'Términos y condiciones') + legalRow('privacidad', 'Política de tratamiento de datos') + '</div><div class="ver">Cobro · v' + esc(APP_VERSION) + (APP_BUILD ? ' · ' + APP_BUILD : '') + '</div>';
    $view.html(h);
  }

  // ---------- Formularios ----------
  function field(id, label, val, type, extra) { return '<label for="' + id + '">' + esc(label) + '</label><input id="' + id + '" type="' + (type || 'text') + '" value="' + esc(val) + '" ' + (extra || '') + '>'; }
  function select(id, label, options) { return '<label for="' + id + '">' + esc(label) + '</label><select id="' + id + '">' + options + '</select>'; }
  function v(id) { return $.trim($('#' + id).val()); }

  function loanForm(opts) {
    var l = opts.loan || {}, h = '', df = loanDefaults();
    var per = opts.loan ? (l.periodicity && l.installments ? l.periodicity : '0') : df.per;
    var n = opts.loan ? (l.installments || '') : df.n;
    if (!opts.loan) {
      h += '<label for="f_name">Persona (si no existe, se crea)</label><div class="ac"><input id="f_name" type="text" autocomplete="off" autocapitalize="words" placeholder="Escribe el nombre">' +
        '<button type="button" class="acx" id="f_unlock" hidden aria-label="Cambiar persona">Cambiar</button><div class="acbox" id="f_sug" role="listbox" hidden></div></div>' +
        field('f_phone', 'Teléfono (opcional)', '', 'tel');
    }
    function popt(val, lbl) { return '<option value="' + val + '"' + (per === val ? ' selected' : '') + '>' + lbl + '</option>'; }
    h += field('f_amount', 'Monto prestado (COP)', l.principal ? num(l.principal) : '', 'text', 'inputmode="numeric" class="js-money" placeholder="0"') +
      field('f_rate', 'Interés mensual %', l.rate != null ? l.rate : df.rate, 'text', 'inputmode="decimal" placeholder="' + esc(df.rate) + '"') +
      field('f_start', 'Fecha del préstamo', l.start_date || today(), 'date') +
      '<div class="two"><div>' + select('f_per', 'Pago en cuotas', popt('mensual', 'Mensuales') + popt('quincenal', 'Quincenales') + popt('semanal', 'Semanales') + popt('0', 'Sin cuotas')) + '</div><div>' + field('f_n', '# de cuotas', n, 'text', 'inputmode="numeric" placeholder="2"') + '</div></div>' +
      '<div class="hintline" id="f_hint"></div>' +
      '<div id="f_duewrap" style="display:none">' + field('f_due', 'Vence (sin cuotas)', l.due_date || '', 'date') + '</div>' +
      select('f_src', 'Fuente del dinero', accOptions(opts.loan ? (l.account_id != null ? l.account_id : '') : df.acc, 'No registrada')) +
      '<label for="f_notes">Notas</label><textarea id="f_notes" rows="2">' + esc(l.notes || '') + '</textarea>';
    return Sheet.fire({
      title: opts.loan ? 'Editar préstamo' : 'Nuevo préstamo', html: h, showCancelButton: true, confirmButtonText: 'Guardar', cancelButtonText: 'Cancelar', focusConfirm: false,
      didOpen: function () {
        function hint() {
          var p = $('#f_per').val(), cnt = parseInt($('#f_n').val(), 10);
          $('#f_duewrap').toggle(p === '0'); $('#f_n').prop('disabled', p === '0');
          var end = p === '0' ? '' : planEnd($('#f_start').val(), cnt, p);
          $('#f_hint').text(end ? 'Termina el ' + shortDate(end) + ' · el interés se cobra por mes completo' : (p === '0' ? 'Sin cuotas: se cobra al vencimiento' : ''));
        }
        $('#f_per').on('change', function () { if (this.value !== '0') { $('#f_n').val(DEF_N[this.value]); } hint(); });
        $('#f_n, #f_start').on('input change', hint); hint();
        if (!opts.loan) { personPicker(opts.name || ''); }
      },
      preConfirm: function () {
        var p = v('f_per'), d = { principal: v('f_amount'), rate: v('f_rate') || 0, start_date: v('f_start'), notes: v('f_notes') || null, account_id: v('f_src') || null };
        if (p === '0') { d.installments = 0; d.due_date = v('f_due') || null; }
        else { d.periodicity = p; d.installments = parseInt(v('f_n'), 10) || DEF_N[p]; }
        if (!opts.loan) {
          var pid = $('#f_name').data('pid');
          d.person_name = v('f_name');
          if (pid) { d.person_id = pid; } else { d.phone = v('f_phone'); }
          if (!d.person_name) { Swal.showValidationMessage('Falta el nombre'); return false; }
          // recordar la elección también sin conexión (el servidor la guarda al crear el préstamo)
          S.prefs = $.extend({}, S.prefs || PREFS0, { last_periodicity: p, last_installments: p === '0' ? null : d.installments, last_account_id: d.account_id ? +d.account_id : '' });
        }
        if (!d.principal) { Swal.showValidationMessage('Falta el monto'); return false; }
        return d;
      }
    });
  }
  // Autocompletar de personas: sugerencias solo al escribir; al elegir una, nombre y teléfono quedan bloqueados
  function personPicker(preset) {
    var $n = $('#f_name'), $p = $('#f_phone'), $box = $('#f_sug'), $x = $('#f_unlock'), list = [], at = -1;
    function lock(pp) {
      $n.val(pp.name).prop('readonly', true).data('pid', pp.id).addClass('locked');
      $p.val(pp.phone || '').prop('readonly', true).addClass('locked').attr('placeholder', pp.phone ? '' : 'Sin teléfono');
      $x.prop('hidden', false); $box.prop('hidden', true).empty();
      $('#f_amount').trigger('focus');
    }
    function unlock() {
      $n.val('').prop('readonly', false).removeData('pid').removeClass('locked');
      $p.val('').prop('readonly', false).removeClass('locked').attr('placeholder', '');
      $x.prop('hidden', true); $n.trigger('focus');
    }
    function show() {
      var q = norm($n.val()).trim();
      if (!q) { $box.prop('hidden', true).empty(); list = []; return; }
      list = S.persons.filter(function (pp) { return norm(pp.name).indexOf(q) !== -1 || String(pp.phone || '').indexOf(q) !== -1; })
        .sort(function (a, b) { return (norm(a.name).indexOf(q) === 0 ? 0 : 1) - (norm(b.name).indexOf(q) === 0 ? 0 : 1) || a.name.localeCompare(b.name); }).slice(0, 6);
      at = -1;
      if (!list.length) { $box.html('<div class="acnew">Nueva persona: <b>' + esc($n.val()) + '</b></div>').prop('hidden', false); return; }
      $box.html(list.map(function (pp, i) {
        var t = pp.totales || {};
        return '<button type="button" class="acitem" role="option" data-i="' + i + '">' + av(pp.name) + '<span class="m"><b>' + esc(pp.name) + '</b><small>' + esc(pp.phone || 'Sin teléfono') + (t.total_adeudado > 0 ? ' · debe ' + money(t.total_adeudado) : '') + '</small></span></button>';
      }).join('')).prop('hidden', false);
    }
    $n.on('input', show);
    $n.on('keydown', function (e) {
      if ($box.prop('hidden') || !list.length) { return; }
      if (e.key === 'ArrowDown' || e.key === 'ArrowUp') { e.preventDefault(); at = (at + (e.key === 'ArrowDown' ? 1 : list.length - 1)) % list.length; $box.find('.acitem').removeClass('on').eq(at).addClass('on'); }
      else if (e.key === 'Enter' && at >= 0) { e.preventDefault(); lock(list[at]); }
    });
    // mousedown: elige antes de que el campo pierda el foco
    $box.on('mousedown touchstart', '.acitem', function (e) { e.preventDefault(); lock(list[+$(this).data('i')]); });
    $n.on('blur', function () { setTimeout(function () { $box.prop('hidden', true); }, 150); });
    $x.on('click', unlock);
    if (preset) {
      var hit = S.persons.filter(function (pp) { return norm(pp.name) === norm(preset); })[0];
      if (hit) { lock(hit); } else { $n.val(preset); }
    }
  }
  function newLoan(name) {
    loanForm({ name: name }).then(function (r) {
      if (!r.isConfirmed) { return; }
      api('POST', 'loans', r.value).done(function (d) {
        toast(d.texto);
        if (d.pendiente || !d.prestamo) { return; }
        location.hash = '#/persona/' + d.prestamo.person_id; reload();
      }).fail(fail);
    });
  }
  function pay(loanId) {
    var loan = S.loans.filter(function (x) { return x.id === loanId; })[0];
    Sheet.fire({
      title: 'Registrar abono', showCancelButton: true, confirmButtonText: 'Guardar', cancelButtonText: 'Cancelar', focusConfirm: false,
      html: (loan ? '<p class="hint" style="margin:0 0 6px">Debe <b>' + money(loan.calculo.total_adeudado) + '</b>. Se paga primero el interés; si ya está pagado, va a capital.</p>' : '') +
        field('p_amount', 'Monto (COP)', '', 'text', 'inputmode="numeric" class="js-money" placeholder="0"') + field('p_date', 'Fecha', today(), 'date') +
        select('p_dst', 'Entra a', accOptions((loan && loan.account_id) || S.lastDst, 'No registrar')) + field('p_note', 'Nota (opcional)', '') +
        (loan ? '<label class="wacheck"><input type="checkbox" id="p_settle"> <span>Saldar con descuento: con este pago queda en cero</span></label><p class="hint" id="p_shint" hidden></p>' : ''),
      didOpen: function () {
        function hint() {
          var on = $('#p_settle').is(':checked'), owed = loan ? loan.calculo.total_adeudado : 0, amt = digits(v('p_amount'));
          $('#p_shint').prop('hidden', !on).html(!on ? '' : !amt ? 'Escribe cuánto te paga y el resto se descuenta.' : amt >= owed ? 'No hace falta descuento: el pago cubre lo que debe.' : 'Se descuentan <b>' + money(owed - amt) + '</b> y el préstamo queda pagado. El descuento no cuenta como dinero cobrado.');
        }
        $('#p_settle').on('change', hint); $('#p_amount').on('input', hint);
      },
      preConfirm: function () {
        if (!v('p_amount')) { Swal.showValidationMessage('Falta el monto'); return false; }
        S.lastDst = v('p_dst') || '';
        var o = { loan_id: loanId, amount: v('p_amount'), paid_at: v('p_date'), note: v('p_note') || null, account_id: v('p_dst') || null };
        if ($('#p_settle').is(':checked')) { o.saldar = true; }
        return o;
      }
    }).then(function (r) {
      if (!r.isConfirmed) { return; }
      api('POST', 'payments', r.value).done(function (d) {
        Sheet.fire({ title: d.pendiente ? 'Guardado sin conexión' : 'Abono registrado', confirmButtonText: 'Listo', html: '<p>' + esc(d.texto) + '</p>' });
        reload();
      }).fail(fail);
    });
  }
  function quickPay() {
    var open = openLoans();
    if (!open.length) { toast('No hay préstamos abiertos', 'info'); return; }
    var opts = {};
    open.forEach(function (l) { opts[l.id] = l.person_name + ' · #' + l.id + ' · debe ' + money(l.calculo.total_adeudado); });
    Sheet.fire({ title: '¿Quién abonó?', input: 'select', inputOptions: opts, showCancelButton: true, confirmButtonText: 'Continuar', cancelButtonText: 'Cancelar' })
      .then(function (r) { if (r.isConfirmed) { pay(parseInt(r.value, 10)); } });
  }

  function prefsForm() {
    var p = S.prefs || PREFS0, per = p.default_periodicity || 'mensual';
    function popt(val, lbl) { return '<option value="' + val + '"' + (per === val ? ' selected' : '') + '>' + lbl + '</option>'; }
    Sheet.fire({
      title: 'Valores por defecto', showCancelButton: true, confirmButtonText: 'Guardar', cancelButtonText: 'Cancelar', focusConfirm: false,
      html: '<p class="hint" style="margin:0 0 6px">Se usan al crear un préstamo. Las cuotas y la fuente cambian solas a la última opción que elijas.</p>' +
        field('s_rate', 'Interés mensual %', p.default_rate, 'text', 'inputmode="decimal"') +
        '<div class="two"><div>' + select('s_per', 'Pago en cuotas', popt('mensual', 'Mensuales') + popt('quincenal', 'Quincenales') + popt('semanal', 'Semanales') + popt('0', 'Sin cuotas')) + '</div><div>' +
        field('s_n', '# de cuotas', p.default_installments, 'text', 'inputmode="numeric"') + '</div></div>' +
        select('s_acc', 'Fuente del dinero', accOptions(p.default_account_id || '', 'No registrada')),
      didOpen: function () {
        $('#s_per').on('change', function () { $('#s_n').prop('disabled', this.value === '0'); if (this.value !== '0' && !$('#s_n').data('t')) { $('#s_n').val(DEF_N[this.value]); } });
        $('#s_n').on('input', function () { $(this).data('t', 1); });
        $('#s_n').prop('disabled', per === '0');
      },
      preConfirm: function () {
        var r = String(v('s_rate')).replace(',', '.');
        if (r === '' || isNaN(+r) || +r < 0 || +r > 100) { Swal.showValidationMessage('Interés entre 0 y 100'); return false; }
        var o = { default_rate: r, default_periodicity: v('s_per'), default_account_id: v('s_acc') || null };
        if (o.default_periodicity !== '0') { o.default_installments = parseInt(v('s_n'), 10) || DEF_N[o.default_periodicity]; }
        return o;
      }
    }).then(function (r) {
      if (!r.isConfirmed) { return; }
      api('PUT', 'settings', r.value).done(function (d) {
        if (d.ajustes) { S.prefs = $.extend({}, PREFS0, d.ajustes); }
        toast(d.pendiente ? d.texto : 'Valores por defecto guardados');
        if (location.hash === '#/yo') { yo(); }
      }).fail(fail);
    });
  }

  // ---------- Panel administrativo (solo el dueño) ----------
  function kb(n) { n = Number(n || 0); return n < 1024 ? n + ' B' : n < 1048576 ? Math.round(n / 1024) + ' KB' : (n / 1048576).toFixed(1) + ' MB'; }
  function adminView() {
    if (!S.isAdmin) { toast('Solo el administrador puede entrar aquí', 'info'); location.hash = '#/inicio'; return; }
    skeleton();
    api('GET', 'admin/spaces').done(function (d) {
      var sp = d.espacios || [];
      var h = appbar('Administración', 'Espacios para otras personas', '<button class="iconbtn" data-act="newspace" aria-label="Nuevo espacio">' + ic('plus') + '</button><a class="iconbtn" href="#/inicio" aria-label="Inicio">' + ic('home') + '</a>');
      h += '<p class="hint">Cada espacio empieza en blanco y está separado del tuyo: la persona entra con su <b>usuario</b> y su contraseña y solo ve sus propios datos.</p>';
      h += '<div class="quick"><button class="btn primary" data-act="newspace">' + ic('plus', 'sm') + ' Nuevo espacio</button><button class="btn" data-act="prefs">' + ic('edit', 'sm') + ' Valores por defecto</button></div>';
      h += '<div class="sec"><h2>Espacios (' + sp.length + ')</h2></div>';
      if (!sp.length) { h += '<div class="card empty">' + ic('users') + '<p><b>Aún no hay espacios</b><br>Crea uno para que otra persona registre sus préstamos.</p></div>'; }
      else {
        h += '<div class="card">';
        sp.forEach(function (s) {
          h += '<div class="item spaceitem" style="cursor:default">' + av(s.name) + '<div class="main"><div class="t">' + esc(s.name) + ' ' + (s.active ? '<span class="tag pagado">activo</span>' : '<span class="tag vencido">desactivado</span>') + '</div><div class="s">Usuario: <b>' + esc(s.slug) + '</b> · ' + esc(kb(s.bytes)) + ' · desde ' + esc(shortDate(s.created_at)) + '</div>' +
            '<div class="s">' + (s.email ? esc(s.email) : 'Sin correo') + (s.invitacion_pendiente ? ' · <span class="tag activo">invitación pendiente</span>' : '') + '</div>' +
            '<div class="spacebtns"><button class="btn sm" data-act="spacemail" data-id="' + s.id + '" data-name="' + esc(s.name) + '" data-mail="' + esc(s.email || '') + '">Correo</button>' +
            '<button class="btn sm" data-act="spacelink" data-id="' + s.id + '" data-name="' + esc(s.name) + '" data-mail="' + esc(s.email || '') + '">Enviar enlace</button>' +
            '<button class="btn sm" data-act="spacepw" data-id="' + s.id + '" data-name="' + esc(s.name) + '">Cambiar clave</button><button class="btn sm ' + (s.active ? 'danger' : 'primary') + '" data-act="spacetoggle" data-id="' + s.id + '" data-on="' + (s.active ? 1 : 0) + '" data-name="' + esc(s.name) + '">' + (s.active ? 'Desactivar' : 'Activar') + '</button></div></div></div>';
        });
        h += '</div>';
      }
      $view.html(h);
    }).fail(function (xhr) {
      if (isNetFail(xhr)) { $view.html('<div class="card empty" style="margin-top:40px">' + ic('alert') + '<p><b>El panel necesita conexión</b></p><button class="btn primary" data-act="goadmin">Reintentar</button></div>'); }
      else { fail(xhr); location.hash = '#/inicio'; }
    });
  }
  // Muestra el resultado y, si hay enlace, permite copiarlo o mandarlo por WhatsApp (por si el correo no llega)
  function linkSheet(title, d) {
    var h = '<p>' + esc(d.texto) + '</p>';
    if (d.enlace) {
      h += '<input id="lk" class="sheet-input" readonly value="' + esc(d.enlace) + '">' +
        '<div class="quick" style="margin-top:8px"><button type="button" class="btn" id="lkcopy">Copiar enlace</button>' +
        '<a class="btn primary" target="_blank" rel="noopener" href="https://wa.me/?text=' + encodeURIComponent('Tu acceso a Cobro: ' + d.enlace) + '">WhatsApp</a></div>';
    }
    Sheet.fire({ title: title, confirmButtonText: 'Listo', html: h, didOpen: function () {
      $('#lkcopy').on('click', function () {
        var t = $('#lk').val();
        (navigator.clipboard ? navigator.clipboard.writeText(t) : Promise.reject()).then(function () { toast('Enlace copiado'); }, function () { $('#lk').trigger('select'); document.execCommand('copy'); toast('Enlace copiado'); });
      });
    } });
  }
  function spaceForm() {
    Sheet.fire({
      title: 'Nuevo espacio', showCancelButton: true, confirmButtonText: 'Crear', cancelButtonText: 'Cancelar', focusConfirm: false, showLoaderOnConfirm: true,
      html: field('n_name', 'Nombre de la persona', '', 'text', 'autocapitalize="words" maxlength="60"') +
        field('n_user', 'Usuario para entrar', '', 'text', 'autocapitalize="none" autocomplete="off" spellcheck="false" maxlength="30" placeholder="ej. ana"') +
        field('n_mail', 'Correo (para su enlace y recuperar la contraseña)', '', 'email', 'autocapitalize="none" autocomplete="off" spellcheck="false" inputmode="email"') +
        field('n_pw', 'Contraseña (opcional)', '', 'text', 'autocapitalize="none" autocomplete="new-password" spellcheck="false" placeholder="Vacía: la crea con el enlace del correo"') +
        '<p class="hint">Con correo y sin contraseña, le llega un enlace para crear la suya. En la entrada escribe su usuario en "Espacio".</p>',
      didOpen: function () {
        var touched = false;
        $('#n_user').on('input', function () { touched = true; });
        $('#n_name').on('input', function () { if (!touched) { $('#n_user').val(norm(this.value).replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 30)); } });
      },
      preConfirm: function () {
        if (!v('n_name')) { Swal.showValidationMessage('Falta el nombre'); return false; }
        var pw = String($('#n_pw').val());
        if (!pw && !v('n_mail')) { Swal.showValidationMessage('Escribe un correo o una contraseña'); return false; }
        if (pw && pw.length < 6) { Swal.showValidationMessage('La contraseña debe tener al menos 6 caracteres'); return false; }
        return api('POST', 'admin/spaces', { nombre: v('n_name'), usuario: v('n_user'), correo: v('n_mail') || null, password: pw || null }).then(null, function (xhr) { Swal.showValidationMessage(errText(xhr)); });
      }
    }).then(function (r) {
      if (!r.isConfirmed || !r.value) { return; }
      linkSheet('Espacio creado', r.value);
      adminView();
    });
  }

  var CATS = {
    gasto: ['Préstamos anteriores', 'Costos financieros', 'Comida', 'Transporte', 'Servicios', 'Arriendo', 'Salud', 'Otros'],
    ingreso: ['Sueldo', 'Ventas', 'Cobro de préstamos', 'Otros']
  };
  function mvForm(kind) {
    if (!S.accounts.length) { toast('Crea primero una cuenta', 'info'); return; }
    Sheet.fire({
      title: kind === 'gasto' ? 'Registrar gasto' : 'Registrar ingreso', showCancelButton: true, confirmButtonText: 'Guardar', cancelButtonText: 'Cancelar', focusConfirm: false,
      html: select('m_acc', kind === 'gasto' ? 'Sale de' : 'Entra a', accOptions(S.lastSrc || S.accounts[0].id)) + field('m_amount', 'Monto (COP)', '', 'text', 'inputmode="numeric" class="js-money" placeholder="0"') +
        field('m_cat', 'Categoría', '', 'text', 'list="catlist" autocomplete="off"') + '<datalist id="catlist">' + CATS[kind].map(function (c) { return '<option value="' + esc(c) + '">'; }).join('') + '</datalist>' +
        field('m_date', 'Fecha', today(), 'date') + field('m_note', 'Nota (opcional)', ''),
      preConfirm: function () {
        if (!v('m_amount')) { Swal.showValidationMessage('Falta el monto'); return false; }
        return { kind: kind, account_id: v('m_acc'), amount: v('m_amount'), category: v('m_cat') || null, moved_at: v('m_date'), note: v('m_note') || null };
      }
    }).then(function (r) {
      if (!r.isConfirmed) { return; }
      S.lastSrc = r.value.account_id;
      api('POST', 'movements', r.value).done(function (d) { toast(d.texto); yo(); }).fail(fail);
    });
  }
  function transferForm() {
    if (S.accounts.length < 2) { toast('Necesitas al menos 2 cuentas (p. ej. tu tarjeta y Efectivo)', 'info'); return; }
    var card = S.accounts.filter(function (a) { return a.kind === 'tarjeta'; })[0], cash = S.accounts.filter(function (a) { return a.kind !== 'tarjeta'; })[0];
    Sheet.fire({
      title: 'Transferir / avance de tarjeta', showCancelButton: true, confirmButtonText: 'Guardar', cancelButtonText: 'Cancelar', focusConfirm: false,
      html: '<p class="hint" style="margin:0 0 6px">Un avance de la tarjeta: sale de la TC (sube tu deuda) y entra a Efectivo o tu banco.</p>' +
        select('t_from', 'Desde', accOptions(card ? card.id : S.accounts[0].id)) + select('t_to', 'Hacia', accOptions(cash ? cash.id : S.accounts[1].id)) +
        field('t_amount', 'Monto (COP)', '', 'text', 'inputmode="numeric" class="js-money" placeholder="0"') + field('t_fee', 'Comisión del avance (opcional)', '', 'text', 'inputmode="numeric" class="js-money" placeholder="0"') +
        field('t_date', 'Fecha', today(), 'date') + field('t_note', 'Nota (opcional)', ''),
      preConfirm: function () {
        if (!v('t_amount')) { Swal.showValidationMessage('Falta el monto'); return false; }
        if (v('t_from') === v('t_to')) { Swal.showValidationMessage('Elige cuentas distintas'); return false; }
        return { kind: 'transferencia', from_account_id: v('t_from'), to_account_id: v('t_to'), amount: v('t_amount'), fee: v('t_fee') || null, moved_at: v('t_date'), note: v('t_note') || null };
      }
    }).then(function (r) {
      if (!r.isConfirmed) { return; }
      api('POST', 'movements', r.value).done(function (d) { toast(d.texto); yo(); }).fail(fail);
    });
  }
  function accForm(a) {
    var isNew = !a;
    function kopt(k, l) { return '<option value="' + k + '"' + ((a ? a.kind : 'efectivo') === k ? ' selected' : '') + '>' + l + '</option>'; }
    return Sheet.fire({
      title: isNew ? 'Nueva cuenta' : 'Editar cuenta', showCancelButton: true, showDenyButton: !isNew, denyButtonText: 'Eliminar', confirmButtonText: 'Guardar', cancelButtonText: 'Cancelar', focusConfirm: false,
      html: field('a_name', 'Nombre (ej. TC Visa, Bancolombia)', a ? a.name : '', 'text', 'autocapitalize="words"') +
        select('a_kind', 'Tipo', kopt('efectivo', 'Efectivo') + kopt('banco', 'Banco') + kopt('tarjeta', 'Tarjeta de crédito') + kopt('otro', 'Otro')) +
        field('a_open', 'Saldo inicial (negativo si ya debes)', a ? num(a.opening) : '', 'text', 'inputmode="text" class="js-signed" placeholder="0"') +
        field('a_limit', 'Cupo (solo tarjetas)', a && a.credit_limit ? num(a.credit_limit) : '', 'text', 'inputmode="numeric" class="js-money" placeholder="0"') +
        field('a_pay', 'Datos para que te paguen (opcional)', a && a.pay_info ? a.pay_info : '', 'text', 'placeholder="Ej. Bre-B: @recogedor" maxlength="160"') +
        '<p class="hint">Si lo llenas, va en el mensaje de WhatsApp para que te transfieran (llave Bre-B, banco y número…).</p>',
      preConfirm: function () {
        if (!v('a_name')) { Swal.showValidationMessage('Falta el nombre'); return false; }
        var raw = v('a_open'), neg = raw.indexOf('-') !== -1;
        return { person_name: v('a_name'), kind: v('a_kind'), opening: (neg ? -1 : 1) * digits(raw), credit_limit: v('a_limit') || null, pay_info: v('a_pay') || null };
      }
    });
  }

  // ---------- Acciones ----------
  // Antes de enviar: el mensaje se puede revisar y editar, y opcionalmente llevar el historial mes a mes.
  // El botón es un enlace real (toque directo) para que el navegador del teléfono no lo bloquee.
  function openWa(pid) {
    var r = remOf(pid), p = S.persons.filter(function (x) { return x.id === pid; })[0];
    var phone = r ? r.phone : (p ? p.phone : '');
    if (!waUrl(phone, 'x')) { toast('Esta persona no tiene teléfono', 'info'); return; }
    var base = r ? r.mensaje : 'Hola ' + String(p.name).split(' ')[0] + ',';
    var hist = r && r.historial ? r.historial : '';
    Sheet.fire({
      title: 'Mensaje para ' + esc(String((r || p).name).split(' ')[0]), showConfirmButton: false, showCancelButton: true, cancelButtonText: 'Cancelar',
      html: '<p class="hint" style="margin:0 0 6px">Revísalo y cámbialo si quieres antes de enviarlo.</p>' +
        '<textarea id="wa_txt" rows="11" class="watxt">' + esc(base) + '</textarea>' +
        (hist ? '<label class="wacheck"><input type="checkbox" id="wa_hist"> Incluir el historial del crédito (mes a mes)</label>' : '') +
        '<a id="wa_go" class="btn primary block" target="_blank" rel="noopener" style="margin-top:10px">' + ic('chat', 'sm') + ' Enviar por WhatsApp</a>',
      didOpen: function () {
        var $t = $('#wa_txt'), sep = '\n\n';
        function link() { $('#wa_go').attr('href', waUrl(phone, $t.val())); }
        $t.on('input', link);
        $('#wa_hist').on('change', function () {
          var v = $t.val();
          if (this.checked) { if (v.indexOf(hist) === -1) { $t.val(v.replace(/\s+$/, '') + sep + hist); } }
          else { $t.val(v.replace(sep + hist, '').replace(hist, '')); }
          link();
        });
        $('#wa_go').on('click', function () {
          if (!$.trim($t.val())) { return false; }
          setTimeout(function () { Swal.close(); }, 50);
          if (r && !r.enviado) { api('POST', 'reminders', { person_id: pid }).done(function () { reload(); }).fail(fail); }
        });
        link();
      }
    });
  }
  var actions = {
    person: function ($b) { location.hash = '#/persona/' + $b.data('id'); },
    back: function () { if (history.length > 1) { history.back(); } else { location.hash = '#/personas'; } },
    refresh: function () { reload().done(function () { if (net === 'ok') { toast('Actualizado'); sync(); } else { toast('Sin conexión: mostrando datos guardados', 'info'); } }); },
    newloan: function ($b) { newLoan($b.data('name') || ''); },
    quickpay: quickPay,
    pay: function ($b) { pay($b.data('id')); },
    filter: function ($b) { S.filter = $b.data('val'); renderPeopleList(); },
    cobmode: function ($b) { S.cob = $b.data('val'); cobros(); },
    gorec: function () { S.cob = 'atr'; if (location.hash === '#/cobros') { cobros(); } else { location.hash = '#/cobros'; } },
    wa: function ($b) { openWa(parseInt($b.data('id'), 10)); },
    sent: function ($b) { api('POST', 'reminders', { person_id: $b.data('id') }).done(function () { reload(); }).fail(fail); },
    unsent: function ($b) { api('DELETE', 'reminders/' + $b.data('id')).done(function () { reload(); }).fail(fail); },
    theme: function ($b) { setTheme($b.data('val')); more(); },
    outbox: showOutbox,
    tour: function () { startTour(); },
    gran: function ($b) { S.gran = String($b.data('val')); try { localStorage.setItem('cobro.gran', S.gran); } catch (e) { /* nada */ } $b.addClass('on').siblings().removeClass('on'); loadStats(); },
    rango: function ($b) { S.meses = String($b.data('val')); try { localStorage.setItem('cobro.meses', S.meses); } catch (e) { /* nada */ } $b.addClass('on').siblings().removeClass('on'); loadStats(); },
    prefs: prefsForm,
    goadmin: function () { if (location.hash === '#/admin') { adminView(); } else { location.hash = '#/admin'; } },
    newspace: spaceForm,
    spacemail: function ($b) {
      var id = $b.data('id');
      Sheet.fire({ title: 'Correo de ' + esc($b.data('name')), input: 'email', inputValue: $b.data('mail') || '', inputAttributes: { autocapitalize: 'none' }, showCancelButton: true, confirmButtonText: 'Guardar', cancelButtonText: 'Cancelar', showLoaderOnConfirm: true,
        preConfirm: function (m) { return api('PUT', 'admin/spaces/' + id, { correo: m || null }).then(null, function (xhr) { Swal.showValidationMessage(errText(xhr)); }); }
      }).then(function (r) { if (r.isConfirmed && r.value) { toast('Correo guardado'); adminView(); } });
    },
    spacelink: function ($b) {
      var id = $b.data('id');
      danger('¿Enviar enlace a ' + $b.data('name') + '?', ($b.data('mail') ? 'Le llega a ' + $b.data('mail') + ' para crear una contraseña nueva (vence en 2 horas).' : 'No tiene correo: te mostraré el enlace para que se lo compartas.'), 'Enviar').then(function (r) {
        if (!r.isConfirmed) { return; }
        api('PUT', 'admin/spaces/' + id, { enviar_enlace: true }).done(function (d) { linkSheet('Enlace', d); }).fail(fail);
      });
    },
    spacepw: function ($b) {
      var id = $b.data('id');
      Sheet.fire({ title: 'Nueva contraseña', text: 'Para ' + $b.data('name'), input: 'text', inputAttributes: { autocapitalize: 'none', autocomplete: 'new-password' }, showCancelButton: true, confirmButtonText: 'Guardar', cancelButtonText: 'Cancelar', showLoaderOnConfirm: true,
        preConfirm: function (pw) { if (String(pw).length < 6) { Swal.showValidationMessage('Mínimo 6 caracteres'); return false; } return api('PUT', 'admin/spaces/' + id, { password: pw }).then(null, function (xhr) { Swal.showValidationMessage(errText(xhr)); }); }
      }).then(function (r) { if (r.isConfirmed && r.value) { toast('Contraseña cambiada'); } });
    },
    spacetoggle: function ($b) {
      var id = $b.data('id'), on = +$b.data('on') === 1;
      function go() { api('PUT', 'admin/spaces/' + id, { active: !on }).done(function () { toast(on ? 'Espacio desactivado' : 'Espacio activado'); adminView(); }).fail(fail); }
      if (on) { danger('¿Desactivar ' + $b.data('name') + '?', 'No podrá entrar (se cierra su sesión). Sus datos se conservan y puedes activarlo de nuevo.', 'Desactivar').then(function (r) { if (r.isConfirmed) { go(); } }); } else { go(); }
    },
    pkon: function () {
      pkEnable().done(function () { toast('Face ID activado'); more(); }).fail(function (e) { if (e !== 'cancel') { toast(e, 'error'); } });
    },
    pkoff: function () {
      danger('¿Desactivar Face ID?', 'Se quitará este dispositivo. Entrarás con la contraseña.', 'Desactivar').then(function (r) {
        if (!r.isConfirmed) { return; }
        api('GET', 'passkeys').done(function (d) {
          var mine = (d.dispositivos || []).filter(function (x) { return x.cred_id === pkId(); })[0];
          if (!mine) { pkSet(''); more(); return; }
          api('DELETE', 'passkeys/' + mine.id).done(function () { pkSet(''); toast('Face ID desactivado'); more(); }).fail(fail);
        }).fail(function (xhr) { if (isNetFail(xhr)) { toast('Sin conexión: hazlo cuando haya internet', 'info'); } else { fail(xhr); } });
      });
    },
    dropop: function ($b) { var id = String($b.data('id')); saveOutbox(outbox().filter(function (x) { return x.id !== id; })); Swal.close(); reload(); showOutbox(); },
    mv: function ($b) { mvForm($b.data('kind')); },
    transfer: transferForm,
    mprev: function () { S.month = shiftMonth(S.month, -1); yo(); },
    mnext: function () { S.month = shiftMonth(S.month, 1); yo(); },
    delmv: function ($b) { var id = $b.data('id'); danger('¿Quitar movimiento?', 'Se actualizará el saldo de la cuenta.').then(function (r) { if (r.isConfirmed) { api('DELETE', 'movements/' + id).done(refreshMoney).fail(fail); } }); },
    acc: function ($b) { location.hash = '#/cuenta/' + $b.data('id'); },
    newacc: function () { accForm(null).then(function (r) { if (r.isConfirmed) { api('POST', 'accounts', r.value).done(function (d) { toast(d.pendiente ? d.texto : 'Cuenta creada'); yo(); }).fail(fail); } }); },
    editacc: function ($b) {
      var id = $b.data('id'), a = S.accounts.filter(function (x) { return x.id === id; })[0];
      if (!a) { return; }
      accForm(a).then(function (r) {
        if (r.isConfirmed) { api('PUT', 'accounts/' + id, r.value).done(function () { toast('Guardado'); refreshMoney(); }).fail(fail); }
        else if (r.isDenied) { danger('¿Eliminar cuenta?', 'Solo se puede si no tiene movimientos ni préstamos.').then(function (d) { if (d.isConfirmed) { api('DELETE', 'accounts/' + id).done(function () { toast('Eliminada'); if (location.hash.indexOf('#/cuenta') === 0) { location.hash = '#/yo'; } else { yo(); } }).fail(fail); } }); }
      });
    },
    delpay: function ($b) { var id = $b.data('id'); danger('¿Quitar abono?', 'Se recalculará el saldo.').then(function (r) { if (r.isConfirmed) { api('DELETE', 'payments/' + id).done(reload).fail(fail); } }); },
    delloan: function ($b) { var id = $b.data('id'); danger('¿Eliminar préstamo?', 'Se borran también sus abonos y sus movimientos de dinero.').then(function (r) { if (r.isConfirmed) { api('DELETE', 'loans/' + id).done(reload).fail(fail); } }); },
    delperson: function ($b) { var id = $b.data('id'); danger('¿Eliminar persona?', 'No tiene préstamos.').then(function (r) { if (r.isConfirmed) { api('DELETE', 'persons/' + id).done(function () { location.hash = '#/personas'; reload(); }).fail(fail); } }); },
    editloan: function ($b) {
      var id = $b.data('id');
      api('GET', 'loans/' + id).done(function (d) {
        loanForm({ loan: d.prestamo }).then(function (r) { if (r.isConfirmed) { api('PUT', 'loans/' + id, r.value).done(function () { toast('Guardado'); reload(); }).fail(fail); } });
      }).fail(fail);
    },
    editperson: function ($b) {
      var id = $b.data('id'), p = S.persons.filter(function (x) { return x.id === id; })[0];
      if (!p) { return; }
      Sheet.fire({
        title: 'Editar persona', showCancelButton: true, confirmButtonText: 'Guardar', cancelButtonText: 'Cancelar', focusConfirm: false,
        html: field('e_name', 'Nombre', p.name, 'text', 'autocapitalize="words"') + field('e_phone', 'Teléfono', p.phone || '', 'tel') + '<label for="e_notes">Notas</label><textarea id="e_notes" rows="3">' + esc(p.notes || '') + '</textarea>',
        preConfirm: function () { return { person_name: v('e_name'), phone: v('e_phone') || null, notes: v('e_notes') || null }; }
      }).then(function (r) { if (r.isConfirmed) { api('PUT', 'persons/' + id, r.value).done(function () { toast('Guardado'); reload(); }).fail(fail); } });
    },
    backup: function () {
      Sheet.fire({ title: 'Creando backup…', didOpen: function () { Swal.showLoading(); }, allowOutsideClick: false, showConfirmButton: false });
      api('POST', 'backup').done(function (d) {
        var b = d.backup;
        Sheet.fire({ title: b.errores.length ? 'Backup con avisos' : 'Backup listo', confirmButtonText: 'Listo', html: '<p>' + esc(b.archivo) + '<br><span style="color:var(--muted)">' + esc(b.bytes) + ' bytes' + (b.cifrado ? ' · cifrado' : '') + '</span></p><p>Correo: <b>' + (b.correo ? 'enviado' : 'no') + '</b> · Drive: <b>' + (b.drive ? 'subido' : 'no') + '</b></p>' + (b.errores.length ? '<p style="color:var(--danger);font-size:var(--fs-base)">' + esc(b.errores.join('; ')) + '</p>' : '') });
      }).fail(function (xhr) { Swal.close(); fail(xhr); });
    },
    import: function () {
      Sheet.fire({
        title: 'Importar préstamos', showCancelButton: true, confirmButtonText: 'Importar', cancelButtonText: 'Cancelar',
        html: '<p style="color:var(--muted);font-size:var(--fs-base);margin:0 0 6px">Pega un JSON con <code>items</code>. Con <b>ref</b> único puedes repetirlo sin duplicar.</p><textarea id="imp" rows="9" style="font-family:monospace;font-size:var(--fs-sm)" placeholder=\'{"items":[{"person_name":"Ana","principal":300000,"rate":8,"start_date":"2025-11-01","ref":"wa-001"}]}\'></textarea>',
        preConfirm: function () { try { return JSON.parse($('#imp').val()); } catch (e) { Swal.showValidationMessage('JSON inválido'); return false; } }
      }).then(function (r) {
        if (!r.isConfirmed) { return; }
        api('POST', 'import', r.value).done(function (d) {
          Sheet.fire({ title: d.ok ? 'Importado' : 'Revisa los errores', confirmButtonText: 'Listo', html: '<p>' + esc(d.texto) + '</p>' + (d.errores ? '<pre style="font-size:var(--fs-sm);white-space:pre-wrap">' + esc(JSON.stringify(d.errores, null, 1)) + '</pre>' : '') });
          if (d.ok) { reload(); }
        }).fail(fail);
      });
    },
    install: function () { if (S.deferred) { S.deferred.prompt(); S.deferred = null; } },
    iosinstall: function () { Sheet.fire({ title: 'Instalar en iPhone', confirmButtonText: 'Entendido', html: '<p>Abre esta página en <b>Safari</b>, toca <b>Compartir</b> y luego <b>Añadir a pantalla de inicio</b>.</p>' }); },
    delaccount: function () {
      Sheet.fire({
        title: 'Eliminar mi cuenta', input: 'password', inputPlaceholder: 'Tu contraseña', inputAttributes: { autocomplete: 'current-password' },
        html: '<p>Se borran tu espacio, las personas, los préstamos y todo tu dinero registrado. No se puede deshacer. Escribe tu contraseña para confirmar.</p>',
        showCancelButton: true, confirmButtonText: 'Eliminar', cancelButtonText: 'Cancelar', customClass: $.extend({}, CLS, { confirmButton: 'btn danger' }), showLoaderOnConfirm: true,
        preConfirm: function (pw) {
          if (!pw) { Swal.showValidationMessage('Escribe tu contraseña'); return false; }
          return api('POST', 'account/delete', { password: pw }).then(null, function (xhr) { Swal.showValidationMessage(errText(xhr)); });
        }
      }).then(function (r) {
        if (!r.isConfirmed || !r.value) { return; }
        Store.clear(); if (pkSpace() === curSpace) { pkSet(''); } setSpace('', '', false); S.loaded = false; $view.html(''); renderBanner(); login(); toast('Tu cuenta y tus datos se eliminaron');
      });
    },
    logout: function () {
      var n = outbox().length;
      function go() { api('POST', 'logout').always(function () { Store.clear(); S.loaded = false; $view.html(''); renderBanner(); login(); }); }
      if (n) { danger('Hay ' + n + ' cambio(s) sin sincronizar', 'Si sales ahora se perderán.', 'Salir y perderlos').then(function (r) { if (r.isConfirmed) { go(); } }); } else { go(); }
    }
  };

  // Menú del botón "+"
  var MENU = {
    loan: function () { newLoan(''); }, pay: quickPay,
    gasto: function () { mvForm('gasto'); }, ingreso: function () { mvForm('ingreso'); }, transfer: transferForm
  };
  function fabMenu() {
    function b(k, icon, t, s) { return '<button class="item" data-menu="' + k + '">' + chipIcon(icon, '') + '<div class="main"><div class="t">' + t + '</div><div class="s">' + s + '</div></div></button>'; }
    Sheet.fire({
      title: 'Agregar', showConfirmButton: false, showCancelButton: true, cancelButtonText: 'Cerrar',
      html: '<div class="card menu">' + b('loan', 'plus', 'Nuevo préstamo', 'A una persona, con cuotas') + b('pay', 'coins', 'Registrar abono', 'Un pago recibido') +
        b('gasto', 'arrow-up', 'Gasto', 'Dinero que sale de tus cuentas') + b('ingreso', 'arrow-down', 'Ingreso', 'Dinero que entra') + b('transfer', 'swap', 'Transferir / avance TC', 'Entre tus cuentas') + '</div>'
    });
  }

  $(document).on('click', '[data-menu]', function () { var fn = MENU[$(this).data('menu')]; Swal.close(); if (fn) { setTimeout(fn, 280); } });
  $(document).on('click', '[data-act]', function (e) {
    var $b = $(this), fn = actions[$b.data('act')];
    if (fn) { e.preventDefault(); e.stopPropagation(); fn($b); }
  });
  $(document).on('input', '#q', function () { S.q = this.value; renderPeopleList(); });
  $(document).on('input', '.js-money', function () { var d = this.value.replace(/\D/g, ''); this.value = d ? Number(d).toLocaleString('es-CO') : ''; });
  $(document).on('input', '.js-signed', function () { var neg = this.value.indexOf('-') !== -1, d = this.value.replace(/\D/g, ''); this.value = (neg ? '-' : '') + (d ? Number(d).toLocaleString('es-CO') : ''); });
  $('#fab').on('click', fabMenu);
  $('#syncbtn').on('click', showOutbox);

  window.addEventListener('hashchange', route);
  window.addEventListener('offline', function () { setNet('offline'); });
  window.addEventListener('online', function () { net = 'ok'; renderBanner(); sync(); if (S.loaded && !outbox().length) { reload(); } });
  window.addEventListener('beforeinstallprompt', function (e) { e.preventDefault(); S.deferred = e; });

  // ---------- Arranque ----------
  if ('serviceWorker' in navigator) { window.addEventListener('load', function () { navigator.serviceWorker.register('sw.js?v=' + APP_BUILD).catch(function () { /* sin HTTPS/localhost no hay SW */ }); }); }
  renderBanner();
  $('#loginver').text('v' + APP_VERSION);
  // Etiqueta de versión siempre visible: permite comprobar que la app ya está actualizada
  function verTag() {
    var when = APP_BUILD ? new Date(APP_BUILD * 1000).toLocaleString('es-CO', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : '';
    $('#vertag').text('v' + APP_VERSION + (when ? ' · ' + when : '') + (pendingBuild ? ' · actualizando…' : ''));
  }
  verTag();
  function boot() {
    api('GET', 'me').done(function (d) {
      if (d.autenticado) { if (d.espacio) { setSpace(d.espacio.slug, d.espacio.name, d.admin); } S.termsPending = !!d.terminos_pendientes; route(); sync(); if (S.termsPending) { termsSheet(); } } else { login(); }
    }).fail(function (xhr) {
      // Sin red o servidor caído: se abre con lo guardado en el teléfono
      if (isNetFail(xhr) && Store.get('c:summary')) { route(); } else if (isNetFail(xhr)) { noData(xhr); } else { login(); }
    });
  }
  $('#unlockbtn').on('click', function () { tryUnlock(false); });
  $('#pwbtn').on('click', function () { login(function () { lockUI(false); booted = true; }); });
  // Al volver a la app tras más de 30 s en segundo plano se vuelve a pedir Face ID
  document.addEventListener('visibilitychange', function () {
    if (document.hidden) { hiddenAt = Date.now(); }
    else if (pkReady() && booted && !locked && hiddenAt && Date.now() - hiddenAt > 30000) { lockUI(true); }
  });
  var urlToken = new URLSearchParams(location.search).get('t');
  if (urlToken && /^[A-Za-z0-9_-]{40,60}$/.test(urlToken)) { booted = true; startFromToken(urlToken); }
  else if (pkReady()) { lockUI(true); setTimeout(function () { tryUnlock(true); }, 300); } else { booted = true; boot(); }
})(jQuery);
