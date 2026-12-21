<?php

declare(strict_types=1);

namespace App\Modules\Leave\Domain;

/** HR's year-end choice for an employee's remaining balance (owner, 2026-12-13): carry it into the next year, let it lapse, or pay it out. */
enum YearEndChoice: string
{
    case Carry = 'carry';
    case None = 'none';
    case Cashout = 'cashout';
}
