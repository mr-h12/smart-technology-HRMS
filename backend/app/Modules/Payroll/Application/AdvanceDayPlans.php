<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Application;

use App\Modules\Attendance\Domain\AttendanceRefusal;
use App\Modules\Attendance\Domain\AttendanceRefused;
use App\Modules\Attendance\Domain\Period;
use App\Modules\Attendance\Infrastructure\Eloquent\AttendanceDay;
use App\Modules\Payroll\Infrastructure\Eloquent\AdvanceInstallment;
use App\Modules\Payroll\Infrastructure\Eloquent\AdvanceRepayment;
use App\Modules\Payroll\Infrastructure\Eloquent\EmployeeAdvance;
use App\Modules\Payroll\Infrastructure\PayrollGuard;
use App\Support\Money\Decimal;
use WeakMap;

/**
 * Keeps a day advance's installment plan in step with its day (spec 2026-11-28, "The plan follows the day"). Runs inside the day write's
 * transaction, on the AttendanceDay saving and deleting events: it never creates a plan row, drops the plan when the advance goes, and
 * refuses (409) a drop or a cut below what was repaid. A plan with stored installments pins the day's amount to their sum (#187, owner
 * 2026-12-16): any other amount but none is refused (422); HR changes both through AdvanceWrites::setInstallments' day amount.
 * A restored day (the attendance lock) has no plan row left, so it passes.
 */
final class AdvanceDayPlans
{
    /** @var WeakMap<AttendanceDay, array<string, array{period: Period, amount: numeric-string}>>|null the deductions before a planned day's write, per day model */
    private static ?WeakMap $before = null;

    public function __construct(private readonly AdvanceLedger $ledger) {}

    /** After the day is written: a lowered or cleared advance may not leave an Advances override above what is owed. */
    public function settled(AttendanceDay $day, bool $deleted = false): void
    {
        [$old, $new] = $this->amounts($day, $deleted);
        if (bccomp($old, '0', 6) > 0 && bccomp($new, $old, 6) < 0) {
            AdvanceWrites::lock((string) $day->employee_id);
            $this->ledger->assertOverridesWithinBalance((string) $day->employee_id);
        }
        $before = self::$before[$day] ?? null;
        if ($before !== null) {
            unset(self::$before[$day]);
            AdvanceLedger::assertChangedPeriodsOpen($before, $this->ledger->deductionsByPeriod((string) $day->employee_id), PayrollGuard::assertOpen(...));
        }
    }

    /** @return array{numeric-string, numeric-string} */
    private function amounts(AttendanceDay $day, bool $deleting): array
    {
        $old = Decimal::of((string) ($day->getOriginal('advance_amount') ?? '0'), 'advance_amount');

        return [$old, $deleting ? '0' : Decimal::of((string) ($day->getAttribute('advance_amount') ?? '0'), 'advance_amount')];
    }

    public function follow(AttendanceDay $day, bool $deleting = false): void
    {
        [$old, $new] = $this->amounts($day, $deleting);
        if (! $day->exists || bccomp($old, '0', 6) <= 0 || bccomp($new, $old, 6) === 0) {
            return;
        }
        $employeeId = (string) $day->employee_id;
        AdvanceWrites::lock($employeeId);
        $plan = EmployeeAdvance::where(['employee_id' => $employeeId, 'source' => 'day', 'date' => (string) $day->date])->first();
        if ($plan === null) {
            return;
        }
        if (bccomp($new, '0', 6) > 0) {
            $rows = AdvanceInstallment::where('advance_id', $plan->id)->pluck('amount');
            $sum = '0';
            foreach ($rows as $amount) {
                $sum = bcadd($sum, Decimal::of((string) $amount, 'amount'), 6);
            }
            if ($rows->isNotEmpty() && bccomp($sum, $new, 6) !== 0) {
                throw AttendanceRefused::because(AttendanceRefusal::AdvanceScheduleMismatch);
            }
        }
        // A plan row means the amount is spread over later periods: settled() compares them after the day row is written.
        self::$before ??= new WeakMap;
        self::$before[$day] = $this->ledger->deductionsByPeriod($employeeId);
        if (bccomp($new, $old, 6) > 0) {
            return;
        }
        $repaid = '0';
        foreach (AdvanceRepayment::where('advance_id', $plan->id)->pluck('amount') as $amount) {
            $repaid = bcadd($repaid, Decimal::of((string) $amount, 'amount'), 6);
        }
        if (bccomp($repaid, '0', 6) > 0 && bccomp($new, $repaid, 6) < 0) {
            throw AttendanceRefused::because(AttendanceRefusal::AdvanceHasRepayments);
        }
        if (bccomp($new, '0', 6) === 0) {
            AdvanceWrites::remove($plan, __('errors.advance_removed_from_day', [], 'ar'));
        }
    }
}
