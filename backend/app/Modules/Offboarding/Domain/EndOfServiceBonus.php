<?php

declare(strict_types=1);

namespace App\Modules\Offboarding\Domain;

/**
 * The end-of-service bonus the system suggests (CLAUDE.md business rules; the client's «مكافأة نهاية الخدمة»): half a month of the last
 * total wage for each FULL year of service; a part year earns nothing (HR answer 4 and owner, 2026-12-13, as the client's paper:
 * 1 year and 5 months → 1 year). HR edits the figure.
 */
final class EndOfServiceBonus
{
    /**
     * half a month × full years, with no intermediate rounding.
     *
     * @param  numeric-string  $monthlyWage
     * @return numeric-string
     */
    public static function suggest(int $fullYears, string $monthlyWage): string
    {
        return bcmul(bcdiv($monthlyWage, '2', 6), (string) max(0, $fullYears), 6);
    }

    /**
     * The service from the hire date to the last day, both counted.
     *
     * @return array{years: int, months: int, days: int}
     */
    public static function service(string $hireDate, string $lastDay): array
    {
        $hire = new \DateTimeImmutable($hireDate);
        $end = (new \DateTimeImmutable($lastDay))->modify('+1 day');
        $diff = $hire->diff($end);

        return ['years' => $diff->y, 'months' => $diff->m, 'days' => $diff->d];
    }
}
