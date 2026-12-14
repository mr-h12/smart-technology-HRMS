<?php

declare(strict_types=1);

namespace App\Modules\Leave\Domain;

/** The yearly leave balance of a monthly employee (docs/calculations.md §7); the rules come in as arguments, read from settings. */
final class LeaveBalance
{
    /** Annual entitlement for $year from the hire date (Y-m-d); null when the hire date is unknown. */
    public static function entitlement(?string $hireDate, int $year, int $underOneYear, int $oneYearPlus): ?int
    {
        if ($hireDate === null) {
            return null;
        }
        if ($hireDate <= sprintf('%04d-01-01', $year - 1)) {
            return $oneYearPlus;
        }
        if ($hireDate < sprintf('%04d-01-01', $year)) {
            return $underOneYear;
        }
        if ($hireDate > sprintf('%04d-12-31', $year)) {
            return 0;
        }
        [, $month, $day] = array_map('intval', explode('-', $hireDate));
        $fullMonths = 12 - $month + ($day === 1 ? 1 : 0);

        return intdiv($underOneYear * $fullMonths, 12);
    }

    /**
     * @param  array{annual: int, casual: int, sick: int, unpaid: int}  $counts  stored attendance days in the year, by leave code
     * @param  int  $carriedIn  «رصيد مُرحَّل»: the days HR carried from the year before; they add to the remaining balance, not the casual cap
     * @return array{entitlement: ?int, carried_in: int, casual_cap: ?int, used: int, casual_used: int, remaining: ?int, casual_remaining: ?int, sick_days: int, unpaid_days: int}
     */
    public static function compute(?int $entitlement, int $casualDays, int $openingUsed, int $openingCasualUsed, array $counts, int $carriedIn = 0): array
    {
        $casualCap = $entitlement === null ? null : min($casualDays, $entitlement);
        $used = $counts['annual'] + $counts['casual'] + $openingUsed;
        $casualUsed = $counts['casual'] + $openingCasualUsed;

        return [
            'entitlement' => $entitlement,
            'carried_in' => $carriedIn,
            'casual_cap' => $casualCap,
            'used' => $used,
            'casual_used' => $casualUsed,
            'remaining' => $entitlement === null ? null : $entitlement + $carriedIn - $used,
            'casual_remaining' => $casualCap === null ? null : $casualCap - $casualUsed,
            'sick_days' => $counts['sick'],
            'unpaid_days' => $counts['unpaid'],
        ];
    }

    /**
     * How many of a request's $days keep their kind; the rest become unpaid (L2). Annual keeps what the remaining balance covers,
     * casual what the smaller of the remaining and the casual balance covers. Sick and unpaid, a null balance or an unknown
     * entitlement keep every day. remaining_after is the remaining balance less the kept days for annual and casual (only they
     * deduct), the remaining balance for sick and unpaid, and null when the remaining balance is unknown.
     *
     * @param  array<string, ?int>|null  $balance  compute()'s result
     * @return array{keep: int, unpaid: int, remaining_after: ?int}
     */
    public static function split(LeaveKind $kind, int $days, ?array $balance): array
    {
        $remaining = $balance['remaining'] ?? null;
        $covered = match (true) {
            $remaining === null, $kind === LeaveKind::Sick, $kind === LeaveKind::Unpaid => $days,
            $kind === LeaveKind::Casual => min($remaining, (int) ($balance['casual_remaining'] ?? 0)),
            default => $remaining,
        };
        $keep = min($days, max(0, $covered));
        $deducted = in_array($kind, [LeaveKind::Annual, LeaveKind::Casual], true) ? $keep : 0;

        return ['keep' => $keep, 'unpaid' => $days - $keep, 'remaining_after' => $remaining === null ? null : $remaining - $deducted];
    }
}
