# Cobro — Registro de préstamos a amigos (diseño)

Fecha: 2026-12-11 · Estado: aprobado por delegación total del usuario ("toma el control, no hagas preguntas"). Todas las decisiones de abajo son **llamadas mías**, corregibles.

## Intención
Julio presta dinero a amigos. Quiere registrar/consultar préstamos hablando (Claude, Siri Atajos) y por una web simple, migrar créditos desde WhatsApp y otros sistemas, y no perder los datos si cae el hosting.

## Metas
- API REST JSON usable por Claude (skill), Siri Atajos y la web.
- "Crea un préstamo a X": si X no existe se crea la persona; si existe se reutiliza/actualiza y se agrega el préstamo.
- Consultas en lenguaje natural: cuánto debe X, capital, interés, vencimientos (`/query` devuelve campo `texto` listo para voz).
- Importación masiva idempotente (`ref` único) para migrar desde WhatsApp/otros sistemas.
- Backups automáticos comprimidos (gzip), opcionalmente cifrados, enviados por correo y/o a Google Drive.

## No metas / anti-metas
- Sin frameworks ni Composer (hosting compartido). Solo PHP ≥ 7.4 + PDO SQLite; en el navegador jQuery + SweetAlert2 por CDN.
- No guardar secretos en el repo/chat: `config.php` lo genera `bin/setup.php` localmente y está en `.gitignore`.
- No multiusuario: un solo dueño.

## Enfoques considerados
1. **PHP plano + SQLite + router por `?r=`** (elegido): cero dependencias, funciona en cualquier cPanel, fácil de depurar.
2. Micro-framework (Slim/Laravel): más ordenado pero exige Composer/CLI, contrario al pedido "nada avanzado".
3. Backend con MySQL del hosting: el usuario pidió SQLite explícitamente (un archivo = backup trivial).

## Decisiones clave
- **Dinero** en pesos enteros (COP, sin decimales). Interés: tasa **% mensual sobre capital pendiente**, devengo diario (tasa/30), simple (no compuesto). Un abono paga primero el interés acumulado y luego capital. Todo se calcula al consultar (no se guardan saldos → no se desincronizan).
- **Autenticación**: web = contraseña + sesión (cookie HttpOnly, SameSite=Lax, cabecera `X-Requested-With` anti-CSRF); API = `Authorization: Bearer <clave>` (o `X-Api-Key`), se guarda solo su SHA-256. Límite de intentos de login por IP.
- **SQLite** con `journal_mode=DELETE` (seguro en discos de red de hostings), `foreign_keys=ON`, `busy_timeout`.
- **Backups**: `VACUUM INTO` (copia consistente) → gzip → opcional AES-256-GCM (`backup_passphrase`) → correo con adjunto (`mail()`) y/o POST a un Google Apps Script propio que guarda en Drive; retención local configurable. Se ejecuta por cron CLI (`cron/backup.php`).
- **Seguridad de archivos**: `storage/` fuera de acceso web por `.htaccess` (y recomendación de ubicarlo fuera de `public_html`).

## Esquema
`persons(id, name, name_key UNIQUE, phone, notes, …)` · `loans(id, person_id, principal, rate, start_date, due_date, notes, ref UNIQUE, …)` · `payments(id, loan_id, amount, paid_at, note, …)` · `login_attempts`.

## Qué queda al implementador
Detalles de UI, textos, estilos. Ver plan en `docs/superpowers/plans/`.
