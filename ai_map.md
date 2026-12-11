# ai_map — búsquedas resueltas (rutas, binarios, hallazgos de entorno)

| Qué se buscó | Resultado | Fecha | Cómo |
|---|---|---|---|
| PHP CLI (no está en PATH) | `C:\laragon\bin\php\php-8.1.10-Win32-vs16-x64\php.exe` (8.1.10 ZTS; ext: pdo_sqlite, zip, zlib, curl, openssl, mbstring). También hay 7.0, 7.2 | 2026-12-11 | `Get-ChildItem C:\laragon\bin\php` |
| PHP CGI para probar la capa HTTP | `C:\laragon\bin\php\php-8.1.10-Win32-vs16-x64\php-cgi.exe` (con env `REDIRECT_STATUS=1 REQUEST_METHOD QUERY_STRING CONTENT_LENGTH SCRIPT_FILENAME HTTP_AUTHORIZATION`, cuerpo por stdin) | 2026-12-11 | probado: funciona |
| `php -S` (servidor embebido) | **No responde en este entorno** (acepta la conexión y se cuelga, incluso con un `ping.php`); no es bug del proyecto. Usar php-cgi o Apache de Laragon (`C:\laragon\bin\apache\httpd-2.4.54-win64-VS16`) | 2026-12-11 | prueba con curl y `--max-time` |
| Carpeta del proyecto | `J:\www\cobro_claude` (no es repo git). Otros proyectos vecinos no relacionados: `J:\www\api_cobross`, `J:\www\amortizacion` | 2026-12-11 | `ls /j/www` |
| Skill instalada a nivel usuario | `C:\Users\cesar\.claude\skills\prestamos\SKILL.md` (fuente: `skill/prestamos/SKILL.md`). Config del usuario: `C:\Users\cesar\.claude\prestamos.env` (NO existe aún; la crea el usuario) | 2026-12-11 | `cp` |
| Copia de pruebas E2E | `C:\Users\cesar\AppData\Local\Temp\claude\s\882607373008\scratchpad\e2e_run1` (config de PRUEBA, contraseña de prueba; descartable) | 2026-12-11 | — |
| Hooks que intervienen | GateGuard (ECC) pide "facts" antes de la 1ª escritura de cada archivo y en `rm`; se satisface presentando los datos y repitiendo la misma llamada | 2026-12-11 | — |
