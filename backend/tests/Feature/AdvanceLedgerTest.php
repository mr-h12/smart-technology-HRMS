<?php

namespace Tests\Feature;

use App\Modules\Attendance\Domain\Period;
use App\Modules\Attendance\Infrastructure\Eloquent\AttendanceDay;
use App\Modules\Employees\Application\EmployeeRoster;
use App\Modules\Employees\Application\EmployeeService;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Payroll\Application\AdvanceLedger;
use App\Modules\Payroll\Infrastructure\Eloquent\AdvanceRepayment;
use App\Modules\Payroll\Infrastructure\Eloquent\EmployeeAdvance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/** The advances reader (spec 2026-11-28, "The reader"): what a period deducts, from manual advances, day plans and the days' advances. */
class AdvanceLedgerTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    private string $site;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cairo('2026-12-01 10:00');
        $this->signIn('hr');
        $this->leaveTypes();
        $this->site = $this->workSite();
    }

    public function test_office_100_over_3_across_calendar_months(): void
    {
        $e = $this->employee('office');
        $this->manual($e, '2026-10-10', '100', 3);

        $this->assertSame(
            ['0', '33.333333', '33.333333', '33.333334', '0'],
            [$this->due($e, EmployeeType::Office, '2026-09-01'), $this->due($e, EmployeeType::Office, '2026-10-01'), $this->due($e, EmployeeType::Office, '2026-11-01'), $this->due($e, EmployeeType::Office, '2026-12-01'), $this->due($e, EmployeeType::Office, '2027-01-01')],
        );
    }

    public function test_engineer_installments_cross_the_25th_26th_boundary(): void
    {
        $e = $this->employee('engineer');
        $this->manual($e, '2026-10-25', '100', 2);   // the last day of the 26th Sep to 25th Oct period: the first installment is in it

        $this->assertSame(['50.000000', '50.000000', '0'], [
            $this->due($e, EmployeeType::Engineer, '2026-09-26'), $this->due($e, EmployeeType::Engineer, '2026-10-26'), $this->due($e, EmployeeType::Engineer, '2026-11-26'),
        ]);
    }

    public function test_day_laborer_installments_cross_the_15th_16th_boundary(): void
    {
        $e = $this->employee('day_laborer');
        $this->manual($e, '2026-10-15', '100', 3);

        $this->assertSame(['33.333333', '33.333333', '33.333334', '0'], [
            $this->due($e, EmployeeType::DayLaborer, '2026-10-01'), $this->due($e, EmployeeType::DayLaborer, '2026-10-16'),
            $this->due($e, EmployeeType::DayLaborer, '2026-11-01'), $this->due($e, EmployeeType::DayLaborer, '2026-11-16'),
        ]);
    }

    public function test_installments_cross_a_year_end(): void
    {
        $e = $this->employee('office');
        $this->manual($e, '2026-11-20', '90', 3);

        $this->assertSame(['30.000000', '30.000000', '30.000000'], [
            $this->due($e, EmployeeType::Office, '2026-11-01'), $this->due($e, EmployeeType::Office, '2026-12-01'), $this->due($e, EmployeeType::Office, '2027-01-01'),
        ]);
    }

    public function test_two_advances_due_in_one_period_sum(): void
    {
        $e = $this->employee('office');
        $this->manual($e, '2026-10-02', '100', 2);
        $this->manual($e, '2026-10-20', '60', 1);

        $this->assertSame(['110.000000', '50.000000'], [$this->due($e, EmployeeType::Office, '2026-10-01'), $this->due($e, EmployeeType::Office, '2026-11-01')]);
    }

    public function test_a_day_advance_with_no_row_is_one_payment_in_its_own_period(): void
    {
        $e = $this->employee('day_laborer');
        $this->dayAdvance($e, '2026-10-20', '75');
        $this->dayAdvance($e, '2026-10-22', '25');

        $this->assertSame(['0', '100.000000', '0'], [
            $this->due($e, EmployeeType::DayLaborer, '2026-10-01'), $this->due($e, EmployeeType::DayLaborer, '2026-10-16'), $this->due($e, EmployeeType::DayLaborer, '2026-11-01'),
        ]);
    }

    public function test_a_day_plan_follows_the_days_current_amount(): void
    {
        $e = $this->employee('day_laborer');
        $day = $this->dayAdvance($e, '2026-10-20', '300');
        EmployeeAdvance::create(['employee_id' => $e, 'source' => 'day', 'date' => '2026-10-20', 'installments' => 3, 'version' => 1]);

        $this->assertSame(['100.000000', '100.000000', '100.000000', '0'], $this->dueRun($e, EmployeeType::DayLaborer, ['2026-10-16', '2026-11-01', '2026-11-16', '2026-12-01']));

        $day->update(['advance_amount' => '600']);

        $this->assertSame(['200.000000', '200.000000', '200.000000'], $this->dueRun($e, EmployeeType::DayLaborer, ['2026-10-16', '2026-11-01', '2026-11-16']));
    }

    public function test_a_plan_row_whose_day_holds_no_advance_is_ignored(): void
    {
        $e = $this->employee('day_laborer');
        EmployeeAdvance::create(['employee_id' => $e, 'source' => 'day', 'date' => '2026-10-20', 'installments' => 3, 'version' => 1]);
        $this->dayAdvance($e, '2026-10-21', '90');   // another day's advance, not planned

        $this->assertSame(['90.000000', '0'], $this->dueRun($e, EmployeeType::DayLaborer, ['2026-10-16', '2026-11-01']));
    }

    public function test_a_repayment_in_period_1_lowers_installment_1_itself(): void
    {
        $e = $this->employee('office');
        $a = $this->manual($e, '2026-10-10', '100', 2);
        $this->repay($a, '2026-10-20', '20');

        $this->assertSame(['40.000000', '40.000000'], $this->dueRun($e, EmployeeType::Office, ['2026-10-01', '2026-11-01']));
    }

    public function test_a_mid_plan_repayment_re_spreads_over_the_remaining_count(): void
    {
        $e = $this->employee('office');
        $a = $this->manual($e, '2026-10-10', '100', 4);
        $this->repay($a, '2026-11-10', '25');

        // Nov: (75 - 25) / 3 = 16.666666, Dec: 33.333334 / 2, Jan the rest; the installments and the repayment sum to 100.
        $this->assertSame(['25.000000', '16.666666', '16.666667', '16.666667', '0'], $this->dueRun($e, EmployeeType::Office, ['2026-10-01', '2026-11-01', '2026-12-01', '2027-01-01', '2027-02-01']));
    }

    public function test_two_repayments(): void
    {
        $e = $this->employee('office');
        $a = $this->manual($e, '2026-10-10', '100', 4);
        $this->repay($a, '2026-11-05', '10');
        $this->repay($a, '2026-11-12', '15');

        $this->assertSame(['25.000000', '16.666666'], $this->dueRun($e, EmployeeType::Office, ['2026-10-01', '2026-11-01']));
    }

    public function test_a_repayment_clearing_the_balance_zeroes_every_later_installment(): void
    {
        $e = $this->employee('office');
        $a = $this->manual($e, '2026-10-10', '100', 3);
        $this->repay($a, '2026-11-02', '66.666667');

        $this->assertSame(['33.333333', '0', '0'], $this->dueRun($e, EmployeeType::Office, ['2026-10-01', '2026-11-01', '2026-12-01']));
    }

    public function test_a_repayment_dated_on_the_last_day_of_a_period_counts_in_that_period(): void
    {
        $e = $this->employee('office');
        $a = $this->manual($e, '2026-10-10', '100', 2);
        $this->repay($a, '2026-10-31', '10');

        $this->assertSame(['45.000000', '45.000000'], $this->dueRun($e, EmployeeType::Office, ['2026-10-01', '2026-11-01']));
    }

    public function test_deleting_a_repayment_restores_the_schedule(): void
    {
        $e = $this->employee('office');
        $a = $this->manual($e, '2026-10-10', '100', 2);
        $r = $this->repay($a, '2026-10-20', '20');
        $r->delete();

        $this->assertSame(['50.000000', '50.000000'], $this->dueRun($e, EmployeeType::Office, ['2026-10-01', '2026-11-01']));
    }

    public function test_engineer_to_office_mid_plan_continues_in_calendar_months(): void
    {
        $e = $this->employee('engineer');
        app(EmployeeService::class)->addTypeChange($e, ['type' => 'office', 'effective_from' => '2026-11-01']);
        app(EmployeeService::class)->addPayChange($e, ['effective_from' => '2026-11-01', 'salary' => '9000']);
        $this->manual($e, '2026-10-20', '90', 3);

        $this->assertSame(['30.000000', '30.000000'], $this->dueRun($e, EmployeeType::Engineer, ['2026-09-26', '2026-10-26']));
        $this->assertSame(['30.000000', '0'], $this->dueRun($e, EmployeeType::Office, ['2026-11-01', '2026-12-01']));
    }

    public function test_day_laborer_to_engineer_mid_plan_continues_in_the_new_periods(): void
    {
        $e = $this->employee('day_laborer');
        app(EmployeeService::class)->addTypeChange($e, ['type' => 'engineer', 'effective_from' => '2026-11-26']);
        app(EmployeeService::class)->addPayChange($e, ['effective_from' => '2026-11-26', 'salary' => '9000']);
        $this->manual($e, '2026-11-10', '90', 3);

        $this->assertSame(['30.000000', '30.000000'], $this->dueRun($e, EmployeeType::DayLaborer, ['2026-11-01', '2026-11-16']));
        $this->assertSame(['30.000000'], $this->dueRun($e, EmployeeType::Engineer, ['2026-11-26']));
    }

    public function test_a_leaver_keeps_the_last_type_held(): void
    {
        $e = $this->employee('office', '2026-01-01', ['termination_date' => '2026-10-31']);
        $this->manual($e, '2026-10-10', '90', 3);

        $this->assertSame(['30.000000', '30.000000', '30.000000'], $this->dueRun($e, EmployeeType::Office, ['2026-10-01', '2026-11-01', '2026-12-01']));
    }

    public function test_the_query_count_does_not_grow_with_the_employees(): void
    {
        $ids = [];
        for ($i = 0; $i < 30; $i++) {
            $ids[] = $e = $this->employee('office');
            $this->manual($e, '2026-10-10', '100', 3);
        }
        $count = function (array $subset): int {
            $rows = array_values(array_intersect_key(app(EmployeeRoster::class)->findMany($subset), array_flip($subset)));
            DB::flushQueryLog();
            DB::enableQueryLog();
            app(AdvanceLedger::class)->dueForPeriod(Period::startingAt(EmployeeType::Office, '2026-11-01'), $rows);

            return count(DB::getQueryLog());
        };

        $this->assertSame($count(array_slice($ids, 0, 2)), $count($ids));
    }

    private function manual(string $employeeId, string $date, string $amount, int $installments): EmployeeAdvance
    {
        return EmployeeAdvance::create(['employee_id' => $employeeId, 'source' => 'manual', 'date' => $date, 'amount' => $amount, 'installments' => $installments, 'version' => 1]);
    }

    private function repay(EmployeeAdvance $advance, string $date, string $amount): AdvanceRepayment
    {
        return AdvanceRepayment::create(['employee_id' => $advance->employee_id, 'advance_id' => $advance->id, 'date' => $date, 'amount' => $amount, 'version' => 1]);
    }

    private function dayAdvance(string $employeeId, string $date, string $amount): AttendanceDay
    {
        return AttendanceDay::create([
            'employee_id' => $employeeId, 'date' => $date, 'site_id' => $this->site, 'in_time' => '08:00', 'out_time' => '17:00',
            'source' => 'entered', 'version' => 1, 'advance_amount' => $amount,
        ]);
    }

    private function due(string $employeeId, EmployeeType $group, string $start): string
    {
        $row = app(EmployeeRoster::class)->find($employeeId);

        return app(AdvanceLedger::class)->dueForPeriod(Period::startingAt($group, $start), [$row])[$employeeId];
    }

    /**
     * @param  list<string>  $starts
     * @return list<string>
     */
    private function dueRun(string $employeeId, EmployeeType $group, array $starts): array
    {
        return array_map(fn (string $s) => $this->due($employeeId, $group, $s), $starts);
    }
}
