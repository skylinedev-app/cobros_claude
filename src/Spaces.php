<?php
declare(strict_types=1);

/**
 * Espacios: cada persona invitada tiene su propia base SQLite (storage/spaces/<usuario>.sqlite),
 * totalmente separada de la principal. El registro de espacios (usuario, nombre, contraseña) vive
 * en la base principal. Espacio '' = el principal (el dueño, que es el único que administra).
 */
final class Spaces
{
    public const MIN_PASSWORD = 6;

    /** Normaliza y valida un usuario de espacio ("Ana María" → "ana-maria"). */
    public static function slug(string $s): string
    {
        $map = ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n'];
        $s = strtr(mb_strtolower(trim($s), 'UTF-8'), $map);
        $s = trim((string) preg_replace('/[^a-z0-9]+/', '-', $s), '-');
        return $s;
    }

    public static function validSlug(string $s): bool
    {
        return (bool) preg_match('/^[a-z0-9](?:[a-z0-9-]{1,28}[a-z0-9])$/', $s) && !in_array($s, ['principal', 'admin', 'root'], true);
    }

    public static function mainPath(array $cfg): string
    {
        return COBRO_ROOT . '/' . ($cfg['db_path'] ?? 'storage/prestamos.sqlite');
    }

    public static function path(array $cfg, string $slug): string
    {
        if ($slug === '') {
            return self::mainPath($cfg);
        }
        if (!self::validSlug($slug)) {
            throw new ApiException(400, 'Espacio inválido');
        }
        return COBRO_ROOT . '/storage/spaces/' . $slug . '.sqlite';
    }

    /** Abre (y crea/migra si hace falta) la base de un espacio. */
    public static function connect(array $cfg, string $slug): PDO
    {
        $path = self::path($cfg, $slug);
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException('No se pudo crear storage/spaces');
        }
        return Db::connect($path);
    }

    /** Espacio activo con ese usuario, o null. */
    public static function find(Repo $main, string $slug): ?array
    {
        if ($slug === '' || !self::validSlug($slug)) {
            return null;
        }
        $s = $main->spaceBySlug($slug);
        return ($s && (int) $s['active'] === 1) ? $s : null;
    }

    // ---------- Administración (solo el espacio principal) ----------

    public static function adminRoute(array $cfg, Repo $main, string $method, string $route, array $b): array
    {
        $name = $b['name'] ?? $b['nombre'] ?? $b['person_name'] ?? null;
        if ($route === 'admin/spaces' && $method === 'GET') {
            $out = [];
            foreach ($main->listSpaces() as $s) {
                $file = self::path($cfg, (string) $s['slug']);
                $s['active'] = (int) $s['active'] === 1;
                $s['bytes'] = is_file($file) ? (int) filesize($file) : 0;
                $out[] = $s;
            }
            return [200, ['ok' => true, 'espacios' => $out]];
        }
        if ($route === 'admin/spaces' && $method === 'POST') {
            $nm = is_string($name) ? trim($name) : '';
            if ($nm === '' || mb_strlen($nm) > 60) {
                throw new ApiException(422, 'Escribe el nombre del espacio (máx. 60)');
            }
            $slug = self::slug(is_string($b['usuario'] ?? null) && trim($b['usuario']) !== '' ? $b['usuario'] : $nm);
            if (!self::validSlug($slug)) {
                throw new ApiException(422, 'Usuario inválido: 3 a 30 letras, números o guiones');
            }
            if ($main->spaceBySlug($slug)) {
                throw new ApiException(409, 'Ya existe un espacio con el usuario "' . $slug . '"');
            }
            $pw = self::password($b['password'] ?? null);
            if (is_file(self::path($cfg, $slug))) {
                throw new ApiException(409, 'Ya hay datos guardados para "' . $slug . '"; usa otro usuario');
            }
            self::connect($cfg, $slug); // crea la base vacía, ya migrada
            $s = $main->createSpace($slug, $nm, password_hash($pw, PASSWORD_DEFAULT));
            unset($s['password_hash']);
            return [201, ['ok' => true, 'espacio' => $s, 'texto' => 'Espacio "' . $nm . '" creado. Entra con el usuario ' . $slug . ' y la contraseña que pusiste.']];
        }
        if ($method === 'PUT' && preg_match('#^admin/spaces/(\d+)$#', $route, $m)) {
            $s = $main->getSpace((int) $m[1]);
            if (!$s) {
                throw new ApiException(404, 'No existe ese espacio');
            }
            $f = [];
            if ($name !== null) {
                $nm = is_string($name) ? trim($name) : '';
                if ($nm === '' || mb_strlen($nm) > 60) {
                    throw new ApiException(422, 'Nombre inválido');
                }
                $f['name'] = $nm;
            }
            if (array_key_exists('password', $b) && $b['password'] !== null && $b['password'] !== '') {
                $f['password_hash'] = password_hash(self::password($b['password']), PASSWORD_DEFAULT);
            }
            if (array_key_exists('active', $b)) {
                $f['active'] = filter_var($b['active'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
            }
            $main->updateSpace((int) $s['id'], $f);
            return [200, ['ok' => true, 'texto' => 'Espacio actualizado.']];
        }
        throw new ApiException(404, 'Ruta no encontrada');
    }

    private static function password($pw): string
    {
        if (!is_string($pw) || mb_strlen($pw) < self::MIN_PASSWORD || mb_strlen($pw) > 200) {
            throw new ApiException(422, 'La contraseña debe tener al menos ' . self::MIN_PASSWORD . ' caracteres');
        }
        return $pw;
    }
}
