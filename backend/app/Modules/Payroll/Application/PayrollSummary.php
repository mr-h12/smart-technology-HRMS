<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Application;

use App\Modules\Attendance\Application\AttendanceGrid;
use App\Modules\Attendance\Domain\Period;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Payroll\Domain\Money;
use App\Support\Money\Decimal;

/**
 * Every group's payroll for one month (D2, #164): the sheet of each period that ENDS in the month (day laborers have two), as the sheet
 * endpoint serves it, plus the sums of net and paid. Period rules stay in Period; the figures stay in PayrollSheet.
 */
final class PayrollSummary
{
    public function __construct(private readonly PayrollSheet $sheet, private readonly AttendanceGrid $grid) {}

    /**
     * @return array{month: string, periods: list<array<string, mixed>>, totals: array{net: string, paid: string}}
     */
    public function month(string $month, ?string $siteId): array
    {
        $periods = [];
        $net = $paid = '0';
        foreach (EmployeeType::cases() as $group) {
            foreach (self::periodsEndingIn($group, $month) as $p) {
                $sheet = $this->sheet->sheet($p, $siteId === null ? null : $this->grid->idsAtSite($p, $siteId, false));
                $net = Money::add($net, Decimal::of($sheet['totals']['net'] ?? '0', 'net'));
                $paid = Money::add($paid, Decimal::of((string) ($sheet['payout']['paid'] ?? '0'), 'paid'));
                $periods[] = ['group' => $group->value, 'period_start' => $p->start, 'period_end' => $p->end, ...$sheet];
            }
        }

        return ['month' => $month, 'periods' => $periods, 'totals' => ['net' => Money::round6($net), 'paid' => Money::round6($paid)]];
    }

    /** @return list<Period> the group's periods whose last day falls in $month (YYYY-MM), by start */
    private static function periodsEndingIn(EmployeeType $group, string $month): array
    {
        $found = [];
        for ($d = 1; $d <= 31 && checkdate((int) substr($month, 5), $d, (int) substr($month, 0, 4)); $d++) {
            $p = Period::containing($group, sprintf('%s-%02d', $month, $d));
            if (str_starts_with($p->end, $month)) {
                $found[$p->start] = $p;
            }
        }
        ksort($found);

        return array_values($found);
    }
}
