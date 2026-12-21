<?php

declare(strict_types=1);

namespace App\Modules\Reminders\Domain;

use DateTimeImmutable;

/** Whole-day arithmetic on Y-m-d strings, free of time zones (both ends are calendar dates). */
final class CalendarDays
{
    public static function add(string $date, int $days): string
    {
        return self::parse($date)->modify(($days >= 0 ? '+' : '').$days.' days')->format('Y-m-d');
    }

    /** $to − $from in days; negative when $to is earlier. */
    public static function between(string $from, string $to): int
    {
        $diff = self::parse($from)->diff(self::parse($to));

        return (int) $diff->days * ($diff->invert === 1 ? -1 : 1);
    }

    private static function parse(string $date): DateTimeImmutable
    {
        return DateTimeImmutable::createFromFormat('!Y-m-d', $date) ?: throw new \InvalidArgumentException("Not a Y-m-d date: {$date}");
    }
}
