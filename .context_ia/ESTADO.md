# ESTADO — Cobro (préstamos a amigos) · actualizado 2026-12-11

## Objetivo
Sistema para registrar préstamos de Julio a amigos, operable por: web (jQuery+SweetAlert2), Claude (skill `prestamos`), Siri Atajos (API). Migrar créditos desde WhatsApp/otros sistemas. Backups comprimidos/cifrados por correo y Google Drive. Hosting compartido → PHP plano + SQLite.

## Stack y decisiones vigentes
PHP ≥7.4 sin Composer · SQLite (PDO, journal DELETE) · jQuery 3.7.1 + SweetAlert2 11 por CDN (CSP) · Interés simple % mensual, devengo diario (tasa/30), abono paga interés→capital, saldos calculados al consultar · Auth: sesión+`X-Requested-With` (web) o Bearer SHA-256 (API) · Backups: VACUUM INTO→gzip→AES-256-GCM→mail()/Apps Script→Drive; sin passphrase no se envía.
Diseño: `docs/superpowers/specs/2026-12-11-cobro-prestamos-design.md` · Plan: `docs/superpowers/plans/2026-12-11-cobro-prestamos-plan.md`.

## Mapa de archivos
`src/{Calculator,Db,Repo,Api,ApiException,Auth,Backup,bootstrap}.php` · `api/index.php` (router `?r=`) · `index.html`, `assets/app.{js,css}` · `cron/backup.php` (CLI) · `bin/setup.php` (genera config.php, clave API, passphrase) · `bin/restore.php` · `tests/run.php` · `skill/prestamos/SKILL.md` (copia instalada en `C:\Users\cesar\.claude\skills\prestamos\`) · `docs/{BACKUPS,SIRI}.md`, `README.md`.

## Hecho
Todo el código, 54 pruebas pasando (`php tests/run.php`), prueba HTTP real vía php-cgi OK, revisión ECC php-reviewer + security-reviewer aplicada (rutas, XSS, sesiones, transacciones, backups cifrados obligatorios).

## Rediseño móvil/PWA (2026-12-11, 2ª tanda)
UI mobile-first rehecha: `index.html` (sprite SVG, tabbar con FAB), `assets/app.css` (tokens claro/oscuro, hero con anillo, hojas SweetAlert), `assets/app.js` (router por hash: inicio/personas/cobros/persona/mas/nuevo), `assets/theme.js`, `manifest.webmanifest`, `sw.js` (VERSION cobro-v2; shell SWR, CDN cache-first, api/ nunca), `assets/icons/*.png` (`bin/make-icons.php`). Verificada visualmente en el navegador del panel a 375×812 (oscuro) con API simulada (node mock en el scratchpad). NO verificado: registro del service worker (el panel lo bloquea), instalación real, modo claro, escritorio. Los 4 enlaces de Facebook del usuario NO se pudieron ver (reels con login); pedir capturas si quiere ajustar al estilo de esos videos.

### 3ª tanda: estilo "vidrio" (capturas de Cirrel/Taivo/Horalo que envió el usuario)
- `GET summary` ahora devuelve `por_mes` (6 meses: prestado por `start_date`, cobrado por `paid_at`); 56 pruebas pasan.
- `app.css`: fondo con luces radiales, tarjetas translúcidas con blur, entrada escalonada (`rise`), gráfica (`.chart`, línea que se dibuja, área, punto final), `.delta`.
- `app.js`: `areaChart()`, `smooth()`, `delta()`; KPI "Prestado/mes" con variación y tarjeta "Flujo de los últimos 6 meses". `sw.js` VERSION cobro-v3.
- Verificado en 375×812 en tema oscuro y claro con API simulada. No se pudo ver el movimiento de los reels (solo imágenes); si pasa el video, instalar ffmpeg para sacar fotogramas.

### 4ª tanda (2026-12-11): interés por mes completo, cuotas, dinero propio, recordatorios, offline-first
- Modelo nuevo (`Calculator`, `Schedule`): mes completo desde el día 1, interés impago → capital, abono a interés primero y luego capital; cuotas semanal/quincenal/mensual (defecto 2 meses). Sustituye el devengo diario de arriba (`interes_diario` ya no existe; ahora `interes_mes`, `proximo_cobro`, `cuotas[]`).
- Dinero propio (`Ledger`, tablas `accounts`/`movements`, pestaña **Yo**), recordatorios por persona/mes (`reminders`, pestaña Cobros→Recordar), idempotencia `cid` (tabla `idempotency`). `Db::LATEST=2`; migra solo y deja `storage/prestamos.sqlite.pre-v2.bak`. Respaldo manual previo: `storage/prestamos.PRE-CUOTAS-20261211.sqlite`.
- Offline-first en `assets/app.js`: caché de GET en localStorage (`cobro.v1.c:*`), cola `cobro.v1.outbox`, banner "Sin internet" / "El servidor no responde", sync al volver la red (cada 20 s), superposición optimista de abonos/movimientos. `sw.js` VERSION cobro-v4.
- 119 pruebas pasan. Verificado en navegador 375×812 con un mock que sirve instantáneas de la API real: carga con servidor caído, aviso, abono encolado y sincronizado una sola vez. NO verificado: SW real, correo/Drive, Apache/.htaccess, un teléfono real, modo claro de las pantallas nuevas.

### 5ª tanda (2026-12-11): despliegue y Face ID
- Desplegado en https://cobros.skylinedev.top (git, rama master, remoto skylinedev-app/cobros_claude). Bugs de producción corregidos: CSP `connect-src` para el CDN (sw.js), y la BD real quedó en v2 sin tabla `idempotency` → migración v3 de reparación. El aviso de red ahora muestra el código/ruta del fallo.
- Face ID (WebAuthn): `src/Passkey.php`, tabla `passkeys` (migración v4, `Db::LATEST=4`), rutas `passkey/options|login` (sin sesión) y `passkey/register-options|register`, `passkeys`, `DELETE passkeys/ID` (con sesión web). Cliente: pantalla `#lock`, `pkEnable/pkUnlock/tryUnlock` en `assets/app.js`, fila en **Más**, botón "Face ID" en el login. Flag local `cobro.pk` (id de credencial, sobrevive al logout). `sw.js` cobro-v6. 136 pruebas (incluye registro/entrada con clave P-256 real). NO verificado con biometría real (solo en iPhone del usuario).

### 6ª tanda (2026-12-11): login nuevo y actualización por versión
- Login a pantalla completa (`#login` en `index.html`, `login()` en `app.js`; ya no es un Swal). Error animado, botón Ver/Ocultar, Face ID si está activo.
- Versionado: `src/Build.php` (`id()` = mtime máx. del shell, `VERSION`='1.2.0'), `index.php` (página dinámica sin caché con `?v=` y `<meta name="app-build">`), cabecera `X-App-Build` en toda la API + `build` en `me`, cliente: `newBuild/applyUpdate` (limpia SW y cachés y recarga `/?v=N`; guard `sessionStorage cobro.upd` contra bucles). `sw.js` ahora se registra `sw.js?v=N` (caché `cobro-N`, red primero para páginas, `?v=` inmutable, avisa `sw-updated`). `.htaccess`: `DirectoryIndex index.php`, `index.html` se reescribe a `index.php`. 144 pruebas. Verificado en navegador con mock (login OK/KO, actualización 1000→2000). NO verificado: el service worker real (el panel no lo permite), Apache real.
- Transición: los teléfonos con el SW viejo (v6) necesitan una apertura extra tras el primer despliegue.

### 7ª tanda (2026-12-11): datos de cobro en el mensaje y versión visible
- `accounts.pay_info` (migración v5, `Db::LATEST=5`; bases con datos reciben la cuenta "Bre-B" con `@recogedor`). `Ledger::message($r, $payTo)` agrega "Puedes pagarme por transferencia: • <cuenta>: <pay_info>". API: `pay_info` (alias `datos_pago`, `llave`). UI: campo en el formulario de cuenta; etiqueta `#vertag` (`Build::VERSION`=1.3.0 + fecha del build). 152 pruebas.

### 8ª tanda (2026-12-19): espacios, valores por defecto, autocompletar y métricas
- Migración v6 (`settings`, `spaces`). `src/Spaces.php` (slug, `connect`, `adminRoute`), `api/index.php` abre la base del espacio de la sesión (`$_SESSION['space']`; '' = principal; clave API = principal); rutas `admin/spaces` (GET/POST/PUT, solo sesión del principal), `login`/`passkey/*` aceptan `espacio`. `Auth::login($pw,$ip,$space,$hash)`, `openSession($space)`, `space()`. Backups con prefijo por espacio (`cfg backup.prefix`), `cron/backup.php` recorre espacios activos.
- `Api`: `settings` (GET/PUT; `DEFAULT_RATE`=10; guarda `last_*` al crear préstamo), `stats` (gran dia|semana|mes, meses 1|3|6, `previo`). Préstamo nuevo sin `rate` → interés por defecto.
- Cliente: caché/cola por espacio (`cobro.v1.s-<slug>.`), login con campo Espacio y enlace "Panel administrativo", vista `#/admin`, `prefsForm`, `personPicker` (autocompletar con bloqueo, envía `person_id`), tarjeta "Movimiento" con segmentos. `Build::VERSION`=1.4.0. 171 pruebas + 23 HTTP (php-cgi, `scratchpad/http.py`).

### 9ª tanda (2026-12-19): correo/enlaces y mensaje editable con historial
- Migración v7 (`spaces.email`, `token_hash`, `token_expires`, `token_kind`). `src/Mailer.php` (mail() + `baseUrl`). `Spaces::issueLink/byToken/setPasswordWithToken`; rutas públicas `recover`, `token`, `token/password` en `api/index.php`; `admin/spaces` acepta `correo`, contraseña opcional (invitación) y `enviar_enlace`.
- `Calculator::simulate(..., &$log)` + `Calculator::history()`; `Ledger::historyText()`; recordatorios traen `historial`; el mensaje ya no lleva "#id". Cliente: `openWa` abre hoja editable con casilla de historial (enlace real a wa.me), `linkSheet`, botones Correo/Enviar enlace, "¿Olvidaste tu contraseña?", pantalla `?t=` para crear contraseña. `Build::VERSION`=1.5.0. 177 pruebas + 19 HTTP (`scratchpad/http2.py`). NO verificado: entrega real de correo (mail() del hosting).

### 10ª tanda (2026-12-30): pagados plegados, saldar con descuento y detalle de fuente
- Migración v8: `payments.kind` ('abono'|'descuento'). `POST payments` con `saldar:true` crea el descuento por lo que falte a esa fecha (`Calculator::summarize(..., $date)`). `simulate` separa `total_pagado` (dinero) de `descontado`; summary/stats/recordatorios ignoran descuentos; `historyText` muestra "− $X descuento".
- Cliente: `closedCard` + `abonosTl` (pagados abajo en `<details>`), casilla en `pay()`, `accountView` (ruta `#/cuenta/<id>`, usa `movements&month=all&account_id=`), `mvItem` compartido, `refreshMoney`, `numify()` en `api()` (algunos PHP devuelven ids/montos como texto). `Build::VERSION`=1.7.0. 186 pruebas. Probado en navegador con copia aislada `J:/www/cobro_e2e` (datos sintéticos).

### 11ª tanda (2026-12-30): /finalizar-web (v1.8.0)
- Auditoría en `docs/FINALIZAR_WEB.md`. `legal.php`, `404.html`, `LICENSE`; migración v9 (`spaces.terms_*`, tabla `audit`); rutas `terms/accept` y `account/delete`; `Spaces::delete`; `cobro_security_headers/host_allowed/legal` en bootstrap; SRI en CDN; tokens `--sp-*`/`--fs-*`; `sw.js` solo cachea la app como página offline.
- Falta: `config.php` → `'legal' => ['responsable','ciudad','correo']`, y el titular en `LICENSE`. Commit local SIN push (regla de la skill).

## Pendiente (requiere al usuario)
1. Subir al hosting y correr `php bin/setup.php --email=...` (guardar contraseña, clave API y clave de backups).
2. Crear `C:\Users\cesar\.claude\prestamos.env` con `PRESTAMOS_URL` y `PRESTAMOS_KEY` para la skill.
3. Configurar cron diario y (opcional) Apps Script de Drive (`docs/BACKUPS.md`); crear atajo Siri (`docs/SIRI.md`).
4. Migración: pegar chats de WhatsApp en una conversación con Claude → skill arma el JSON de `import` con `ref` estable.
5. Mejoras no hechas (revisión): límite de frecuencia de `POST backup`, clave de API con alcance reducido, contador global de intentos de login, alojar jQuery/Swal en local con SRI.

## Comandos
`C:\laragon\bin\php\php-8.1.10-Win32-vs16-x64\php.exe tests/run.php` · `php -S` NO responde en este entorno (usar php-cgi, ver ai_map.md).

## Reglas del usuario
Usar superpowers y ECC; sin preguntas; jQuery + SweetAlert; SQLite; nada de librerías avanzadas. GateGuard (ECC) exige presentar "facts" antes de cada primera escritura/`rm`.

## Próximo paso
Desplegar y ejecutar `bin/setup.php`; luego importar los créditos de WhatsApp.
