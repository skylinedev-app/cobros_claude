<?php
// Plantilla. NO pongas secretos reales aquí: ejecuta "php bin/setup.php" y se genera config.php (ignorado por git).
return [
    'timezone' => 'America/Bogota',
    'db_path' => 'storage/prestamos.sqlite',
    'admin_password_hash' => '',   // password_hash() de la contraseña web
    'api_key_sha256' => '',        // hash('sha256', clave_api)
    // Se muestran en las páginas legales y en el pie
    'legal' => ['responsable' => '', 'ciudad' => '', 'correo' => ''],
    'allowed_hosts' => [],         // ej. ['cobros.midominio.com']; vacío = sin chequeo
    'backup' => [
        'dir' => 'storage/backups',
        'keep_local' => 14,
        'email_to' => '',
        'email_from' => '',
        'passphrase' => '',
        'drive_url' => '',
        'drive_secret' => '',
    ],
];
