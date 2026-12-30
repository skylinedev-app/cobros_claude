<?php
declare(strict_types=1);

/**
 * Página de inicio: sirve index.html con la versión de la interfaz inyectada (?v=) y SIEMPRE sin caché,
 * así un `git pull` se ve en la siguiente apertura sin depender de cachés del navegador.
 */
require __DIR__ . '/src/bootstrap.php';

$html = is_file(__DIR__ . '/index.html') ? (string) file_get_contents(__DIR__ . '/index.html') : '';
if ($html === '') {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Falta index.html';
    exit;
}

cobro_security_headers();
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-cache');
header('X-App-Build: ' . Build::id());
$legal = cobro_legal();
$foot = '© ' . date('Y') . ' ' . $legal['responsable'] . ' · ' . $legal['ciudad'] . ' · ' . $legal['correo'];
echo str_replace('<!--legal-->', htmlspecialchars($foot, ENT_QUOTES, 'UTF-8'), Build::render($html));
