<?php
declare(strict_types=1);

/**
 * Dinero propio (cuentas y movimientos) y recordatorios de cobro.
 * Recibe datos ya validados por Api; aquí solo hay reglas de negocio y agregados.
 */
final class Ledger
{
    /** @var Repo */
    private $repo;

    private const MONTHS = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];

    public function __construct(Repo $repo)
    {
        $this->repo = $repo;
    }

    // ---------- Cuentas ----------

    public function accounts(): array
    {
        $flows = $this->repo->accountFlows();
        $out = [];
        foreach ($this->repo->listAccounts() as $a) {
            $saldo = (int) $a['opening'] + ($flows[(int) $a['id']] ?? 0);
            $a['saldo'] = $saldo;
            if ($a['kind'] === 'tarjeta') {
                $a['deuda'] = max(0, -$saldo);
                $a['cupo_disponible'] = $a['credit_limit'] !== null ? max(0, (int) $a['credit_limit'] + $saldo) : null;
            }
            $out[] = $a;
        }
        return $out;
    }

    /** Desembolso automático de un préstamo contra su fuente (o nada si no tiene fuente). */
    public function syncLoanMovement(array $loan): void
    {
        $this->repo->deleteLoanMovement((int) $loan['id']);
        if (!empty($loan['account_id'])) {
            $this->repo->addMovement((int) $loan['account_id'], 'out', 'prestamo', (int) $loan['principal'], 'Préstamo',
                'Préstamo a ' . ($loan['person_name'] ?? 'persona'), (string) $loan['start_date'], (int) $loan['id']);
        }
    }

    /** Entrada automática de un abono hacia la cuenta elegida. */
    public function paymentMovement(array $loan, array $payment): void
    {
        if (!empty($payment['account_id'])) {
            $this->repo->addMovement((int) $payment['account_id'], 'in', 'abono', (int) $payment['amount'], 'Cobro de préstamos',
                'Abono de ' . ($loan['person_name'] ?? 'persona'), (string) $payment['paid_at'], (int) $loan['id'], (int) $payment['id']);
        }
    }

    /**
     * Transferencia entre cuentas (p. ej. avance de tarjeta → efectivo). La comisión sale como gasto de la cuenta origen.
     * @return array<int,array> los movimientos creados
     */
    public function transfer(int $from, int $to, int $amount, int $fee, string $date, ?string $note): array
    {
        $out = $this->repo->addMovement($from, 'out', 'transferencia', $amount, 'Transferencia', $note ?? 'Transferencia', $date);
        $tid = (int) $out['id'];
        $this->repo->setTransferId($tid, $tid);
        $in = $this->repo->addMovement($to, 'in', 'transferencia', $amount, 'Transferencia', $note ?? 'Transferencia', $date, null, null, $tid);
        $made = [$this->repo->getMovement($tid), $in];
        if ($fee > 0) {
            $made[] = $this->repo->addMovement($from, 'out', 'gasto', $fee, 'Costos financieros', 'Comisión de la transferencia', $date, null, null, $tid);
        }
        return $made;
    }

    // ---------- Resumen "Yo" ----------

    public function finance(string $month, int $receivable): array
    {
        $accounts = $this->accounts();
        $cash = 0;
        $debt = 0;
        foreach ($accounts as $a) {
            if ($a['kind'] === 'tarjeta' && $a['saldo'] < 0) {
                $debt += -$a['saldo'];
            } else {
                $cash += $a['saldo'];
            }
        }
        $m = ['ingresos' => 0, 'gastos' => 0, 'prestado' => 0, 'cobrado' => 0];
        $cats = [];
        foreach ($this->repo->listMovements($month, null, 5000) as $r) {
            $amt = (int) $r['amount'];
            if ($r['kind'] === 'ingreso') {
                $m['ingresos'] += $amt;
            } elseif ($r['kind'] === 'gasto') {
                $m['gastos'] += $amt;
                $c = $r['category'] !== null && $r['category'] !== '' ? $r['category'] : 'Sin categoría';
                $cats[$c] = ($cats[$c] ?? 0) + $amt;
            } elseif ($r['kind'] === 'prestamo') {
                $m['prestado'] += $amt;
            } elseif ($r['kind'] === 'abono') {
                $m['cobrado'] += $amt;
            }
        }
        arsort($cats);
        $top = [];
        foreach (array_slice($cats, 0, 6, true) as $c => $v) {
            $top[] = ['categoria' => $c, 'total' => $v];
        }
        $m['neto'] = $m['ingresos'] + $m['cobrado'] - $m['gastos'] - $m['prestado'];
        return [
            'mes' => $month,
            'cuentas' => $accounts,
            'disponible' => $cash,
            'deuda_tarjetas' => $debt,
            'por_cobrar' => $receivable,
            'patrimonio' => $cash - $debt + $receivable,
            'mes_resumen' => $m,
            'gastos_por_categoria' => $top,
        ];
    }

    // ---------- Recordatorios ----------

    public static function shortDate(string $d): string
    {
        $p = explode('-', $d);
        return (int) $p[2] . ' ' . self::MONTHS[(int) $p[1] - 1];
    }

    /**
     * Deudores con su estado de cobro del mes: atraso, si abonaron este mes y si ya se les recordó (check).
     * @return array<int,array>
     */
    public function reminders(?string $asOf = null): array
    {
        $asOf = $asOf ?: date('Y-m-d');
        $period = substr($asOf, 0, 7);
        $pay = $this->repo->paymentsByLoan();
        $sent = $this->repo->remindersOf($period);
        $payTo = array_values(array_filter($this->repo->listAccounts(), function ($a) {
            return trim((string) ($a['pay_info'] ?? '')) !== '';
        }));
        $by = [];
        foreach ($this->repo->listLoans() as $l) {
            $payments = $pay[(int) $l['id']] ?? [];
            $c = Calculator::summarize($l, $payments, $asOf);
            $pid = (int) $l['person_id'];
            if (!isset($by[$pid])) {
                $by[$pid] = ['person_id' => $pid, 'name' => $l['person_name'], 'total_adeudado' => 0, 'capital' => 0, 'intereses' => 0,
                    'abono_mes' => 0, 'prestamos' => [], 'atrasado' => false, 'dias_atraso' => 0];
            }
            foreach ($payments as $p) {
                if (substr((string) $p['paid_at'], 0, 7) === $period && ($p['kind'] ?? 'abono') !== 'descuento') {
                    $by[$pid]['abono_mes'] += (int) $p['amount'];
                }
            }
            if ($c['total_adeudado'] <= 0) {
                continue;
            }
            $by[$pid]['total_adeudado'] += $c['total_adeudado'];
            $by[$pid]['capital'] += $c['capital_pendiente'];
            $by[$pid]['intereses'] += $c['interes_pendiente'];
            $late = $c['estado'] === 'vencido';
            $days = $c['dias_atraso'];
            if ($late && !$c['cuota_vencida'] && !empty($l['due_date'])) {
                $days = max(0, Calculator::days((string) $l['due_date'], $asOf));
            }
            $by[$pid]['atrasado'] = $by[$pid]['atrasado'] || $late;
            $by[$pid]['dias_atraso'] = max($by[$pid]['dias_atraso'], $days);
            $by[$pid]['prestamos'][] = ['id' => (int) $l['id'], 'principal' => (int) $l['principal'], 'rate' => (float) $l['rate'], 'start_date' => (string) $l['start_date'],
                'historial' => Calculator::history($l, $payments, $asOf),
                'saldo' => $c['total_adeudado'], 'capital' => $c['capital_pendiente'], 'intereses' => $c['interes_pendiente'],
                'estado' => $c['estado'], 'proxima_cuota' => $c['proxima_cuota'], 'cuotas_total' => $c['cuotas_total'],
                'due_date' => $l['due_date'], 'dias_atraso' => $days];
        }
        $phones = [];
        foreach ($this->repo->listPersons() as $p) {
            $phones[(int) $p['id']] = $p['phone'];
        }
        $out = [];
        foreach ($by as $pid => $r) {
            if ($r['total_adeudado'] <= 0) {
                continue;
            }
            $r['phone'] = $phones[$pid] ?? null;
            $r['sin_abono_mes'] = $r['abono_mes'] <= 0;
            $r['enviado'] = isset($sent[$pid]) ? ['id' => (int) $sent[$pid]['id'], 'sent_at' => $sent[$pid]['sent_at']] : null;
            $r['mensaje'] = self::message($r, $payTo);
            $r['historial'] = self::historyText($r);
            foreach ($r['prestamos'] as &$pp) {
                unset($pp['historial']); // el texto ya va en 'historial'; no se repite en la respuesta
            }
            unset($pp);
            $out[] = $r;
        }
        usort($out, function ($a, $b) {
            return [$b['atrasado'], $b['sin_abono_mes'], $b['total_adeudado']] <=> [$a['atrasado'], $a['sin_abono_mes'], $a['total_adeudado']];
        });
        return $out;
    }

    /**
     * Historial para el mensaje, con el formato del cuaderno:
     *   $1.000.000 ——— 30 mar / + $100.000 interés / − $500.000 abono 25 abr / ———— / $600.000 ——— 30 abr …
     */
    public static function historyText(array $r): string
    {
        $out = [];
        foreach ($r['prestamos'] as $p) {
            $h = $p['historial'] ?? null;
            if (!$h) {
                continue;
            }
            $lines = ['*Historial del préstamo del ' . self::shortDate((string) $p['start_date']) . ' de ' . substr((string) $p['start_date'], 0, 4) . '*'];
            $n = count($h['bloques']);
            foreach ($h['bloques'] as $i => $b) {
                $lines[] = Api::cop((int) $b['saldo']) . ' ——— ' . self::shortDate((string) $b['fecha']);
                if ($b['interes'] > 0) {
                    $lines[] = '+ ' . Api::cop((int) $b['interes']) . ' interés';
                }
                foreach ($b['abonos'] as $a) {
                    $lines[] = '− ' . Api::cop((int) $a['monto']) . (!empty($a['descuento']) ? ' descuento ' : ' abono ') . self::shortDate((string) $a['fecha']);
                }
                if ($i < $n - 1) {
                    $lines[] = '——————————';
                }
            }
            $lines[] = '——————————';
            $lines[] = 'Debes hoy: ' . Api::cop((int) $h['saldo']);
            $out[] = implode("\n", $lines);
        }
        return implode("\n\n", $out);
    }

    /** Texto de WhatsApp: una línea por préstamo (una persona puede tener varios). */
    public static function message(array $r, array $payTo = []): string
    {
        $first = explode(' ', trim((string) $r['name']))[0];
        $lines = ['Hola ' . $first . ', te escribo para recordarte lo que tienes pendiente:'];
        foreach ($r['prestamos'] as $p) {
            $s = '• ' . (count($r['prestamos']) > 1 ? 'Préstamo del ' . self::shortDate((string) $p['start_date']) . ': debes ' : 'Debes ') . Api::cop($p['saldo']);
            if ($p['intereses'] > 0) {
                $s .= ' (capital ' . Api::cop($p['capital']) . ' + intereses ' . Api::cop($p['intereses']) . ')';
            }
            $q = $p['proxima_cuota'];
            if ($q) {
                $s .= '. Cuota ' . $q['n'] . ' de ' . $p['cuotas_total'] . ': ' . Api::cop((int) $q['restante']) . ($q['estado'] === 'vencida' ? ', venció el ' : ', vence el ') . self::shortDate($q['fecha']);
            } elseif ($p['estado'] === 'vencido' && $p['due_date']) {
                $s .= '. Venció el ' . self::shortDate((string) $p['due_date']);
            }
            $lines[] = $s;
        }
        if (count($r['prestamos']) > 1) {
            $lines[] = 'Total: ' . Api::cop((int) $r['total_adeudado']);
        }
        if ($payTo) {
            $lines[] = '';
            $lines[] = 'Puedes pagarme por transferencia:';
            foreach ($payTo as $a) {
                $lines[] = '• ' . $a['name'] . ': ' . trim((string) $a['pay_info']);
            }
            $lines[] = '';
        }
        $lines[] = '¿Cuándo puedes abonar? ¡Gracias!';
        return implode("\n", $lines);
    }
}
