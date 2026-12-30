<?php
declare(strict_types=1);

/** Acceso a datos (sentencias preparadas siempre). */
final class Repo
{
    /** @var PDO */
    private $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    /** Clave de búsqueda: minúsculas, sin tildes, espacios colapsados. */
    public static function nameKey(string $name): string
    {
        $map = ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
                'Á' => 'a', 'É' => 'e', 'Í' => 'i', 'Ó' => 'o', 'Ú' => 'u', 'Ü' => 'u', 'Ñ' => 'n'];
        $s = mb_strtolower(strtr($name, $map), 'UTF-8');
        $s = preg_replace('/[^a-z0-9 ]+/', ' ', $s);
        return trim((string) preg_replace('/\s+/', ' ', (string) $s));
    }

    private static function now(): string
    {
        return date('Y-m-d H:i:s');
    }

    // ---------- Personas ----------

    public function findPersonByName(string $name): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM persons WHERE name_key = ?');
        $st->execute([self::nameKey($name)]);
        $r = $st->fetch();
        return $r ?: null;
    }

    /** Coincidencias parciales (para consultas por voz). */
    public function searchPersons(string $name): array
    {
        $key = self::nameKey($name);
        if ($key === '') {
            return [];
        }
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $key) . '%';
        $st = $this->pdo->prepare("SELECT * FROM persons WHERE name_key LIKE ? ESCAPE '\\' ORDER BY name");
        $st->execute([$like]);
        return $st->fetchAll();
    }

    public function getPerson(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM persons WHERE id = ?');
        $st->execute([$id]);
        $r = $st->fetch();
        return $r ?: null;
    }

    public function listPersons(): array
    {
        return $this->pdo->query('SELECT * FROM persons ORDER BY name COLLATE NOCASE')->fetchAll();
    }

    /**
     * Crea la persona si no existe; si existe, actualiza teléfono/notas solo si vienen con valor.
     * @return array{0:array,1:bool} [persona, creada]
     */
    public function upsertPerson(string $name, ?string $phone = null, ?string $notes = null): array
    {
        $name = trim($name);
        if (self::nameKey($name) === '') {
            throw new ApiException(422, 'El nombre debe tener letras o números');
        }
        $existing = $this->findPersonByName($name);
        $now = self::now();
        if ($existing) {
            $phone = ($phone !== null && trim($phone) !== '') ? trim($phone) : $existing['phone'];
            $notes = ($notes !== null && trim($notes) !== '') ? trim($notes) : $existing['notes'];
            $st = $this->pdo->prepare('UPDATE persons SET phone = ?, notes = ?, updated_at = ? WHERE id = ?');
            $st->execute([$phone, $notes, $now, $existing['id']]);
            return [$this->getPerson((int) $existing['id']), false];
        }
        $st = $this->pdo->prepare('INSERT INTO persons (name, name_key, phone, notes, created_at, updated_at) VALUES (?,?,?,?,?,?)');
        $st->execute([$name, self::nameKey($name), $phone !== null ? trim($phone) : null, $notes !== null ? trim($notes) : null, $now, $now]);
        return [$this->getPerson((int) $this->pdo->lastInsertId()), true];
    }

    public function updatePerson(int $id, array $f): ?array
    {
        $p = $this->getPerson($id);
        if (!$p) {
            return null;
        }
        $name = array_key_exists('name', $f) ? trim((string) $f['name']) : $p['name'];
        if (self::nameKey($name) === '') {
            throw new ApiException(422, 'El nombre debe tener letras o números');
        }
        $phone = array_key_exists('phone', $f) ? $f['phone'] : $p['phone'];
        $notes = array_key_exists('notes', $f) ? $f['notes'] : $p['notes'];
        $st = $this->pdo->prepare('UPDATE persons SET name = ?, name_key = ?, phone = ?, notes = ?, updated_at = ? WHERE id = ?');
        $st->execute([$name, self::nameKey($name), $phone, $notes, self::now(), $id]);
        return $this->getPerson($id);
    }

    public function deletePerson(int $id): bool
    {
        $st = $this->pdo->prepare('DELETE FROM persons WHERE id = ?');
        $st->execute([$id]);
        return $st->rowCount() > 0;
    }

    // ---------- Préstamos ----------

    public function getLoan(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT l.*, p.name AS person_name FROM loans l JOIN persons p ON p.id = l.person_id WHERE l.id = ?');
        $st->execute([$id]);
        $r = $st->fetch();
        return $r ?: null;
    }

    public function findLoanByRef(string $ref): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM loans WHERE ref = ?');
        $st->execute([$ref]);
        $r = $st->fetch();
        return $r ?: null;
    }

    public function listLoans(?int $personId = null): array
    {
        $sql = 'SELECT l.*, p.name AS person_name FROM loans l JOIN persons p ON p.id = l.person_id';
        $args = [];
        if ($personId !== null) {
            $sql .= ' WHERE l.person_id = ?';
            $args[] = $personId;
        }
        $st = $this->pdo->prepare($sql . ' ORDER BY l.start_date DESC, l.id DESC');
        $st->execute($args);
        return $st->fetchAll();
    }

    /** @param array $extra installments, periodicity, account_id (todos opcionales) */
    public function createLoan(int $personId, int $principal, float $rate, string $start, ?string $due, ?string $notes, ?string $ref, array $extra = []): array
    {
        $now = self::now();
        $st = $this->pdo->prepare('INSERT INTO loans (person_id, principal, rate, start_date, due_date, notes, ref, installments, periodicity, account_id, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
        $st->execute([$personId, $principal, $rate, $start, $due, $notes, $ref,
            $extra['installments'] ?? null, $extra['periodicity'] ?? null, $extra['account_id'] ?? null, $now, $now]);
        return $this->getLoan((int) $this->pdo->lastInsertId());
    }

    public function updateLoan(int $id, array $f): ?array
    {
        $l = $this->getLoan($id);
        if (!$l) {
            return null;
        }
        foreach (['principal', 'rate', 'start_date', 'due_date', 'notes', 'installments', 'periodicity', 'account_id'] as $k) {
            if (array_key_exists($k, $f)) {
                $l[$k] = $f[$k];
            }
        }
        $st = $this->pdo->prepare('UPDATE loans SET principal = ?, rate = ?, start_date = ?, due_date = ?, notes = ?, installments = ?, periodicity = ?, account_id = ?, updated_at = ? WHERE id = ?');
        $st->execute([$l['principal'], $l['rate'], $l['start_date'], $l['due_date'], $l['notes'], $l['installments'], $l['periodicity'], $l['account_id'], self::now(), $id]);
        return $this->getLoan($id);
    }

    public function deleteLoan(int $id): bool
    {
        $st = $this->pdo->prepare('DELETE FROM loans WHERE id = ?');
        $st->execute([$id]);
        return $st->rowCount() > 0;
    }

    // ---------- Abonos ----------

    public function paymentsForLoan(int $loanId): array
    {
        $st = $this->pdo->prepare('SELECT * FROM payments WHERE loan_id = ? ORDER BY paid_at, id');
        $st->execute([$loanId]);
        return $st->fetchAll();
    }

    /** Todos los abonos agrupados por préstamo (evita N+1). */
    public function paymentsByLoan(): array
    {
        $out = [];
        foreach ($this->pdo->query('SELECT * FROM payments ORDER BY paid_at, id') as $p) {
            $out[(int) $p['loan_id']][] = $p;
        }
        return $out;
    }

    public function addPayment(int $loanId, int $amount, string $date, ?string $note, ?int $accountId = null, string $kind = 'abono'): array
    {
        $st = $this->pdo->prepare('INSERT INTO payments (loan_id, amount, paid_at, note, account_id, kind, created_at) VALUES (?,?,?,?,?,?,?)');
        $st->execute([$loanId, $amount, $date, $note, $accountId, $kind === 'descuento' ? 'descuento' : 'abono', self::now()]);
        $id = (int) $this->pdo->lastInsertId();
        $q = $this->pdo->prepare('SELECT * FROM payments WHERE id = ?');
        $q->execute([$id]);
        return $q->fetch();
    }

    public function deletePayment(int $id): bool
    {
        $st = $this->pdo->prepare('DELETE FROM payments WHERE id = ?');
        $st->execute([$id]);
        return $st->rowCount() > 0;
    }

    // ---------- Cuentas (fuentes de dinero) ----------

    public function listAccounts(): array
    {
        return $this->pdo->query('SELECT * FROM accounts ORDER BY id')->fetchAll();
    }

    public function getAccount(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM accounts WHERE id = ?');
        $st->execute([$id]);
        $r = $st->fetch();
        return $r ?: null;
    }

    public function findAccountByName(string $name): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM accounts WHERE name_key = ?');
        $st->execute([self::nameKey($name)]);
        $r = $st->fetch();
        return $r ?: null;
    }

    public function createAccount(string $name, string $kind, int $opening, ?int $limit, ?string $notes, ?string $payInfo = null): array
    {
        if (self::nameKey($name) === '') {
            throw new ApiException(422, 'El nombre de la cuenta debe tener letras o números');
        }
        $st = $this->pdo->prepare('INSERT INTO accounts (name, name_key, kind, opening, credit_limit, notes, pay_info, created_at) VALUES (?,?,?,?,?,?,?,?)');
        $st->execute([$name, self::nameKey($name), $kind, $opening, $limit, $notes, $payInfo, self::now()]);
        return $this->getAccount((int) $this->pdo->lastInsertId());
    }

    public function updateAccount(int $id, array $f): ?array
    {
        $a = $this->getAccount($id);
        if (!$a) {
            return null;
        }
        foreach (['name', 'kind', 'opening', 'credit_limit', 'notes', 'pay_info'] as $k) {
            if (array_key_exists($k, $f)) {
                $a[$k] = $f[$k];
            }
        }
        if (self::nameKey((string) $a['name']) === '') {
            throw new ApiException(422, 'El nombre de la cuenta debe tener letras o números');
        }
        $st = $this->pdo->prepare('UPDATE accounts SET name = ?, name_key = ?, kind = ?, opening = ?, credit_limit = ?, notes = ?, pay_info = ? WHERE id = ?');
        $st->execute([$a['name'], self::nameKey((string) $a['name']), $a['kind'], $a['opening'], $a['credit_limit'], $a['notes'], $a['pay_info'] ?? null, $id]);
        return $this->getAccount($id);
    }

    public function accountInUse(int $id): bool
    {
        $st = $this->pdo->prepare('SELECT (SELECT COUNT(*) FROM movements WHERE account_id = ?) + (SELECT COUNT(*) FROM loans WHERE account_id = ?) + (SELECT COUNT(*) FROM payments WHERE account_id = ?)');
        $st->execute([$id, $id, $id]);
        return (int) $st->fetchColumn() > 0;
    }

    public function deleteAccount(int $id): bool
    {
        $st = $this->pdo->prepare('DELETE FROM accounts WHERE id = ?');
        $st->execute([$id]);
        return $st->rowCount() > 0;
    }

    /** Saldo por cuenta = saldo inicial + entradas − salidas. @return array<int,int> */
    public function accountFlows(): array
    {
        $out = [];
        foreach ($this->pdo->query("SELECT account_id, SUM(CASE WHEN dir = 'in' THEN amount ELSE -amount END) AS net FROM movements GROUP BY account_id") as $r) {
            $out[(int) $r['account_id']] = (int) $r['net'];
        }
        return $out;
    }

    // ---------- Movimientos ----------

    public function addMovement(int $accountId, string $dir, string $kind, int $amount, ?string $category, ?string $note, string $date, ?int $loanId = null, ?int $paymentId = null, ?int $transferId = null): array
    {
        $st = $this->pdo->prepare('INSERT INTO movements (account_id, dir, kind, amount, category, note, moved_at, loan_id, payment_id, transfer_id, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
        $st->execute([$accountId, $dir, $kind, $amount, $category, $note, $date, $loanId, $paymentId, $transferId, self::now()]);
        return $this->getMovement((int) $this->pdo->lastInsertId());
    }

    public function getMovement(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT m.*, a.name AS account_name FROM movements m JOIN accounts a ON a.id = m.account_id WHERE m.id = ?');
        $st->execute([$id]);
        $r = $st->fetch();
        return $r ?: null;
    }

    public function setTransferId(int $movementId, int $transferId): void
    {
        $this->pdo->prepare('UPDATE movements SET transfer_id = ? WHERE id = ?')->execute([$transferId, $movementId]);
    }

    /** @return array movimientos del mes (AAAA-MM) o de todo el tiempo si $month es null */
    public function listMovements(?string $month, ?int $accountId, int $limit = 300): array
    {
        $sql = 'SELECT m.*, a.name AS account_name FROM movements m JOIN accounts a ON a.id = m.account_id WHERE 1=1';
        $args = [];
        if ($month !== null) {
            $sql .= ' AND substr(m.moved_at, 1, 7) = ?';
            $args[] = $month;
        }
        if ($accountId !== null) {
            $sql .= ' AND m.account_id = ?';
            $args[] = $accountId;
        }
        $st = $this->pdo->prepare($sql . ' ORDER BY m.moved_at DESC, m.id DESC LIMIT ' . (int) $limit);
        $st->execute($args);
        return $st->fetchAll();
    }

    public function deleteMovement(int $id): void
    {
        $this->pdo->prepare('DELETE FROM movements WHERE id = ?')->execute([$id]);
    }

    public function deleteMovementsOfTransfer(int $transferId): void
    {
        $this->pdo->prepare('DELETE FROM movements WHERE transfer_id = ?')->execute([$transferId]);
    }

    /** Quita el movimiento automático del desembolso de un préstamo. */
    public function deleteLoanMovement(int $loanId): void
    {
        $this->pdo->prepare("DELETE FROM movements WHERE loan_id = ? AND kind = 'prestamo'")->execute([$loanId]);
    }

    // ---------- Recordatorios ----------

    /** @return array<int,array> persona => último recordatorio del periodo */
    public function remindersOf(string $period): array
    {
        $out = [];
        $st = $this->pdo->prepare('SELECT * FROM reminders WHERE period = ? ORDER BY id');
        $st->execute([$period]);
        foreach ($st->fetchAll() as $r) {
            $out[(int) $r['person_id']] = $r;
        }
        return $out;
    }

    public function addReminder(int $personId, string $period): array
    {
        $st = $this->pdo->prepare('INSERT INTO reminders (person_id, period, sent_at) VALUES (?,?,?)');
        $st->execute([$personId, $period, self::now()]);
        $q = $this->pdo->prepare('SELECT * FROM reminders WHERE id = ?');
        $q->execute([(int) $this->pdo->lastInsertId()]);
        return $q->fetch();
    }

    public function deleteRemindersOf(int $personId, string $period): void
    {
        $this->pdo->prepare('DELETE FROM reminders WHERE person_id = ? AND period = ?')->execute([$personId, $period]);
    }

    // ---------- Idempotencia (escrituras guardadas sin conexión) ----------

    public function idemGet(string $cid): ?array
    {
        $st = $this->pdo->prepare('SELECT status, body FROM idempotency WHERE cid = ?');
        $st->execute([$cid]);
        $r = $st->fetch();
        return $r ?: null;
    }

    public function idemPut(string $cid, int $status, string $body): void
    {
        $this->pdo->prepare("DELETE FROM idempotency WHERE created_at < datetime('now', '-30 day')")->execute();
        $this->pdo->prepare('INSERT OR IGNORE INTO idempotency (cid, status, body, created_at) VALUES (?,?,?,?)')
            ->execute([$cid, $status, $body, self::now()]);
    }

    // ---------- Ajustes ----------

    /** @return array<string,string|null> */
    public function settings(): array
    {
        $out = [];
        foreach ($this->pdo->query('SELECT key, value FROM settings') as $r) {
            $out[$r['key']] = $r['value'];
        }
        return $out;
    }

    public function setSetting(string $key, ?string $value): void
    {
        $this->pdo->prepare('INSERT OR REPLACE INTO settings (key, value) VALUES (?, ?)')
            ->execute([$key, $value]);
    }

    // ---------- Espacios (base principal) ----------

    public function listSpaces(): array
    {
        return $this->pdo->query('SELECT id, slug, name, email, active, created_at, token_kind, token_expires FROM spaces ORDER BY id')->fetchAll();
    }

    public function getSpace(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM spaces WHERE id = ?');
        $st->execute([$id]);
        $r = $st->fetch();
        return $r ?: null;
    }

    public function spaceBySlug(string $slug): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM spaces WHERE slug = ?');
        $st->execute([$slug]);
        $r = $st->fetch();
        return $r ?: null;
    }

    public function createSpace(string $slug, string $name, string $hash): array
    {
        $this->pdo->prepare('INSERT INTO spaces (slug, name, password_hash, active, created_at) VALUES (?,?,?,1,?)')
            ->execute([$slug, $name, $hash, self::now()]);
        return $this->getSpace((int) $this->pdo->lastInsertId());
    }

    public function updateSpace(int $id, array $f): void
    {
        foreach (['name', 'password_hash', 'active', 'email'] as $k) {
            if (array_key_exists($k, $f)) {
                $this->pdo->prepare("UPDATE spaces SET $k = ? WHERE id = ?")->execute([$f[$k], $id]);
            }
        }
    }

    /** Guarda la prueba de aceptación: versión del texto y fecha. */
    public function acceptTerms(int $id, string $version): void
    {
        $this->pdo->prepare('UPDATE spaces SET terms_version = ?, terms_at = ? WHERE id = ?')->execute([$version, self::now(), $id]);
    }

    public function deleteSpace(int $id): void
    {
        $this->pdo->prepare('DELETE FROM spaces WHERE id = ?')->execute([$id]);
    }

    /** Registro de acciones sensibles (sin contraseñas, enlaces ni montos). Se conserva un año. */
    public function audit(string $action, ?string $detail, ?string $ip): void
    {
        $this->pdo->prepare('DELETE FROM audit WHERE at < ?')->execute([date('Y-m-d H:i:s', time() - 365 * 86400)]);
        $this->pdo->prepare('INSERT INTO audit (at, action, detail, ip) VALUES (?,?,?,?)')->execute([date('Y-m-d H:i:s'), $action, $detail, $ip]);
    }

    public function setSpaceToken(int $id, ?string $hash, ?int $expires, ?string $kind): void
    {
        $this->pdo->prepare('UPDATE spaces SET token_hash = ?, token_expires = ?, token_kind = ? WHERE id = ?')->execute([$hash, $expires, $kind, $id]);
    }

    public function spaceByToken(string $hash): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM spaces WHERE token_hash = ? AND token_expires > ? AND active = 1');
        $st->execute([$hash, time()]);
        $r = $st->fetch();
        return $r ?: null;
    }

    // ---------- Face ID / passkeys ----------

    /** @return string[] */
    public function passkeyCredIds(): array
    {
        return $this->pdo->query('SELECT cred_id FROM passkeys ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    }

    public function passkeyByCredId(string $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM passkeys WHERE cred_id = ?');
        $st->execute([$id]);
        $r = $st->fetch();
        return $r ?: null;
    }

    public function listPasskeys(): array
    {
        return $this->pdo->query('SELECT id, cred_id, name, created_at FROM passkeys ORDER BY id')->fetchAll();
    }

    public function addPasskey(string $credId, string $pem, int $count, string $name): void
    {
        $this->pdo->prepare('INSERT INTO passkeys (cred_id, public_key, sign_count, name, created_at) VALUES (?,?,?,?,?)')
            ->execute([$credId, $pem, $count, mb_substr($name, 0, 60), self::now()]);
    }

    public function touchPasskey(int $id, int $count): void
    {
        $this->pdo->prepare('UPDATE passkeys SET sign_count = ? WHERE id = ?')->execute([$count, $id]);
    }

    public function deletePasskey(int $id): bool
    {
        $st = $this->pdo->prepare('DELETE FROM passkeys WHERE id = ?');
        $st->execute([$id]);
        return $st->rowCount() > 0;
    }

    // ---------- Throttling de login ----------

    public function recentFailures(string $ip, int $window): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND at > ?');
        $st->execute([$ip, time() - $window]);
        return (int) $st->fetchColumn();
    }

    public function recordFailure(string $ip): void
    {
        $this->pdo->prepare('DELETE FROM login_attempts WHERE at < ?')->execute([time() - 86400]);
        $this->pdo->prepare('INSERT INTO login_attempts (ip, at) VALUES (?, ?)')->execute([$ip, time()]);
    }

    public function clearFailures(string $ip): void
    {
        $this->pdo->prepare('DELETE FROM login_attempts WHERE ip = ?')->execute([$ip]);
    }
}
