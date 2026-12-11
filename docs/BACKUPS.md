# Backups

`cron/backup.php` (o el botón **Backup** / `POST ?r=backup`) hace:
1. Copia consistente de SQLite con `VACUUM INTO`.
2. Comprime con gzip (la base de unos cientos de préstamos pesa unos pocos KB).
3. Cifra con AES-256-GCM (extensión `.enc`) usando `backup.passphrase` de `config.php`, que `bin/setup.php` genera y muestra una sola vez. **Guárdala fuera del hosting**: sin ella el backup no se puede abrir. **Sin passphrase no se envía nada por correo ni Drive** (queda solo la copia local y un aviso en el reporte).
4. Lo envía por correo (`backup.email_to`) y/o a Google Drive (`backup.drive_url`).
5. Conserva localmente los últimos `backup.keep_local` (14 por defecto).

El correo y Drive son **independientes**: si uno falla, el otro sigue y el error queda en el reporte (el cron termina con código 2 y cPanel te avisa por correo).

## Correo
Pon `email_to` y `email_from` (idealmente una cuenta del mismo dominio del hosting para que no caiga en spam). Usa `mail()` de PHP, disponible en casi todo hosting compartido. Límite ~15 MB de adjunto.

## Google Drive (sin librerías ni OAuth)
1. Entra a <https://script.google.com> → **Nuevo proyecto** y pega:
   ```js
   const SECRET = 'PON_AQUI_UNA_CLAVE_LARGA';      // la misma que backup.drive_secret
   const FOLDER_ID = 'ID_DE_LA_CARPETA_DE_DRIVE';  // el final de la URL de la carpeta

   function doPost(e) {
     try {
       const d = JSON.parse(e.postData.contents);
       if (d.secret !== SECRET) return out({ ok: false });
       const name = String(d.filename).replace(/[^A-Za-z0-9._-]/g, '_');
       const blob = Utilities.newBlob(Utilities.base64Decode(d.data), 'application/octet-stream', name);
       DriveApp.getFolderById(FOLDER_ID).createFile(blob);
       return out({ ok: true });
     } catch (err) { return out({ ok: false }); }
   }
   function out(o) {
     return ContentService.createTextOutput(JSON.stringify(o)).setMimeType(ContentService.MimeType.JSON);
   }
   ```
2. **Implementar → Nueva implementación → Aplicación web**; ejecutar como: *yo*; acceso: *cualquier persona*. Autoriza los permisos de Drive y copia la URL `https://script.google.com/macros/s/…/exec`.
3. En `config.php`: `'drive_url' => '<esa URL>'`, `'drive_secret' => '<tu SECRET>'`.
4. Prueba con `php cron/backup.php` y revisa la carpeta de Drive.

## Restaurar si se cae el hosting
En cualquier PHP (incluso tu PC):
```
php bin/restore.php prestamos-AAAAMMDD-HHMMSS.sqlite.gz [destino.sqlite] [--pass=CLAVE_SI_ESTA_CIFRADO]
```
Genera `storage/prestamos.restored.sqlite`; renómbralo a `storage/prestamos.sqlite` en el hosting nuevo, sube el código, ejecuta `php bin/setup.php` y el sistema queda de vuelta. No necesita nada más: la base contiene todos los datos.
