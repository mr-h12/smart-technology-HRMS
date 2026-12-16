<?php

declare(strict_types=1);

namespace App\Modules\Leave\Domain;

/** Why a leave request was refused; the value is the API error code and the lang key under leave.refusal. */
enum LeaveRefusal: string
{
    case DayLaborer = 'leave_day_laborer';
    case Overlap = 'leave_overlap';
    case NoDays = 'leave_no_days';
    case CrossesYear = 'leave_crosses_year';
    case TooLong = 'leave_too_long';
    case NotInReach = 'site_not_in_reach';
    case DaysBlocked = 'leave_days_blocked';
    case CancelBlocked = 'leave_cancel_blocked';
    case DaysReplaced = 'leave_days_replaced';
    case EmployeeHasOpenRequests = 'leave_employee_has_open_requests';
    case YearBeforeFirst = 'leave_year_before_first';
    case YearClosed = 'leave_year_closed';
    case YearHasPendingCashouts = 'leave_year_pending_cashouts';
    case DecisionLocked = 'leave_decision_locked';
    case CashoutNotEligible = 'leave_cashout_not_eligible';
    case CashoutNoDays = 'leave_cashout_no_days';
    case CashoutNoDayValue = 'leave_cashout_no_day_value';
    case CashoutOwnRequest = 'leave_cashout_own_request';
    case DaysOverBalance = 'leave_year_days_over_balance';
    // the company's leave decision of 2026-12-09
    case AnnualShortNotice = 'leave_annual_short_notice';
    case SickNeedsDocument = 'leave_sick_needs_document';
    case DocumentNotSick = 'leave_document_not_sick';
    case DocumentType = 'leave_document_type';

    public function status(): int
    {
        return match (true) {
            in_array($this, [self::DaysBlocked, self::DaysReplaced, self::CancelBlocked, self::EmployeeHasOpenRequests, self::YearHasPendingCashouts, self::DecisionLocked], true) => 409,
            $this === self::YearClosed => 423,
            $this === self::CashoutOwnRequest => 403,
            default => 422,
        };
    }
}
