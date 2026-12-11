<?php
declare(strict_types=1);

/**
 * Plan de cuotas de un préstamo.
 *
 * El capital se divide en partes iguales (la última absorbe el residuo). Cada cuota = su parte de capital
 * + el interés que se debería en esa fecha si se hubieran pagado las cuotas anteriores a tiempo
 * (se proyecta con el mismo motor de Calculator::simulate).
 * Una cuota está "pagada" cuando el total abonado alcanza lo acumulado del plan hasta ella.
 * Préstamos sin plan (installments NULL) no tienen cuotas: se juzgan solo por due_date.
 */
final class Schedule
{
    public const PERIODICITIES = ['semanal', 'quincenal', 'mensual'];
    public const MAX_INSTALLMENTS = 60;

    /** Cuotas por defecto para "2 meses" según la periodicidad. */
    public static function defaultInstallments(string $periodicity): int
    {
        $map = ['mensual' => 2, 'quincenal' => 4, 'semanal' => 8];
        return $map[$periodicity] ?? 2;
    }

    /** @return string[] fechas de vencimiento de cada cuota */
    public static function dates(string $start, int $n, string $periodicity): array
    {
        $out = [];
        for ($i = 1; $i <= $n; $i++) {
            if ($periodicity === 'semanal') {
                $out[] = Calculator::addDays($start, 7 * $i);
            } elseif ($periodicity === 'quincenal') {
                $out[] = Calculator::addDays($start, 15 * $i);
            } else {
                $out[] = Calculator::addMonths($start, $i);
            }
        }
        return $out;
    }

    /** Fecha de la última cuota (sirve como vencimiento final). */
    public static function lastDate(string $start, int $n, string $periodicity): ?string
    {
        $d = self::dates($start, $n, $periodicity);
        return $d ? $d[count($d) - 1] : null;
    }

    /**
     * @return array{cuotas:array,pagadas:int,proxima:?array,atrasada:bool,dias_atraso:int}
     */
    public static function build(array $loan, array $payments, string $asOf, int $totalPaid, bool $settled): array
    {
        $empty = ['cuotas' => [], 'pagadas' => 0, 'proxima' => null, 'atrasada' => false, 'dias_atraso' => 0];
        $n = (int) ($loan['installments'] ?? 0);
        $per = (string) ($loan['periodicity'] ?? '');
        if ($n < 1 || !in_array($per, self::PERIODICITIES, true)) {
            return $empty;
        }
        $n = min($n, self::MAX_INSTALLMENTS);
        $principal = (int) $loan['principal'];
        $base = intdiv($principal, $n);
        $dates = self::dates((string) $loan['start_date'], $n, $per);

        $ideal = [];
        $cum = 0;
        $rows = [];
        $paidCount = 0;
        $proxima = null;
        $overdueSince = null;
        foreach ($dates as $i => $d) {
            $capShare = $i === $n - 1 ? $principal - $base * ($n - 1) : $base;
            $sim = Calculator::simulate($loan, $ideal, $d);
            $int = $sim['interes'];
            $amount = $capShare + $int;
            $cum += $amount;
            $ideal[] = ['amount' => $amount, 'paid_at' => $d, 'id' => $i + 1];

            if ($settled || $totalPaid >= $cum) {
                $state = 'pagada';
                $paidCount++;
            } elseif (strcmp($d, $asOf) < 0) {
                $state = 'vencida';
                $overdueSince = $overdueSince ?? $d;
            } else {
                $state = 'pendiente';
            }
            $row = ['n' => $i + 1, 'fecha' => $d, 'capital' => $capShare, 'interes' => $int, 'monto' => $amount,
                'acumulado' => $cum, 'estado' => $state];
            if ($state !== 'pagada' && $proxima === null) {
                $row['restante'] = max(0, $cum - $totalPaid);
                $proxima = $row;
            }
            $rows[] = $row;
        }
        return [
            'cuotas' => $rows,
            'pagadas' => $paidCount,
            'proxima' => $proxima,
            'atrasada' => $overdueSince !== null,
            'dias_atraso' => $overdueSince !== null ? max(0, Calculator::days($overdueSince, $asOf)) : 0,
        ];
    }
}
