<?php
declare(strict_types=1);

/** Correos de texto simples con mail() del hosting (invitaciones y recuperación de contraseña). */
final class Mailer
{
    public static function validEmail(?string $e): bool
    {
        return is_string($e) && strlen($e) <= 120 && filter_var($e, FILTER_VALIDATE_EMAIL) !== false;
    }

    /** Envía y devuelve si mail() lo aceptó (en local normalmente es false). */
    public static function send(array $cfg, string $to, string $subject, string $body, string $host): bool
    {
        if (!self::validEmail($to)) {
            return false;
        }
        $from = (string) ($cfg['mail_from'] ?? ($cfg['backup']['email_from'] ?? ''));
        if (!self::validEmail($from)) {
            $from = 'no-reply@' . preg_replace('/:\d+$/', '', $host);
        }
        $headers = implode("\r\n", [
            'From: Cobro <' . $from . '>',
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: 8bit',
        ]);
        return @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, $headers);
    }

    /** URL base de la app a partir de la petición (https://host/ruta/). */
    public static function baseUrl(array $server): string
    {
        $https = (!empty($server['HTTPS']) && $server['HTTPS'] !== 'off')
            || (isset($server['HTTP_X_FORWARDED_PROTO']) && $server['HTTP_X_FORWARDED_PROTO'] === 'https');
        $host = strtolower((string) ($server['HTTP_HOST'] ?? 'localhost'));
        if (!preg_match('/^[a-z0-9.-]+(:\d+)?$/', $host)) {
            $host = 'localhost';
        }
        $path = (string) ($server['SCRIPT_NAME'] ?? '/api/index.php');
        $dir = rtrim(str_replace('\\', '/', dirname(dirname($path))), '/');
        return ($https ? 'https' : 'http') . '://' . $host . $dir . '/';
    }
}
