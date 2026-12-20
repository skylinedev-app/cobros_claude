<?php
declare(strict_types=1);

/**
 * Copia de seguridad: VACUUM INTO (copia consistente) → gzip → (opcional) AES-256-GCM
 * → correo con adjunto y/o webhook de Google Apps Script (Drive) → retención local.
 */
final class Backup
{
    private const MAGIC = 'COBRO1';
    private const MAX_MAIL_BYTES = 15000000;

    /** @var array */
    private $cfg;
    /** @var PDO */
    private $pdo;

    public function __construct(array $cfg, PDO $pdo)
    {
        $this->cfg = $cfg['backup'] ?? [];
        $this->pdo = $pdo;
    }

    /** Prefijo del archivo: "prestamos" (principal) o "espacio-<usuario>" (cada espacio se rota por separado). */
    private function prefix(): string
    {
        $p = (string) ($this->cfg['prefix'] ?? 'prestamos');
        return preg_match('/^[a-z0-9-]{1,40}$/', $p) ? $p : 'prestamos';
    }

    public function run(): array
    {
        $dir = $this->dir();
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException('No se pudo crear el directorio de backups');
        }
        $base = $this->prefix() . '-' . date('Ymd-His') . '-' . bin2hex(random_bytes(3));
        $raw = $dir . '/' . $base . '.sqlite';
        try {
            $this->snapshot($raw);
            $contents = file_get_contents($raw);
            $data = $contents === false ? false : gzencode($contents, 9);
        } finally {
            @unlink($raw); // nunca dejar la base en claro en disco
        }
        if ($data === false) {
            throw new RuntimeException('No se pudo comprimir la copia');
        }
        $name = $base . '.sqlite.gz';
        $pass = (string) ($this->cfg['passphrase'] ?? '');
        if ($pass !== '') {
            $data = self::encrypt($data, $pass);
            $name .= '.enc';
        }
        $path = $dir . '/' . $name;
        if (file_put_contents($path, $data, LOCK_EX) === false) {
            throw new RuntimeException('No se pudo escribir el backup');
        }
        @chmod($path, 0640);

        $report = ['archivo' => $name, 'bytes' => strlen($data), 'cifrado' => $pass !== '', 'correo' => null, 'drive' => null, 'errores' => []];
        if ($pass === '' && (!empty($this->cfg['email_to']) || !empty($this->cfg['drive_url']))) {
            // Los datos financieros no salen del hosting sin cifrar.
            $report['errores'][] = 'envío omitido: define backup.passphrase para cifrar antes de enviar por correo/Drive';
        } elseif (!empty($this->cfg['email_to'])) {
            try {
                $report['correo'] = $this->email($name, $data);
            } catch (Throwable $e) {
                $report['errores'][] = 'correo: ' . $e->getMessage();
            }
        }
        if ($pass !== '' && !empty($this->cfg['drive_url'])) {
            try {
                $report['drive'] = $this->drive($name, $data);
            } catch (Throwable $e) {
                $report['errores'][] = 'drive: ' . $e->getMessage();
            }
        }
        $report['eliminados'] = $this->prune($dir);
        return $report;
    }

    // ---------- Formato ----------

    public static function encrypt(string $plain, string $pass): string
    {
        $salt = random_bytes(16);
        $iv = random_bytes(12);
        $key = hash_pbkdf2('sha256', $pass, $salt, 200000, 32, true);
        $tag = '';
        $ct = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
        if ($ct === false) {
            throw new RuntimeException('Fallo al cifrar');
        }
        return self::MAGIC . $salt . $iv . $tag . $ct;
    }

    /** Descifra (si aplica) y descomprime: devuelve los bytes de la base SQLite. */
    public static function decode(string $bytes, string $pass = ''): string
    {
        if (strncmp($bytes, self::MAGIC, strlen(self::MAGIC)) === 0) {
            if ($pass === '') {
                throw new RuntimeException('El backup está cifrado: falta la contraseña');
            }
            $o = strlen(self::MAGIC);
            $salt = substr($bytes, $o, 16);
            $iv = substr($bytes, $o + 16, 12);
            $tag = substr($bytes, $o + 28, 16);
            $ct = substr($bytes, $o + 44);
            $key = hash_pbkdf2('sha256', $pass, $salt, 200000, 32, true);
            $bytes = openssl_decrypt($ct, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
            if ($bytes === false) {
                throw new RuntimeException('Contraseña incorrecta o archivo dañado');
            }
        }
        $plain = @gzdecode($bytes);
        if ($plain === false) {
            throw new RuntimeException('No se pudo descomprimir');
        }
        return $plain;
    }

    // ---------- Pasos ----------

    private function dir(): string
    {
        return COBRO_ROOT . '/' . trim((string) ($this->cfg['dir'] ?? 'storage/backups'), '/');
    }

    private function snapshot(string $dest): void
    {
        $ver = (string) $this->pdo->query('SELECT sqlite_version()')->fetchColumn();
        if (version_compare($ver, '3.27.0', '>=')) {
            $this->pdo->exec('VACUUM INTO ' . $this->pdo->quote($dest));
        } else {
            // SQLite < 3.27: copia directa (journal DELETE → consistente si no hay escritura en curso)
            $file = $this->pdo->query('PRAGMA database_list')->fetch()['file'] ?? '';
            if ($file === '' || !copy($file, $dest)) {
                throw new RuntimeException('No se pudo copiar la base de datos');
            }
        }
        if (!is_file($dest) || filesize($dest) === 0) {
            throw new RuntimeException('Copia de la base vacía');
        }
    }

    private function email(string $name, string $data): bool
    {
        if (strlen($data) > self::MAX_MAIL_BYTES) {
            throw new RuntimeException('Adjunto demasiado grande para correo');
        }
        $to = (string) $this->cfg['email_to'];
        $from = (string) ($this->cfg['email_from'] ?? $to);
        $b = 'cobro' . bin2hex(random_bytes(8));
        $subject = '=?UTF-8?B?' . base64_encode('Backup préstamos ' . date('Y-m-d H:i')) . '?=';
        $headers = "From: $from\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"$b\"";
        $msg = "--$b\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\nCopia de seguridad adjunta: $name (" . strlen($data) . " bytes).\r\n"
            . "--$b\r\nContent-Type: application/octet-stream; name=\"$name\"\r\nContent-Transfer-Encoding: base64\r\n"
            . "Content-Disposition: attachment; filename=\"$name\"\r\n\r\n" . chunk_split(base64_encode($data)) . "--$b--";
        if (!mail($to, $subject, $msg, $headers)) {
            throw new RuntimeException('mail() devolvió false');
        }
        return true;
    }

    private function drive(string $name, string $data): bool
    {
        $payload = json_encode([
            'secret' => (string) ($this->cfg['drive_secret'] ?? ''),
            'filename' => $name,
            'data' => base64_encode($data),
        ]);
        $ch = curl_init((string) $this->cfg['drive_url']);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => 90,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_MAXREDIRS => 3,
        ]);
        $resp = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($resp === false) {
            throw new RuntimeException($err ?: 'curl falló');
        }
        $j = json_decode((string) $resp, true);
        if ($code >= 400 || !is_array($j) || empty($j['ok'])) {
            throw new RuntimeException('respuesta inesperada del webhook (HTTP ' . $code . ')');
        }
        return true;
    }

    private function prune(string $dir): int
    {
        $keep = max(1, (int) ($this->cfg['keep_local'] ?? 14));
        $files = glob($dir . '/' . $this->prefix() . '-2*.sqlite.gz*') ?: [];
        rsort($files); // nombre con fecha → el más nuevo primero
        $n = 0;
        foreach (array_slice($files, $keep) as $f) {
            if (@unlink($f)) {
                $n++;
            }
        }
        return $n;
    }
}
