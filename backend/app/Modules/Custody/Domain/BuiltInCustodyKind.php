<?php

declare(strict_types=1);

namespace App\Modules\Custody\Domain;

/**
 * The kinds seeded with the register. HR adds, renames and stops kinds from Settings (owner 2026-12-09, س5); these two codes keep
 * their behaviour: a mobile line needs its number (the receipt «استلام خط موبايل» prints it), and cash custody «عهدة مالية» needs its
 * amount (owner 2026-12-09, س4: shown at clearance in the final settlement).
 */
enum BuiltInCustodyKind: string
{
    case MobileLine = 'mobile_line';
    case MobilePhone = 'mobile_phone';
    case Laptop = 'laptop';
    case Tool = 'tool';
    case Vehicle = 'vehicle';
    case Money = 'money';
    case Document = 'document';
    case Other = 'other';
}
