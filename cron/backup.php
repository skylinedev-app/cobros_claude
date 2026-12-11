<?php
declare(strict_types=1);

// Solo por línea de comandos (cron). Ej. cPanel:  0 3 * * *  /usr/local/bin/php /home/USUARIO/cobro/cron/backup.php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../src/bootstrap.php';

try {
    $cfg = cobro_config();
    $pdo = Db::connect(COBRO_ROOT . '/' . ($cfg['db_path'] ?? 'storage/prestamos.sqlite'));
    $r = (new Backup($cfg, $pdo))->run();
    echo date('c') . ' OK ' . json_encode($r, JSON_UNESCAPED_UNICODE) . PHP_EOL;
    exit($r['errores'] ? 2 : 0);
} catch (Throwable $e) {
    fwrite(STDERR, date('c') . ' ERROR ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
