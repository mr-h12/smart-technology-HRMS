<?php

namespace Tests;

use App\Modules\Attendance\Application\AttendanceLocks;
use App\Modules\Attendance\Domain\Period;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Payroll\Application\PayrollClose;
use App\Modules\Payroll\Application\PayrollSheet;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollPeriod;

/** Payout test setup: an approved engineer period with one employee whose net is pinned. Call `payoutSetUp()` from setUp(). */
trait PayoutFixtures
{
    use AttendanceFixtures;

    protected function payoutSetUp(): void
    {
        $this->cairo('2026-11-05 10:00');
        $this->signIn('hr');
        $this->leaveTypes();
    }

    /**
     * An engineer period (2026-09-26) with one employee, attendance locked, net pinned by an override, closed and approved (version 2).
     *
     * @return array{0: Period, 1: string} the period and the employee's id
     */
    protected function payoutPeriod(string $net = '1000.000000'): array
    {
        $id = $this->employee('engineer');
        $p = Period::startingAt(EmployeeType::Engineer, '2026-09-26');
        app(AttendanceLocks::class)->lock($p->group, $p->start, true);
        app(PayrollSheet::class)->addOverride($p, $id, 'net', $net, 'fixture');
        app(PayrollClose::class)->close($p, null);
        app(PayrollClose::class)->approve($p, 1);

        return [$p, $id];
    }

    /** Reopens the approved period, pins a new net, closes and approves again (version 2 becomes 5). */
    protected function reapprove(Period $p, string $employeeId, string $net): void
    {
        $close = app(PayrollClose::class);
        $sheet = app(PayrollSheet::class);
        $close->reopen($p, $this->periodVersion($p), 'fixture');
        $old = $sheet->employee($p, $employeeId)['components']['net']['override']['id'];
        $sheet->revertOverride($p, $employeeId, $old, 'fixture');
        $sheet->addOverride($p, $employeeId, 'net', $net, 'fixture');
        $close->close($p, $this->periodVersion($p));
        $close->approve($p, $this->periodVersion($p));
    }

    protected function periodVersion(Period $p): int
    {
        return PayrollPeriod::where(['employee_type' => $p->group->value, 'period_start' => $p->start])->value('version');
    }
}
