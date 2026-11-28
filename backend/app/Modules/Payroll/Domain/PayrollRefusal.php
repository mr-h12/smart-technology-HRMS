<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Domain;

/** Why a payroll write or transition was refused; the value is the API error code and the `errors.*` lang key. */
enum PayrollRefusal: string
{
    case PeriodClosed = 'payroll_period_closed';
    case WrongState = 'payroll_wrong_state';

    public function status(): int
    {
        return match ($this) {
            self::PeriodClosed => 423,
            self::WrongState => 409,
        };
    }
}
