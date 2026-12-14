<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Domain;

use App\Modules\Employees\Domain\EmployeeType;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * One group's attendance period, as inclusive Y-m-d calendar dates: engineers and permanent workers the 26th to the 25th, day laborers the
 * 1st–15th or the 16th to month end, office a calendar month until November 2026, then the 26th to the 25th (owner decision 2026-12-14;
 * the bridge 1–25 December 2026 is paid as a full month).
 */
final readonly class Period
{
    /** First day office staff leave calendar months; the first period is the bridge from here to the 25th. */
    private const OFFICE_26_25_FROM = '2026-12-01';

    public function __construct(public EmployeeType $group, public string $start, public string $end) {}

    public static function containing(EmployeeType $group, string $date): self
    {
        $d = self::parse($date);
        $day = (int) $d->format('j');
        $month = $d->modify('first day of this month');
        $from26 = $group === EmployeeType::Engineer || $group === EmployeeType::PermanentWorker
            || ($group === EmployeeType::Office && $date >= self::OFFICE_26_25_FROM);

        if ($from26) {
            $start = ($day >= 26 ? $month : $month->modify('-1 month'))->modify('+25 days');
            $end = $start->modify('+1 month -1 day');
            if ($group === EmployeeType::Office && $start->format('Y-m-d') < self::OFFICE_26_25_FROM) {
                $start = self::parse(self::OFFICE_26_25_FROM);
            }
        } elseif ($group === EmployeeType::DayLaborer) {
            $start = $day <= 15 ? $month : $month->modify('+15 days');
            $end = $day <= 15 ? $month->modify('+14 days') : $month->modify('last day of this month');
        } else {
            $start = $month;
            $end = $month->modify('last day of this month');
        }

        return new self($group, $start->format('Y-m-d'), $end->format('Y-m-d'));
    }

    public static function startingAt(EmployeeType $group, string $start): self
    {
        $period = self::containing($group, $start);
        if ($period->start !== $start) {
            throw new InvalidArgumentException("{$start} is not the start of a {$group->value} period.");
        }

        return $period;
    }

    public function previous(): self
    {
        return self::containing($this->group, self::parse($this->start)->modify('-1 day')->format('Y-m-d'));
    }

    public function next(): self
    {
        return self::containing($this->group, self::parse($this->end)->modify('+1 day')->format('Y-m-d'));
    }

    /** @return list<string> */
    public function days(): array
    {
        $days = [];
        for ($d = self::parse($this->start); $d->format('Y-m-d') <= $this->end; $d = $d->modify('+1 day')) {
            $days[] = $d->format('Y-m-d');
        }

        return $days;
    }

    public function contains(string $date): bool
    {
        return $this->start <= $date && $date <= $this->end;
    }

    private static function parse(string $date): DateTimeImmutable
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($d === false || $d->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException("{$date} is not a Y-m-d date.");
        }

        return $d;
    }
}
