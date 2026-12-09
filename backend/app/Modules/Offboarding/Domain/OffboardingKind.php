<?php

declare(strict_types=1);

namespace App\Modules\Offboarding\Domain;

/** Why the employment ends: the employee resigned, the company ended it, or a fixed-term contract ran out. */
enum OffboardingKind: string
{
    case Resignation = 'resignation';
    case Termination = 'termination';
    case ContractEnd = 'contract_end';

    public function arabic(): string
    {
        return match ($this) {
            self::Resignation => 'استقالة',
            self::Termination => 'إنهاء خدمة من الشركة',
            self::ContractEnd => 'انتهاء العقد',
        };
    }
}
