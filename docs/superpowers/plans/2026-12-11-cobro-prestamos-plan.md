# Plan de implementación — Cobro

Orden TDD: cada módulo con su prueba en `tests/run.php` (runner propio, sin PHPUnit).

1. **Calculator** (`src/Calculator.php`): resumen de un préstamo (capital, interés devengado, pagos aplicados interés→capital, estado). Pruebas con casos a mano.
2. **Db + Repo** (`src/Db.php`, `src/Repo.php`): migraciones por `user_version`, upsert de persona por `name_key` (sin tildes/mayúsculas), CRUD, import idempotente.
3. **Api** (`src/Api.php`, `api/index.php`): router `?r=`, validación, `/query` con `texto`, `/summary`, `/import`, `/backup`.
4. **Auth** (`src/Auth.php`): sesión + Bearer, throttling, CSRF header.
5. **Web** (`index.html`, `assets/app.js|css`): login, tablero, personas, préstamos, abonos con SweetAlert2.
6. **Backups** (`src/Backup.php`, `cron/backup.php`, `bin/restore.php`): VACUUM INTO + gzip (+cifrado) + correo + Drive webhook + retención.
7. **Setup/Deploy** (`bin/setup.php`, `.htaccess`, docs): genera config y clave API; guía cPanel/cron.
8. **Integraciones**: guía Siri Atajos y skill de Claude (`skill/prestamos/SKILL.md`).
9. **Revisión**: agentes `ecc:php-reviewer` y `ecc:security-reviewer`; verificación con tests + prueba HTTP en el servidor embebido de PHP.
