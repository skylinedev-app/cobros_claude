<?php
declare(strict_types=1);

/**
 * Lógica de la API (sin HTTP): recibe método/ruta/consulta/cuerpo y devuelve [status, payload].
 * Así se prueba sin servidor web.
 */
final class Api
{
    /** @var Repo */
    private $repo;
    /** @var callable|null */
    private $backupRunner;

    /** Alias en español → campo canónico (cómodo para Siri/voz). */
    private const ALIASES = [
        'persona' => 'person_name', 'nombre' => 'person_name', 'name' => 'person_name',
        'monto' => 'principal', 'valor' => 'principal', 'capital' => 'principal',
        'interes' => 'rate', 'interés' => 'rate', 'tasa' => 'rate',
        'fecha' => 'start_date', 'vence' => 'due_date', 'vencimiento' => 'due_date',
        'notas' => 'notes', 'nota' => 'notes', 'telefono' => 'phone', 'teléfono' => 'phone',
        'abono' => 'amount', 'pago' => 'amount', 'prestamo_id' => 'loan_id', 'préstamo_id' => 'loan_id',
        'cuotas' => 'installments', 'periodicidad' => 'periodicity', 'periodo' => 'periodicity',
        'cuenta' => 'account_id', 'fuente' => 'account_id', 'cuenta_id' => 'account_id',
        'tipo' => 'kind', 'categoria' => 'category', 'categoría' => 'category', 'comision' => 'fee', 'comisión' => 'fee',
        'origen' => 'from_account_id', 'destino' => 'to_account_id', 'saldo_inicial' => 'opening', 'cupo' => 'credit_limit', 'datos_pago' => 'pay_info', 'llave' => 'pay_info',
    ];

    private const ACCOUNT_KINDS = ['efectivo', 'banco', 'tarjeta', 'otro'];

    /** @var Ledger */
    private $ledger;

    public function __construct(Repo $repo, ?callable $backupRunner = null)
    {
        $this->repo = $repo;
        $this->ledger = new Ledger($repo);
        $this->backupRunner = $backupRunner;
    }

    /** Ejecuta $fn dentro de una transacción inmediata (ROLLBACK seguro si falla). */
    private function tx(callable $fn)
    {
        $pdo = $this->repo->pdo();
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $r = $fn();
            $pdo->exec('COMMIT');
            return $r;
        } catch (Throwable $e) {
            try {
                $pdo->exec('ROLLBACK');
            } catch (Throwable $ignored) {
                // sin transacción activa
            }
            throw $e;
        }
    }

    /**
     * Punto de entrada. Un POST con "cid" (id único que genera la app al guardar sin conexión) es idempotente:
     * si ya se procesó, se devuelve la misma respuesta sin repetir el efecto.
     * @return array{0:int,1:array}
     */
    public function handle(string $method, string $route, array $query, array $body): array
    {
        $cid = (isset($body['cid']) && is_string($body['cid']) && preg_match('/^[A-Za-z0-9_-]{8,64}$/', $body['cid'])) ? $body['cid'] : null;
        $isPost = strtoupper($method) === 'POST';
        if ($cid !== null && $isPost) {
            $hit = $this->repo->idemGet($cid);
            if ($hit) {
                $r = json_decode((string) $hit['body'], true);
                $r = is_array($r) ? $r : ['ok' => true];
                $r['repetido'] = true;
                return [(int) $hit['status'], $r];
            }
        }
        $res = $this->dispatch($method, $route, $query, $body);
        if ($cid !== null && $isPost && $res[0] < 400) {
            $this->repo->idemPut($cid, $res[0], (string) json_encode($res[1], JSON_UNESCAPED_UNICODE));
        }
        return $res;
    }

    /** @return array{0:int,1:array} */
    private function dispatch(string $method, string $route, array $query, array $body): array
    {
        $seg = array_values(array_filter(explode('/', trim($route, '/')), 'strlen'));
        if (count($seg) > 2 || (isset($seg[1]) && !ctype_digit($seg[1]))) {
            throw new ApiException(404, 'Ruta no encontrada');
        }
        $res = $seg[0] ?? '';
        $id = isset($seg[1]) ? (int) $seg[1] : null;
        $body = $this->normalize($body);
        $method = strtoupper($method);

        switch ($res) {
            case 'settings':
                return $this->settingsRoute($method, $body);
            case 'stats':
                $this->only($method, ['GET']);
                return [200, $this->stats($query)];
            case 'summary':
                $this->only($method, ['GET']);
                return [200, ['ok' => true, 'resumen' => $this->summary()]];
            case 'persons':
                return $this->persons($method, $id, $query, $body);
            case 'loans':
                return $this->loans($method, $id, $query, $body);
            case 'payments':
                return $this->payments($method, $id, $body);
            case 'accounts':
                return $this->accounts($method, $id, $body);
            case 'movements':
                return $this->movements($method, $id, $query, $body);
            case 'finance':
                $this->only($method, ['GET']);
                return [200, ['ok' => true, 'yo' => $this->ledger->finance($this->month($query['month'] ?? null), $this->summary()['total_por_cobrar'])]];
            case 'reminders':
                return $this->reminders($method, $id, $query, $body);
            case 'query':
                $this->only($method, ['GET', 'POST']);
                return [200, $this->query((string) ($query['name'] ?? $body['person_name'] ?? ''))];
            case 'import':
                $this->only($method, ['POST']);
                return [200, $this->import($body)];
            case 'backup':
                $this->only($method, ['POST']);
                if (!$this->backupRunner) {
                    throw new ApiException(501, 'Backup no configurado');
                }
                return [200, ['ok' => true, 'backup' => call_user_func($this->backupRunner)]];
        }
        throw new ApiException(404, 'Ruta no encontrada');
    }

    // ---------- Rutas ----------

    private function persons(string $m, ?int $id, array $q, array $b): array
    {
        if ($m === 'GET' && $id === null) {
            return [200, ['ok' => true, 'personas' => $this->personList()]];
        }
        if ($m === 'GET') {
            $p = $this->mustPerson($id);
            return [200, ['ok' => true, 'persona' => $this->personDetail($p)]];
        }
        if ($m === 'POST' && $id === null) {
            $name = $this->str($b, 'person_name', 120, true);
            [$p, $created] = $this->repo->upsertPerson($name, $this->str($b, 'phone', 40), $this->str($b, 'notes', 1000));
            return [$created ? 201 : 200, ['ok' => true, 'creada' => $created, 'persona' => $this->personDetail($p)]];
        }
        if ($m === 'PUT' && $id !== null) {
            $this->mustPerson($id);
            $f = [];
            if (array_key_exists('person_name', $b)) {
                $f['name'] = $this->str($b, 'person_name', 120, true);
                $other = $this->repo->findPersonByName($f['name']);
                if ($other && (int) $other['id'] !== $id) {
                    throw new ApiException(409, 'Ya existe otra persona con ese nombre');
                }
            }
            foreach (['phone' => 40, 'notes' => 1000] as $k => $max) {
                if (array_key_exists($k, $b)) {
                    $f[$k] = $this->str($b, $k, $max);
                }
            }
            return [200, ['ok' => true, 'persona' => $this->personDetail($this->repo->updatePerson($id, $f))]];
        }
        if ($m === 'DELETE' && $id !== null) {
            $this->mustPerson($id);
            if ($this->repo->listLoans($id)) {
                throw new ApiException(409, 'La persona tiene préstamos; elimínalos primero');
            }
            $this->repo->deletePerson($id);
            return [200, ['ok' => true]];
        }
        throw new ApiException(405, 'Método no permitido');
    }

    private function loans(string $m, ?int $id, array $q, array $b): array
    {
        if ($m === 'GET' && $id === null) {
            $pid = isset($q['person_id']) && ctype_digit((string) $q['person_id']) ? (int) $q['person_id'] : null;
            $pay = $this->repo->paymentsByLoan();
            $out = [];
            foreach ($this->repo->listLoans($pid) as $l) {
                $out[] = $this->loanView($l, $pay[(int) $l['id']] ?? [], false);
            }
            return [200, ['ok' => true, 'prestamos' => $out]];
        }
        if ($m === 'GET') {
            $l = $this->mustLoan($id);
            return [200, ['ok' => true, 'prestamo' => $this->loanView($l, $this->repo->paymentsForLoan($id), true)]];
        }
        if ($m === 'POST' && $id === null) {
            $data = $this->validateLoan($b, true, true);
            [$person, $created, $loan] = $this->tx(function () use ($b, $data) {
                [$person, $created] = $this->resolvePerson($b);
                if ($data['ref'] !== null && $this->repo->findLoanByRef($data['ref'])) {
                    throw new ApiException(409, 'Ya existe un préstamo con esa ref');
                }
                $loan = $this->repo->createLoan((int) $person['id'], $data['principal'], $data['rate'], $data['start_date'], $data['due_date'], $data['notes'], $data['ref'], $data);
                $this->ledger->syncLoanMovement($loan);
                // Recordar la última opción de cuotas y de fuente para el próximo préstamo
                $this->repo->setSetting('last_periodicity', $loan['periodicity'] !== null && $loan['installments'] !== null ? (string) $loan['periodicity'] : '0');
                $this->repo->setSetting('last_installments', $loan['installments'] !== null ? (string) $loan['installments'] : '');
                $this->repo->setSetting('last_account_id', $loan['account_id'] !== null ? (string) $loan['account_id'] : '');
                return [$person, $created, $loan];
            });
            return [201, ['ok' => true, 'persona_creada' => $created, 'prestamo' => $this->loanView($loan, [], true), 'texto' => $this->loanSentence($person, $loan, $created)]];
        }
        if ($m === 'PUT' && $id !== null) {
            $cur = $this->mustLoan($id);
            $f = $this->validateLoan($b, false);
            // Si cambia el plan o la fecha y no se indicó vencimiento, el vencimiento pasa a ser la última cuota
            $touchesPlan = array_key_exists('installments', $f) || array_key_exists('periodicity', $f) || array_key_exists('start_date', $f);
            if ($touchesPlan && !array_key_exists('due_date', $f)) {
                $per = array_key_exists('periodicity', $f) ? $f['periodicity'] : $cur['periodicity'];
                $n = array_key_exists('installments', $f) ? $f['installments'] : $cur['installments'];
                if ($per !== null && $n === null && !array_key_exists('installments', $f)) {
                    $n = Schedule::defaultInstallments((string) $per);
                    $f['installments'] = $n;
                }
                if ($per === null && $n !== null) {
                    $per = 'mensual';
                    $f['periodicity'] = $per;
                }
                if ($per !== null && $n !== null) {
                    $f['due_date'] = Schedule::lastDate((string) ($f['start_date'] ?? $cur['start_date']), (int) $n, (string) $per);
                }
            }
            $l = $this->tx(function () use ($id, $f) {
                $l = $this->repo->updateLoan($id, $f);
                if (array_key_exists('principal', $f) || array_key_exists('start_date', $f) || array_key_exists('account_id', $f)) {
                    $this->ledger->syncLoanMovement($l);
                }
                return $l;
            });
            return [200, ['ok' => true, 'prestamo' => $this->loanView($l, $this->repo->paymentsForLoan($id), true)]];
        }
        if ($m === 'DELETE' && $id !== null) {
            $this->mustLoan($id);
            $this->repo->deleteLoan($id);
            return [200, ['ok' => true]];
        }
        throw new ApiException(405, 'Método no permitido');
    }

    private function payments(string $m, ?int $id, array $b): array
    {
        if ($m === 'POST' && $id === null) {
            $loan = null;
            if (isset($b['loan_id'])) {
                $loan = $this->mustLoan((int) $b['loan_id']);
            } elseif (isset($b['person_name'])) {
                $loan = $this->singleOpenLoanFor((string) $b['person_name']);
            } else {
                throw new ApiException(422, 'Indica loan_id o person_name');
            }
            $amount = $this->money($b['amount'] ?? null, 'amount');
            $date = $this->date($b['paid_at'] ?? $b['start_date'] ?? null, 'paid_at', true);
            $accountId = $this->accountRef($b['account_id'] ?? null);
            $settle = !empty($b['saldar']) && $b['saldar'] !== 'false';
            $prev = Calculator::summarize($loan, $this->repo->paymentsForLoan((int) $loan['id']));
            [$p, $disc] = $this->tx(function () use ($loan, $amount, $date, $b, $accountId, $settle) {
                $lid = (int) $loan['id'];
                $p = $this->repo->addPayment($lid, $amount, $date, $this->str($b, 'note', 300) ?? $this->str($b, 'notes', 300), $accountId);
                $this->ledger->paymentMovement($loan, $p);
                $disc = 0;
                if ($settle) {
                    // Lo que falte a esa fecha se perdona: queda como descuento y el préstamo queda en cero
                    $disc = Calculator::summarize($loan, $this->repo->paymentsForLoan($lid), $date)['total_adeudado'];
                    if ($disc > 0) {
                        $this->repo->addPayment($lid, $disc, $date, 'Descuento al saldar', null, 'descuento');
                    }
                }
                return [$p, $disc];
            });
            $view = $this->loanView($loan, $this->repo->paymentsForLoan((int) $loan['id']), true);
            if ($disc > 0) {
                $t = $loan['person_name'] . ' pagó ' . self::cop($amount) . ' y le descontaste ' . self::cop($disc) . '. El préstamo quedó saldado.';
            } else {
                $toI = $view['calculo']['interes_pagado'] - $prev['interes_pagado'];
                $toC = $view['calculo']['capital_pagado'] - $prev['capital_pagado'];
                $t = $loan['person_name'] . ' abonó ' . self::cop($amount) . ': ' . self::cop($toI) . ' a intereses y ' . self::cop($toC) . ' a capital. Ahora debe ' . self::cop($view['calculo']['total_adeudado']) . '.';
            }
            return [201, ['ok' => true, 'abono' => $p, 'descuento' => $disc, 'prestamo' => $view, 'texto' => $t]];
        }
        if ($m === 'DELETE' && $id !== null) {
            if (!$this->repo->deletePayment($id)) {
                throw new ApiException(404, 'Abono no encontrado');
            }
            return [200, ['ok' => true]];
        }
        throw new ApiException(405, 'Método no permitido');
    }

    // ---------- Dinero propio ----------

    private function accounts(string $m, ?int $id, array $b): array
    {
        if ($m === 'GET' && $id === null) {
            return [200, ['ok' => true, 'cuentas' => $this->ledger->accounts()]];
        }
        if ($m === 'POST' && $id === null) {
            $name = $this->str($b, 'person_name', 60, true); // "name" y "nombre" se normalizan a person_name
            if ($this->repo->findAccountByName((string) $name)) {
                throw new ApiException(409, 'Ya existe una cuenta con ese nombre');
            }
            $a = $this->repo->createAccount((string) $name, $this->kind($b['kind'] ?? 'efectivo'), $this->signed($b['opening'] ?? 0, 'opening'),
                $this->optionalAmount($b['credit_limit'] ?? null, 'credit_limit'), $this->str($b, 'notes', 300), $this->str($b, 'pay_info', 160));
            return [201, ['ok' => true, 'cuenta' => $a]];
        }
        if ($id === null) {
            throw new ApiException(405, 'Método no permitido');
        }
        $acc = $this->repo->getAccount($id);
        if (!$acc) {
            throw new ApiException(404, 'Cuenta no encontrada');
        }
        if ($m === 'PUT') {
            $f = [];
            if (array_key_exists('name', $b) || array_key_exists('person_name', $b)) {
                $f['name'] = $this->str($b, array_key_exists('name', $b) ? 'name' : 'person_name', 60, true);
                $other = $this->repo->findAccountByName((string) $f['name']);
                if ($other && (int) $other['id'] !== $id) {
                    throw new ApiException(409, 'Ya existe otra cuenta con ese nombre');
                }
            }
            if (array_key_exists('kind', $b)) {
                $f['kind'] = $this->kind($b['kind']);
            }
            if (array_key_exists('opening', $b)) {
                $f['opening'] = $this->signed($b['opening'], 'opening');
            }
            if (array_key_exists('credit_limit', $b)) {
                $f['credit_limit'] = $this->optionalAmount($b['credit_limit'], 'credit_limit');
            }
            if (array_key_exists('notes', $b)) {
                $f['notes'] = $this->str($b, 'notes', 300);
            }
            if (array_key_exists('pay_info', $b)) {
                $f['pay_info'] = $this->str($b, 'pay_info', 160);
            }
            $this->repo->updateAccount($id, $f);
            foreach ($this->ledger->accounts() as $a) {
                if ((int) $a['id'] === $id) {
                    return [200, ['ok' => true, 'cuenta' => $a]];
                }
            }
        }
        if ($m === 'DELETE') {
            if ($this->repo->accountInUse($id)) {
                throw new ApiException(409, 'La cuenta tiene movimientos o préstamos; no se puede eliminar');
            }
            $this->repo->deleteAccount($id);
            return [200, ['ok' => true]];
        }
        throw new ApiException(405, 'Método no permitido');
    }

    private function movements(string $m, ?int $id, array $q, array $b): array
    {
        if ($m === 'GET' && $id === null) {
            $month = isset($q['month']) && $q['month'] === 'all' ? null : $this->month($q['month'] ?? null);
            $acc = isset($q['account_id']) && ctype_digit((string) $q['account_id']) ? (int) $q['account_id'] : null;
            return [200, ['ok' => true, 'mes' => $month, 'movimientos' => $this->repo->listMovements($month, $acc)]];
        }
        if ($m === 'POST' && $id === null) {
            $kind = (string) ($b['kind'] ?? '');
            $amount = $this->money($b['amount'] ?? null, 'amount');
            $date = $this->date($b['moved_at'] ?? $b['start_date'] ?? null, 'fecha', true);
            $note = $this->str($b, 'note', 300) ?? $this->str($b, 'notes', 300);
            if ($kind === 'transferencia') {
                $from = $this->accountRef($b['from_account_id'] ?? null);
                $to = $this->accountRef($b['to_account_id'] ?? null);
                if ($from === null || $to === null || $from === $to) {
                    throw new ApiException(422, 'Indica una cuenta de origen y otra de destino distintas');
                }
                $fee = $this->optionalAmount($b['fee'] ?? null, 'fee') ?? 0;
                $made = $this->tx(function () use ($from, $to, $amount, $fee, $date, $note) {
                    return $this->ledger->transfer($from, $to, $amount, $fee, $date, $note);
                });
                return [201, ['ok' => true, 'movimientos' => $made, 'texto' => 'Pasé ' . self::cop($amount) . ' de ' . $made[0]['account_name'] . ' a ' . $made[1]['account_name'] . ($fee > 0 ? ' con comisión de ' . self::cop($fee) : '') . '.']];
            }
            if ($kind !== 'ingreso' && $kind !== 'gasto') {
                throw new ApiException(422, 'kind debe ser ingreso, gasto o transferencia');
            }
            $acc = $this->accountRef($b['account_id'] ?? null);
            if ($acc === null) {
                throw new ApiException(422, 'Indica la cuenta (account_id)');
            }
            $mv = $this->repo->addMovement($acc, $kind === 'ingreso' ? 'in' : 'out', $kind, $amount, $this->str($b, 'category', 60), $note, $date);
            return [201, ['ok' => true, 'movimiento' => $mv, 'texto' => 'Registré ' . ($kind === 'ingreso' ? 'un ingreso' : 'un gasto') . ' de ' . self::cop($amount) . ' en ' . $mv['account_name'] . '.']];
        }
        if ($m === 'DELETE' && $id !== null) {
            $mv = $this->repo->getMovement($id);
            if (!$mv) {
                throw new ApiException(404, 'Movimiento no encontrado');
            }
            if ($mv['kind'] === 'prestamo' || $mv['kind'] === 'abono') {
                throw new ApiException(409, 'Este movimiento nace de un préstamo o abono; se elimina junto con él');
            }
            if ($mv['transfer_id'] !== null) {
                $this->repo->deleteMovementsOfTransfer((int) $mv['transfer_id']);
            } else {
                $this->repo->deleteMovement($id);
            }
            return [200, ['ok' => true]];
        }
        throw new ApiException(405, 'Método no permitido');
    }

    private function reminders(string $m, ?int $id, array $q, array $b): array
    {
        $period = date('Y-m');
        if ($m === 'GET' && $id === null) {
            $list = $this->ledger->reminders();
            $only = (string) ($q['solo'] ?? '');
            if ($only === 'atrasados' || $only === 'sin_abono') {
                $list = array_values(array_filter($list, function ($r) use ($only) {
                    return $only === 'atrasados' ? $r['atrasado'] : $r['sin_abono_mes'];
                }));
            }
            return [200, ['ok' => true, 'periodo' => $period, 'recordatorios' => $list]];
        }
        if ($m === 'POST' && $id === null) {
            $pid = (int) ($b['person_id'] ?? 0);
            $p = $this->mustPerson($pid);
            $r = $this->repo->addReminder($pid, $period);
            return [201, ['ok' => true, 'recordatorio' => $r, 'texto' => 'Marqué como recordado a ' . $p['name'] . '.']];
        }
        if ($m === 'DELETE' && $id !== null) {
            $this->mustPerson($id);
            $this->repo->deleteRemindersOf($id, $period);
            return [200, ['ok' => true]];
        }
        throw new ApiException(405, 'Método no permitido');
    }

    // ---------- Consultas ----------

    private function query(string $name): array
    {
        $name = trim($name);
        if ($name === '') {
            throw new ApiException(422, 'Falta el nombre');
        }
        $exact = $this->repo->findPersonByName($name);
        $matches = $exact ? [$exact] : $this->repo->searchPersons($name);
        if (!$matches) {
            return ['ok' => true, 'encontrados' => 0, 'texto' => 'No encontré a ' . $name . ' en tus registros.'];
        }
        if (count($matches) > 1) {
            $names = array_map(function ($p) {
                return $p['name'];
            }, $matches);
            return ['ok' => true, 'encontrados' => count($matches), 'personas' => $names, 'texto' => 'Encontré varias personas: ' . implode(', ', $names) . '. ¿Cuál de ellas?'];
        }
        $d = $this->personDetail($matches[0]);
        $t = $d['totales'];
        if ($t['total_adeudado'] <= 0) {
            $texto = $d['name'] . ' no tiene deuda pendiente.';
        } else {
            $texto = $d['name'] . ' debe ' . self::cop($t['total_adeudado']) . ' en total: capital ' . self::cop($t['capital_pendiente'])
                . ' e intereses ' . self::cop($t['interes_pendiente']) . ', en ' . $t['prestamos_abiertos'] . ' préstamo(s) abierto(s).'
                . ($t['vencidos'] ? ' Tiene ' . $t['vencidos'] . ' vencido(s).' : '')
                . ' Ha pagado ' . self::cop($t['total_pagado']) . '.';
        }
        return ['ok' => true, 'encontrados' => 1, 'persona' => $d, 'texto' => $texto];
    }

    private function summary(): array
    {
        $pay = $this->repo->paymentsByLoan();
        $tot = ['total_prestado' => 0, 'total_cobrado' => 0, 'capital_pendiente' => 0, 'interes_pendiente' => 0, 'total_por_cobrar' => 0, 'prestamos_abiertos' => 0, 'vencidos' => 0];
        $byPerson = [];
        // Serie de los últimos 6 meses (incluye el actual): prestado y cobrado
        $months = [];
        for ($i = 5; $i >= 0; $i--) {
            $months[date('Y-m', strtotime('first day of -' . $i . ' month'))] = ['prestado' => 0, 'cobrado' => 0];
        }
        foreach ($this->repo->listLoans() as $l) {
            $c = Calculator::summarize($l, $pay[(int) $l['id']] ?? []);
            $mk = substr((string) $l['start_date'], 0, 7);
            if (isset($months[$mk])) {
                $months[$mk]['prestado'] += (int) $l['principal'];
            }
            foreach ($pay[(int) $l['id']] ?? [] as $p) {
                $pk = substr((string) $p['paid_at'], 0, 7);
                if (isset($months[$pk]) && ($p['kind'] ?? 'abono') !== 'descuento') {
                    $months[$pk]['cobrado'] += (int) $p['amount'];
                }
            }
            $tot['total_prestado'] += (int) $l['principal'];
            $tot['total_cobrado'] += $c['total_pagado'];
            $tot['capital_pendiente'] += $c['capital_pendiente'];
            $tot['interes_pendiente'] += $c['interes_pendiente'];
            $tot['total_por_cobrar'] += $c['total_adeudado'];
            if ($c['estado'] !== 'pagado') {
                $tot['prestamos_abiertos']++;
            }
            if ($c['estado'] === 'vencido') {
                $tot['vencidos']++;
            }
            $byPerson[$l['person_name']] = ($byPerson[$l['person_name']] ?? 0) + $c['total_adeudado'];
        }
        arsort($byPerson);
        $top = [];
        foreach (array_slice($byPerson, 0, 5, true) as $n => $v) {
            if ($v > 0) {
                $top[] = ['persona' => $n, 'debe' => $v];
            }
        }
        $tot['mayores_deudores'] = $top;
        $tot['por_mes'] = [];
        foreach ($months as $k => $v) {
            $tot['por_mes'][] = ['mes' => $k, 'prestado' => $v['prestado'], 'cobrado' => $v['cobrado']];
        }
        $tot['personas'] = count($this->repo->listPersons());
        $rem = $this->ledger->reminders();
        $tot['sin_abono_mes'] = count(array_filter($rem, function ($r) {
            return $r['sin_abono_mes'];
        }));
        $tot['recordatorios_pendientes'] = count(array_filter($rem, function ($r) {
            return ($r['atrasado'] || $r['sin_abono_mes']) && !$r['enviado'];
        }));
        return $tot;
    }

    private function import(array $b): array
    {
        $items = $b['items'] ?? null;
        if (!is_array($items) || !$items) {
            throw new ApiException(422, 'Envía "items": [ {person_name, principal, ...} ]');
        }
        if (count($items) > 500) {
            throw new ApiException(422, 'Máximo 500 items por importación');
        }
        $prepared = [];
        $errors = [];
        foreach ($items as $i => $raw) {
            try {
                if (!is_array($raw)) {
                    throw new ApiException(422, 'Item inválido');
                }
                $raw = $this->normalize($raw);
                $loan = $this->validateLoan($raw, true);
                $payments = [];
                foreach ((array) ($raw['payments'] ?? []) as $p) {
                    $p = $this->normalize((array) $p);
                    $payments[] = [
                        'amount' => $this->money($p['amount'] ?? null, 'amount'),
                        'paid_at' => $this->date($p['paid_at'] ?? $p['start_date'] ?? null, 'paid_at', true),
                        'note' => $this->str($p, 'note', 300) ?? $this->str($p, 'notes', 300),
                    ];
                }
                if (empty($raw['person_id'])) {
                    $this->str($raw, 'person_name', 120, true);
                }
                $prepared[] = [$raw, $loan, $payments];
            } catch (ApiException $e) {
                $errors[] = ['indice' => $i, 'error' => $e->getMessage()];
            }
        }
        if ($errors) {
            return ['ok' => false, 'errores' => $errors, 'texto' => 'No se importó nada: hay ' . count($errors) . ' item(s) con errores.'];
        }
        $pdo = $this->repo->pdo();
        $pdo->exec('BEGIN IMMEDIATE');
        $r = ['personas_creadas' => 0, 'prestamos_creados' => 0, 'abonos_creados' => 0, 'omitidos_por_ref' => 0];
        try {
            foreach ($prepared as [$raw, $loan, $payments]) {
                if ($loan['ref'] !== null && $this->repo->findLoanByRef($loan['ref'])) {
                    $r['omitidos_por_ref']++;
                    continue;
                }
                [$person, $created] = $this->resolvePerson($raw);
                $r['personas_creadas'] += $created ? 1 : 0;
                $l = $this->repo->createLoan((int) $person['id'], $loan['principal'], $loan['rate'], $loan['start_date'], $loan['due_date'], $loan['notes'], $loan['ref'], $loan);
                $this->ledger->syncLoanMovement($l);
                $r['prestamos_creados']++;
                foreach ($payments as $p) {
                    $this->repo->addPayment((int) $l['id'], $p['amount'], $p['paid_at'], $p['note']);
                    $r['abonos_creados']++;
                }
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
        $r['ok'] = true;
        $r['texto'] = sprintf('Importé %d préstamo(s), %d persona(s) nueva(s), %d abono(s); omití %d ya existentes.', $r['prestamos_creados'], $r['personas_creadas'], $r['abonos_creados'], $r['omitidos_por_ref']);
        return $r;
    }

    // ---------- Vistas ----------

    private function loanView(array $loan, array $payments, bool $withPayments): array
    {
        $out = $loan;
        $out['calculo'] = Calculator::summarize($loan, $payments);
        if ($withPayments) {
            $out['abonos'] = $payments;
        }
        return $out;
    }

    private function personTotals(int $personId): array
    {
        $pay = $this->repo->paymentsByLoan();
        $t = ['capital_pendiente' => 0, 'interes_pendiente' => 0, 'total_adeudado' => 0, 'total_pagado' => 0, 'total_prestado' => 0, 'prestamos' => 0, 'prestamos_abiertos' => 0, 'vencidos' => 0];
        foreach ($this->repo->listLoans($personId) as $l) {
            $c = Calculator::summarize($l, $pay[(int) $l['id']] ?? []);
            $t['capital_pendiente'] += $c['capital_pendiente'];
            $t['interes_pendiente'] += $c['interes_pendiente'];
            $t['total_adeudado'] += $c['total_adeudado'];
            $t['total_pagado'] += $c['total_pagado'];
            $t['total_prestado'] += (int) $l['principal'];
            $t['prestamos']++;
            $t['prestamos_abiertos'] += $c['estado'] === 'pagado' ? 0 : 1;
            $t['vencidos'] += $c['estado'] === 'vencido' ? 1 : 0;
        }
        return $t;
    }

    private function personList(): array
    {
        $pay = $this->repo->paymentsByLoan();
        $acc = [];
        foreach ($this->repo->listLoans() as $l) {
            $c = Calculator::summarize($l, $pay[(int) $l['id']] ?? []);
            $pid = (int) $l['person_id'];
            if (!isset($acc[$pid])) {
                $acc[$pid] = ['total_adeudado' => 0, 'prestamos_abiertos' => 0, 'vencidos' => 0, 'prestamos' => 0];
            }
            $acc[$pid]['total_adeudado'] += $c['total_adeudado'];
            $acc[$pid]['prestamos']++;
            $acc[$pid]['prestamos_abiertos'] += $c['estado'] === 'pagado' ? 0 : 1;
            $acc[$pid]['vencidos'] += $c['estado'] === 'vencido' ? 1 : 0;
        }
        $out = [];
        foreach ($this->repo->listPersons() as $p) {
            $p['totales'] = $acc[(int) $p['id']] ?? ['total_adeudado' => 0, 'prestamos_abiertos' => 0, 'vencidos' => 0, 'prestamos' => 0];
            $out[] = $p;
        }
        return $out;
    }

    private function personDetail(array $p): array
    {
        $pay = $this->repo->paymentsByLoan();
        $p['totales'] = $this->personTotals((int) $p['id']);
        $p['prestamos'] = [];
        foreach ($this->repo->listLoans((int) $p['id']) as $l) {
            $p['prestamos'][] = $this->loanView($l, $pay[(int) $l['id']] ?? [], true);
        }
        return $p;
    }

    private function loanSentence(array $person, array $loan, bool $created): string
    {
        return ($created ? 'Creé a ' . $person['name'] . ' y registré' : 'Registré a ' . $person['name'])
            . ' un préstamo de ' . self::cop((int) $loan['principal'])
            . ((float) $loan['rate'] > 0 ? ' al ' . rtrim(rtrim(number_format((float) $loan['rate'], 2, ',', ''), '0'), ',') . '% mensual' : ' sin interés')
            . ' desde el ' . $loan['start_date']
            . (!empty($loan['installments']) ? ', en ' . $loan['installments'] . ' cuota(s) ' . $this->perWord((string) $loan['periodicity'], (int) $loan['installments']) . ' hasta el ' . $loan['due_date'] : '')
            . '. El interés se cobra por mes completo desde el primer día.';
    }

    // ---------- Helpers ----------

    private function perWord(string $per, int $n): string
    {
        $m = ['mensual' => ['mensual', 'mensuales'], 'quincenal' => ['quincenal', 'quincenales'], 'semanal' => ['semanal', 'semanales']];
        return $m[$per][$n === 1 ? 0 : 1] ?? $per;
    }

    private function resolvePerson(array $b): array
    {
        if (isset($b['person_id']) && $b['person_id'] !== '') {
            return [$this->mustPerson((int) $b['person_id']), false];
        }
        $name = $this->str($b, 'person_name', 120, true);
        return $this->repo->upsertPerson($name, $this->str($b, 'phone', 40), $this->str($b, 'person_notes', 1000));
    }

    private function singleOpenLoanFor(string $name): array
    {
        $p = $this->repo->findPersonByName($name);
        if (!$p) {
            throw new ApiException(404, 'No encontré a ' . trim($name));
        }
        $pay = $this->repo->paymentsByLoan();
        $open = [];
        foreach ($this->repo->listLoans((int) $p['id']) as $l) {
            if (Calculator::summarize($l, $pay[(int) $l['id']] ?? [])['estado'] !== 'pagado') {
                $open[] = $l;
            }
        }
        if (count($open) !== 1) {
            throw new ApiException(409, $p['name'] . ' tiene ' . count($open) . ' préstamos abiertos; indica loan_id');
        }
        return $open[0];
    }

    private function month($v): string
    {
        if ($v === null || $v === '') {
            return date('Y-m');
        }
        if (!is_string($v) || !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $v)) {
            throw new ApiException(422, 'month debe tener formato AAAA-MM');
        }
        return $v;
    }

    private function kind($v): string
    {
        $v = is_string($v) ? mb_strtolower(trim($v), 'UTF-8') : '';
        if (!in_array($v, self::ACCOUNT_KINDS, true)) {
            throw new ApiException(422, 'kind debe ser efectivo, banco, tarjeta u otro');
        }
        return $v;
    }

    /** Entero con signo (saldo inicial: una tarjeta puede empezar debiendo). */
    private function signed($v, string $field): int
    {
        if ($v === null || $v === '') {
            return 0;
        }
        if (is_string($v)) {
            $neg = strpos($v, '-') !== false;
            $v = ($neg ? '-' : '') . (string) $this->money(str_replace('-', '', $v) ?: '0', $field, true);
        }
        if (!is_numeric($v) || abs((float) $v) > 100000000000 || floor((float) $v) !== (float) $v) {
            throw new ApiException(422, $field . ' debe ser un entero en pesos');
        }
        return (int) $v;
    }

    private function optionalAmount($v, string $field): ?int
    {
        return ($v === null || $v === '' || $v === 0 || $v === '0') ? null : $this->money($v, $field);
    }

    /** id de cuenta válido o null. */
    private function accountRef($v): ?int
    {
        if ($v === null || $v === '' || $v === 0 || $v === '0') {
            return null;
        }
        if (!is_scalar($v) || !ctype_digit((string) $v) || !$this->repo->getAccount((int) $v)) {
            throw new ApiException(422, 'La cuenta indicada no existe');
        }
        return (int) $v;
    }

    /** $defaultPlan: al crear (no al importar) un préstamo sin cuotas indicadas queda en 2 meses mensual. */
    public const DEFAULT_RATE = 10.0;

    /** Ajustes del espacio con sus valores por defecto. */
    private function prefs(): array
    {
        $s = $this->repo->settings();
        $per = $s['default_periodicity'] ?? 'mensual';
        if ($per !== '0' && !in_array($per, Schedule::PERIODICITIES, true)) {
            $per = 'mensual';
        }
        $n = (int) ($s['default_installments'] ?? 0);
        if ($n < 1 || $n > Schedule::MAX_INSTALLMENTS) {
            $n = $per === '0' ? 2 : Schedule::defaultInstallments($per);
        }
        $acc = isset($s['default_account_id']) && ctype_digit((string) $s['default_account_id']) ? (int) $s['default_account_id'] : null;
        $lp = $s['last_periodicity'] ?? null;
        $lp = ($lp === '0' || in_array($lp, Schedule::PERIODICITIES, true)) ? $lp : null;
        $ln = isset($s['last_installments']) && ctype_digit((string) $s['last_installments']) ? (int) $s['last_installments'] : null;
        $la = $s['last_account_id'] ?? null;
        return [
            'default_rate' => isset($s['default_rate']) && is_numeric($s['default_rate']) ? (float) $s['default_rate'] : self::DEFAULT_RATE,
            'default_periodicity' => $per,
            'default_installments' => $n,
            'default_account_id' => $acc,
            // null = nunca se ha creado un préstamo desde aquí; '' en cuenta = "No registrada"
            'last_periodicity' => $lp,
            'last_installments' => $ln,
            'last_account_id' => $la === null ? null : (ctype_digit((string) $la) ? (int) $la : ''),
        ];
    }

    private function settingsRoute(string $m, array $b): array
    {
        if ($m === 'GET') {
            return [200, ['ok' => true, 'ajustes' => $this->prefs()]];
        }
        if ($m !== 'PUT') {
            throw new ApiException(405, 'Método no permitido');
        }
        if (array_key_exists('default_rate', $b)) {
            $this->repo->setSetting('default_rate', (string) $this->rate($b['default_rate']));
        }
        if (array_key_exists('default_periodicity', $b)) {
            $per = is_string($b['default_periodicity']) ? mb_strtolower(trim($b['default_periodicity']), 'UTF-8') : (string) $b['default_periodicity'];
            if ($per !== '0' && !in_array($per, Schedule::PERIODICITIES, true)) {
                throw new ApiException(422, 'default_periodicity debe ser semanal, quincenal, mensual o 0 (sin cuotas)');
            }
            $this->repo->setSetting('default_periodicity', $per);
            $this->repo->setSetting('last_periodicity', $per);
        }
        if (array_key_exists('default_installments', $b)) {
            $n = $b['default_installments'];
            if (!is_numeric($n) || (int) $n != $n || (int) $n < 1 || (int) $n > Schedule::MAX_INSTALLMENTS) {
                throw new ApiException(422, 'default_installments debe ser un entero entre 1 y ' . Schedule::MAX_INSTALLMENTS);
            }
            $this->repo->setSetting('default_installments', (string) (int) $n);
            $this->repo->setSetting('last_installments', (string) (int) $n);
        }
        if (array_key_exists('default_account_id', $b)) {
            $acc = $this->accountRef($b['default_account_id']);
            $this->repo->setSetting('default_account_id', $acc === null ? '' : (string) $acc);
            $this->repo->setSetting('last_account_id', $acc === null ? '' : (string) $acc);
        }
        return [200, ['ok' => true, 'ajustes' => $this->prefs(), 'texto' => 'Valores por defecto guardados.']];
    }

    /** Prestado y cobrado por día, semana o mes en los últimos 1, 3 o 6 meses, y el periodo anterior igual de largo. */
    private function stats(array $q): array
    {
        $gran = in_array($q['gran'] ?? '', ['dia', 'semana', 'mes'], true) ? $q['gran'] : 'mes';
        $meses = in_array((int) ($q['meses'] ?? 6), [1, 3, 6], true) ? (int) $q['meses'] : 6;
        $to = date('Y-m-d');
        if ($gran === 'mes') {
            $from = date('Y-m-01', strtotime('first day of -' . ($meses - 1) . ' month'));
        } else {
            $from = date('Y-m-d', strtotime('-' . $meses . ' month +1 day'));
            if ($gran === 'semana') {
                $from = date('Y-m-d', strtotime('monday this week', strtotime($from)));
            }
        }
        $len = (int) round((strtotime($to) - strtotime($from)) / 86400) + 1;
        $prevTo = date('Y-m-d', strtotime($from . ' -1 day'));
        $prevFrom = date('Y-m-d', strtotime($prevTo . ' -' . ($len - 1) . ' day'));
        $key = function (string $d) use ($gran): string {
            if ($gran === 'dia') {
                return $d;
            }
            if ($gran === 'semana') {
                return date('Y-m-d', strtotime('monday this week', strtotime($d)));
            }
            return substr($d, 0, 7);
        };
        $serie = [];
        for ($t = strtotime($from); $t <= strtotime($to); $t = strtotime('+1 day', $t)) {
            $serie[$key(date('Y-m-d', $t))] = ['prestado' => 0, 'cobrado' => 0];
        }
        $tot = ['prestado' => 0, 'cobrado' => 0];
        $prev = ['prestado' => 0, 'cobrado' => 0];
        $add = function (string $d, string $field, int $v) use (&$serie, &$tot, &$prev, $key, $from, $to, $prevFrom, $prevTo) {
            if ($d >= $from && $d <= $to) {
                $serie[$key($d)][$field] += $v;
                $tot[$field] += $v;
            } elseif ($d >= $prevFrom && $d <= $prevTo) {
                $prev[$field] += $v;
            }
        };
        $pay = $this->repo->paymentsByLoan();
        foreach ($this->repo->listLoans() as $l) {
            $add(substr((string) $l['start_date'], 0, 10), 'prestado', (int) $l['principal']);
            foreach ($pay[(int) $l['id']] ?? [] as $p) {
                if (($p['kind'] ?? 'abono') === 'descuento') {
                    continue;
                }
                $add(substr((string) $p['paid_at'], 0, 10), 'cobrado', (int) $p['amount']);
            }
        }
        $out = [];
        foreach ($serie as $k => $v) {
            $out[] = ['k' => $k, 'prestado' => $v['prestado'], 'cobrado' => $v['cobrado']];
        }
        return ['ok' => true, 'gran' => $gran, 'meses' => $meses, 'desde' => $from, 'hasta' => $to, 'serie' => $out, 'total' => $tot, 'previo' => $prev];
    }

    private function validateLoan(array $b, bool $full, bool $defaultPlan = false): array
    {
        $o = [];
        if ($full || array_key_exists('principal', $b)) {
            $o['principal'] = $this->money($b['principal'] ?? null, 'principal');
        }
        if ($full || array_key_exists('rate', $b)) {
            // Préstamo nuevo sin interés indicado: el interés por defecto del espacio (10% si no se configuró)
            $o['rate'] = ($full && $defaultPlan && !array_key_exists('rate', $b)) ? $this->prefs()['default_rate'] : $this->rate($b['rate'] ?? 0);
        }
        if (!$full && array_key_exists('start_date', $b) && ($b['start_date'] === null || $b['start_date'] === '')) {
            throw new ApiException(422, 'start_date no puede quedar vacía');
        }
        if ($full || array_key_exists('start_date', $b)) {
            $o['start_date'] = $this->date($b['start_date'] ?? null, 'start_date', true);
        }
        if ($full || array_key_exists('due_date', $b)) {
            $o['due_date'] = $this->date($b['due_date'] ?? null, 'due_date', false);
        }
        if ($full || array_key_exists('notes', $b)) {
            $o['notes'] = $this->str($b, 'notes', 1000);
        }
        if ($full) {
            $o['ref'] = $this->str($b, 'ref', 100);
        }

        // Cuotas: installments 0/vacío = sin plan; periodicity semanal|quincenal|mensual
        $hasN = array_key_exists('installments', $b);
        $hasP = array_key_exists('periodicity', $b) && $b['periodicity'] !== null && $b['periodicity'] !== '';
        if ($hasP) {
            $per = is_string($b['periodicity']) ? mb_strtolower(trim($b['periodicity']), 'UTF-8') : '';
            if (!in_array($per, Schedule::PERIODICITIES, true)) {
                throw new ApiException(422, 'periodicity debe ser semanal, quincenal o mensual');
            }
            $o['periodicity'] = $per;
        }
        if ($hasN) {
            $n = $b['installments'];
            if ($n === null || $n === '' || $n === 0 || $n === '0') {
                $o['installments'] = null;
                $o['periodicity'] = null; // sin plan
            } else {
                if (!is_numeric($n) || (int) $n != $n || (int) $n < 1 || (int) $n > Schedule::MAX_INSTALLMENTS) {
                    throw new ApiException(422, 'installments debe ser un entero entre 1 y ' . Schedule::MAX_INSTALLMENTS);
                }
                $o['installments'] = (int) $n;
                $o['periodicity'] = $o['periodicity'] ?? 'mensual';
            }
        } elseif ($hasP) {
            $o['installments'] = Schedule::defaultInstallments($o['periodicity']);
        } elseif ($full && $defaultPlan) {
            $pf = $this->prefs();
            if ($pf['default_periodicity'] !== '0') {
                $o['installments'] = $pf['default_installments'];
                $o['periodicity'] = $pf['default_periodicity'];
            }
        }
        if (array_key_exists('account_id', $b)) {
            $o['account_id'] = $this->accountRef($b['account_id']);
        }
        if ($full && !empty($o['installments']) && empty($o['due_date'])) {
            $o['due_date'] = Schedule::lastDate($o['start_date'], $o['installments'], $o['periodicity']);
        }
        return $o;
    }

    /** Pasa claves en español y en mayúsculas a su forma canónica. */
    private function normalize(array $b): array
    {
        $out = [];
        foreach ($b as $k => $v) {
            $key = is_string($k) ? mb_strtolower($k, 'UTF-8') : $k;
            $out[self::ALIASES[$key] ?? $key] = $v;
        }
        return $out;
    }

    private function only(string $m, array $allowed): void
    {
        if (!in_array($m, $allowed, true)) {
            throw new ApiException(405, 'Método no permitido');
        }
    }

    private function mustPerson(int $id): array
    {
        $p = $this->repo->getPerson($id);
        if (!$p) {
            throw new ApiException(404, 'Persona no encontrada');
        }
        return $p;
    }

    private function mustLoan(int $id): array
    {
        $l = $this->repo->getLoan($id);
        if (!$l) {
            throw new ApiException(404, 'Préstamo no encontrado');
        }
        return $l;
    }

    private function str(array $b, string $key, int $max, bool $required = false): ?string
    {
        $v = $b[$key] ?? null;
        if ($v === null || (is_string($v) && trim($v) === '')) {
            if ($required) {
                throw new ApiException(422, 'Falta ' . $key);
            }
            return null;
        }
        if (!is_scalar($v)) {
            throw new ApiException(422, $key . ' inválido');
        }
        $v = trim((string) $v);
        if (mb_strlen($v, 'UTF-8') > $max) {
            throw new ApiException(422, $key . ' demasiado largo (máx ' . $max . ')');
        }
        return $v;
    }

    private function money($v, string $field, bool $allowZero = false): int
    {
        if (is_string($v)) {
            $s = preg_replace('/[\s$]|COP/i', '', $v);
            if (preg_match('/^\d{1,3}(\.\d{3})+(,\d+)?$/', $s)) {
                $s = str_replace(',', '.', str_replace('.', '', $s));
            } elseif (preg_match('/^\d{1,3}(,\d{3})+(\.\d+)?$/', $s)) {
                $s = str_replace(',', '', $s);
            } else {
                $s = str_replace(',', '.', $s);
            }
            $v = $s;
        }
        if (!is_numeric($v) || (float) $v < ($allowZero ? 0 : 1) || (float) $v > 100000000000 || (is_string($v) && floor((float) $v) !== (float) $v)) {
            throw new ApiException(422, $field . ' debe ser un monto entero positivo en pesos');
        }
        return (int) round((float) $v);
    }

    private function rate($v): float
    {
        if (is_string($v)) {
            $v = str_replace([',', '%', ' '], ['.', '', ''], $v);
        }
        if ($v === null || $v === '') {
            return 0.0;
        }
        if (!is_numeric($v) || (float) $v < 0 || (float) $v > 100) {
            throw new ApiException(422, 'rate debe estar entre 0 y 100 (% mensual)');
        }
        return round((float) $v, 4);
    }

    private function date($v, string $field, bool $required): ?string
    {
        if ($v === null || $v === '') {
            return $required ? date('Y-m-d') : null;
        }
        $v = trim((string) $v);
        if (strcasecmp($v, 'hoy') === 0) {
            return date('Y-m-d');
        }
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new ApiException(422, $field . ' debe tener formato AAAA-MM-DD');
        }
        return $v;
    }

    public static function cop(int $n): string
    {
        return '$' . number_format($n, 0, ',', '.');
    }
}
