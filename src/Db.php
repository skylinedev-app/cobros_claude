<?php
declare(strict_types=1);

/** Conexión PDO a SQLite + migraciones por PRAGMA user_version. */
final class Db
{
    public static function connect(string $path): PDO
    {
        $pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA busy_timeout = 5000');
        $pdo->exec('PRAGMA journal_mode = DELETE');
        self::migrate($pdo, $path);
        return $pdo;
    }

    private const LATEST = 9;

    private static function migrate(PDO $pdo, string $path): void
    {
        $current = (int) $pdo->query('PRAGMA user_version')->fetchColumn();
        if ($current >= self::LATEST) {
            return;
        }
        // Una BD con datos reales se copia antes de cambiarle el esquema (queda al lado, en storage/)
        if ($current >= 1 && $path !== ':memory:' && $path !== '' && is_file($path)) {
            $bak = $path . '.pre-v' . self::LATEST . '.bak';
            if (!is_file($bak)) {
                @copy($path, $bak);
            }
        }
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            // Releer ya con el bloqueo: otra petición pudo migrar mientras tanto
            $v = (int) $pdo->query('PRAGMA user_version')->fetchColumn();
        if ($v < 1) {
            $pdo->exec('CREATE TABLE persons (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                name_key TEXT NOT NULL UNIQUE,
                phone TEXT,
                notes TEXT,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )');
            $pdo->exec('CREATE TABLE loans (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                person_id INTEGER NOT NULL REFERENCES persons(id) ON DELETE RESTRICT,
                principal INTEGER NOT NULL CHECK (principal > 0),
                rate REAL NOT NULL DEFAULT 0 CHECK (rate >= 0),
                start_date TEXT NOT NULL,
                due_date TEXT,
                notes TEXT,
                ref TEXT UNIQUE,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )');
            $pdo->exec('CREATE INDEX idx_loans_person ON loans(person_id)');
            $pdo->exec('CREATE TABLE payments (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                loan_id INTEGER NOT NULL REFERENCES loans(id) ON DELETE CASCADE,
                amount INTEGER NOT NULL CHECK (amount > 0),
                paid_at TEXT NOT NULL,
                note TEXT,
                created_at TEXT NOT NULL
            )');
            $pdo->exec('CREATE INDEX idx_payments_loan ON payments(loan_id)');
            $pdo->exec('CREATE TABLE login_attempts (ip TEXT NOT NULL, at INTEGER NOT NULL)');
            $pdo->exec('CREATE INDEX idx_attempts ON login_attempts(ip, at)');
            $pdo->exec('PRAGMA user_version = 1');
        }
        if ($v < 2) {
            // Cuotas por préstamo (NULL = sin plan, como los préstamos que ya existían)
            $pdo->exec('ALTER TABLE loans ADD COLUMN installments INTEGER');
            $pdo->exec('ALTER TABLE loans ADD COLUMN periodicity TEXT');
            // Fuentes de dinero y control personal
            $pdo->exec("CREATE TABLE accounts (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                name_key TEXT NOT NULL UNIQUE,
                kind TEXT NOT NULL DEFAULT 'efectivo' CHECK (kind IN ('efectivo','banco','tarjeta','otro')),
                opening INTEGER NOT NULL DEFAULT 0,
                credit_limit INTEGER,
                notes TEXT,
                created_at TEXT NOT NULL
            )");
            $pdo->exec('ALTER TABLE loans ADD COLUMN account_id INTEGER REFERENCES accounts(id) ON DELETE SET NULL');
            $pdo->exec('ALTER TABLE payments ADD COLUMN account_id INTEGER REFERENCES accounts(id) ON DELETE SET NULL');
            $pdo->exec("CREATE TABLE movements (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                account_id INTEGER NOT NULL REFERENCES accounts(id) ON DELETE RESTRICT,
                dir TEXT NOT NULL CHECK (dir IN ('in','out')),
                kind TEXT NOT NULL CHECK (kind IN ('ingreso','gasto','transferencia','prestamo','abono')),
                amount INTEGER NOT NULL CHECK (amount > 0),
                category TEXT,
                note TEXT,
                moved_at TEXT NOT NULL,
                loan_id INTEGER REFERENCES loans(id) ON DELETE CASCADE,
                payment_id INTEGER REFERENCES payments(id) ON DELETE CASCADE,
                transfer_id INTEGER,
                created_at TEXT NOT NULL
            )");
            $pdo->exec('CREATE INDEX idx_mov_account ON movements(account_id)');
            $pdo->exec('CREATE INDEX idx_mov_date ON movements(moved_at)');
            $pdo->exec('CREATE INDEX idx_mov_loan ON movements(loan_id)');
            $pdo->exec('CREATE INDEX idx_mov_payment ON movements(payment_id)');
            $pdo->exec('CREATE INDEX idx_mov_transfer ON movements(transfer_id)');
            // Recordatorios enviados (check por persona y mes)
            $pdo->exec('CREATE TABLE reminders (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                person_id INTEGER NOT NULL REFERENCES persons(id) ON DELETE CASCADE,
                period TEXT NOT NULL,
                sent_at TEXT NOT NULL
            )');
            $pdo->exec('CREATE INDEX idx_rem ON reminders(period, person_id)');
            // Respuestas de escrituras ya procesadas (evita duplicar al reintentar desde la app)
            $pdo->exec('CREATE TABLE idempotency (cid TEXT PRIMARY KEY, status INTEGER NOT NULL, body TEXT NOT NULL, created_at TEXT NOT NULL)');
            $pdo->exec("INSERT INTO accounts (name, name_key, kind, opening, created_at) VALUES ('Efectivo', 'efectivo', 'efectivo', 0, datetime('now'))");
            $pdo->exec('PRAGMA user_version = 2');
        }
        if ($v < 3) {
            // Reparación: algunas bases quedaron en v2 antes de que este paso incluyera "idempotency"
            $pdo->exec('CREATE TABLE IF NOT EXISTS idempotency (cid TEXT PRIMARY KEY, status INTEGER NOT NULL, body TEXT NOT NULL, created_at TEXT NOT NULL)');
            $pdo->exec('PRAGMA user_version = 3');
        }
        if ($v < 4) {
            // Face ID / huella (WebAuthn): solo claves públicas de los dispositivos autorizados
            $pdo->exec('CREATE TABLE IF NOT EXISTS passkeys (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                cred_id TEXT NOT NULL UNIQUE,
                public_key TEXT NOT NULL,
                sign_count INTEGER NOT NULL DEFAULT 0,
                name TEXT,
                created_at TEXT NOT NULL
            )');
            $pdo->exec('PRAGMA user_version = 4');
        }
        if ($v < 5) {
            // Datos para que te paguen (se incluyen en el mensaje de cobro por WhatsApp)
            $cols = array_column($pdo->query('PRAGMA table_info(accounts)')->fetchAll(), 'name');
            if (!in_array('pay_info', $cols, true)) {
                $pdo->exec('ALTER TABLE accounts ADD COLUMN pay_info TEXT');
            }
            if ($v >= 1) { // bases con datos: deja lista la llave Bre-B (las instalaciones nuevas la crean desde la app)
                $info = '@recogedor (llave Bre-B, funciona desde cualquier banco)';
                $st = $pdo->prepare("INSERT OR IGNORE INTO accounts (name, name_key, kind, opening, pay_info, created_at) VALUES ('Bre-B', ?, 'otro', 0, ?, datetime('now'))");
                $st->execute([Repo::nameKey('Bre-B'), $info]);
                $pdo->prepare('UPDATE accounts SET pay_info = ? WHERE name_key = ? AND (pay_info IS NULL OR pay_info = ?)')
                    ->execute([$info, Repo::nameKey('Bre-B'), '']);
            }
            $pdo->exec('PRAGMA user_version = 5');
        }
        if ($v < 6) {
            // Ajustes por espacio (interés por defecto, última cuota/fuente usadas)
            $pdo->exec('CREATE TABLE IF NOT EXISTS settings (key TEXT PRIMARY KEY, value TEXT)');
            // Espacios de otras personas (solo se usa en la base principal; cada espacio tiene su propio archivo)
            $pdo->exec("CREATE TABLE IF NOT EXISTS spaces (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                slug TEXT NOT NULL UNIQUE,
                name TEXT NOT NULL,
                password_hash TEXT NOT NULL,
                active INTEGER NOT NULL DEFAULT 1,
                created_at TEXT NOT NULL
            )");
            $pdo->exec('PRAGMA user_version = 6');
        }
        if ($v < 7) {
            // Correo del espacio (recuperar contraseña) y enlace de un solo uso (invitación / restablecer)
            $cols = array_column($pdo->query('PRAGMA table_info(spaces)')->fetchAll(), 'name');
            foreach (['email TEXT', 'token_hash TEXT', 'token_expires INTEGER', 'token_kind TEXT'] as $col) {
                if (!in_array(explode(' ', $col)[0], $cols, true)) {
                    $pdo->exec('ALTER TABLE spaces ADD COLUMN ' . $col);
                }
            }
            $pdo->exec('PRAGMA user_version = 7');
        }
        if ($v < 8) {
            // Descuento al saldar: baja la deuda pero no es dinero recibido (kind = 'descuento')
            $cols = array_column($pdo->query('PRAGMA table_info(payments)')->fetchAll(), 'name');
            if (!in_array('kind', $cols, true)) {
                $pdo->exec("ALTER TABLE payments ADD COLUMN kind TEXT NOT NULL DEFAULT 'abono'");
            }
            $pdo->exec('PRAGMA user_version = 8');
        }
        if ($v < 9) {
            // Prueba de aceptación de términos (por espacio) y registro de acciones sensibles
            $cols = array_column($pdo->query('PRAGMA table_info(spaces)')->fetchAll(), 'name');
            foreach (['terms_version TEXT', 'terms_at TEXT'] as $col) {
                if (!in_array(explode(' ', $col)[0], $cols, true)) {
                    $pdo->exec('ALTER TABLE spaces ADD COLUMN ' . $col);
                }
            }
            $pdo->exec('CREATE TABLE IF NOT EXISTS audit (id INTEGER PRIMARY KEY AUTOINCREMENT, at TEXT NOT NULL, action TEXT NOT NULL, detail TEXT, ip TEXT)');
            $pdo->exec('PRAGMA user_version = 9');
        }
            $pdo->exec('COMMIT');
        } catch (Throwable $e) {
            try {
                $pdo->exec('ROLLBACK');
            } catch (Throwable $ignored) {
                // sin transacción activa
            }
            throw $e;
        }
    }
}
