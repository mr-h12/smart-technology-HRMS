<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Domain;

/** Why an attendance write was refused; the value is the API error code and the lang key suffix. */
enum AttendanceRefusal: string
{
    case PeriodLocked = 'period_locked';
    case FutureDate = 'future_date';
    case EmployeeNotActive = 'employee_not_active';
    case MissingDaysUnconfirmed = 'missing_days_unconfirmed';
    case PeriodAlreadyLocked = 'period_already_locked';
    case PeriodNotLocked = 'period_not_locked';
    case LeaveTypeMissing = 'leave_type_missing';
    case TemplateMismatch = 'template_mismatch';
    case UnreadableFile = 'unreadable_file';
    case TooManyRows = 'too_many_rows';
    case SiteNotInReach = 'site_not_in_reach';
    case LeaveNeedsRequest = 'leave_needs_request';
    // the company's leave decision (2026-12-09): a sick day goes through a sick leave request, which holds the medical document
    case SickNeedsRequest = 'sick_needs_request';
    case LeaveDaysBlocked = 'leave_days_blocked';
    case OutsideManagerWindow = 'outside_manager_window';
    case HrDay = 'hr_day';
    case OpenEarlierDay = 'open_earlier_day';
    case OpenDays = 'open_days';
    // the site manager's day (PR #22 review): stable codes for each business refusal, never a field error
    case ClearNotAllowed = 'clear_not_allowed';
    case SiteNotForManager = 'site_not_for_manager';
    case ArrivalRequired = 'arrival_required';
    case DepartureOnly = 'departure_only';
    case CrewOnOtherSite = 'crew_on_other_site';
    case CrewHasDay = 'crew_has_day';
    case CrewMovedHasDay = 'crew_moved_has_day';
    // the site workbook's confirm (W15): the stored days changed since the preview
    case PreviewStale = 'preview_stale';
    // the advances ledger: the day's advance has repayments recorded against its installment plan
    case AdvanceHasRepayments = 'advance_has_repayments';
    case AdvanceScheduleMismatch = 'advance_schedule_mismatch';
    // the advance limit (owner, 2026-12-23): HR's message has the amounts, the site manager's does not
    case AdvanceOverLimit = 'advance_over_limit';
    case AdvanceRequestOverLimit = 'advance_request_over_limit';
    // the fingerprint import: no sheet's row 1 is the device's header
    case NotFingerprintFile = 'not_fingerprint_file';
    // the site manager's sign-off (owner, 2026-12-02): a signed period is HR's; signing waits for the period's last day and complete days
    case SignedPeriod = 'signed_period';
    case SignoffTooEarly = 'signoff_too_early';
    case SignoffIncomplete = 'signoff_incomplete';
    // the late permission (owner 2026-12-04): one a day, and the two limits of the settings
    case LatePermissionExists = 'late_permission_exists';
    case LatePermissionTooLong = 'late_permission_too_long';
    case LatePermissionMonthLimit = 'late_permission_month_limit';
    case EarlyLeavePermissionExists = 'early_leave_permission_exists';
    case EarlyLeavePermissionTooLong = 'early_leave_permission_too_long';
    case EarlyLeavePermissionMonthLimit = 'early_leave_permission_month_limit';

    public function status(): int
    {
        return match ($this) {
            self::PeriodAlreadyLocked, self::LeaveDaysBlocked, self::PreviewStale, self::AdvanceHasRepayments, self::LatePermissionExists, self::EarlyLeavePermissionExists => 409,
            self::PeriodLocked => 423,
            self::FutureDate, self::EmployeeNotActive, self::MissingDaysUnconfirmed, self::PeriodNotLocked, self::LeaveTypeMissing,
            self::TemplateMismatch, self::UnreadableFile, self::TooManyRows, self::SiteNotInReach, self::LeaveNeedsRequest, self::SickNeedsRequest,
            self::OutsideManagerWindow, self::HrDay, self::OpenEarlierDay, self::OpenDays, self::ClearNotAllowed, self::SiteNotForManager,
            self::ArrivalRequired, self::DepartureOnly, self::CrewOnOtherSite, self::CrewHasDay, self::CrewMovedHasDay, self::NotFingerprintFile,
            self::SignedPeriod, self::SignoffTooEarly, self::SignoffIncomplete,
            self::LatePermissionTooLong, self::LatePermissionMonthLimit, self::EarlyLeavePermissionTooLong, self::EarlyLeavePermissionMonthLimit,
            self::AdvanceScheduleMismatch, self::AdvanceOverLimit, self::AdvanceRequestOverLimit => 422,
        };
    }
}
