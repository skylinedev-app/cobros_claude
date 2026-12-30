<?php
declare(strict_types=1);

/**
 * Cálculo de saldos de un préstamo.
 *
 * Modelo (interés MENSUAL COMPUESTO por periodos completos):
 *  - Cada periodo empieza en start_date + k meses. Al empezar un periodo se cobra el MES COMPLETO:
 *    interés = tasa% × (capital pendiente + interés impago acumulado).
 *    El primer periodo se cobra desde el día de inicio; los siguientes, al día siguiente de cumplirse el mes.
 *  - El interés impago se suma a la base del mes siguiente ("se usa como capital").
 *  - Cada abono paga primero el interés debido; si ya no hay interés debido, va directo a capital.
 *  - Un abono hecho el mismo día en que vence el mes se aplica ANTES del nuevo cobro.
 * Nada se guarda: se recalcula siempre a partir del préstamo y sus abonos. Todo en pesos enteros.
 */
final class Calculator
{
    public static function days(string $from, string $to): int
    {
        $a = strtotime($from . ' 00:00:00 UTC');
        $b = strtotime($to . ' 00:00:00 UTC');
        if ($a === false || $b === false) {
            throw new InvalidArgumentException('Fecha inválida');
        }
        return (int) round(($b - $a) / 86400);
    }

    /** Suma meses conservando el día de inicio (31 ene + 1 mes = 28/29 feb; ancla siempre al día original). */
    public static function addMonths(string $date, int $n): string
    {
        $p = explode('-', $date);
        $t = (int) $p[0] * 12 + ((int) $p[1] - 1) + $n;
        $y = intdiv($t, 12);
        $m = $t % 12 + 1;
        $dim = (int) date('t', mktime(0, 0, 0, $m, 1, $y));
        return sprintf('%04d-%02d-%02d', $y, $m, min((int) $p[2], $dim));
    }

    public static function addDays(string $date, int $n): string
    {
        return gmdate('Y-m-d', strtotime($date . ' 00:00:00 UTC') + $n * 86400);
    }

    /**
     * Estado exacto a la fecha $asOf.
     * @return array{capital:int,interes:int,pagado_interes:int,pagado_capital:int,exceso:int,total_pagado:int,periodos:int,proximo:?string}
     */
    public static function simulate(array $loan, array $payments, string $asOf, ?array &$log = null): array
    {
        $start = (string) $loan['start_date'];
        $rate = ((float) $loan['rate']) / 100;
        $capital = (int) $loan['principal'];
        $interest = 0;
        $paidI = 0;
        $paidC = 0;
        $excess = 0;
        $total = 0;
        $discount = 0;
        $periods = 0;
        $next = null;

        $events = [];
        foreach ($payments as $p) {
            $d = (string) $p['paid_at'];
            if (strcmp($d, $asOf) > 0) {
                continue; // abono posterior a la fecha de consulta
            }
            if (strcmp($d, $start) < 0) {
                $d = $start; // abono anterior al inicio: cuenta como del día de inicio
            }
            $events[] = [$d, 1, (int) ($p['id'] ?? 0), (int) $p['amount'], ($p['kind'] ?? 'abono') === 'descuento'];
        }
        if ($rate > 0) {
            for ($k = 0; $k < 1200; $k++) {
                $b = $k === 0 ? $start : self::addMonths($start, $k);
                $applies = $k === 0 ? strcmp($b, $asOf) <= 0 : strcmp($b, $asOf) < 0;
                if (!$applies) {
                    $next = $b;
                    break;
                }
                $events[] = [$b, $k === 0 ? 0 : 2, $k, null];
            }
        }
        usort($events, function ($x, $y) {
            return strcmp($x[0], $y[0]) ?: ($x[1] <=> $y[1]) ?: ($x[2] <=> $y[2]);
        });

        foreach ($events as $e) {
            if ($e[3] === null) {
                $charge = (int) round(($capital + $interest) * $rate);
                if ($log !== null) {
                    $log[] = ['t' => 'interes', 'fecha' => $e[0], 'monto' => $charge, 'saldo_antes' => $capital + $interest];
                }
                $interest += $charge;
                $periods++;
                continue;
            }
            $amount = $e[3];
            $isDisc = !empty($e[4]); // el descuento baja la deuda pero no es dinero recibido
            if ($isDisc) {
                $discount += $amount;
            } else {
                $total += $amount;
            }
            $toI = min($amount, $interest);
            $interest -= $toI;
            $paidI += $toI;
            $left = $amount - $toI;
            $toC = min($left, $capital);
            $capital -= $toC;
            $paidC += $toC;
            $excess += $left - $toC;
            if ($log !== null) {
                $log[] = ['t' => 'abono', 'fecha' => $e[0], 'monto' => $amount, 'a_interes' => $toI, 'a_capital' => $toC, 'descuento' => $isDisc];
            }
        }
        return ['capital' => $capital, 'interes' => $interest, 'pagado_interes' => $paidI, 'pagado_capital' => $paidC,
            'exceso' => $excess, 'total_pagado' => $total, 'descontado' => $discount, 'periodos' => $periods, 'proximo' => $next];
    }

    /**
     * Historial mes a mes (como en el cuaderno): un bloque por mes con el saldo al cumplirse el mes,
     * el interés cobrado y los abonos de ese mes. Usa el mismo motor que el saldo, así que cuadra exacto.
     * @return array{bloques: array<int,array{fecha:string,saldo:int,interes:int,abonos:array}>, saldo:int}
     */
    public static function history(array $loan, array $payments, ?string $asOf = null): array
    {
        $asOf = $asOf ?: date('Y-m-d');
        usort($payments, function ($x, $y) {
            return strcmp((string) $x['paid_at'], (string) $y['paid_at']) ?: ((int) ($x['id'] ?? 0) <=> (int) ($y['id'] ?? 0));
        });
        $log = [];
        $s = self::simulate($loan, $payments, $asOf, $log);
        $blocks = [];
        foreach ($log as $e) {
            if ($e['t'] === 'interes') {
                $blocks[] = ['fecha' => $e['fecha'], 'saldo' => $e['saldo_antes'], 'interes' => $e['monto'], 'abonos' => []];
                continue;
            }
            if (!$blocks) { // préstamo sin interés: un solo bloque desde el inicio
                $blocks[] = ['fecha' => (string) $loan['start_date'], 'saldo' => (int) $loan['principal'], 'interes' => 0, 'abonos' => []];
            }
            $blocks[count($blocks) - 1]['abonos'][] = ['fecha' => $e['fecha'], 'monto' => $e['monto'], 'descuento' => !empty($e['descuento'])];
        }
        if (!$blocks) {
            $blocks[] = ['fecha' => (string) $loan['start_date'], 'saldo' => (int) $loan['principal'], 'interes' => 0, 'abonos' => []];
        }
        return ['bloques' => $blocks, 'saldo' => $s['capital'] + $s['interes']];
    }

    /**
     * @param array $loan     [principal, rate, start_date, due_date?, installments?, periodicity?]
     * @param array $payments cada uno [amount, paid_at]
     * @return array<string,mixed>
     */
    public static function summarize(array $loan, array $payments, ?string $asOf = null): array
    {
        $asOf = $asOf ?: date('Y-m-d');
        usort($payments, function ($x, $y) {
            return strcmp((string) $x['paid_at'], (string) $y['paid_at']) ?: ((int) ($x['id'] ?? 0) <=> (int) ($y['id'] ?? 0));
        });
        $s = self::simulate($loan, $payments, $asOf);
        $owed = $s['capital'] + $s['interes'];
        $rate = ((float) $loan['rate']) / 100;
        $plan = Schedule::build($loan, $payments, $asOf, $s['total_pagado'], $owed <= 0);
        $due = $loan['due_date'] ?? null;

        if ($owed <= 0) {
            $status = 'pagado';
        } elseif (($due && strcmp((string) $due, $asOf) < 0) || $plan['atrasada']) {
            $status = 'vencido';
        } else {
            $status = 'activo';
        }

        return [
            'capital_pendiente' => $s['capital'],
            'interes_pendiente' => $s['interes'],
            'total_adeudado' => $owed,
            'total_pagado' => $s['total_pagado'],
            'descontado' => $s['descontado'],
            'capital_pagado' => $s['pagado_capital'],
            'interes_pagado' => $s['pagado_interes'],
            'exceso_pagado' => $s['exceso'],
            'interes_mes' => $owed > 0 ? (int) round($owed * $rate) : 0,
            'proximo_cobro' => $owed > 0 ? $s['proximo'] : null,
            'periodos' => $s['periodos'],
            'dias' => max(0, self::days((string) $loan['start_date'], $asOf)),
            'estado' => $status,
            'cuotas' => $plan['cuotas'],
            'cuotas_total' => count($plan['cuotas']),
            'cuotas_pagadas' => $plan['pagadas'],
            'proxima_cuota' => $plan['proxima'],
            'cuota_vencida' => $plan['atrasada'],
            'dias_atraso' => $plan['dias_atraso'],
            'al_dia' => $asOf,
        ];
    }
}
