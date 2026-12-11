<?php
declare(strict_types=1);

/**
 * Genera config.php con contraseña y clave de API aleatorias (se muestran UNA sola vez).
 * Uso:  php bin/setup.php [--password=XXXX] [--email=tu@correo.com] [--force]
 */
if (PHP_SAPI !== 'cli') {
    exit;
}
$root = dirname(__DIR__);
$opt = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z]+)(?:=(.*))?$/', $a, $m)) {
        $opt[$m[1]] = $m[2] ?? true;
    }
}
$file = $root . '/config.php';
if (is_file($file) && empty($opt['force'])) {
    fwrite(STDERR, "config.php ya existe. Usa --force para regenerarlo (invalida la clave y contraseña actuales).\n");
    exit(1);
}
$password = isset($opt['password']) && is_string($opt['password']) ? $opt['password'] : rtrim(strtr(base64_encode(random_bytes(12)), '+/', '-_'), '=');
if (strlen($password) < 10) {
    fwrite(STDERR, "La contraseña debe tener al menos 10 caracteres.\n");
    exit(1);
}
$apiKey = bin2hex(random_bytes(24));
$backupPass = bin2hex(random_bytes(16));
$email = isset($opt['email']) && is_string($opt['email']) ? $opt['email'] : '';

$cfg = [
    'timezone' => 'America/Bogota',
    'db_path' => 'storage/prestamos.sqlite',
    'admin_password_hash' => password_hash($password, PASSWORD_DEFAULT),
    'api_key_sha256' => hash('sha256', $apiKey),
    'backup' => [
        'dir' => 'storage/backups',
        'keep_local' => 14,
        'email_to' => $email,
        'email_from' => $email,
        'passphrase' => $backupPass, // cifra los backups (AES-256-GCM). Sin ella NO se envían por correo/Drive. GUÁRDALA fuera del hosting.
        'drive_url' => '',       // URL del Google Apps Script (ver docs/BACKUPS.md)
        'drive_secret' => '',
    ],
];
file_put_contents($file, "<?php\nreturn " . var_export($cfg, true) . ";\n", LOCK_EX);
@chmod($file, 0640);

echo "config.php creado.\n\n";
echo "Contraseña web : $password\n";
echo "Clave de API   : $apiKey\n";
echo "Clave de backups (para restaurar): $backupPass\n\n";
echo "Guárdalas en tu gestor de contraseñas: no se vuelven a mostrar.\n";
