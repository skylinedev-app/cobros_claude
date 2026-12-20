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
