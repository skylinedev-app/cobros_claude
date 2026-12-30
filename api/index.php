<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
header('X-App-Build: ' . Build::id());
cobro_security_headers();

function out(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    exit;
}

try {
    $cfg = cobro_config();
    if (!cobro_host_allowed($cfg, $_SERVER)) {
        throw new ApiException(403, 'Dominio no autorizado');
    }
    // La base principal guarda el registro de espacios y el control de intentos de entrada
    $main = Db::connect(Spaces::mainPath($cfg));
    $mainRepo = new Repo($main);
    $auth = new Auth($cfg, $mainRepo);
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '0');

    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $route = is_string($_GET['r'] ?? null) ? $_GET['r'] : '';
    $body = [];
    if (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
        $raw = file_get_contents('php://input');
        if ($raw !== false && trim($raw) !== '') {
            $body = json_decode($raw, true);
            if (!is_array($body)) {
                throw new ApiException(400, 'JSON inválido');
            }
        }
    }
    // Espacio pedido antes de entrar (login y Face ID): '' = principal
    $askedSpace = function () use ($body): string {
        $v = $body['espacio'] ?? ($_GET['espacio'] ?? '');
        return is_string($v) ? Spaces::slug($v) : '';
    };
    $spaceRepo = function (string $slug) use ($cfg, $mainRepo): Repo {
        return $slug === '' ? $mainRepo : new Repo(Spaces::connect($cfg, $slug));
    };

    // ---------- Rutas sin autenticación previa ----------
    if ($route === 'login' && $method === 'POST') {
        if (!$auth->csrfOk($_SERVER)) {
            throw new ApiException(403, 'Falta cabecera X-Requested-With');
        }
        $pw = $body['password'] ?? '';
        if (!is_string($pw)) {
            throw new ApiException(422, 'Contraseña inválida');
        }
        $slug = $askedSpace();
        $sp = $slug === '' ? null : Spaces::find($mainRepo, $slug);
        $auth->login($pw, $ip, $slug, $slug === '' ? null : ($sp['password_hash'] ?? null));
        if ($slug !== '') {
            Spaces::connect($cfg, $slug); // asegura la base del espacio (y su migración)
        }
        out(200, ['ok' => true, 'espacio' => $slug === '' ? null : ['slug' => $slug, 'name' => $sp['name']]]);
    }
    // ¿Olvidaste tu contraseña? (espacios con correo). Respuesta igual exista o no, y con límite por IP.
    if ($route === 'recover' && $method === 'POST') {
        if (!$auth->csrfOk($_SERVER)) {
            throw new ApiException(403, 'Falta cabecera X-Requested-With');
        }
        if ($mainRepo->recentFailures($ip, 900) >= 5) {
            throw new ApiException(429, 'Demasiados intentos; espera 15 minutos');
        }
        $mainRepo->recordFailure($ip);
        $sp = Spaces::find($mainRepo, $askedSpace());
        if ($sp && !empty($sp['email'])) {
            Spaces::issueLink($cfg, $mainRepo, $sp, 'reset', $_SERVER);
        }
        out(200, ['ok' => true, 'texto' => 'Si ese espacio tiene un correo registrado, te enviamos un enlace para crear una contraseña nueva. Revisa tu bandeja (y el spam).']);
    }
    // Enlace del correo: ver a quién pertenece y crear la contraseña (entra de una vez)
    if ($route === 'token' && $method === 'POST') {
        $sp = Spaces::byToken($mainRepo, $body['token'] ?? null);
        if (!$sp) {
            throw new ApiException(404, 'El enlace no es válido o ya venció. Pide uno nuevo.');
        }
        out(200, ['ok' => true, 'nombre' => $sp['name'], 'usuario' => $sp['slug'], 'tipo' => $sp['token_kind'], 'pide_terminos' => Spaces::termsPending($sp)]);
    }
    if ($route === 'token/password' && $method === 'POST') {
        if (!$auth->csrfOk($_SERVER)) {
            throw new ApiException(403, 'Falta cabecera X-Requested-With');
        }
        $sp = Spaces::byToken($mainRepo, $body['token'] ?? null);
        $askTerms = $sp !== null && Spaces::termsPending($sp);
        if ($askTerms && ($body['acepta'] ?? false) !== true) {
            throw new ApiException(422, 'Para continuar debes aceptar los términos y la política de datos');
        }
        $sp = Spaces::setPasswordWithToken($mainRepo, $body['token'] ?? null, $body['password'] ?? null);
        if ($askTerms) {
            $mainRepo->acceptTerms((int) $sp['id'], Spaces::TERMS_VERSION);
            $mainRepo->audit('terminos_aceptados', $sp['slug'] . ' ' . Spaces::TERMS_VERSION, $ip);
        }
        $mainRepo->audit('clave_por_enlace', (string) $sp['slug'], $ip);
        Spaces::connect($cfg, (string) $sp['slug']);
        $auth->openSession((string) $sp['slug']);
        out(200, ['ok' => true, 'espacio' => ['slug' => $sp['slug'], 'name' => $sp['name']]]);
    }
    // Face ID: reto y entrada (sin sesión previa), en el espacio indicado
    if (($route === 'passkey/options' && $method === 'GET') || ($route === 'passkey/login' && $method === 'POST')) {
        $slug = $askedSpace();
        if ($slug !== '' && !Spaces::find($mainRepo, $slug)) {
            throw new ApiException(401, 'Face ID no reconocido en el servidor; entra con la contraseña');
        }
        $pk = new Passkey($cfg, $spaceRepo($slug));
        if ($route === 'passkey/options') {
            out(200, $pk->loginOptions($_SERVER));
        }
        if (!$auth->csrfOk($_SERVER)) {
            throw new ApiException(403, 'Falta cabecera X-Requested-With');
        }
        $pk->verifyLogin($body, $_SERVER, $ip);
        $mainRepo->clearFailures($ip);
        $auth->openSession($slug);
        out(200, ['ok' => true]);
    }

    $how = $auth->method($_SERVER);
    $space = $how === 'session' ? $auth->space() : '';
    $spaceInfo = null;
    if ($how !== null && $space !== '') {
        $spaceInfo = Spaces::find($mainRepo, $space);
        if (!$spaceInfo) { // espacio desactivado mientras había sesión abierta
            $auth->logout();
            $how = null;
        }
    }
    if ($route === 'me') {
        out(200, [
            'ok' => true, 'autenticado' => $how !== null, 'build' => Build::id(), 'version' => Build::VERSION,
            'espacio' => $how === null ? null : ($space === '' ? ['slug' => '', 'name' => 'Principal'] : ['slug' => $space, 'name' => $spaceInfo['name']]),
            'admin' => $how !== null && $space === '',
            'terminos_pendientes' => $spaceInfo !== null && $how !== null && Spaces::termsPending($spaceInfo),
        ]);
    }
    if ($how === null) {
        throw new ApiException(401, 'No autenticado');
    }
    if ($how === 'session' && $method !== 'GET' && !$auth->csrfOk($_SERVER)) {
        throw new ApiException(403, 'Falta cabecera X-Requested-With');
    }
    // Cuenta propia de un espacio (el principal es del dueño: no se acepta ni se elimina a sí mismo)
    if ($route === 'terms/accept' || $route === 'account/delete') {
        if ($how !== 'session' || $space === '') {
            throw new ApiException(403, 'Solo para espacios');
        }
        if ($method !== 'POST') {
            throw new ApiException(405, 'Método no permitido');
        }
        if ($route === 'terms/accept') {
            if (($body['acepta'] ?? false) !== true) {
                throw new ApiException(422, 'Marca la casilla para aceptar');
            }
            $mainRepo->acceptTerms((int) $spaceInfo['id'], Spaces::TERMS_VERSION);
            $mainRepo->audit('terminos_aceptados', $space . ' ' . Spaces::TERMS_VERSION, $ip);
            out(200, ['ok' => true]);
        }
        if ($mainRepo->recentFailures($ip, 900) >= 5) {
            throw new ApiException(429, 'Demasiados intentos; espera 15 minutos');
        }
        if (!is_string($body['password'] ?? null) || !password_verify($body['password'], (string) $spaceInfo['password_hash'])) {
            $mainRepo->recordFailure($ip);
            throw new ApiException(403, 'Contraseña incorrecta');
        }
        Spaces::delete($cfg, $mainRepo, $spaceInfo);
        $mainRepo->audit('cuenta_eliminada', $space, $ip);
        $auth->logout();
        out(200, ['ok' => true, 'texto' => 'Tu cuenta y tus datos se eliminaron.']);
    }
    $pdo = $space === '' ? $main : Spaces::connect($cfg, $space);
    $repo = $space === '' ? $mainRepo : new Repo($pdo);

    // Panel administrativo: solo el dueño (espacio principal) desde la app web
    if (strpos($route, 'admin/') === 0) {
        if ($how !== 'session' || $space !== '') {
            throw new ApiException(403, 'Solo el administrador puede hacer esto');
        }
        [$status, $payload] = Spaces::adminRoute($cfg, $mainRepo, $method, $route, $body, $_SERVER);
        if ($method !== 'GET') { // qué cambió, nunca los valores
            $target = $payload['espacio']['slug'] ?? $route;
            $fields = array_intersect(array_keys($body), ['nombre', 'name', 'correo', 'email', 'password', 'active', 'enviar_enlace']);
            $mainRepo->audit('admin_' . strtolower($method), $target . ' [' . implode(',', $fields) . ']', $ip);
        }
        out($status, $payload);
    }

    // Gestión de Face ID (solo con sesión web)
    if ($route === 'passkey/register-options' || $route === 'passkey/register' || $route === 'passkeys' || strpos($route, 'passkeys/') === 0) {
        if ($how !== 'session') {
            throw new ApiException(403, 'Solo desde la app web');
        }
        $pk = new Passkey($cfg, $repo);
        if ($route === 'passkey/register-options' && $method === 'GET') {
            out(200, $pk->registerOptions($_SERVER));
        }
        if ($route === 'passkey/register' && $method === 'POST') {
            $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
            $name = stripos($ua, 'iPhone') !== false ? 'iPhone' : (stripos($ua, 'iPad') !== false ? 'iPad' : (stripos($ua, 'Android') !== false ? 'Android' : 'Dispositivo'));
            out(201, $pk->register($body, $_SERVER, $name));
        }
        if ($route === 'passkeys' && $method === 'GET') {
            out(200, ['ok' => true, 'dispositivos' => $repo->listPasskeys()]);
        }
        if ($method === 'DELETE' && preg_match('#^passkeys/(\d+)$#', $route, $m)) {
            if (!$repo->deletePasskey((int) $m[1])) {
                throw new ApiException(404, 'No existe ese dispositivo');
            }
            out(200, ['ok' => true]);
        }
        throw new ApiException(404, 'Ruta no encontrada');
    }
    if ($route === 'logout') {
        if ($method !== 'POST') {
            throw new ApiException(405, 'Método no permitido');
        }
        $auth->logout();
        out(200, ['ok' => true]);
    }

    $runner = function () use ($cfg, $pdo, $space) {
        if ($space !== '') {
            $cfg['backup'] = array_merge($cfg['backup'] ?? [], ['prefix' => 'espacio-' . $space]);
        }
        return (new Backup($cfg, $pdo))->run();
    };
    [$status, $payload] = (new Api($repo, $runner))->handle($method, $route, $_GET, $body);
    if ($method === 'DELETE' && $status < 300) {
        $repo->audit('eliminar', $route, $ip);
    }
    out($status, $payload);
} catch (ApiException $e) {
    out($e->status, ['ok' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('[cobro] ' . $e);
    if ($e instanceof RuntimeException && strpos($e->getMessage(), 'Falta config.php') === 0) {
        out(503, ['ok' => false, 'error' => 'Servidor sin configurar: falta config.php (súbelo o ejecuta php bin/setup.php)']);
    }
    out(500, ['ok' => false, 'error' => 'Error interno']);
}
