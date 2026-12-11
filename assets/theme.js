/* Aplica el tema guardado antes de pintar (evita el destello claro/oscuro). 'auto' sigue al sistema. */
(function () {
  try {
    var t = localStorage.getItem('cobro.theme');
    if (t === 'light' || t === 'dark') { document.documentElement.setAttribute('data-theme', t); }
  } catch (e) { /* almacenamiento bloqueado: se usa el tema del sistema */ }
})();
