<?php
declare(strict_types=1);

// Ejecutar:  php tests/run.php   (sin PHPUnit; SQLite en memoria)
require __DIR__ . '/../src/bootstrap.php';
date_default_timezone_set('America/Bogota');

$pass = 0;
$fail = 0;
function check(string $name, $actual, $expected): void
{
    global $pass, $fail;
    if ($actual === $expected) {
        $pass++;
        echo "  ok   $name\n";
    } else {
        $fail++;
        echo "  FAIL $name\n       esperado: " . json_encode($expected, JSON_UNESCAPED_UNICODE) . "\n       obtenido: " . json_encode($actual, JSON_UNESCAPED_UNICODE) . "\n";
    }
}
function newApi(): array
{
    $repo = new Repo(Db::connect(':memory:'));
    return [new Api($repo), $repo];
}
function call(Api $api, string $m, string $r, array $q = [], array $b = []): array
{
    try {
        return $api->handle($m, $r, $q, $b);
    } catch (ApiException $e) {
        return [$e->status, ['error' => $e->getMessage()]];
    }
}

echo "Calculator: interés mensual por periodos completos\n";
$loan = ['principal' => 1000000, 'rate' => 10, 'start_date' => '2026-01-01', 'due_date' => null];
check('el día de inicio ya se debe el mes completo', Calculator::summarize($loan, [], '2026-01-01')['interes_pendiente'], 100000);
check('a mitad de mes sigue siendo el mes completo', Calculator::summarize($loan, [], '2026-01-15')['interes_pendiente'], 100000);
check('el día que se cumple el mes aún no hay otro mes', Calculator::summarize($loan, [], '2026-02-01')['interes_pendiente'], 100000);
check('al día siguiente se cobra otro mes sobre capital + interés', Calculator::summarize($loan, [], '2026-02-02')['interes_pendiente'], 210000);
check('préstamo futuro no genera interés', Calculator::summarize($loan, [], '2025-12-20')['interes_pendiente'], 0);

$diego = ['principal' => 2000000, 'rate' => 10, 'start_date' => '2026-01-01', 'due_date' => null];
$c = Calculator::summarize($diego, [['amount' => 700000, 'paid_at' => '2026-01-15']], '2026-01-20');
check('Diego: 700 → 200 a interés y 500 a capital', [$c['interes_pagado'], $c['capital_pagado'], $c['capital_pendiente']], [200000, 500000, 1500000]);
check('Diego: ese mes ya no debe más interés', $c['interes_pendiente'], 0);
$c = Calculator::summarize($diego, [['amount' => 700000, 'paid_at' => '2026-01-15']], '2026-02-05');
check('Diego: el mes siguiente paga solo 150.000 de interés', $c['interes_pendiente'], 150000);
$c = Calculator::summarize($diego, [], '2026-02-05');
check('Diego: si no abona, el siguiente mes son 220.000 (acumula 420.000)', $c['interes_pendiente'], 420000);
$c = Calculator::summarize($diego, [['amount' => 200000, 'paid_at' => '2026-01-05'], ['amount' => 300000, 'paid_at' => '2026-01-10']], '2026-01-20');
check('pagado el interés del mes, el abono va directo a capital', [$c['interes_pendiente'], $c['capital_pendiente']], [0, 1700000]);
$c = Calculator::summarize($diego, [['amount' => 700000, 'paid_at' => '2026-02-01']], '2026-02-02');
check('abono el día que vence el mes se aplica antes del nuevo cobro', [$c['capital_pendiente'], $c['interes_pendiente']], [1500000, 150000]);
$c = Calculator::summarize($loan, [['amount' => 2000000, 'paid_at' => '2026-01-31']], '2026-01-31');
check('sobrepago queda como exceso', [$c['exceso_pagado'], $c['estado']], [900000, 'pagado']);
$c = Calculator::summarize(['principal' => 500000, 'rate' => 0, 'start_date' => '2026-01-01', 'due_date' => '2026-02-01'], [], '2026-03-01');
check('sin interés y vencido', [$c['interes_pendiente'], $c['estado']], [0, 'vencido']);
$c = Calculator::summarize($loan, [['amount' => 50000, 'paid_at' => '2026-06-01']], '2026-01-31');
check('abono futuro se ignora', $c['total_pagado'], 0);
$c = Calculator::summarize($loan, [], '2026-01-10');
check('próximo cobro e interés estimado del mes siguiente', [$c['proximo_cobro'], $c['interes_mes']], ['2026-02-01', 110000]);
check('fin de mes se ajusta (31 ene + 1 mes)', Calculator::addMonths('2026-01-31', 1), '2026-02-28');
check('y vuelve al día 31 después', Calculator::addMonths('2026-01-31', 2), '2026-03-31');

echo "Schedule: cuotas\n";
$pl = ['principal' => 2000000, 'rate' => 10, 'start_date' => '2026-01-04', 'due_date' => '2026-03-04', 'installments' => 2, 'periodicity' => 'mensual'];
$c = Calculator::summarize($pl, [], '2026-01-20');
check('2 cuotas mensuales: montos 1.2M y 1.1M', [$c['cuotas'][0]['monto'], $c['cuotas'][1]['monto']], [1200000, 1100000]);
check('fechas de las cuotas', [$c['cuotas'][0]['fecha'], $c['cuotas'][1]['fecha']], ['2026-02-04', '2026-03-04']);
check('antes de vencer: activo y sin atraso', [$c['estado'], $c['cuota_vencida']], ['activo', false]);
$c = Calculator::summarize($pl, [], '2026-02-10');
check('cuota 1 sin pagar vencida: estado vencido y 6 días', [$c['estado'], $c['dias_atraso']], ['vencido', 6]);
$c = Calculator::summarize($pl, [['amount' => 1200000, 'paid_at' => '2026-02-04']], '2026-02-10');
check('pagar la cuota 1 deja 1 pagada y ya no hay atraso', [$c['cuotas_pagadas'], $c['cuota_vencida'], $c['proxima_cuota']['n']], [1, false, 2]);
check('periodicidad: semanal 8, quincenal 4, mensual 2 por defecto', [Schedule::defaultInstallments('semanal'), Schedule::defaultInstallments('quincenal'), Schedule::defaultInstallments('mensual')], [8, 4, 2]);
check('quincenal cada 15 días', Schedule::dates('2026-01-01', 2, 'quincenal'), ['2026-01-16', '2026-01-31']);
check('semanal cada 7 días', Schedule::dates('2026-01-01', 2, 'semanal'), ['2026-01-08', '2026-01-15']);
$c = Calculator::summarize(['principal' => 100, 'rate' => 0, 'start_date' => '2026-01-01', 'due_date' => null, 'installments' => 3, 'periodicity' => 'mensual'], [], '2026-01-02');
check('el residuo del capital va en la última cuota', array_column($c['cuotas'], 'capital'), [33, 33, 34]);

echo "Repo\n";
check('nameKey sin tildes/mayúsculas', Repo::nameKey('  José  PÉREZ '), 'jose perez');

echo "Api: personas y préstamos\n";
[$api, $repo] = newApi();
[$s, $r] = call($api, 'POST', 'loans', [], ['persona' => 'José Pérez', 'monto' => '1.000.000', 'interes' => '10', 'fecha' => '2026-01-01', 'telefono' => '3001112233']);
check('crea préstamo y persona nueva (201)', [$s, $r['persona_creada']], [201, true]);
check('monto con puntos se interpreta', $r['prestamo']['principal'], 1000000);
[$s, $r] = call($api, 'POST', 'loans', [], ['persona' => 'jose perez', 'monto' => 200000, 'interes' => 5, 'fecha' => '2026-02-01']);
check('misma persona (otra escritura) se reutiliza', [$s, $r['persona_creada']], [201, false]);
check('solo existe una persona', count($repo->listPersons()), 1);
check('teléfono se conserva al reutilizar', $repo->listPersons()[0]['phone'], '3001112233');
[$s, $r] = call($api, 'GET', 'query', ['name' => 'jose']);
check('consulta parcial encuentra a la persona', [$s, $r['encontrados']], [200, 1]);
check('texto de consulta menciona deuda', strpos($r['texto'], 'José Pérez debe $') === 0, true);
[$s, $r] = call($api, 'GET', 'query', ['name' => 'nadie']);
check('consulta sin resultados', $r['encontrados'], 0);

echo "Api: validación\n";
check('monto inválido → 422', call($api, 'POST', 'loans', [], ['persona' => 'A', 'monto' => 'abc'])[0], 422);
check('monto negativo → 422', call($api, 'POST', 'loans', [], ['persona' => 'A', 'monto' => -5])[0], 422);
check('fecha inválida → 422', call($api, 'POST', 'loans', [], ['persona' => 'A', 'monto' => 1000, 'fecha' => '2026-13-45'])[0], 422);
check('tasa > 100 → 422', call($api, 'POST', 'loans', [], ['persona' => 'A', 'monto' => 1000, 'interes' => 500])[0], 422);
check('sin nombre → 422', call($api, 'POST', 'loans', [], ['monto' => 1000])[0], 422);
check('persona no se creó tras errores', count($repo->listPersons()), 1);
check('ruta desconocida → 404', call($api, 'GET', 'nada')[0], 404);
check('método no permitido → 405', call($api, 'DELETE', 'summary')[0], 405);

check('segmentos sobrantes → 404 (no borra)', call($api, 'DELETE', 'loans/1/loquesea')[0], 404);
check('id no numérico → 404', call($api, 'GET', 'persons/abc')[0], 404);
check('nombre solo símbolos → 422', call($api, 'POST', 'persons', [], ['persona' => '!!!'])[0], 422);
check('PUT con start_date vacía → 422', call($api, 'PUT', 'loans/1', [], ['start_date' => ''])[0], 422);
check('monto con decimales en texto → 422', call($api, 'POST', 'loans', [], ['persona' => 'A', 'monto' => '12,5'])[0], 422);
check('el préstamo 1 sigue existiendo', $repo->getLoan(1) !== null, true);

echo "Api: abonos\n";
[$s, $r] = call($api, 'POST', 'payments', [], ['persona' => 'x', 'abono' => 1000]);
check('abono a persona inexistente → 404', $s, 404);
[$s, $r] = call($api, 'POST', 'payments', [], ['person_name' => 'José Pérez', 'abono' => 1000]);
check('abono con 2 préstamos abiertos → 409', $s, 409);
$loanId = (int) $repo->listLoans()[0]['id'];
[$s, $r] = call($api, 'POST', 'payments', [], ['loan_id' => $loanId, 'amount' => '50.000', 'paid_at' => '2026-03-01']);
check('abono registrado', [$s, $r['abono']['amount']], [201, 50000]);
[$s, $r] = call($api, 'DELETE', 'persons/' . $repo->listPersons()[0]['id']);
check('no se borra persona con préstamos → 409', $s, 409);

echo "Api: resumen e importación\n";
[$s, $r] = call($api, 'GET', 'summary');
check('resumen cuenta préstamos', [$s, $r['resumen']['prestamos_abiertos']], [200, 2]);
check('serie mensual: 6 meses', count($r['resumen']['por_mes']), 6);
call($api, 'POST', 'loans', [], ['persona' => 'Hoy Test', 'monto' => 70000, 'fecha' => 'hoy']);
[$s, $r] = call($api, 'GET', 'summary');
check('serie mensual: un préstamo de hoy cae en el último mes', end($r['resumen']['por_mes'])['prestado'], 70000);
$items = [
    ['person_name' => 'Ana', 'principal' => 300000, 'rate' => 8, 'start_date' => '2025-11-01', 'ref' => 'wa-001',
     'payments' => [['amount' => 50000, 'paid_at' => '2025-12-01']]],
    ['person_name' => 'Luis', 'principal' => 150000, 'start_date' => '2025-12-10', 'ref' => 'wa-002'],
];
[$s, $r] = call($api, 'POST', 'import', [], ['items' => $items]);
check('importa 2 préstamos, 2 personas, 1 abono', [$r['prestamos_creados'], $r['personas_creadas'], $r['abonos_creados']], [2, 2, 1]);
[$s, $r] = call($api, 'POST', 'import', [], ['items' => $items]);
check('reimportar es idempotente', [$r['prestamos_creados'], $r['omitidos_por_ref']], [0, 2]);
$before = count($repo->listLoans());
[$s, $r] = call($api, 'POST', 'import', [], ['items' => [['person_name' => 'Zoe', 'principal' => 1000, 'ref' => 'ok'], ['person_name' => 'Mal', 'principal' => 'x']]]);
check('importación con error es atómica', [$r['ok'], count($repo->listLoans()), $repo->findPersonByName('Zoe')], [false, $before, null]);

echo "Api: cuotas por defecto\n";
[$api, $repo] = newApi();
[$s, $r] = call($api, 'POST', 'loans', [], ['persona' => 'Diego', 'monto' => 2000000, 'interes' => 10, 'fecha' => '2026-12-04']);
check('por defecto: 2 cuotas mensuales y vence a los 2 meses', [$r['prestamo']['installments'], $r['prestamo']['periodicity'], $r['prestamo']['due_date']], [2, 'mensual', '2027-02-04']);
check('el texto explica cuotas e interés por mes completo', strpos($r['texto'], '2 cuota(s) mensuales') !== false && strpos($r['texto'], 'mes completo') !== false, true);
[$s, $r] = call($api, 'POST', 'loans', [], ['persona' => 'Diego', 'monto' => 1000000, 'periodicidad' => 'semanal', 'fecha' => '2026-12-04']);
check('semanal sin número: 8 cuotas', [$r['prestamo']['installments'], $r['prestamo']['due_date']], [8, '2027-01-29']);
[$s, $r] = call($api, 'POST', 'loans', [], ['persona' => 'Diego', 'monto' => 1000000, 'cuotas' => 5, 'periodicidad' => 'quincenal', 'fecha' => '2026-12-04']);
check('5 cuotas quincenales', [$r['prestamo']['installments'], count($r['prestamo']['calculo']['cuotas'])], [5, 5]);
[$s, $r] = call($api, 'POST', 'loans', [], ['persona' => 'Diego', 'monto' => 1000000, 'cuotas' => 0, 'fecha' => '2026-12-04']);
check('cuotas 0 = sin plan', [$r['prestamo']['installments'], $r['prestamo']['due_date']], [null, null]);
check('periodicidad inválida → 422', call($api, 'POST', 'loans', [], ['persona' => 'D', 'monto' => 1000, 'periodicidad' => 'diaria'])[0], 422);
check('demasiadas cuotas → 422', call($api, 'POST', 'loans', [], ['persona' => 'D', 'monto' => 1000, 'cuotas' => 500])[0], 422);
$id1 = (int) $repo->listLoans()[count($repo->listLoans()) - 1]['id'];
[$s, $r] = call($api, 'PUT', 'loans/' . $id1, [], ['cuotas' => 3, 'periodicidad' => 'mensual']);
check('editar el plan recalcula el vencimiento', [$r['prestamo']['installments'], $r['prestamo']['due_date']], [3, '2027-03-04']);
[$s, $r] = call($api, 'POST', 'import', [], ['items' => [['person_name' => 'Vieja', 'principal' => 1000, 'ref' => 'old-1']]]);
check('importar no impone plan a préstamos viejos', $repo->findLoanByRef('old-1')['installments'], null);

echo "Api: abono repartido\n";
[$api, $repo] = newApi();
call($api, 'POST', 'loans', [], ['persona' => 'Diego', 'monto' => 2000000, 'interes' => 10, 'fecha' => date('Y-m-d')]);
[$s, $r] = call($api, 'POST', 'payments', [], ['person_name' => 'Diego', 'abono' => 700000, 'paid_at' => 'hoy']);
check('el abono dice cuánto fue a interés y a capital', strpos($r['texto'], '$200.000 a intereses y $500.000 a capital') !== false, true);

echo "Api: cuentas, avances y control personal\n";
[$api, $repo] = newApi();
[$s, $r] = call($api, 'GET', 'accounts');
check('existe la cuenta Efectivo por defecto', [$s, $r['cuentas'][0]['name']], [200, 'Efectivo']);
$cash = (int) $r['cuentas'][0]['id'];
[$s, $r] = call($api, 'POST', 'accounts', [], ['name' => 'TC Visa', 'kind' => 'tarjeta', 'credit_limit' => '5.000.000']);
$tc = (int) $r['cuenta']['id'];
check('crea tarjeta con cupo', [$s, $r['cuenta']['credit_limit']], [201, 5000000]);
check('cuenta duplicada → 409', call($api, 'POST', 'accounts', [], ['name' => 'tc visa'])[0], 409);
check('tipo de cuenta inválido → 422', call($api, 'POST', 'accounts', [], ['name' => 'X', 'kind' => 'oro'])[0], 422);
[$s, $r] = call($api, 'POST', 'movements', [], ['kind' => 'transferencia', 'from_account_id' => $tc, 'to_account_id' => $cash, 'amount' => 2000000, 'fee' => 50000, 'moved_at' => date('Y-m-d')]);
check('avance de TC a efectivo con comisión', [$s, count($r['movimientos'])], [201, 3]);
$by = [];
foreach (call($api, 'GET', 'accounts')[1]['cuentas'] as $a) {
    $by[$a['name']] = $a;
}
check('efectivo +2M y la tarjeta debe 2.05M', [$by['Efectivo']['saldo'], $by['TC Visa']['saldo'], $by['TC Visa']['deuda'], $by['TC Visa']['cupo_disponible']], [2000000, -2050000, 2050000, 2950000]);
check('transferir a la misma cuenta → 422', call($api, 'POST', 'movements', [], ['kind' => 'transferencia', 'from_account_id' => $cash, 'to_account_id' => $cash, 'amount' => 10])[0], 422);

[$s, $r] = call($api, 'POST', 'loans', [], ['persona' => 'Diego', 'monto' => 1500000, 'interes' => 10, 'fecha' => date('Y-m-d'), 'cuenta' => $cash]);
$loanId = (int) $r['prestamo']['id'];
check('el préstamo con fuente descuenta de la cuenta', call($api, 'GET', 'accounts')[1]['cuentas'][0]['saldo'], 500000);
check('fuente inexistente → 422', call($api, 'POST', 'loans', [], ['persona' => 'Z', 'monto' => 1000, 'cuenta' => 999])[0], 422);
call($api, 'POST', 'payments', [], ['loan_id' => $loanId, 'abono' => 300000, 'paid_at' => 'hoy', 'cuenta' => $cash]);
check('el abono con cuenta entra al efectivo', call($api, 'GET', 'accounts')[1]['cuentas'][0]['saldo'], 800000);
call($api, 'POST', 'movements', [], ['kind' => 'gasto', 'account_id' => $cash, 'amount' => 800000, 'category' => 'Préstamos anteriores', 'note' => 'Préstamos viejos sin registrar']);
call($api, 'POST', 'movements', [], ['kind' => 'ingreso', 'account_id' => $cash, 'amount' => 100000, 'category' => 'Sueldo']);
[$s, $r] = call($api, 'GET', 'finance');
$y = $r['yo'];
check('resumen: gastos por categoría incluye Préstamos anteriores', [$y['gastos_por_categoria'][0]['categoria'], $y['gastos_por_categoria'][0]['total']], ['Préstamos anteriores', 800000]);
check('resumen del mes', [$y['mes_resumen']['ingresos'], $y['mes_resumen']['gastos'] >= 850000, $y['mes_resumen']['prestado'], $y['mes_resumen']['cobrado']], [100000, true, 1500000, 300000]);
check('patrimonio = efectivo − deuda TC + por cobrar', $y['patrimonio'], $y['disponible'] - $y['deuda_tarjetas'] + $y['por_cobrar']);
$mov = call($api, 'GET', 'movements', ['month' => 'all'])[1]['movimientos'];
$mvLoan = null;
foreach ($mov as $m) {
    if ($m['kind'] === 'prestamo') {
        $mvLoan = $m;
    }
}
check('no se borra a mano el movimiento de un préstamo → 409', call($api, 'DELETE', 'movements/' . $mvLoan['id'])[0], 409);
check('no se borra una cuenta con movimientos → 409', call($api, 'DELETE', 'accounts/' . $cash)[0], 409);
call($api, 'DELETE', 'loans/' . $loanId);
check('borrar el préstamo revierte sus movimientos', call($api, 'GET', 'accounts')[1]['cuentas'][0]['saldo'], 2000000 - 800000 + 100000);
$tr = null;
foreach (call($api, 'GET', 'movements', ['month' => 'all'])[1]['movimientos'] as $m) {
    if ($m['kind'] === 'transferencia') {
        $tr = $m;
    }
}
call($api, 'DELETE', 'movements/' . $tr['id']);
check('borrar una transferencia quita ambas patas y la comisión', call($api, 'GET', 'accounts')[1]['cuentas'][1]['saldo'], 0);

echo "Recordatorios y atrasados\n";
[$api, $repo] = newApi();
$led = new Ledger($repo);
call($api, 'POST', 'loans', [], ['persona' => 'Ana López', 'monto' => 1000000, 'interes' => 10, 'fecha' => '2026-01-01', 'telefono' => '3001112233']);
call($api, 'POST', 'loans', [], ['persona' => 'Ana López', 'monto' => 500000, 'interes' => 0, 'fecha' => '2026-02-01']);
call($api, 'POST', 'loans', [], ['persona' => 'Beto Ruiz', 'monto' => 400000, 'interes' => 5, 'fecha' => '2026-03-01']);
$betoLoan = (int) $repo->listLoans(1 + (int) $repo->findPersonByName('Beto Ruiz')['id'] - 1)[0]['id'];
call($api, 'POST', 'payments', [], ['loan_id' => $betoLoan, 'abono' => 20000, 'paid_at' => '2026-03-08']);
$rem = $led->reminders('2026-03-10');
$names = array_column($rem, 'name');
check('hay una fila por persona aunque tenga varios préstamos', $names, ['Ana López', 'Beto Ruiz']);
check('Ana: 2 préstamos, atrasada y sin abono en el mes', [count($rem[0]['prestamos']), $rem[0]['atrasado'], $rem[0]['sin_abono_mes']], [2, true, true]);
check('Beto abonó en marzo: no es "sin abono"', $rem[1]['sin_abono_mes'], false);
check('el mensaje lista los dos préstamos y el total', substr_count($rem[0]['mensaje'], '• Préstamo del ') === 2 && strpos($rem[0]['mensaje'], '#') === false && strpos($rem[0]['mensaje'], 'Total:') !== false, true);
check('el mensaje saluda por el primer nombre', strpos($rem[0]['mensaje'], 'Hola Ana,') === 0, true);
check('todavía sin check de enviado', $rem[0]['enviado'], null);
$pid = (int) $rem[0]['person_id'];
[$s, $r] = call($api, 'POST', 'reminders', [], ['person_id' => $pid]);
check('marcar como recordado (201)', $s, 201);
[$s, $r] = call($api, 'GET', 'reminders');
$ana = null;
foreach ($r['recordatorios'] as $x) {
    if ($x['person_id'] === $pid) {
        $ana = $x;
    }
}
check('queda el check de enviado este mes', $ana !== null && $ana['enviado'] !== null, true);
call($api, 'DELETE', 'reminders/' . $pid);
[$s, $r] = call($api, 'GET', 'reminders', ['solo' => 'sin_abono']);
check('desmarcar quita el check', $r['recordatorios'][0]['enviado'], null);
check('recordar a persona inexistente → 404', call($api, 'POST', 'reminders', [], ['person_id' => 999])[0], 404);

echo "Migración v1 → v2 (no pierde datos)\n";
$old = sys_get_temp_dir() . '/cobro_v1_' . getmypid() . '.sqlite';
$raw = new PDO('sqlite:' . $old);
$raw->exec("CREATE TABLE persons (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, name_key TEXT NOT NULL UNIQUE, phone TEXT, notes TEXT, created_at TEXT NOT NULL, updated_at TEXT NOT NULL)");
$raw->exec("CREATE TABLE loans (id INTEGER PRIMARY KEY AUTOINCREMENT, person_id INTEGER NOT NULL REFERENCES persons(id) ON DELETE RESTRICT, principal INTEGER NOT NULL CHECK (principal > 0), rate REAL NOT NULL DEFAULT 0 CHECK (rate >= 0), start_date TEXT NOT NULL, due_date TEXT, notes TEXT, ref TEXT UNIQUE, created_at TEXT NOT NULL, updated_at TEXT NOT NULL)");
$raw->exec("CREATE TABLE payments (id INTEGER PRIMARY KEY AUTOINCREMENT, loan_id INTEGER NOT NULL REFERENCES loans(id) ON DELETE CASCADE, amount INTEGER NOT NULL CHECK (amount > 0), paid_at TEXT NOT NULL, note TEXT, created_at TEXT NOT NULL)");
$raw->exec("CREATE TABLE login_attempts (ip TEXT NOT NULL, at INTEGER NOT NULL)");
$raw->exec("INSERT INTO persons VALUES (1,'Diego','diego',NULL,NULL,'x','x')");
$raw->exec("INSERT INTO loans VALUES (1,1,2000000,10,'2026-12-04','2027-03-04',NULL,NULL,'x','x')");
$raw->exec("INSERT INTO payments VALUES (1,1,100000,'2026-12-20','n','x')");
$raw->exec('PRAGMA user_version = 1');
$raw = null;
$migrated = Db::connect($old);
check('versión del esquema = 9', (int) $migrated->query('PRAGMA user_version')->fetchColumn(), 9);
check('la base con datos recibe la llave Bre-B', $migrated->query("SELECT pay_info FROM accounts WHERE name = 'Bre-B'")->fetchColumn(), '@recogedor (llave Bre-B, funciona desde cualquier banco)');
check('conserva persona, préstamo y abono', [(int) $migrated->query('SELECT COUNT(*) FROM persons')->fetchColumn(), (int) $migrated->query('SELECT principal FROM loans')->fetchColumn(), (int) $migrated->query('SELECT amount FROM payments')->fetchColumn()], [1, 2000000, 100000]);
check('el préstamo viejo queda sin plan de cuotas', $migrated->query('SELECT installments FROM loans')->fetchColumn(), null);
check('se creó la copia previa .pre-v9.bak', is_file($old . '.pre-v9.bak'), true);
check('hay cuenta Efectivo inicial', $migrated->query('SELECT name FROM accounts')->fetchColumn(), 'Efectivo');
$migrated = null;
@unlink($old);
@unlink($old . '.pre-v9.bak');

// Reparación: una BD que quedó en v2 sin la tabla idempotency debe repararse al abrir
$fix = sys_get_temp_dir() . '/cobro_fix_' . getmypid() . '.sqlite';
@unlink($fix);
$tmp = Db::connect($fix);
$tmp->exec('DROP TABLE idempotency');
$tmp->exec('PRAGMA user_version = 2');
unset($tmp);
$fixed = Db::connect($fix);
check('BD v2 sin idempotency se repara (v9)', (int) $fixed->query('PRAGMA user_version')->fetchColumn(), 9);
check('la tabla idempotency existe', (int) $fixed->query("SELECT COUNT(*) FROM sqlite_master WHERE name='idempotency'")->fetchColumn(), 1);
$apiFix = new Api(new Repo($fixed));
check('crear cuenta con cid funciona tras reparar', $apiFix->handle('POST', 'accounts', [], ['person_name' => 'Banco', 'kind' => 'banco', 'cid' => 'cfix12345678'])[0], 201);
unset($fixed, $apiFix);
@unlink($fix);
@unlink($fix . '.pre-v9.bak');

echo "Sincronización: escrituras repetidas no duplican\n";
[$api, $repo] = newApi();
$body = ['persona' => 'Sync Test', 'monto' => 100000, 'interes' => 0, 'cid' => 'abc12345-def'];
[$s1, $r1] = call($api, 'POST', 'loans', [], $body);
[$s2, $r2] = call($api, 'POST', 'loans', [], $body);
check('el segundo envío con el mismo cid devuelve lo mismo', [$s1, $s2, $r2['repetido'] ?? false, $r1['prestamo']['id'] === $r2['prestamo']['id']], [201, 201, true, true]);
check('no se creó un segundo préstamo', count($repo->listLoans()), 1);
[$s, $r] = call($api, 'POST', 'payments', [], ['loan_id' => 1, 'amount' => 1000, 'cid' => 'pay-0000001']);
call($api, 'POST', 'payments', [], ['loan_id' => 1, 'amount' => 1000, 'cid' => 'pay-0000001']);
check('un abono reenviado se registra una sola vez', count($repo->paymentsForLoan(1)), 1);
[$s, $r] = call($api, 'POST', 'payments', [], ['loan_id' => 1, 'amount' => 1000]);
[$s, $r] = call($api, 'POST', 'payments', [], ['loan_id' => 1, 'amount' => 1000]);
check('sin cid dos abonos iguales sí son dos', count($repo->paymentsForLoan(1)), 3);
check('un error no se guarda como respuesta repetible', [call($api, 'POST', 'payments', [], ['loan_id' => 999, 'amount' => 5, 'cid' => 'err-0000001'])[0], call($api, 'POST', 'payments', [], ['loan_id' => 1, 'amount' => 5, 'cid' => 'err-0000001'])[0]], [404, 201]);

echo "Auth: límite de intentos\n";
$repo2 = new Repo(Db::connect(':memory:'));
$auth = new Auth(['admin_password_hash' => password_hash('correcta-123', PASSWORD_DEFAULT), 'api_key_sha256' => hash('sha256', 'k')], $repo2);
$codes = [];
for ($i = 0; $i < 6; $i++) {
    try {
        $auth->login('mala', '1.2.3.4');
    } catch (ApiException $e) {
        $codes[] = $e->status;
    }
}
check('5 fallos 401 y el 6º 429', $codes, [401, 401, 401, 401, 401, 429]);
check('clave API correcta', $auth->method(['HTTP_AUTHORIZATION' => 'Bearer k']), 'key');
check('clave API incorrecta', $auth->method(['HTTP_AUTHORIZATION' => 'Bearer otra']), null);
check('X-Api-Key también sirve', $auth->method(['HTTP_X_API_KEY' => 'k']), 'key');

echo "Backup\n";
$dir = 'storage/backups_test_' . getmypid();
$full = COBRO_ROOT . '/' . $dir;
$repo3 = new Repo(Db::connect(':memory:'));
$repo3->upsertPerson('Backup Test');
$bk = new Backup(['backup' => ['dir' => $dir, 'keep_local' => 2]], $repo3->pdo());
$rep = $bk->run();
$plain = Backup::decode((string) file_get_contents($full . '/' . $rep['archivo']));
check('backup comprimido es SQLite válido', substr($plain, 0, 15), 'SQLite format 3');
check('gzip pesa menos que la base', $rep['bytes'] < strlen($plain), true);
sleep(1); // nombres con segundos: evita ordenar al azar archivos del mismo segundo
$noEnc = (new Backup(['backup' => ['dir' => $dir, 'keep_local' => 5, 'email_to' => 'a@b.c']], $repo3->pdo()))->run();
check('sin passphrase no se envía por correo', [$noEnc['correo'], count($noEnc['errores'])], [null, 1]);
check('no queda .sqlite en claro', count(glob($full . '/*.sqlite')), 0);
sleep(1);
$enc = new Backup(['backup' => ['dir' => $dir, 'keep_local' => 2, 'passphrase' => 'clave-de-prueba']], $repo3->pdo());
$rep2 = $enc->run();
check('backup cifrado termina en .enc', substr($rep2['archivo'], -4), '.enc');
check('descifra con la clave correcta', substr(Backup::decode((string) file_get_contents($full . '/' . $rep2['archivo']), 'clave-de-prueba'), 0, 15), 'SQLite format 3');
$bad = false;
try {
    Backup::decode((string) file_get_contents($full . '/' . $rep2['archivo']), 'otra');
} catch (RuntimeException $e) {
    $bad = true;
}
check('clave incorrecta falla', $bad, true);
sleep(1);
$enc->run();
check('retención deja solo 2 archivos', count(glob($full . '/prestamos-*')), 2);

// Restauración real: el backup abre como base y contiene la persona
$restored = tempnam(sys_get_temp_dir(), 'cobro');
file_put_contents($restored, $plain);
$rdb = new PDO('sqlite:' . $restored);
check('la base restaurada conserva los datos', $rdb->query('SELECT name FROM persons')->fetchColumn(), 'Backup Test');
$rdb = null;
@unlink($restored);
array_map('unlink', glob($full . '/*'));
rmdir($full);


// ---------- Face ID (WebAuthn) ----------
echo "Face ID (passkeys)\n";
function cbh(int $maj, int $n): string { return $n < 24 ? chr($maj << 5 | $n) : ($n < 256 ? chr($maj << 5 | 24) . chr($n) : chr($maj << 5 | 25) . pack('n', $n)); }
function cb($v): string
{
    if (is_int($v)) { return $v >= 0 ? cbh(0, $v) : cbh(1, -1 - $v); }
    if (isset($v['_b'])) { return cbh(2, strlen($v['_b'])) . $v['_b']; }
    if (isset($v['_t'])) { return cbh(3, strlen($v['_t'])) . $v['_t']; }
    $o = cbh(5, count($v['_m']));
    foreach ($v['_m'] as $pair) { $o .= cb($pair[0]) . cb($pair[1]); }
    return $o;
}
$pkCfg = ['admin_password_hash' => password_hash('x', PASSWORD_DEFAULT), 'api_key_sha256' => hash('sha256', 'k')];
$pkRepo = new Repo(Db::connect(':memory:'));
$pk = new Passkey($pkCfg, $pkRepo);
$srv = ['HTTP_HOST' => 'cobros.test', 'HTTPS' => 'on', 'HTTP_USER_AGENT' => 'iPhone'];
$rpHash = hash('sha256', 'cobros.test', true);
$ecOpts = ['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC];
$key = @openssl_pkey_new($ecOpts);
if ($key === false) { // Windows sin openssl.cnf en el entorno
    foreach ([dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf', 'C:/laragon/etc/ssl/openssl.cnf'] as $cnf) {
        if (is_file($cnf) && ($key = @openssl_pkey_new($ecOpts + ['config' => $cnf])) !== false) { putenv('OPENSSL_CONF=' . $cnf); break; }
    }
}
$ec = openssl_pkey_get_details($key)['ec'];
$cred = random_bytes(32);
$cose = ['_m' => [[1, 2], [3, -7], [-1, 1], [-2, ['_b' => str_pad($ec['x'], 32, "\0", STR_PAD_LEFT)]], [-3, ['_b' => str_pad($ec['y'], 32, "\0", STR_PAD_LEFT)]]]];
$cdJson = function (string $type, string $chal, string $origin = 'https://cobros.test') { return json_encode(['type' => $type, 'challenge' => $chal, 'origin' => $origin]); };
$expect = function (callable $fn, int $status) {
    try { $fn(); return 'sin error'; } catch (ApiException $e) { return $e->status === $status ? 'ok' : 'status ' . $e->status; }
};

$o = $pk->registerOptions($srv);
check('opciones de registro con rpId', $o['rp']['id'], 'cobros.test');
$mkAtt = function (int $flags) use ($rpHash, $cred, $cose) {
    $auth = $rpHash . chr($flags) . pack('N', 0) . str_repeat("\0", 16) . pack('n', strlen($cred)) . $cred . cb($cose);
    return Passkey::b64u(cb(['_m' => [[['_t' => 'fmt'], ['_t' => 'none']], [['_t' => 'attStmt'], ['_m' => []]], [['_t' => 'authData'], ['_b' => $auth]]]]));
};
check('registro sin verificación biométrica se rechaza', $expect(function () use ($pk, $srv, $cdJson, $mkAtt) {
    $c = $pk->registerOptions($srv)['challenge'];
    $pk->register(['clientDataJSON' => Passkey::b64u($cdJson('webauthn.create', $c)), 'attestationObject' => $mkAtt(0x41)], $srv, 'iPhone');
}, 401), 'ok');
check('registro con origen falso se rechaza', $expect(function () use ($pk, $srv, $cdJson, $mkAtt) {
    $c = $pk->registerOptions($srv)['challenge'];
    $pk->register(['clientDataJSON' => Passkey::b64u($cdJson('webauthn.create', $c, 'https://evil.test')), 'attestationObject' => $mkAtt(0x45)], $srv, 'iPhone');
}, 401), 'ok');
$reg = $pk->register(['clientDataJSON' => Passkey::b64u($cdJson('webauthn.create', $o['challenge'])), 'attestationObject' => $mkAtt(0x45)], $srv, 'iPhone');
check('registro válido', $reg['ok'], true);
check('la credencial quedó guardada', count($pkRepo->passkeyCredIds()), 1);
check('reutilizar el mismo reto falla', $expect(function () use ($pk, $srv, $cdJson, $mkAtt, $o) {
    $pk->register(['clientDataJSON' => Passkey::b64u($cdJson('webauthn.create', $o['challenge'])), 'attestationObject' => $mkAtt(0x45)], $srv, 'iPhone');
}, 401), 'ok');

$assert = function (int $flags, int $count, string $origin = 'https://cobros.test', bool $tamper = false) use ($pk, $srv, $cdJson, $rpHash, $key, $cred) {
    $c = $pk->loginOptions($srv)['challenge'];
    $cd = $cdJson('webauthn.get', $c, $origin);
    $auth = $rpHash . chr($flags) . pack('N', $count);
    openssl_sign($auth . hash('sha256', $cd, true), $sig, $key, OPENSSL_ALGO_SHA256);
    if ($tamper) { $sig[strlen($sig) - 1] = chr(ord($sig[strlen($sig) - 1]) ^ 1); }
    return ['id' => Passkey::b64u($cred), 'clientDataJSON' => Passkey::b64u($cd), 'authenticatorData' => Passkey::b64u($auth), 'signature' => Passkey::b64u($sig)];
};
$good = $assert(0x05, 1);
$pk->verifyLogin($good, $srv, '1.1.1.1');
check('entrada con Face ID válida', true, true);
check('repetir la misma respuesta falla (reto de un uso)', $expect(function () use ($pk, $good, $srv) { $pk->verifyLogin($good, $srv, '1.1.1.1'); }, 401), 'ok');
check('firma alterada falla', $expect(function () use ($pk, $assert, $srv) { $pk->verifyLogin($assert(0x05, 2, 'https://cobros.test', true), $srv, '2.2.2.2'); }, 401), 'ok');
check('sin verificación de usuario falla', $expect(function () use ($pk, $assert, $srv) { $pk->verifyLogin($assert(0x01, 3), $srv, '2.2.2.2'); }, 401), 'ok');
check('origen falso falla', $expect(function () use ($pk, $assert, $srv) { $pk->verifyLogin($assert(0x05, 4, 'https://evil.test'), $srv, '2.2.2.2'); }, 401), 'ok');
check('contador que no avanza falla', $expect(function () use ($pk, $assert, $srv) { $pk->verifyLogin($assert(0x05, 1), $srv, '2.2.2.2'); }, 401), 'ok');
check('credencial desconocida falla', $expect(function () use ($pk, $assert, $srv) { $a = $assert(0x05, 9); $a['id'] = Passkey::b64u(random_bytes(32)); $pk->verifyLogin($a, $srv, '3.3.3.3'); }, 401), 'ok');
$expect(function () use ($pk, $assert, $srv) { $pk->verifyLogin($assert(0x05, 1), $srv, '2.2.2.2'); }, 401); // 5.º fallo
check('tras 5 fallos la IP se bloquea (429)', $expect(function () use ($pk, $assert, $srv) { $pk->verifyLogin($assert(0x05, 10), $srv, '2.2.2.2'); }, 429), 'ok');


echo "Build (versión de la interfaz)\n";
$bid = Build::id();
check('el build es un número de fecha válido', $bid > 1700000000, true);
$tpl = '<meta charset="utf-8"><link rel="stylesheet" href="assets/app.css"><script src="assets/theme.js"></script><script src="assets/app.js"></script>';
$out = Build::render($tpl, 1234567890);
check('css versionado', strpos($out, 'assets/app.css?v=1234567890') !== false, true);
check('js versionado', strpos($out, 'assets/app.js?v=1234567890') !== false, true);
check('theme versionado', strpos($out, 'assets/theme.js?v=1234567890') !== false, true);
check('etiqueta app-build', strpos($out, '<meta name="app-build" content="1234567890">') !== false, true);
check('etiqueta app-version', strpos($out, 'name="app-version"') !== false, true);
check('la etiqueta va justo tras el charset', strpos($out, '<meta charset="utf-8">') < strpos($out, 'app-build'), true);
check('renderizar dos veces con otro build cambia las URLs', strpos(Build::render($tpl, 99), '?v=99') !== false, true);


echo "Datos de cobro en el mensaje (Bre-B)\n";
[$apiP, $repoP] = newApi();
check('una instalación nueva no trae cuentas de cobro', count(array_filter($repoP->listAccounts(), function ($a) { return !empty($a['pay_info']); })), 0);
call($apiP, 'POST', 'loans', [], ['persona' => 'Ana Ruiz', 'monto' => 100000, 'interes' => 10, 'fecha' => date('Y-m-d', strtotime('-40 day')), 'telefono' => '3001112233']);
$antes = call($apiP, 'GET', 'reminders')[1]['recordatorios'][0]['mensaje'];
check('sin cuenta de cobro el mensaje no pide transferencia', strpos($antes, 'transferencia') === false, true);
$cta = call($apiP, 'POST', 'accounts', [], ['person_name' => 'Bre-B', 'kind' => 'otro', 'pay_info' => '@recogedor (llave Bre-B, funciona desde cualquier banco)']);
check('crear cuenta con datos de cobro', [$cta[0], $cta[1]['cuenta']['pay_info']], [201, '@recogedor (llave Bre-B, funciona desde cualquier banco)']);
$msg = call($apiP, 'GET', 'reminders')[1]['recordatorios'][0]['mensaje'];
check('el mensaje incluye la llave', strpos($msg, '• Bre-B: @recogedor') !== false, true);
check('el mensaje la anuncia como transferencia', strpos($msg, 'Puedes pagarme por transferencia:') !== false, true);
check('la llave va antes del cierre', strpos($msg, '@recogedor') < strpos($msg, '¿Cuándo puedes abonar?'), true);
call($apiP, 'PUT', 'accounts/' . $cta[1]['cuenta']['id'], [], ['pay_info' => '']);
check('quitar los datos de cobro los saca del mensaje', strpos(call($apiP, 'GET', 'reminders')[1]['recordatorios'][0]['mensaje'], 'recogedor') === false, true);


echo "Ajustes: interés por defecto y última opción\n";
[$apiS, $repoS] = newApi();
$aj = call($apiS, 'GET', 'settings')[1]['ajustes'];
check('interés por defecto 10%', $aj['default_rate'], 10.0);
check('plan por defecto 2 mensuales', [$aj['default_periodicity'], $aj['default_installments']], ['mensual', 2]);
check('sin préstamos no hay última opción', $aj['last_periodicity'], null);
$l1 = call($apiS, 'POST', 'loans', [], ['persona' => 'Pepe', 'monto' => 100000]);
check('préstamo sin interés indicado toma el 10%', (float) $l1[1]['prestamo']['rate'], 10.0);
$l0 = call($apiS, 'POST', 'loans', [], ['persona' => 'Pepe', 'monto' => 100000, 'interes' => 0]);
check('interés 0 explícito se respeta', (float) $l0[1]['prestamo']['rate'], 0.0);
call($apiS, 'POST', 'loans', [], ['persona' => 'Pepe', 'monto' => 100000, 'cuotas' => 6, 'periodicidad' => 'quincenal', 'cuenta' => 1]);
$aj = call($apiS, 'GET', 'settings')[1]['ajustes'];
check('recuerda la última cuota y fuente', [$aj['last_periodicity'], $aj['last_installments'], $aj['last_account_id']], ['quincenal', 6, 1]);
call($apiS, 'POST', 'loans', [], ['persona' => 'Pepe', 'monto' => 100000, 'cuotas' => 0]);
$aj = call($apiS, 'GET', 'settings')[1]['ajustes'];
check('recuerda "sin cuotas" y sin fuente', [$aj['last_periodicity'], $aj['last_installments'], $aj['last_account_id']], ['0', null, '']);
$put = call($apiS, 'PUT', 'settings', [], ['default_rate' => '8', 'default_periodicity' => 'semanal', 'default_installments' => 4, 'default_account_id' => 1]);
check('guardar valores por defecto', [$put[0], $put[1]['ajustes']['default_rate'], $put[1]['ajustes']['last_periodicity']], [200, 8.0, 'semanal']);
$l2 = call($apiS, 'POST', 'loans', [], ['persona' => 'Pepe', 'monto' => 100000]);
check('el préstamo nuevo usa los valores configurados', [(float) $l2[1]['prestamo']['rate'], $l2[1]['prestamo']['periodicity'], (int) $l2[1]['prestamo']['installments']], [8.0, 'semanal', 4]);
check('periodicidad inválida da 422', call($apiS, 'PUT', 'settings', [], ['default_periodicity' => 'anual'])[0], 422);
check('cuotas fuera de rango dan 422', call($apiS, 'PUT', 'settings', [], ['default_installments' => 99])[0], 422);

echo "Métricas por periodo\n";
[$apiM] = newApi();
call($apiM, 'POST', 'loans', [], ['persona' => 'Ana', 'monto' => 300000, 'fecha' => date('Y-m-d', strtotime('-10 day'))]);
call($apiM, 'POST', 'loans', [], ['persona' => 'Bea', 'monto' => 200000, 'fecha' => date('Y-m-d', strtotime('-75 day'))]);
call($apiM, 'POST', 'payments', [], ['loan_id' => 1, 'abono' => 50000, 'fecha' => date('Y-m-d')]);
$st1 = call($apiM, 'GET', 'stats', ['gran' => 'dia', 'meses' => 1])[1];
check('día/1 mes: ~30 puntos', count($st1['serie']) >= 28 && count($st1['serie']) <= 32, true);
check('día/1 mes: totales del periodo', $st1['total'], ['prestado' => 300000, 'cobrado' => 50000]);
check('día/1 mes: el préstamo de hace 75 días no entra en el anterior (30 días)', $st1['previo']['prestado'], 0);
$st3 = call($apiM, 'GET', 'stats', ['gran' => 'semana', 'meses' => 3])[1];
check('semana/3 meses: incluye ambos préstamos', $st3['total']['prestado'], 500000);
check('semana: las claves son lunes', date('N', strtotime($st3['serie'][0]['k'])), '1');
$st6 = call($apiM, 'GET', 'stats', ['gran' => 'mes', 'meses' => 6])[1];
check('mes/6: 6 meses', count($st6['serie']), 6);
check('mes/6: suma de la serie = total', array_sum(array_column($st6['serie'], 'prestado')), $st6['total']['prestado']);
check('parámetros raros caen en mes/6', [call($apiM, 'GET', 'stats', ['gran' => 'x', 'meses' => 9])[1]['gran'], call($apiM, 'GET', 'stats', ['gran' => 'x', 'meses' => 9])[1]['meses']], ['mes', 6]);


echo "Historial del crédito (formato del cuaderno)\n";
$jl = ['principal' => 1000000, 'rate' => 10, 'start_date' => '2026-03-30'];
$jp = [['id' => 1, 'amount' => 500000, 'paid_at' => '2026-04-25'], ['id' => 2, 'amount' => 100000, 'paid_at' => '2026-06-10']];
$jh = Calculator::history($jl, $jp, '2026-08-30');
check('historial: saldos de cada mes como en el cuaderno', array_column($jh['bloques'], 'saldo'), [1000000, 600000, 660000, 626000, 688600]);
check('historial: intereses de cada mes', array_column($jh['bloques'], 'interes'), [100000, 60000, 66000, 62600, 68860]);
check('historial: los abonos caen en su mes', [count($jh['bloques'][0]['abonos']), count($jh['bloques'][2]['abonos'])], [1, 1]);
check('historial: el saldo final cuadra con el cálculo', $jh['saldo'], Calculator::summarize($jl, $jp, '2026-08-30')['total_adeudado']);
$jt = Ledger::historyText(['prestamos' => [['start_date' => '2026-03-30', 'historial' => $jh]]]);
check('texto del historial con líneas', strpos($jt, "$1.000.000 ——— 30 mar\n+ $100.000 interés\n− $500.000 abono 25 abr\n——————————\n$600.000 ——— 30 abr") !== false, true);
$z = Calculator::history(['principal' => 300000, 'rate' => 0, 'start_date' => '2026-01-10'], [['id' => 1, 'amount' => 100000, 'paid_at' => '2026-02-01']], '2026-03-01');
check('sin interés: un bloque con sus abonos', [count($z['bloques']), $z['saldo']], [1, 200000]);

echo "Saldar con descuento\n";
[$dApi, $dRepo] = newApi();
$t0 = date('Y-m-d');
[$s, $r] = call($dApi, 'POST', 'loans', [], ['persona' => 'Carlos', 'monto' => 150000, 'interes' => 0, 'fecha' => $t0]);
$dLoan = (int) $r['prestamo']['id'];
$dAcc = $dRepo->createAccount('Caja', 'efectivo', 0, null, null);
[$s, $r] = call($dApi, 'POST', 'payments', [], ['loan_id' => $dLoan, 'amount' => 120000, 'paid_at' => $t0, 'saldar' => true, 'account_id' => $dAcc['id']]);
check('saldar: responde 201', $s, 201);
check('saldar: descuenta lo que falta', $r['descuento'], 30000);
check('saldar: el préstamo queda pagado', [$r['prestamo']['calculo']['estado'], $r['prestamo']['calculo']['total_adeudado']], ['pagado', 0]);
check('saldar: lo cobrado es solo el dinero recibido', [$r['prestamo']['calculo']['total_pagado'], $r['prestamo']['calculo']['descontado']], [120000, 30000]);
check('saldar: el texto lo explica', strpos($r['texto'], 'descontaste $30.000') !== false, true);
check('saldar: el descuento no entra a la cuenta', array_sum(array_column($dRepo->listMovements(null, (int) $dAcc['id']), 'amount')), 120000);
$st = call($dApi, 'GET', 'stats', ['gran' => 'mes', 'meses' => '1'])[1];
check('saldar: métricas cuentan solo lo cobrado', $st['total']['cobrado'], 120000);
[$s, $r] = call($dApi, 'POST', 'loans', [], ['persona' => 'Carlos', 'monto' => 100000, 'interes' => 0, 'fecha' => $t0]);
[$s, $r] = call($dApi, 'POST', 'payments', [], ['loan_id' => (int) $r['prestamo']['id'], 'amount' => 40000, 'paid_at' => $t0]);
check('abono normal: sin descuento y sigue debiendo', [$r['descuento'], $r['prestamo']['calculo']['total_adeudado']], [0, 60000]);
$dh = Calculator::history(['principal' => 150000, 'rate' => 0, 'start_date' => '2026-01-01'], [['id' => 1, 'amount' => 120000, 'paid_at' => '2026-02-01'], ['id' => 2, 'amount' => 30000, 'paid_at' => '2026-02-01', 'kind' => 'descuento']], '2026-03-01');
check('historial: el descuento sale como descuento', strpos(Ledger::historyText(['prestamos' => [['start_date' => '2026-01-01', 'historial' => $dh]]]), '− $30.000 descuento 1 feb') !== false, true);

echo "Términos, auditoría y dominio\n";
$tRepo = new Repo(Db::connect(':memory:'));
$tSp = $tRepo->createSpace('ana', 'Ana', 'x');
check('espacio nuevo: faltan los términos', Spaces::termsPending($tSp), true);
$tRepo->acceptTerms((int) $tSp['id'], Spaces::TERMS_VERSION);
$tSp = $tRepo->getSpace((int) $tSp['id']);
check('aceptados: queda versión y fecha', [Spaces::termsPending($tSp), !empty($tSp['terms_at'])], [false, true]);
$tRepo->audit('prueba', 'ana', '127.0.0.1');
check('auditoría guarda la acción', $tRepo->pdo()->query('SELECT action FROM audit')->fetchColumn(), 'prueba');
check('sin allowed_hosts no se bloquea', cobro_host_allowed([], ['HTTP_HOST' => 'x.com']), true);
check('dominio permitido y local pasan', [cobro_host_allowed(['allowed_hosts' => ['a.com']], ['HTTP_HOST' => 'A.com:443']), cobro_host_allowed(['allowed_hosts' => ['a.com']], ['HTTP_HOST' => 'localhost']), cobro_host_allowed(['allowed_hosts' => ['a.com']], [])], [true, true, true]);
check('otro dominio se rechaza', cobro_host_allowed(['allowed_hosts' => ['a.com']], ['HTTP_HOST' => 'copia.com']), false);

echo "\n$pass pasaron, $fail fallaron\n";
exit($fail ? 1 : 0);
