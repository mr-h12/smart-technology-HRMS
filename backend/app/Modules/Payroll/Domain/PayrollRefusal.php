<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Domain;

/** Why a payroll write or transition was refused; the value is the API error code and the `errors.*` lang key. */
enum PayrollRefusal: string
{
    case PeriodClosed = 'payroll_period_closed';
    case WrongState = 'payroll_wrong_state';
    case PaymentExceedsRemaining = 'payment_exceeds_remaining';
    case PaymentCancelled = 'payment_cancelled';
    case PayslipNetMismatch = 'payslip_net_mismatch';
    case PayslipsNotReady = 'payslips_not_ready';
    case NegativeNet = 'payroll_negative_net';
    case DaysMissing = 'payroll_days_missing';
    case PeriodNotEnded = 'payroll_period_not_ended';

    public function status(): int
    {
        return match ($this) {
            self::PeriodClosed => 423,
            self::WrongState, self::PaymentCancelled, self::PayslipsNotReady => 409,
            self::PaymentExceedsRemaining, self::PayslipNetMismatch, self::NegativeNet, self::DaysMissing, self::PeriodNotEnded => 422,
        };
    }
}
