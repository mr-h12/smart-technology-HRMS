<?php

declare(strict_types=1);

namespace App\Modules\Custody\Domain;

/**
 * The kinds seeded with the register. HR adds, renames and stops kinds from Settings (owner 2026-12-09, س5). Custody is things only,
 * with no cash custody (owner 2026-12-14). One code keeps its behaviour: a mobile line needs its number (the receipt
 * «استلام خط موبايل» prints it).
 */
enum BuiltInCustodyKind: string
{
    case MobileLine = 'mobile_line';
    case MobilePhone = 'mobile_phone';
    case Laptop = 'laptop';
    case Tool = 'tool';
    case Vehicle = 'vehicle';
    case Document = 'document';
    case Other = 'other';
}
