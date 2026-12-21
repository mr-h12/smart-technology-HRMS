<?php

declare(strict_types=1);

namespace App\Modules\Leave\Domain;

/** A cash-out HR asks for waits for the CEO, who approves or refuses it. */
enum CashoutStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Refused = 'refused';
}
