# Interés por mes completo, cuotas, dinero propio, recordatorios y offline-first
- 2026-12-11 · Claude Sonnet 5.5 · J:\www\cobro_claude · Tipo: implementación

## 1. Consulta del usuario
Lista de 10 puntos: interés por mes completo si el préstamo ya empezó; cuotas (por tiempo, X cuotas, semanal/quincenal/mensual; defecto 2 meses); interés compuesto sobre lo adeudado (ej. Diego 2M: 200k; paga 700k → 200 interés + 500 capital → mes siguiente 150k; sin pagar → 220k); pago a interés primero y a capital si el interés del mes ya está pago; fuentes de fondos (avance de TC, "préstamos anteriores"); control total del dinero con botón "Yo"; no perder los datos reales de la BD; lista de morosos para WhatsApp; panel de recordatorios con check por persona. Después: "La app nunca puede dejar de funcionar, así el servidor no responda… guarda datos locales, sincroniza luego, e informa si no hay internet o si el servidor falla".

## 2. Contexto previo
Fases 1–3 (API, PWA, estilo vidrio) en `ESTADO.md`. Se reemplaza el interés simple diario por el modelo mensual compuesto.

## 3. Decisiones
- Interés por periodos mensuales completos; periodo 0 desde el día de inicio; el impago se capitaliza (`Calculator`).
- Cuotas calculadas, no almacenadas (`Schedule`); defecto 2 meses solo al crear por API/UI, no en import.
- Ledger propio (`accounts`/`movements`) ligado a préstamos y abonos; tarjeta con saldo negativo = deuda.
- Recordatorio = fila por persona y mes (`reminders`).
- Offline: localStorage + cola con `cid` idempotente en servidor (tabla `idempotency`), en vez de IndexedDB/Background Sync (más simple, sin librerías).
- Migración automática con copia `.pre-v2.bak`; respaldo manual previo de la BD real.

## 4. Qué se hizo
Backend: `src/Calculator.php`, `Schedule.php`, `Ledger.php` (nuevos), `Db.php` (v2), `Repo.php`, `Api.php` (rutas accounts/movements/finance/reminders, wrapper idempotente), `tests/run.php` (119 pruebas). Frontend: `index.html` (pestaña Yo, banner), `assets/app.css`, `assets/app.js` (reescrito completo con capa offline), `sw.js` cobro-v4. Docs: README, skill (repo + instalada), ESTADO.

## 5. Respuesta al usuario
Resumen en español de lo anterior y de lo no verificado.

## 6. Verificación
`php tests/run.php` → 119 pasaron, 0 fallaron. Navegador 375×812 con mock de instantáneas de la API real (scratchpad `mock2.js`/`seed.php`): carga normal; recarga con servidor caído muestra datos guardados + aviso "El servidor no responde"; abono hecho sin servidor queda en cola; al volver el servidor se envía una sola vez (cid) y el aviso desaparece. NO verificado: service worker real, correo/Drive, Apache, teléfono real, modo claro de pantallas nuevas, flujo de la cola con errores 4xx, pestaña Yo sin conexión con movimientos pendientes (solo código).

## 7. Pendientes y riesgos
- La BD real migra en la primera petición; el préstamo de Diego queda sin plan de cuotas (legado) y se puede editar.
- Datos financieros en localStorage del teléfono (pedido por el usuario); se borran al cerrar sesión.
- Cola de varios dispositivos: no hay resolución de conflictos (último gana por orden de llegada).
- Residuo: `storage/backups_test_51176/` de una prueba fallida (pendiente de borrar).

## 8. Próximo paso exacto
Subir al hosting, abrir la app una vez con internet (migra y llena la caché) y probar modo avión.
