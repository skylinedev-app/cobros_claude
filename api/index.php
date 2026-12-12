<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
header('X-App-Build: ' . Build::id());

function out(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    exit;
}

try {
    $cfg = cobro_config();
    $pdo = Db::connect(COBRO_ROOT . '/' . ($cfg['db_path'] ?? 'storage/prestamos.sqlite'));
    $repo = new Repo($pdo);
    $auth = new Auth($cfg, $repo);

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

    // Rutas sin autenticación previa
    if ($route === 'login' && $method === 'POST') {
        if (!$auth->csrfOk($_SERVER)) {
            throw new ApiException(403, 'Falta cabecera X-Requested-With');
        }
        $pw = $body['password'] ?? '';
        if (!is_string($pw)) {
            throw new ApiException(422, 'Contraseña inválida');
        }
        $auth->login($pw, (string) ($_SERVER['REMOTE_ADDR'] ?? '0'));
        out(200, ['ok' => true]);
    }
    // Face ID: reto y entrada (sin sesión previa)
    if ($route === 'passkey/options' && $method === 'GET') {
        out(200, (new Passkey($cfg, $repo))->loginOptions($_SERVER));
    }
    if ($route === 'passkey/login' && $method === 'POST') {
        if (!$auth->csrfOk($_SERVER)) {
            throw new ApiException(403, 'Falta cabecera X-Requested-With');
        }
        (new Passkey($cfg, $repo))->verifyLogin($body, $_SERVER, (string) ($_SERVER['REMOTE_ADDR'] ?? '0'));
        $repo->clearFailures((string) ($_SERVER['REMOTE_ADDR'] ?? '0'));
        $auth->openSession();
        out(200, ['ok' => true]);
    }
    if ($route === 'me') {
        out(200, ['ok' => true, 'autenticado' => $auth->method($_SERVER) !== null, 'build' => Build::id(), 'version' => Build::VERSION]);
    }

    $how = $auth->method($_SERVER);
    if ($how === null) {
        throw new ApiException(401, 'No autenticado');
    }
    if ($how === 'session' && $method !== 'GET' && !$auth->csrfOk($_SERVER)) {
        throw new ApiException(403, 'Falta cabecera X-Requested-With');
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

    $runner = function () use ($cfg, $pdo) {
        return (new Backup($cfg, $pdo))->run();
    };
    [$status, $payload] = (new Api($repo, $runner))->handle($method, $route, $_GET, $body);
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
