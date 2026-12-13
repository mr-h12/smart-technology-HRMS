<?php

declare(strict_types=1);

namespace App\Modules\Leave\Domain;

use DateTimeImmutable;

/** The year-end arithmetic (docs/calculations.md §7, "Year end"); the rules come in as arguments, read from settings. */
final class LeaveYearEnd
{
    /** Full years of service from the hire date (Y-m-d) to Dec 31 of $year; null when the hire date is unknown, 0 before it. */
    public static function serviceYears(?string $hireDate, int $year): ?int
    {
        if ($hireDate === null) {
            return null;
        }
        $hired = new DateTimeImmutable($hireDate);
        $end = new DateTimeImmutable(sprintf('%04d-12-31', $year));

        return $hired > $end ? 0 : $hired->diff($end)->y;
    }

    /** The days a carry or a cash-out moves: the remaining balance, never below 0 (an unknown entitlement moves none). */
    public static function days(?int $remaining): int
    {
        return max(0, $remaining ?? 0);
    }

    /**
     * Days × the day value of the employee's type, exact at scale 6 (days are whole).
     *
     * @param  numeric-string  $dayValue
     * @return numeric-string
     */
    public static function cashoutAmount(int $days, string $dayValue): string
    {
        return bcmul((string) $days, $dayValue, 6);
    }
}
