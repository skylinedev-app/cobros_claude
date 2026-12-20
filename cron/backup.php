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
    $pdo = Db::connect(Spaces::mainPath($cfg));
    $r = (new Backup($cfg, $pdo))->run();
    echo date('c') . ' OK principal ' . json_encode($r, JSON_UNESCAPED_UNICODE) . PHP_EOL;
    $errors = !empty($r['errores']);
    // Cada espacio activo se respalda aparte (archivos "espacio-<usuario>-…", con su propia rotación)
    foreach ((new Repo($pdo))->listSpaces() as $s) {
        if ((int) $s['active'] !== 1) {
            continue;
        }
        try {
            $c = $cfg;
            $c['backup'] = array_merge($cfg['backup'] ?? [], ['prefix' => 'espacio-' . $s['slug']]);
            $rs = (new Backup($c, Spaces::connect($cfg, (string) $s['slug'])))->run();
            echo date('c') . ' OK ' . $s['slug'] . ' ' . json_encode($rs, JSON_UNESCAPED_UNICODE) . PHP_EOL;
            $errors = $errors || !empty($rs['errores']);
        } catch (Throwable $e) {
            fwrite(STDERR, date('c') . ' ERROR ' . $s['slug'] . ' ' . $e->getMessage() . PHP_EOL);
            $errors = true;
        }
    }
    exit($errors ? 2 : 0);
} catch (Throwable $e) {
    fwrite(STDERR, date('c') . ' ERROR ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
