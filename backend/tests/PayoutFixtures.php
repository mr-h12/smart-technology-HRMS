<?php

namespace Tests;

use App\Modules\Attendance\Application\AttendanceLocks;
use App\Modules\Attendance\Domain\Period;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Payroll\Application\PayrollClose;
use App\Modules\Payroll\Application\PayrollSheet;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollPeriod;
use Illuminate\Support\Facades\DB;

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
     * $count employees are made (all with the same pinned net); the second element is the first one's id, the third lists them all.
     *
     * @return array{0: Period, 1: string, 2: list<string>} the period, the first employee's id, every employee's id (by creation)
     */
    protected function payoutPeriod(string $net = '1000.000000', int $count = 1): array
    {
        $ids = array_map(fn () => $this->employee('engineer'), range(1, $count));
        $p = Period::startingAt(EmployeeType::Engineer, '2026-09-26');
        app(AttendanceLocks::class)->lock($p->group, $p->start, true);
        foreach ($ids as $id) {
            app(PayrollSheet::class)->addOverride($p, $id, 'net', $net, 'fixture');
        }
        app(PayrollClose::class)->close($p, null);
        app(PayrollClose::class)->approve($p, 1);

        return [$p, $ids[0], $ids];
    }

    /** Makes the employee a line of no sheet of the period: its only type change becomes office, so the next close leaves it out. */
    protected function dropFromSheet(string $employeeId): void
    {
        DB::table('employee_type_changes')->where('employee_id', $employeeId)->update(['type' => 'office']);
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
