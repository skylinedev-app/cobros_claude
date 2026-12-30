/* Service worker de Cobro (versionado por build).
 *
 * Se registra como sw.js?v=<build>: cada versión nueva del servidor es un worker nuevo con su propia caché.
 * - Páginas (navegación): primero la RED (máx. 4 s) → siempre ves la versión actual; sin red, la copia guardada.
 * - Archivos con ?v=<build> (app.js, app.css, theme.js): caché exacta por URL → inmutables, rápidos y seguros.
 * - Íconos/manifest: stale-while-revalidate. Librerías de CDN: cache-first.
 * - api/: NUNCA se cachea (son datos financieros).
 * Al activarse una versión nueva avisa a las pestañas abiertas ({type:'sw-updated'}) para que se actualicen.
 */
var BUILD = (new URL(self.location.href).searchParams.get('v') || '0').replace(/\D/g, '') || '0';
var CACHE = 'cobro-' + BUILD;
var PAGE = './';
var SHELL = [
  'assets/app.css?v=' + BUILD, 'assets/app.js?v=' + BUILD, 'assets/theme.js?v=' + BUILD, 'manifest.webmanifest',
  'assets/icons/icon-192.png', 'assets/icons/icon-512.png', 'assets/icons/apple-touch-icon.png', 'assets/icons/favicon-32.png'
];
var CDN = ['code.jquery.com', 'cdn.jsdelivr.net'];

self.addEventListener('install', function (e) {
  e.waitUntil(
    caches.open(CACHE).then(function (c) {
      var jobs = SHELL.map(function (u) { return c.add(new Request(u, { cache: 'reload' })).catch(function () {}); });
      jobs.push(fetch(PAGE, { cache: 'reload' }).then(function (r) { return r.ok ? c.put(PAGE, r) : null; }).catch(function () {}));
      return Promise.all(jobs);
    }).then(function () { return self.skipWaiting(); })
  );
});

self.addEventListener('activate', function (e) {
  e.waitUntil(
    caches.keys().then(function (keys) {
      var old = keys.filter(function (k) { return k !== CACHE; });
      return Promise.all(old.map(function (k) { return caches.delete(k); })).then(function () { return old.length > 0; });
    }).then(function (upgraded) {
      return self.clients.claim().then(function () {
        if (!upgraded) { return; }
        return self.clients.matchAll({ type: 'window' }).then(function (cs) {
          cs.forEach(function (c) { c.postMessage({ type: 'sw-updated', build: Number(BUILD) }); });
        });
      });
    })
  );
});

function put(req, res) {
  if (res && res.ok) { var copy = res.clone(); caches.open(CACHE).then(function (c) { c.put(req, copy); }); }
  return res;
}

self.addEventListener('fetch', function (e) {
  var req = e.request;
  if (req.method !== 'GET') { return; }
  var url = new URL(req.url);

  if (url.origin === location.origin && url.pathname.indexOf('/api/') !== -1) { return; } // red, sin caché

  if (CDN.indexOf(url.hostname) !== -1) {
    e.respondWith(caches.match(req).then(function (hit) { return hit || fetch(req).then(function (res) { return put(req, res); }); }));
    return;
  }
  if (url.origin !== location.origin) { return; }

  // Páginas: red primero (con tope), copia guardada si no hay red
  if (req.mode === 'navigate') {
    // Solo la app: otras páginas (legal.php, 404) no deben reemplazar la copia sin conexión
    if (!/\/(index\.(php|html))?$/.test(url.pathname)) { return; }
    e.respondWith(
      new Promise(function (resolve) {
        var done = false;
        // force=false (tope de 4 s): solo usa la copia si existe, si no sigue esperando a la red
        function fallback(force) {
          caches.match(PAGE, { ignoreSearch: true }).then(function (hit) {
            if (done) { return; }
            if (hit || force) { done = true; resolve(hit || Response.error()); }
          });
        }
        var timer = setTimeout(function () { fallback(false); }, 4000);
        fetch(req).then(function (res) {
          clearTimeout(timer);
          if (res && res.ok) { put(new Request(PAGE), res.clone()); }
          if (!done) { done = true; resolve(res); }
        }).catch(function () { clearTimeout(timer); fallback(true); });
      })
    );
    return;
  }

  // Archivos versionados: la URL exacta (con ?v=) es inmutable
  if (url.searchParams.has('v')) {
    e.respondWith(caches.match(req).then(function (hit) { return hit || fetch(req).then(function (res) { return put(req, res); }); }));
    return;
  }

  // Íconos y manifest: sirve lo guardado y refresca en segundo plano
  e.respondWith(
    caches.match(req).then(function (hit) {
      var net = fetch(req).then(function (res) { return put(req, res); }).catch(function () { return hit; });
      return hit || net;
    })
  );
});
