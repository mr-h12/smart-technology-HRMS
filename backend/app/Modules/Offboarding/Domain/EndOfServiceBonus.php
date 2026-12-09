<?php

declare(strict_types=1);

namespace App\Modules\Offboarding\Domain;

/**
 * The end-of-service bonus the system suggests (CLAUDE.md business rules; the client's «مكافأة نهاية الخدمة»): half a month of the last
 * total wage for each year of service, part years counted by days (owner 2026-12-09: the days after the last full year ÷ 365). The
 * client's paper counts whole years only (1 year and 5 months → 1 year); HR confirms the rule (HR questions sheet, rows 3 and 8). HR edits
 * the figure.
 */
final class EndOfServiceBonus
{
    /**
     * half a month × (full years + extra days ÷ 365), with no intermediate rounding.
     *
     * @param  numeric-string  $monthlyWage
     * @return numeric-string
     */
    public static function suggest(int $fullYears, int $extraDays, string $monthlyWage): string
    {
        $half = bcdiv($monthlyWage, '2', 6);

        return bcadd(bcmul($half, (string) max(0, $fullYears), 6), bcdiv(bcmul($half, (string) max(0, $extraDays), 6), '365', 6), 6);
    }

    /**
     * The service from the hire date to the last day, both counted, and the days after the last full year (`extra_days`).
     *
     * @return array{years: int, months: int, days: int, extra_days: int}
     */
    public static function service(string $hireDate, string $lastDay): array
    {
        $hire = new \DateTimeImmutable($hireDate);
        $end = (new \DateTimeImmutable($lastDay))->modify('+1 day');
        $diff = $hire->diff($end);
        $anniversary = $hire->modify("+{$diff->y} years");

        return ['years' => $diff->y, 'months' => $diff->m, 'days' => $diff->d, 'extra_days' => (int) $anniversary->diff($end)->days];
    }
}
