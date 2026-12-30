# Cobro — registro de préstamos

PHP (≥ 7.4) + SQLite + jQuery/SweetAlert2. Sin Composer ni frameworks: se sube por FTP/cPanel y funciona.

## Instalación en el hosting
1. Sube todo el contenido a una carpeta (ideal: **fuera** de `public_html`, y apunta un subdominio solo a esa carpeta; si no, funciona igual porque `.htaccess` bloquea `storage/`, `src/`, etc.).
2. Asegura permisos de escritura en `storage/`, `storage/backups/` y `storage/sessions/`.
3. Genera la configuración (por SSH o Terminal de cPanel):
   ```
   php bin/setup.php --email=tu@correo.com
   ```
   Imprime **una sola vez** la contraseña web y la clave de API. Guárdalas en tu gestor de contraseñas. (`config.php` queda fuera de git.)
4. Abre la web, entra con la contraseña. La base `storage/prestamos.sqlite` se crea sola.
5. Cron diario (cPanel → Cron Jobs): `0 3 * * * /usr/local/bin/php /ruta/a/cobro/cron/backup.php`
6. Usa **HTTPS** siempre (la clave de API viaja en una cabecera).
7. Comprueba que `https://TU-DOMINIO/cobro/config.php` y `/storage/prestamos.sqlite` responden **403/404**. Si se descargan, tu hosting ignora `.htaccess`: deja en `public_html` solo `index.html`, `assets/` y `api/`, mueve el resto fuera y ajusta el `require` de `api/index.php` y `COBRO_ROOT` en `src/bootstrap.php`.
8. jQuery y SweetAlert2 se cargan por CDN (con CSP restringida); para máxima seguridad descárgalos a `assets/` y cambia las rutas en `index.html`.

## App móvil (PWA)
La interfaz es mobile-first: barra inferior (Inicio · Personas · **+** · Cobros · **Yo**), tablero con anillo de "% recuperado", hojas inferiores para los formularios y tema claro/oscuro/automático. "Más" (tema, importar, backup, instalar, salir) está en el ícono de cuadrícula de Inicio y Yo.
- **Cobros**: Pendientes · Atrasados (quien no abonó este mes) · **Recordar** (un renglón por persona aunque tenga varias deudas, botón de WhatsApp con el mensaje ya redactado y un ✔ que se marca al enviarlo; el ✔ dura el mes).
- **Espacios para otras personas** (panel administrativo): el dueño entra por *Panel administrativo* en la pantalla de entrada (o el ícono de personas en Inicio / *Más*) y crea espacios en blanco con nombre, **usuario** y contraseña. Cada espacio es una base SQLite aparte (`storage/spaces/<usuario>.sqlite`), así que nadie ve datos de otro; la persona entra escribiendo su usuario en "Espacio" (vacío = el principal). Se puede cambiar la clave o desactivar un espacio (se cierra su sesión y sus datos se conservan); no se borran desde la app. Caché, cola sin conexión y Face ID del teléfono quedan separados por espacio. El cron respalda cada espacio activo (`espacio-<usuario>-…`). La clave API (Siri/Claude) siempre opera en el principal.
- **Guía de bienvenida**: la primera vez que alguien entra a un espacio vacío, un recorrido de 9 pasos resalta cada parte (botón +, Inicio, Personas, Cobros, Yo, Más y, para el dueño, el panel) y explica qué hace. Se muestra una vez por espacio en ese teléfono (`cobro.tour.<espacio>`) y se repite desde *Más → Ver guía de la app*.
- **Correo e invitación por enlace**: al crear un espacio puedes poner su **correo** y dejar la contraseña vacía; le llega un enlace (72 h, un solo uso) para crear la suya y entra de una vez. Si el correo no llega, el panel muestra el enlace para copiarlo o mandarlo por WhatsApp. En la entrada, *¿Olvidaste tu contraseña?* envía un enlace de 2 h al correo del espacio (misma respuesta exista o no el usuario, con límite por IP). Usa `mail()` del hosting; el remitente es `mail_from` (o `backup.email_from`) de `config.php`. La contraseña del administrador sigue cambiándose con `bin/setup.php`.
- **Mensaje de WhatsApp editable**: antes de enviarlo se abre para revisarlo y cambiarlo; ya no muestra el número interno del préstamo (si hay varios, los nombra por su fecha). Casilla opcional *Incluir el historial del crédito*: mes a mes, con el formato del cuaderno (saldo ——— fecha, + interés, − abono, línea), calculado con el mismo motor que el saldo.
- **Valores por defecto del préstamo** (en *Yo* y en el panel): interés (10% si no se cambia), cuotas, periodicidad y fuente. El formulario propone siempre la **última** cuota/periodicidad/fuente usadas. Un `POST loans` sin `interes` usa el interés por defecto (antes 0).
- **Persona con autocompletar**: al escribir aparecen solo las coincidencias; al tocar una, nombre y teléfono quedan bloqueados (botón *Cambiar* para elegir otra).
- **Movimiento en Inicio**: Día · Semana · Mes y últimos 1 · 3 · 6 meses (`GET stats&gran=&meses=`), con variación contra el periodo anterior; la elección se recuerda.
- **Datos de cobro en el mensaje**: cada cuenta (en **Yo**) tiene un campo *Datos para que te paguen* (p. ej. `@recogedor (llave Bre-B, funciona desde cualquier banco)`). Todas las cuentas que lo tengan se agregan al mensaje de WhatsApp como "Puedes pagarme por transferencia: • Bre-B: @recogedor…". Las bases con datos reciben automáticamente la cuenta **Bre-B** con la llave `@recogedor` (migración v5); los abonos que registres con "Entra a: Bre-B" suben su saldo. Para quitarla del mensaje, deja el campo vacío.
- **Versión visible**: etiqueta abajo a la derecha (`v1.3.0 · fecha del build`), también en *Más* y en la pantalla de entrada; si coincide con lo último que desplegaste, la app está actualizada.
- **Yo**: control de tu propio dinero: cuentas (efectivo, banco, tarjeta con cupo), ingresos, gastos, transferencias/avances de tarjeta (con comisión) y patrimonio neto = disponible − deuda de tarjetas + por cobrar. Un préstamo con "Fuente del dinero" genera solo el egreso; un abono con "Entra a" genera el ingreso. Para préstamos viejos sin registrar usa un gasto con categoría *Préstamos anteriores*.

### Face ID / huella
- Entra con tu contraseña, ve a **Más → Activar Face ID** y acepta el aviso del teléfono. Desde entonces la app se **bloquea** al abrirla (y al volver tras más de 30 s en segundo plano) y se desbloquea con Face ID; "Usar contraseña" sigue disponible. Para quitarlo: **Más → Face ID activado → Desactivar**.
- Es WebAuthn (passkeys, solo ES256 con verificación de usuario obligatoria). El servidor guarda **solo la clave pública** (tabla `passkeys`), emite retos firmados de un solo uso (3 min) y valida origen, dominio y firma (`src/Passkey.php`). Los intentos fallidos cuentan para el bloqueo de 5 intentos/15 min.
- Requiere **HTTPS** y el mismo dominio con el que se registró. En iPhone funciona en Safari y en la app instalada (iOS 16+, llavero de iCloud).
- Sin internet o con el servidor caído, Face ID desbloquea la app con los datos guardados (verificación solo local); en cuanto hay conexión se vuelve a validar al volver a abrirla.

### Funciona sin internet ni servidor
- Cada lectura exitosa se guarda en el teléfono (`localStorage`, prefijo `cobro.v1.`). Si no hay internet o el servidor falla/tarda más de 12 s, se muestran esos datos y un aviso arriba distingue **"Sin internet"** de **"El servidor no responde"** (con la fecha de la última sincronización).
- Lo que registres sin conexión (préstamos, abonos, movimientos, cuentas, recordatorios, ediciones, borrados) va a una **cola local** y se ve de inmediato (saldos ajustados, etiqueta ⏳). Se envía sola al volver la conexión (evento `online`, reintento cada 20 s y botón **Ver** del aviso). Cada envío lleva un `cid` único: si la respuesta se pierde y se reintenta, el servidor **no duplica** (devuelve `repetido:true`).
- Un cambio que el servidor rechaza (validación) queda marcado con su error en la cola para descartarlo o corregirlo; no bloquea los demás.
- **Privacidad:** los datos financieros quedan en el teléfono. *Cerrar sesión* los borra (avisa si hay cambios sin sincronizar). Usa bloqueo de pantalla.
- **Instalar en Android/Chrome:** abre la web por HTTPS → menú ⋮ → *Instalar app* (o el botón en **Más**).
- **Instalar en iPhone:** Safari → Compartir → *Añadir a pantalla de inicio*.
- **Atajos:** mantener pulsado el ícono ofrece "Nuevo préstamo" y "Cobros pendientes".
- **Actualizaciones automáticas (sin tocar nada):** el build es la fecha de modificación más reciente de los archivos de la interfaz (`src/Build.php`), así que sube solo con cada `git pull`. `index.php` sirve la página sin caché y con `?v=<build>` en css/js; **cada respuesta de la API trae `X-App-Build`** y, si es mayor que el de la app abierta, la app limpia su caché local y recarga con `?v=<build>` (si hay un formulario abierto, muestra "Hay una versión nueva · Actualizar" en vez de interrumpirte). El service worker se registra como `sw.js?v=<build>`: páginas primero por red (4 s máx.), archivos con `?v=` inmutables en caché, y **nunca guarda datos de `api/`**. La versión visible está en *Más* y en la pantalla de entrada (`Build::VERSION`; súbela cuando quieras una etiqueta legible). Despliega siempre con `git pull` (no copies archivos preservando fechas antiguas).
- **Entrada:** pantalla completa con la identidad de la app (contraseña con "Ver", error con animación y botón de Face ID si está activado).
- Regenerar íconos: `php bin/make-icons.php` (requiere GD).
- Los service workers exigen **HTTPS** (o `localhost`).

## Probar en local
```
php tests/run.php        # 119 pruebas, SQLite en memoria
```

## Modelo de cálculo
Interés **% mensual compuesto por mes completo**:
- El préstamo que ya empezó debe el mes completo desde el primer día (no por día).
- Cada mes cumplido cobra `tasa × (capital + interés impago)`: el interés no pagado pasa a ser capital del mes siguiente. Ej.: 2.000.000 al 10% → 200.000 el mes 1; si abona 700.000 (200.000 a interés + 500.000 a capital) el mes 2 cobra 150.000; si no abona, cobra 220.000.
- Un abono paga primero el interés pendiente; si ya está pagado, va directo a capital. Lo que sobre de la deuda queda como `exceso_pagado`.
- **Cuotas**: `installments` + `periodicity` (`semanal|quincenal|mensual`). Por defecto 2 meses (2 mensuales / 4 quincenales / 8 semanales); máx. 60; `cuotas:0` = sin plan (usa `vence`). El capital se reparte igual y la última cuota absorbe el resto; cada cuota suma el interés de ese momento. Un abono adelantado cubre las cuotas en orden.
- **Saldar con descuento**: en el abono, la casilla "Saldar con descuento" (API: `saldar: true` en `POST payments`) registra lo recibido y guarda el resto como un pago `kind: 'descuento'`: el préstamo queda en cero, pero el descuento no entra a ninguna cuenta ni cuenta como cobrado (`total_pagado` es solo dinero recibido; `descontado` aparte).
- Nada se guarda calculado: se recalcula al consultar. La respuesta trae `interes_mes` (próximo cobro), `proximo_cobro`, `cuotas[]`, `cuota_vencida`, `dias_atraso`.
- **Migración de datos:** la base se actualiza sola (`PRAGMA user_version`); antes de migrar un archivo existente guarda `storage/prestamos.sqlite.pre-v2.bak`.

En el perfil de cada persona, los préstamos pagados van al final y plegados (se abren con un toque). En **Yo**, tocar una cuenta o fuente abre su detalle (`#/cuenta/<id>`): saldo, lo que entró y salió y todos sus movimientos por mes (préstamos, abonos, avances, comisiones, gastos), con botón para editarla.

## Legal y privacidad
`legal.php` muestra la política de datos y los términos. Los datos del responsable van en `config.php`:
`'legal' => ['responsable' => '…', 'ciudad' => '…', 'correo' => '…']`. Opcional: `'allowed_hosts' => ['tu-dominio.com']`.
Si cambian los textos de fondo, sube `Spaces::TERMS_VERSION` y la app vuelve a pedir la aceptación. Auditoría: `docs/FINALIZAR_WEB.md`.

## API (JSON)
Base: `api/index.php?r=<ruta>`. Autenticación: `Authorization: Bearer <clave>` (o `X-Api-Key`). Montos en COP enteros; fechas `AAAA-MM-DD` (o `hoy`). Los campos aceptan alias en español (`persona`, `monto`, `interes`, `fecha`, `vence`, `notas`, `telefono`, `abono`).

| Método y ruta | Qué hace |
|---|---|
| `POST loans` `{persona, monto, interes?, fecha?, vence?, notas?, telefono?, ref?}` | Crea el préstamo; **crea la persona si no existe**, si existe la reutiliza (y actualiza teléfono si lo envías) |
| `GET query&name=juan` | Respuesta lista para voz en `texto` + detalle (cuánto debe, capital, intereses, vencidos) |
| `POST payments` `{persona \| loan_id, abono, fecha?, nota?}` | Registra un abono (por nombre si la persona tiene un solo préstamo abierto) |
| `GET summary` | Totales: por cobrar, capital, intereses, cobrado, vencidos, mayores deudores |
| `GET persons` · `GET persons/ID` · `POST persons` · `PUT persons/ID` · `DELETE persons/ID` | Personas |
| `GET loans[&person_id=]` · `GET loans/ID` · `PUT loans/ID` · `DELETE loans/ID` | Préstamos |
| `DELETE payments/ID` | Quita un abono |
| `POST import` `{items:[{person_name, principal, rate, start_date, ref, payments:[…]}]}` | Importación masiva **idempotente** por `ref` (máx. 500, todo o nada) |
| `POST backup` | Crea y envía un backup ahora |
| `POST loans` también acepta `{cuotas, periodicidad, cuenta}` | Plan de cuotas y fuente del dinero (cuenta) |
| `GET reminders[&solo=atrasados\|sin_abono]` · `POST reminders {person_id}` · `DELETE reminders/<person_id>` | Panel de recordatorios por persona (mensaje de WhatsApp en `mensaje`); el ✔ vale para el mes en curso |
| `GET accounts` · `POST/PUT/DELETE accounts` `{nombre, tipo, saldo_inicial, cupo}` | Cuentas (409 si tienen movimientos) |
| `GET movements[&month=AAAA-MM\|all&account_id=]` · `POST movements {kind: ingreso\|gasto\|transferencia, …}` · `DELETE movements/ID` | Ingresos, gastos y transferencias/avances (con `fee`) |
| `GET finance[&month=]` | Patrimonio, disponible, deuda de tarjetas, por cobrar, resumen del mes y gastos por categoría |

**Reintentos seguros:** cualquier `POST` acepta `cid` (8–64 caracteres `A-Za-z0-9_-`); si se repite devuelve la misma respuesta con `repetido:true` sin crear nada nuevo.

Ejemplo:
```
curl -X POST "https://TU-DOMINIO/cobro/api/index.php?r=loans" \
  -H "Authorization: Bearer $CLAVE" -H "Content-Type: application/json" \
  -d '{"persona":"Carlos Gómez","monto":"500.000","interes":10}'
```

## Más guías
- [Despliegue por git y cómo subir tu base de datos](docs/DEPLOY.md)
- [Backups, correo, Google Drive y restauración](docs/BACKUPS.md)
- [Atajo de Siri](docs/SIRI.md)
- [Skill de Claude](skill/prestamos/SKILL.md) (copiar a `~/.claude/skills/prestamos/`)
- Diseño y plan: `docs/superpowers/`
