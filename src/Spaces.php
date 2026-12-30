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
    /** Versión vigente de términos y política (legal.php). Si cambian de fondo, subirla vuelve a pedir la aceptación. */
    public const TERMS_VERSION = '2026-12-30';
    private const INVITE_TTL = 259200; // 72 h
    private const RESET_TTL = 7200;    // 2 h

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

    // ---------- Enlaces de un solo uso (crear o restablecer la contraseña) ----------

    /** Emite un enlace nuevo (invalida el anterior) y lo envía al correo del espacio si tiene. */
    public static function issueLink(array $cfg, Repo $main, array $space, string $kind, array $server): array
    {
        $raw = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $ttl = $kind === 'invite' ? self::INVITE_TTL : self::RESET_TTL;
        $main->setSpaceToken((int) $space['id'], hash('sha256', $raw), time() + $ttl, $kind);
        $link = Mailer::baseUrl($server) . '?t=' . $raw;
        $sent = false;
        if (!empty($space['email'])) {
            $host = (string) ($server['HTTP_HOST'] ?? 'localhost');
            if ($kind === 'invite') {
                $subject = 'Tu espacio en Cobro está listo';
                $body = "Hola " . $space['name'] . ",\n\nTe crearon un espacio en Cobro para registrar tus préstamos.\n\n"
                    . "Tu usuario: " . $space['slug'] . "\n\nAbre este enlace para crear tu contraseña (vence en 72 horas):\n" . $link
                    . "\n\nDespués entra con tu usuario y esa contraseña.\n";
            } else {
                $subject = 'Restablecer tu contraseña de Cobro';
                $body = "Hola " . $space['name'] . ",\n\nPediste cambiar la contraseña de tu espacio (usuario " . $space['slug'] . ").\n\n"
                    . "Abre este enlace para crear una nueva (vence en 2 horas):\n" . $link
                    . "\n\nSi no fuiste tú, ignora este correo: tu contraseña no cambia.\n";
            }
            $sent = Mailer::send($cfg, (string) $space['email'], $subject, $body, $host);
        }
        return ['enlace' => $link, 'correo_enviado' => $sent];
    }

    /** Espacio dueño de un enlace vigente, o null. */
    public static function byToken(Repo $main, $raw): ?array
    {
        if (!is_string($raw) || !preg_match('/^[A-Za-z0-9_-]{40,60}$/', $raw)) {
            return null;
        }
        return $main->spaceByToken(hash('sha256', $raw));
    }

    /** Fija la contraseña con un enlace vigente (lo consume) y devuelve el espacio. */
    public static function setPasswordWithToken(Repo $main, $raw, $pw): array
    {
        $s = self::byToken($main, $raw);
        if (!$s) {
            throw new ApiException(404, 'El enlace no es válido o ya venció. Pide uno nuevo.');
        }
        $main->updateSpace((int) $s['id'], ['password_hash' => password_hash(self::password($pw), PASSWORD_DEFAULT)]);
        $main->setSpaceToken((int) $s['id'], null, null, null);
        return $s;
    }

    /** ¿Falta que este espacio acepte la versión vigente de los textos legales? */
    public static function termsPending(array $space): bool
    {
        return ($space['terms_version'] ?? null) !== self::TERMS_VERSION;
    }

    /**
     * Elimina un espacio: su base, las copias previas a migraciones, sus backups locales y su registro.
     * Los archivos van primero: si alguno no se puede borrar, el espacio sigue existiendo y se puede reintentar.
     */
    public static function delete(array $cfg, Repo $main, array $space): void
    {
        $slug = (string) $space['slug'];
        $path = self::path($cfg, $slug);
        $files = glob($path . '*') ?: [];
        $dir = (string) (($cfg['backup'] ?? [])['dir'] ?? 'storage/backups');
        // Nombre exacto: "espacio-ana" no debe tocar los de "espacio-ana-maria"
        $re = '/^espacio-' . preg_quote($slug, '/') . '-\d{8}-\d{6}-[0-9a-f]{6}\./';
        foreach (glob(COBRO_ROOT . '/' . $dir . '/espacio-*') ?: [] as $f) {
            if (preg_match($re, basename($f))) {
                $files[] = $f;
            }
        }
        foreach ($files as $f) {
            if (is_file($f) && !@unlink($f)) {
                throw new ApiException(500, 'No se pudieron borrar todos los datos. Intenta de nuevo.');
            }
        }
        $main->deleteSpace((int) $space['id']);
    }

    private static function emailField(array $b): ?string
    {
        $e = $b['email'] ?? $b['correo'] ?? null;
        if ($e === null || (is_string($e) && trim($e) === '')) {
            return null;
        }
        $e = is_string($e) ? mb_strtolower(trim($e), 'UTF-8') : '';
        if (!Mailer::validEmail($e)) {
            throw new ApiException(422, 'Correo inválido');
        }
        return $e;
    }

    public static function adminRoute(array $cfg, Repo $main, string $method, string $route, array $b, array $server = []): array
    {
        $name = $b['name'] ?? $b['nombre'] ?? $b['person_name'] ?? null;
        if ($route === 'admin/spaces' && $method === 'GET') {
            $out = [];
            foreach ($main->listSpaces() as $s) {
                $file = self::path($cfg, (string) $s['slug']);
                $s['active'] = (int) $s['active'] === 1;
                $s['bytes'] = is_file($file) ? (int) filesize($file) : 0;
                $s['invitacion_pendiente'] = $s['token_kind'] === 'invite' && (int) $s['token_expires'] > time();
                unset($s['token_kind'], $s['token_expires']);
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
            $email = self::emailField($b);
            $given = isset($b['password']) && is_string($b['password']) && $b['password'] !== '';
            if (!$given && $email === null) {
                throw new ApiException(422, 'Escribe una contraseña o un correo para enviarle el enlace');
            }
            // Sin contraseña: queda una al azar (inutilizable) hasta que la persona cree la suya con el enlace
            $pw = $given ? self::password($b['password']) : bin2hex(random_bytes(24));
            if (is_file(self::path($cfg, $slug))) {
                throw new ApiException(409, 'Ya hay datos guardados para "' . $slug . '"; usa otro usuario');
            }
            self::connect($cfg, $slug); // crea la base vacía, ya migrada
            $s = $main->createSpace($slug, $nm, password_hash($pw, PASSWORD_DEFAULT));
            if ($email !== null) {
                $main->updateSpace((int) $s['id'], ['email' => $email]);
                $s['email'] = $email;
            }
            $out = ['ok' => true, 'espacio' => ['id' => (int) $s['id'], 'slug' => $slug, 'name' => $nm, 'email' => $email]];
            if (!$given) {
                $l = self::issueLink($cfg, $main, $s, 'invite', $server);
                $out += $l;
                $out['texto'] = 'Espacio "' . $nm . '" creado (usuario ' . $slug . '). '
                    . ($l['correo_enviado'] ? 'Le llegó un correo a ' . $email . ' para crear su contraseña.' : 'No se pudo enviar el correo: comparte tú el enlace.');
            } else {
                $out['texto'] = 'Espacio "' . $nm . '" creado. Entra con el usuario ' . $slug . ' y la contraseña que pusiste.';
            }
            return [201, $out];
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
            if (array_key_exists('email', $b) || array_key_exists('correo', $b)) {
                $f['email'] = self::emailField($b);
            }
            $main->updateSpace((int) $s['id'], $f);
            $out = ['ok' => true, 'texto' => 'Espacio actualizado.'];
            if (!empty($b['enviar_enlace'])) {
                $s = $main->getSpace((int) $s['id']);
                $l = self::issueLink($cfg, $main, $s, 'reset', $server);
                $out += $l;
                $out['texto'] = $l['correo_enviado'] ? 'Enlace enviado a ' . $s['email'] . '.' : 'No se pudo enviar el correo: comparte tú el enlace.';
            }
            return [200, $out];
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
