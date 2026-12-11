# Construcción inicial del sistema Cobro (préstamos)
- 2026-12-11 · Claude Sonnet 5.5 · J:\www\cobro_claude · Tipo: diseño + implementación

## 1. Consulta del usuario
"vamos a hacer un proyecto en el cual vamos a registrar préstamos que yo hago a algunos amigos… una skill en la cual yo te diga, crea un préstamo a tal persona y si es nueva se crea… PHP con JavaScript… jQuery… Sweet Alert… comando con Siri… API para consultar… migrar desde WhatsApp… Quiero que tomes el control… no me hagas preguntas… utiliza superpowers también ECC… SQLite… hosting compartido… enviar correos de esa base de datos… comprimida… o a un drive."

## 2. Contexto previo
Carpeta vacía. PHP solo en Laragon (8.1.10).

## 3. Decisiones
- PHP plano + router `?r=` (descartados Slim/Laravel/MySQL) → hosting compartido.
- Interés % mensual simple, devengo diario, abono interés→capital, saldos calculados.
- Auth doble: sesión+X-Requested-With / Bearer SHA-256; throttling por IP.
- Backups: gzip + AES-256-GCM obligatorio para enviar; correo (mail()) + Drive vía Apps Script (sin OAuth).
- Brainstorming omitido por instrucción explícita "no me hagas preguntas"; diseño/plan escritos igual.

## 4. Qué se hizo
Ver ESTADO.md (mapa). Pruebas `tests/run.php` (54). Agentes ECC `php-reviewer` y `security-reviewer`: aplicados rutas con segmentos sobrantes, display_errors, transacciones BEGIN IMMEDIATE (OJO: `inTransaction()` no detecta BEGIN manual en PHP 8.1 → ROLLBACK con try/catch), carrera de migración, nameKey vacío, XSS (esc con comillas, titleText), sesiones con caducidad, logout POST, CSP, backup cifrado obligatorio, restore con comprobaciones. Skill instalada en `C:\Users\cesar\.claude\skills\prestamos\`.

## 5. Respuesta dada al usuario
Resumen de lo construido, qué debe hacer él (setup, env de la skill, cron, Siri) y qué quedó sin hacer.

## 6. Verificación
54/54 pruebas; HTTP real vía php-cgi (login, CSRF, Bearer, abono, backup, logout). NO verificado: UI en navegador (php -S no responde aquí), envío real de correo, subida a Drive, Apache/.htaccess en hosting real.

## 7. Pendientes y riesgos
Ver ESTADO.md §Pendiente. Riesgo: `.htaccess` ignorado en el hosting → comprobar 403 en config.php/storage.

## 8. Próximo paso
Desplegar, `php bin/setup.php`, crear `prestamos.env`, importar créditos de WhatsApp.
