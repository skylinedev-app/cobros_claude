/* Service worker de Cobro.
 * - Shell estático (HTML/CSS/JS/íconos): stale-while-revalidate → abre al instante y también sin conexión.
 * - Librerías de CDN (jQuery, SweetAlert2): cache-first.
 * - api/: NUNCA se cachea (son datos financieros); sin red, la app muestra el aviso "sin conexión".
 * Sube VERSION cuando cambies archivos del shell para que se refresquen.
 */
var VERSION = 'cobro-v4';
var SHELL = [
  './', 'index.html', 'assets/app.css', 'assets/app.js', 'assets/theme.js', 'manifest.webmanifest',
  'assets/icons/icon-192.png', 'assets/icons/icon-512.png', 'assets/icons/apple-touch-icon.png', 'assets/icons/favicon-32.png'
];
var CDN = ['code.jquery.com', 'cdn.jsdelivr.net'];

self.addEventListener('install', function (e) {
  e.waitUntil(
    caches.open(VERSION).then(function (c) {
      return Promise.all(SHELL.map(function (u) { return c.add(u).catch(function () {}); }));
    }).then(function () { return self.skipWaiting(); })
  );
});

self.addEventListener('activate', function (e) {
  e.waitUntil(
    caches.keys().then(function (keys) {
      return Promise.all(keys.filter(function (k) { return k !== VERSION; }).map(function (k) { return caches.delete(k); }));
    }).then(function () { return self.clients.claim(); })
  );
});

self.addEventListener('fetch', function (e) {
  var req = e.request;
  if (req.method !== 'GET') { return; }
  var url = new URL(req.url);

  if (url.origin === location.origin && url.pathname.indexOf('/api/') !== -1) { return; } // red, sin caché

  if (CDN.indexOf(url.hostname) !== -1) {
    e.respondWith(
      caches.match(req).then(function (hit) {
        return hit || fetch(req).then(function (res) {
          var copy = res.clone();
          caches.open(VERSION).then(function (c) { c.put(req, copy); });
          return res;
        });
      })
    );
    return;
  }

  if (url.origin === location.origin) {
    e.respondWith(
      caches.match(req, { ignoreSearch: true }).then(function (hit) {
        var net = fetch(req).then(function (res) {
          if (res && res.ok) {
            var copy = res.clone();
            caches.open(VERSION).then(function (c) { c.put(req, copy); });
          }
          return res;
        }).catch(function () { return hit || (req.mode === 'navigate' ? caches.match('index.html') : undefined); });
        return hit || net;
      })
    );
  }
});
