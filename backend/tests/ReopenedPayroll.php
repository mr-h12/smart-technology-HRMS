<?php

declare(strict_types=1);

namespace Tests;

use App\Modules\Attendance\Domain\Period;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollPeriod;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollSnapshot;

/**
 * An approved period back in open, as HR's reopen left it before the owner made approved final (2026-12-23). The system has no such
 * transition any more: the rows it left (stale snapshots, payments on them, paid differences) must still read right.
 */
final class ReopenedPayroll
{
    public static function of(Period $p): void
    {
        $row = PayrollPeriod::where(['employee_type' => $p->group->value, 'period_start' => $p->start])->where('state', 'approved')->firstOrFail();
        PayrollSnapshot::where('payroll_period_id', $row->getKey())->whereNull('stale_at')->firstOrFail()
            ->update(['outcome' => 'reopened', 'decision_reason' => 'fixture', 'stale_at' => now()]);
        $row->update(['state' => 'open', 'version' => $row->version + 1]);
    }
}
