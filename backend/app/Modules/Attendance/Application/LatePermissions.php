<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Application;

use App\Modules\Attendance\Domain\AttendanceRefusal;

/**
 * The late permission (إذن تأخير; owner 2026-12-04, answers 1أ and س1–س4 أ). Payroll counts lateness only after its end
 * (DayRules::afterPermission).
 */
final class LatePermissions extends TimePermissions
{
    public const TYPE = 'late';

    protected const SETTING = 'late_permission';

    protected function refusals(): array
    {
        return ['exists' => AttendanceRefusal::LatePermissionExists, 'too_long' => AttendanceRefusal::LatePermissionTooLong,
            'month_limit' => AttendanceRefusal::LatePermissionMonthLimit];
    }
}
