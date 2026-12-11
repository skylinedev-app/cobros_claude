<?php
declare(strict_types=1);

/**
 * Restaura un backup (.sqlite.gz o .sqlite.gz.enc) a un archivo SQLite.
 * Uso:  php bin/restore.php storage/backups/prestamos-XXXX.sqlite.gz [destino.sqlite] [--pass=CLAVE]
 * Sin destino escribe storage/prestamos.restored.sqlite (renómbralo a prestamos.sqlite para activarlo).
 */
if (PHP_SAPI !== 'cli') {
    exit;
}
require __DIR__ . '/../src/bootstrap.php';

$args = [];
$pass = '';
foreach (array_slice($argv, 1) as $a) {
    if (strpos($a, '--pass=') === 0) {
        $pass = substr($a, 7);
    } else {
        $args[] = $a;
    }
}
if (!$args) {
    fwrite(STDERR, "Uso: php bin/restore.php <backup> [destino] [--pass=CLAVE]\n");
    exit(1);
}
$dest = $args[1] ?? COBRO_ROOT . '/storage/prestamos.restored.sqlite';
if (is_file($dest)) {
    fwrite(STDERR, "El destino ya existe, no lo sobrescribo: $dest\n");
    exit(1);
}
try {
    if (!is_file($args[0]) || !is_readable($args[0])) {
        throw new RuntimeException('No existe o no se puede leer: ' . $args[0]);
    }
    $plain = Backup::decode((string) file_get_contents($args[0]), $pass);
    if (strncmp($plain, 'SQLite format 3', 15) !== 0) {
        throw new RuntimeException('El contenido no es una base SQLite');
    }
    if (file_put_contents($dest, $plain) === false) {
        throw new RuntimeException('No se pudo escribir ' . $dest);
    }
    echo "Restaurado en $dest (" . strlen($plain) . " bytes)\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'ERROR: ' . $e->getMessage() . "\n");
    exit(1);
}
