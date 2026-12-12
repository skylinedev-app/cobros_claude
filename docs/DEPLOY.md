# Despliegue por git (y cómo subir tus datos)

## Qué va en git y qué NO
- **Va en git:** el código, `index.html`, `assets/`, `sw.js`, `docs/`, `storage/.htaccess` y los `.gitkeep` de `storage/backups` y `storage/sessions`.
- **NO va en git (ya está en `.gitignore`):** `config.php` (contraseña, clave API, passphrase de backups), `.env`, `storage/*.sqlite`, `storage/*.bak` y los backups. Tu base de datos tiene datos de terceros: no la metas nunca en un repositorio, ni privado (queda en el historial para siempre).

## 1. Primer despliegue
```
git add -A && git commit -m "Cobro v2"
git remote add origin <tu-repo> && git push -u origin main
```
En el hosting (cPanel → *Git Version Control* → Clone, o por SSH `git clone`/`git pull`), apunta el subdominio a la carpeta clonada.
Después de cada `git pull` **no hay que hacer nada más**: la versión de la interfaz se calcula sola (fecha de los archivos), la app la detecta en la siguiente petición a la API y se actualiza sola (con un aviso si tienes un formulario abierto). `index.php` debe poder ejecutarse como página de inicio (`DirectoryIndex index.php`, ya está en `.htaccess`).

## 2. Subir la base de datos que ya tienes (fuera de git)
Haz esto **antes de abrir la web por primera vez** (si no, el servidor crea una base vacía y tendrías que reemplazarla).

1. Copia local: `storage/prestamos.sqlite` (la actual, con tus datos). Si quieres, ciérrala antes (no tener la app abierta escribiendo).
2. Súbela por **cPanel → Administrador de archivos** o FTP/SFTP a `<carpeta del sitio>/storage/prestamos.sqlite` (mismo nombre).
3. Permisos: la carpeta `storage/` y el archivo deben ser escribibles por PHP (carpeta 755/775, archivo 644/664; si da error de "readonly database", sube a 664/775).
4. Al abrir la web por primera vez la base **se migra sola** a la versión nueva y deja `storage/prestamos.sqlite.pre-v2.bak` en el servidor (tu respaldo de antes de migrar).

Opcional por SSH, comprimida: `gzip -k storage/prestamos.sqlite`, sube el `.gz` y en el servidor `gunzip storage/prestamos.sqlite.gz`.

## 3. Configuración (`config.php`)
Tienes dos opciones:
- **Reutilizar la tuya** (misma contraseña web y misma clave API; no hay que tocar el atajo de Siri ni `~/.claude/prestamos.env`): sube tu `config.php` local por FTP a la raíz del sitio. Ajusta ahí el correo/Drive de backups si cambia algo.
- **Generar una nueva** en el servidor: `php bin/setup.php --email=tu@correo.com` (imprime contraseña y clave una sola vez; tendrás que actualizar Siri y `prestamos.env`).

## 4. Comprobaciones tras subir
- Abre `https://TU-DOMINIO/` → entra → deben aparecer tus personas y préstamos.
- `https://TU-DOMINIO/config.php` y `https://TU-DOMINIO/storage/prestamos.sqlite` deben dar **403/404**. Si se descargan, tu hosting ignora `.htaccess` (ver README, punto 7).
- Cron diario de backup: `0 3 * * * /usr/local/bin/php /ruta/a/cobro/cron/backup.php`.
- Siempre por **HTTPS** (la PWA y el service worker lo exigen).
- Abre la app una vez con internet en cada teléfono: así llena su caché y luego funciona sin conexión.

## 5. Traer datos del servidor a tu PC (o respaldar a mano)
Descarga `storage/prestamos.sqlite` por FTP, o usa un backup cifrado con `php bin/restore.php` (ver `docs/BACKUPS.md`). Cuando actualices el código con `git pull`, la base del servidor **no se toca** (está fuera de git); las migraciones futuras corren solas.
