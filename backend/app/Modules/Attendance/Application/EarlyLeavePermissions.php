<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Application;

use App\Modules\Attendance\Domain\AttendanceRefusal;

/**
 * The early-leave permission (إذن انصراف; owner 2026-12-05). Early departure is never deducted automatically (R25): payroll shows it
 * to HR, who deducts by hand. An approved permission takes the minutes from its start to the shift end out of that flag, so they are
 * not deducted (DayRules::beforePermission).
 */
final class EarlyLeavePermissions extends TimePermissions
{
    public const TYPE = 'early';

    protected const SETTING = 'early_leave_permission';

    protected const SIGNABLE = true;

    protected function refusals(): array
    {
        return ['exists' => AttendanceRefusal::EarlyLeavePermissionExists, 'too_long' => AttendanceRefusal::EarlyLeavePermissionTooLong,
            'month_limit' => AttendanceRefusal::EarlyLeavePermissionMonthLimit];
    }
}
