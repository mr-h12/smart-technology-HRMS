<?php

declare(strict_types=1);

namespace App\Modules\Custody\Domain;

/**
 * Where a custody item stands (owner, 2026-12-16, design 2026-12-16-assets). `held` and `in_repair` are open: the employee still answers
 * for the item, and it holds back the clearance and a termination date. The other three close it on a date.
 */
enum CustodyStatus: string
{
    case Held = 'held';
    case InRepair = 'in_repair';
    case Returned = 'returned';
    case Lost = 'lost';
    case Retired = 'retired';

    public function open(): bool
    {
        return $this === self::Held || $this === self::InRepair;
    }

    /** A lost or retired item needs HR's reason. */
    public function needsNote(): bool
    {
        return $this === self::Lost || $this === self::Retired;
    }

    /** @return list<string> */
    public static function closing(): array
    {
        return [self::Returned->value, self::Lost->value, self::Retired->value];
    }
}
