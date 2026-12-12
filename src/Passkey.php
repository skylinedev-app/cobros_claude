<?php
declare(strict_types=1);

/**
 * Face ID / huella (WebAuthn, solo ES256 con verificación de usuario obligatoria).
 *
 * - Registro: el teléfono crea una clave en el llavero; aquí solo se guarda la clave PÚBLICA.
 * - Entrada: el servidor emite un reto firmado (HMAC, sin estado, 3 min, un solo uso) y valida la firma.
 * Sin librerías: CBOR mínimo + openssl_verify.
 */
final class Passkey
{
    private const TTL = 180;

    /** @var array */
    private $cfg;
    /** @var Repo */
    private $repo;

    public function __construct(array $cfg, Repo $repo)
    {
        $this->cfg = $cfg;
        $this->repo = $repo;
    }

    // ---------- Utilidades ----------

    public static function b64u(string $b): string
    {
        return rtrim(strtr(base64_encode($b), '+/', '-_'), '=');
    }

    public static function unb64u($s): string
    {
        if (!is_string($s) || $s === '' || strlen($s) > 20000 || !preg_match('/^[A-Za-z0-9_-]+$/', $s)) {
            throw new ApiException(422, 'Dato de Face ID inválido');
        }
        $r = base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4), true);
        if ($r === false) {
            throw new ApiException(422, 'Dato de Face ID inválido');
        }
        return $r;
    }

    private function host(array $server): string
    {
        $h = strtolower((string) ($server['HTTP_HOST'] ?? ''));
        if ($h === '' || !preg_match('/^[a-z0-9.-]+(:\d+)?$/', $h)) {
            throw new ApiException(400, 'Host inválido');
        }
        return $h;
    }

    private function rpId(array $server): string
    {
        return preg_replace('/:\d+$/', '', $this->host($server));
    }

    private function origin(array $server): string
    {
        $https = (!empty($server['HTTPS']) && $server['HTTPS'] !== 'off')
            || (isset($server['HTTP_X_FORWARDED_PROTO']) && $server['HTTP_X_FORWARDED_PROTO'] === 'https');
        return ($https ? 'https' : 'http') . '://' . $this->host($server);
    }

    private function secret(): string
    {
        $s = (string) ($this->cfg['admin_password_hash'] ?? '') . '|' . (string) ($this->cfg['api_key_sha256'] ?? '');
        if ($s === '|') {
            throw new ApiException(503, 'Servidor sin configurar');
        }
        return hash('sha256', $s . '|passkey', true);
    }

    private function newChallenge(): string
    {
        $raw = random_bytes(16) . pack('N', time());
        return self::b64u($raw . substr(hash_hmac('sha256', $raw, $this->secret(), true), 0, 16));
    }

    /** Valida firma, vigencia y que no se haya usado antes. */
    private function useChallenge(string $c): void
    {
        $raw = self::unb64u($c);
        if (strlen($raw) !== 36) {
            throw new ApiException(401, 'Reto inválido');
        }
        $body = substr($raw, 0, 20);
        if (!hash_equals(substr(hash_hmac('sha256', $body, $this->secret(), true), 0, 16), substr($raw, 20))) {
            throw new ApiException(401, 'Reto inválido');
        }
        $ts = (int) unpack('N', substr($raw, 16, 4))[1];
        if (time() - $ts > self::TTL || $ts - time() > 30) {
            throw new ApiException(401, 'El reto venció; intenta de nuevo');
        }
        $key = 'wa:' . hash('sha256', $c);
        if ($this->repo->idemGet($key) !== null) {
            throw new ApiException(401, 'Reto ya usado');
        }
        $this->repo->idemPut($key, 200, '1');
    }

    private function clientData($b64, string $type, array $server): string
    {
        $raw = self::unb64u($b64);
        $cd = json_decode($raw, true);
        if (!is_array($cd) || ($cd['type'] ?? '') !== $type || !is_string($cd['challenge'] ?? null)) {
            throw new ApiException(401, 'Datos del dispositivo inválidos');
        }
        if (($cd['origin'] ?? '') !== $this->origin($server)) {
            throw new ApiException(401, 'Origen no permitido');
        }
        $this->useChallenge($cd['challenge']);
        return $raw;
    }

    // ---------- CBOR mínimo (lo que usa WebAuthn) ----------

    /** @return mixed */
    private static function cbor(string $d, int &$o, int $depth = 0)
    {
        if ($depth > 8 || $o >= strlen($d)) {
            throw new ApiException(422, 'CBOR inválido');
        }
        $b = ord($d[$o++]);
        $maj = $b >> 5;
        $ai = $b & 31;
        if ($ai < 24) {
            $n = $ai;
        } elseif ($ai === 24) {
            $n = ord($d[$o] ?? "\0");
            $o += 1;
        } elseif ($ai === 25) {
            $n = (int) unpack('n', substr($d, $o, 2) . "\0\0")[1];
            $o += 2;
        } elseif ($ai === 26) {
            $n = (int) unpack('N', substr($d, $o, 4) . "\0\0\0\0")[1];
            $o += 4;
        } else {
            if ($maj !== 7) {
                throw new ApiException(422, 'CBOR no soportado');
            }
            $n = 0;
        }
        switch ($maj) {
            case 0:
                return $n;
            case 1:
                return -1 - $n;
            case 2:
            case 3:
                if ($o + $n > strlen($d)) {
                    throw new ApiException(422, 'CBOR inválido');
                }
                $s = substr($d, $o, $n);
                $o += $n;
                return $s;
            case 4:
                $a = [];
                for ($i = 0; $i < $n && $i < 64; $i++) {
                    $a[] = self::cbor($d, $o, $depth + 1);
                }
                return $a;
            case 5:
                $m = [];
                for ($i = 0; $i < $n && $i < 64; $i++) {
                    $k = self::cbor($d, $o, $depth + 1);
                    $m[is_int($k) ? $k : (string) $k] = self::cbor($d, $o, $depth + 1);
                }
                return $m;
            case 7:
                return $ai === 21 ? true : ($ai === 20 ? false : null);
        }
        throw new ApiException(422, 'CBOR no soportado');
    }

    private static function pemFromCose(array $k): string
    {
        $x = $k[-2] ?? null;
        $y = $k[-3] ?? null;
        if (($k[1] ?? null) !== 2 || ($k[3] ?? null) !== -7 || ($k[-1] ?? null) !== 1 || !is_string($x) || !is_string($y) || strlen($x) !== 32 || strlen($y) !== 32) {
            throw new ApiException(422, 'Este dispositivo usa un tipo de clave no soportado (se requiere ES256)');
        }
        $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . "\x04" . $x . $y;
        $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
        if (openssl_pkey_get_public($pem) === false) {
            throw new ApiException(422, 'Clave pública inválida');
        }
        return $pem;
    }

    // ---------- Opciones ----------

    public function loginOptions(array $server): array
    {
        return [
            'ok' => true, 'challenge' => $this->newChallenge(), 'rpId' => $this->rpId($server),
            'allow' => $this->repo->passkeyCredIds(), 'timeout' => 60000,
        ];
    }

    public function registerOptions(array $server): array
    {
        return [
            'ok' => true, 'challenge' => $this->newChallenge(),
            'rp' => ['name' => 'Cobro', 'id' => $this->rpId($server)],
            'user' => ['id' => self::b64u('cobro-owner'), 'name' => 'cobro', 'displayName' => 'Cobro'],
            'exclude' => $this->repo->passkeyCredIds(), 'timeout' => 60000,
        ];
    }

    // ---------- Registro ----------

    public function register(array $b, array $server, string $name): array
    {
        $this->clientData($b['clientDataJSON'] ?? null, 'webauthn.create', $server);
        $att = self::unb64u($b['attestationObject'] ?? null);
        $o = 0;
        $obj = self::cbor($att, $o);
        $auth = is_array($obj) ? ($obj['authData'] ?? null) : null;
        if (!is_string($auth) || strlen($auth) < 55) {
            throw new ApiException(422, 'Respuesta de registro inválida');
        }
        if (!hash_equals(hash('sha256', $this->rpId($server), true), substr($auth, 0, 32))) {
            throw new ApiException(401, 'Dominio no coincide');
        }
        $flags = ord($auth[32]);
        if (($flags & 0x45) !== 0x45) { // presencia + verificación de usuario + datos de credencial
            throw new ApiException(401, 'Se requiere Face ID/huella del dispositivo');
        }
        $count = (int) unpack('N', substr($auth, 33, 4))[1];
        $len = (int) unpack('n', substr($auth, 53, 2))[1];
        $credId = substr($auth, 55, $len);
        if ($len < 16 || strlen($credId) !== $len) {
            throw new ApiException(422, 'Credencial inválida');
        }
        $o = 55 + $len;
        $cose = self::cbor($auth, $o);
        if (!is_array($cose)) {
            throw new ApiException(422, 'Clave inválida');
        }
        $pem = self::pemFromCose($cose);
        $id = self::b64u($credId);
        if ($this->repo->passkeyByCredId($id) !== null) {
            throw new ApiException(409, 'Este dispositivo ya está registrado');
        }
        $this->repo->addPasskey($id, $pem, $count, $name);
        return ['ok' => true, 'id' => $id, 'texto' => 'Face ID activado en este dispositivo.'];
    }

    // ---------- Entrada ----------

    /** Verifica la firma; lanza ApiException si algo no cuadra. */
    public function verifyLogin(array $b, array $server, string $ip): void
    {
        if ($this->repo->recentFailures($ip, 900) >= 5) {
            throw new ApiException(429, 'Demasiados intentos; espera 15 minutos');
        }
        try {
            $cred = $this->repo->passkeyByCredId(self::b64u(self::unb64u($b['id'] ?? null)));
            if ($cred === null) {
                throw new ApiException(401, 'Face ID no reconocido en el servidor; entra con la contraseña');
            }
            $cdRaw = $this->clientData($b['clientDataJSON'] ?? null, 'webauthn.get', $server);
            $auth = self::unb64u($b['authenticatorData'] ?? null);
            $sig = self::unb64u($b['signature'] ?? null);
            if (strlen($auth) < 37 || !hash_equals(hash('sha256', $this->rpId($server), true), substr($auth, 0, 32))) {
                throw new ApiException(401, 'Dominio no coincide');
            }
            if ((ord($auth[32]) & 0x05) !== 0x05) {
                throw new ApiException(401, 'Se requiere Face ID/huella del dispositivo');
            }
            $ok = openssl_verify($auth . hash('sha256', $cdRaw, true), $sig, $cred['public_key'], OPENSSL_ALGO_SHA256);
            if ($ok !== 1) {
                throw new ApiException(401, 'Firma inválida');
            }
            $count = (int) unpack('N', substr($auth, 33, 4))[1];
            if ($count > 0 && $count <= (int) $cred['sign_count']) {
                throw new ApiException(401, 'Credencial clonada o repetida');
            }
            $this->repo->touchPasskey((int) $cred['id'], max($count, (int) $cred['sign_count']));
        } catch (ApiException $e) {
            if ($e->status === 401) {
                $this->repo->recordFailure($ip);
            }
            throw $e;
        }
    }
}
