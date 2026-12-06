<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Domain;

use App\Modules\Employees\Domain\EmployeeType;

/** What a day may hold per employee type, and the minutes computed from its times (docs/calculations.md §1–4). Times are HH:MM wall-clock. */
final class DayRules
{
    public const MAX_MINUTES = 960;

    public const FIELDS = [
        'office' => ['in_time', 'out_time'],
        'engineer' => ['in_time', 'out_time', 'late_minutes', 'ot_minutes', 'outside_minutes', 'advance_amount', 'note'],
        'permanent_worker' => ['scheduled_in', 'scheduled_out', 'in_time', 'out_time', 'outside_amount', 'transport', 'advance_amount', 'note'],
        'day_laborer' => ['in_time', 'out_time', 'ot_minutes', 'late_minutes', 'advance_amount', 'note'],
    ];

    public const LEAVE_DAY_FIELDS = ['advance_amount', 'note'];

    /**
     * @param  array{kind: string, outside_alexandria: bool, active: bool}|null  $site
     * @param  array<string, int|string>  $fields  only the non-null values
     * @return list<array{field: string, code: string}>
     */
    public static function violations(EmployeeType $type, ?array $site, array $fields): array
    {
        $violations = [];
        if ($site === null) {
            if ($type !== EmployeeType::Office) {
                $violations[] = ['field' => 'site_id', 'code' => 'site_required'];
            }
        } elseif ($type === EmployeeType::Office && $site['kind'] !== 'leave') {
            $violations[] = ['field' => 'site_id', 'code' => 'site_not_allowed'];
        } elseif (! $site['active']) {
            $violations[] = ['field' => 'site_id', 'code' => 'site_inactive'];
        }

        // Later checks see only the fields that passed field_not_allowed.
        $accepted = [];
        foreach ($fields as $field => $value) {
            if (! self::allows($type, $site, $field, $value)) {
                $violations[] = ['field' => $field, 'code' => 'field_not_allowed'];
            } elseif (self::outOfBounds($field, $value)) {
                $violations[] = ['field' => $field, 'code' => 'out_of_bounds'];
            } else {
                $accepted[$field] = $value;
            }
        }

        $in = $accepted['in_time'] ?? null;
        $out = $accepted['out_time'] ?? null;
        if ($type === EmployeeType::PermanentWorker) {
            // An arrival alone is an open day: the site manager records the departure in the evening (owner, 2026-11-04), and the
            // period lock refuses while a day is still open. A departure needs its arrival.
            if ($in === null && $out !== null) {
                $violations[] = ['field' => 'in_time', 'code' => 'times_need_both'];
            }
        } elseif ($in !== null && $out !== null && self::minutes((string) $out) < self::minutes((string) $in)) {
            $violations[] = ['field' => 'out_time', 'code' => 'out_before_in'];
        }

        return $violations;
    }

    public static function officeLateMinutes(string $in, string $shiftStart, int $graceMinutes): int
    {
        return max(0, self::minutes($in) - self::minutes($shiftStart) - $graceMinutes);
    }

    /**
     * Late never wraps midnight (question 14). Overtime starts at the shift end (question 20): an out time earlier than its
     * in time is the next day, the actual out against the actual in and the scheduled out against the scheduled in (§3).
     *
     * @return array{late: int, ot: int}
     */
    public static function workerMinutes(string $scheduledIn, string $scheduledOut, string $in, string $out): array
    {
        return [
            'late' => self::lateMinutes($scheduledIn, $in),
            'ot' => max(0, self::endMinutes($in, $out) - self::endMinutes($scheduledIn, $scheduledOut)),
        ];
    }

    /** The end in minutes after the start's midnight: an end before the start is the next day (+24 h). */
    public static function endMinutes(string $start, string $end): int
    {
        return self::minutes($end) + (self::minutes($end) < self::minutes($start) ? 1440 : 0);
    }

    /**
     * Whether the type takes this field on this site (null: office present); ignores bounds and the site's active flag.
     *
     * @param  array{kind: string, outside_alexandria: bool, active: bool}|null  $site
     */
    public static function allows(EmployeeType $type, ?array $site, string $field, int|string $value): bool
    {
        if (! in_array($field, self::FIELDS[$type->value], true)) {
            return false;
        }
        if ($site !== null && $site['kind'] === 'leave') {
            return in_array($field, self::LEAVE_DAY_FIELDS, true) || ($field === 'transport' && $value === 'none');
        }

        return ! str_starts_with($field, 'outside_') || ($site['outside_alexandria'] ?? false);
    }

    private static function outOfBounds(string $field, int|string $value): bool
    {
        if (str_ends_with($field, '_minutes')) {
            return $value < 0 || $value > self::MAX_MINUTES;
        }
        if (str_ends_with($field, '_amount')) {
            $amount = (string) $value;

            return ! is_numeric($amount) || bccomp($amount, '0', 6) <= 0;
        }

        return false;
    }

    /**
     * Whether the overtime a site manager records for this type waits for HR's approval (owner, 2026-12-04): a setting per field type,
     * '1' or '0'. Office staff have none (HR types their monthly total, decision 1ج). HR's own entries never wait.
     *
     * @param  array<string, string>  $settings
     */
    public static function overtimeNeedsApproval(string $type, array $settings): bool
    {
        return ($settings['overtime_needs_approval_'.$type] ?? '0') === '1';
    }

    /**
     * The raw late minutes an approved late permission leaves (calculations §0a; owner 2026-12-04): the day starts at the permission's
     * end, so only the minutes after it count, and the grace still applies after. A permission ending at or before the shift start
     * covers nothing.
     */
    public static function afterPermission(int $lateMinutes, ?string $scheduledIn, ?string $permittedUntil): int
    {
        if ($permittedUntil === null || $scheduledIn === null) {
            return $lateMinutes;
        }

        return max(0, $lateMinutes - max(0, self::minutes($permittedUntil) - self::minutes($scheduledIn)));
    }

    /**
     * The early-departure minutes an approved early-leave permission leaves (R25 flag; owner 2026-12-05): the permission covers its
     * start up to the shift end, so only a departure before its start still shows. A permission starting at or after the shift end
     * covers nothing.
     */
    public static function beforePermission(int $earlyMinutes, ?string $scheduledOut, ?string $permittedFrom): int
    {
        if ($permittedFrom === null || $scheduledOut === null) {
            return $earlyMinutes;
        }

        return max(0, $earlyMinutes - max(0, self::minutes($scheduledOut) - self::minutes($permittedFrom)));
    }

    /** Raw late minutes: the arrival after the scheduled start, no grace (calculations §0a subtracts it once at payroll). */
    public static function lateMinutes(string $scheduledIn, string $in): int
    {
        return max(0, self::minutes($in) - self::minutes($scheduledIn));
    }

    /** "HH:MM" (or "HH:MM:SS") → minutes after midnight. */
    public static function minutes(string $time): int
    {
        [$h, $m] = explode(':', $time);

        return (int) $h * 60 + (int) $m;
    }
}
