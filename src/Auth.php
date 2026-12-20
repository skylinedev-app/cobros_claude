<?php
declare(strict_types=1);

/**
 * Autenticación: sesión (web) o clave de API (Siri/Claude).
 * config: admin_password_hash (password_hash), api_key_sha256 (hash hex de la clave).
 */
final class Auth
{
    private const MAX_FAILS = 5;
    private const WINDOW = 900;
    private const IDLE_TTL = 1800;      // 30 min sin actividad
    private const ABSOLUTE_TTL = 28800; // 8 h máximo

    /** @var array */
    private $cfg;
    /** @var Repo */
    private $repo;

    public function __construct(array $cfg, Repo $repo)
    {
        $this->cfg = $cfg;
        $this->repo = $repo;
    }

    public static function startSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        $dir = COBRO_ROOT . '/storage/sessions';
        if (is_dir($dir) && is_writable($dir)) {
            session_save_path($dir);
        }
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.gc_maxlifetime', (string) self::ABSOLUTE_TTL);
        session_name('cobro');
        session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']);
        session_start();
    }

    /** @return string|null 'key' | 'session' | null */
    public function method(array $server): ?string
    {
        $key = $this->bearer($server);
        if ($key !== null) {
            $hash = (string) ($this->cfg['api_key_sha256'] ?? '');
            return ($hash !== '' && hash_equals($hash, hash('sha256', $key))) ? 'key' : null;
        }
        if (empty($_COOKIE['cobro'])) {
            return null; // no crear archivos de sesión para peticiones anónimas
        }
        self::startSession();
        if (empty($_SESSION['auth'])) {
            return null;
        }
        $now = time();
        if ($now - (int) ($_SESSION['seen'] ?? 0) > self::IDLE_TTL || $now - (int) ($_SESSION['born'] ?? 0) > self::ABSOLUTE_TTL) {
            $this->logout();
            return null;
        }
        $_SESSION['seen'] = $now;
        return 'session';
    }

    /** Las sesiones exigen cabecera personalizada (bloquea CSRF desde formularios de otros sitios). */
    public function csrfOk(array $server): bool
    {
        return isset($server['HTTP_X_REQUESTED_WITH']) && $server['HTTP_X_REQUESTED_WITH'] === 'XMLHttpRequest';
    }

    /**
     * Entrada con contraseña. $space '' = espacio principal (contraseña de config.php);
     * otro = espacio invitado, con su $hash (null si el usuario no existe: falla igual, sin revelarlo).
     */
    public function login(string $password, string $ip, string $space = '', ?string $hash = null): void
    {
        if ($this->repo->recentFailures($ip, self::WINDOW) >= self::MAX_FAILS) {
            throw new ApiException(429, 'Demasiados intentos; espera 15 minutos');
        }
        if ($space === '') {
            $hash = (string) ($this->cfg['admin_password_hash'] ?? '');
        }
        $ok = $hash !== null && $hash !== '' && password_verify($password, $hash);
        if ($hash === null) {
            password_hash($password, PASSWORD_DEFAULT); // usuario inexistente: tarda lo mismo que uno real
        }
        if (!$ok) {
            $this->repo->recordFailure($ip);
            throw new ApiException(401, $space === '' ? 'Contraseña incorrecta' : 'Usuario o contraseña incorrectos');
        }
        $this->repo->clearFailures($ip);
        $this->openSession($space);
    }

    /** Abre la sesión ya verificada la identidad (contraseña o Face ID), atada a un espacio. */
    public function openSession(string $space = ''): void
    {
        self::startSession();
        session_regenerate_id(true);
        $_SESSION['auth'] = true;
        $_SESSION['space'] = $space;
        $_SESSION['born'] = $_SESSION['seen'] = time();
    }

    /** Espacio de la sesión actual ('' = principal). Llamar después de method(). */
    public function space(): string
    {
        return session_status() === PHP_SESSION_ACTIVE ? (string) ($_SESSION['space'] ?? '') : '';
    }

    public function logout(): void
    {
        self::startSession();
        $_SESSION = [];
        if (!headers_sent()) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 3600, $p['path'], '', (bool) $p['secure'], true);
        }
        session_destroy();
    }

    private function bearer(array $server): ?string
    {
        foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $h) {
            if (!empty($server[$h]) && stripos($server[$h], 'Bearer ') === 0) {
                return trim(substr($server[$h], 7));
            }
        }
        if (!empty($server['HTTP_X_API_KEY'])) {
            return trim($server['HTTP_X_API_KEY']);
        }
        return null;
    }
}
