<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Domain;

/** The advance installment rule and the sharing of an overridden deduction (spec 2026-11-28, "Algorithm" steps 3 and 4). Amounts are decimal strings. */
final class AdvanceSchedule
{
    /**
     * What an advance with $balance left deducts when $remaining installments (this one included) are left: the balance over the count,
     * truncated to 6 decimals, and the whole balance for the last one or past it, so the installments sum to the amount exactly.
     *
     * @param  numeric-string  $balance
     * @return numeric-string
     */
    public static function installment(string $balance, int $remaining): string
    {
        if (bccomp($balance, '0', 6) <= 0) {
            return '0.000000';
        }

        return $remaining > 1 ? bcdiv($balance, (string) $remaining, 6) : bcadd($balance, '0', 6);
    }

    /**
     * Shares the amount deducted ($override) over the advances, already ordered oldest first: each takes up to its scheduled installment,
     * then what is left goes to the same advances in order, each up to its balance after that.
     *
     * @param  numeric-string  $override
     * @param  list<array{id: string, scheduled: numeric-string, balance: numeric-string}>  $advances
     * @return array<string, numeric-string>
     */
    public static function allocate(string $override, array $advances): array
    {
        $left = $override;
        $taken = [];
        foreach ($advances as $a) {
            $take = bccomp($a['scheduled'], $left, 6) < 0 ? $a['scheduled'] : $left;
            $taken[$a['id']] = bcadd($take, '0', 6);
            $left = bcsub($left, $take, 6);
        }
        foreach ($advances as $a) {
            $room = bcsub($a['balance'], $taken[$a['id']], 6);
            $more = bccomp($room, $left, 6) < 0 ? $room : $left;
            if (bccomp($more, '0', 6) > 0) {
                $taken[$a['id']] = bcadd($taken[$a['id']], $more, 6);
                $left = bcsub($left, $more, 6);
            }
        }

        return $taken;
    }
}
