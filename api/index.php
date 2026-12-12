<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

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
    if ($route === 'me') {
        out(200, ['ok' => true, 'autenticado' => $auth->method($_SERVER) !== null]);
    }

    $how = $auth->method($_SERVER);
    if ($how === null) {
        throw new ApiException(401, 'No autenticado');
    }
    if ($how === 'session' && $method !== 'GET' && !$auth->csrfOk($_SERVER)) {
        throw new ApiException(403, 'Falta cabecera X-Requested-With');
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
