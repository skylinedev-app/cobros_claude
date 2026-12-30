<?php
declare(strict_types=1);

define('COBRO_ROOT', dirname(__DIR__));

require_once __DIR__ . '/Calculator.php';
require_once __DIR__ . '/Schedule.php';
require_once __DIR__ . '/Db.php';
require_once __DIR__ . '/Repo.php';
require_once __DIR__ . '/ApiException.php';
require_once __DIR__ . '/Ledger.php';
require_once __DIR__ . '/Api.php';
require_once __DIR__ . '/Auth.php';
require_once __DIR__ . '/Passkey.php';
require_once __DIR__ . '/Build.php';
require_once __DIR__ . '/Mailer.php';
require_once __DIR__ . '/Spaces.php';
require_once __DIR__ . '/Backup.php';

/** Carga config.php (generado por bin/setup.php). */
function cobro_config(): array
{
    $file = COBRO_ROOT . '/config.php';
    if (!is_file($file)) {
        throw new RuntimeException('Falta config.php: ejecuta "php bin/setup.php"');
    }
    $cfg = require $file;
    if (!empty($cfg['timezone'])) {
        date_default_timezone_set($cfg['timezone']);
    }
    return $cfg;
}

function cobro_is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
}

/** HSTS solo por HTTPS; el resto de cabeceras de seguridad está en .htaccess. */
function cobro_security_headers(): void
{
    if (cobro_is_https()) {
        header('Strict-Transport-Security: max-age=15552000');
    }
}

/** Lista opcional 'allowed_hosts' de config.php. Vacía = sin chequeo; local y CLI siempre pasan. */
function cobro_host_allowed(array $cfg, array $server): bool
{
    $allowed = array_map('strtolower', (array) ($cfg['allowed_hosts'] ?? []));
    $host = strtolower((string) preg_replace('/:\d+$/', '', (string) ($server['HTTP_HOST'] ?? '')));
    return !$allowed || $host === '' || in_array($host, ['localhost', '127.0.0.1', '[::1]'], true) || in_array($host, $allowed, true);
}

/** Datos del responsable para las páginas legales. @return array{responsable:string,ciudad:string,correo:string} */
function cobro_legal(): array
{
    try {
        $l = (array) (cobro_config()['legal'] ?? []);
    } catch (Throwable $e) {
        $l = [];
    }
    $out = [];
    foreach (['responsable' => 'nombre del responsable', 'ciudad' => 'ciudad', 'correo' => 'correo de contacto'] as $k => $label) {
        $out[$k] = !empty($l[$k]) ? (string) $l[$k] : '[COMPLETAR: ' . $label . ']';
    }
    return $out;
}
