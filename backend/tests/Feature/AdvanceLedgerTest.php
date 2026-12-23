<?php

namespace Tests\Feature;

use App\Modules\Attendance\Domain\Period;
use App\Modules\Attendance\Infrastructure\Eloquent\AttendanceDay;
use App\Modules\Employees\Application\EmployeeRoster;
use App\Modules\Employees\Application\EmployeeService;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Employees\Infrastructure\Eloquent\Employee;
use App\Modules\Payroll\Application\AdvanceLedger;
use App\Modules\Payroll\Application\AdvanceWrites;
use App\Modules\Payroll\Infrastructure\Eloquent\AdvanceInstallment;
use App\Modules\Payroll\Infrastructure\Eloquent\AdvanceRepayment;
use App\Modules\Payroll\Infrastructure\Eloquent\EmployeeAdvance;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollOverride;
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
            [$this->due($e, EmployeeType::Office, '2026-08-26'), $this->due($e, EmployeeType::Office, '2026-09-26'), $this->due($e, EmployeeType::Office, '2026-10-26'), $this->due($e, EmployeeType::Office, '2026-11-26'), $this->due($e, EmployeeType::Office, '2026-12-26')],
        );
    }

    /**
     * A day laborer made a permanent worker inside a half-month: the monthly period holding the change (26 Jan) starts before the day laborer
     * period that comes first (1 Feb), and it still deducts its installment, once, so what is deducted adds up to the advance.
     */
    public function test_a_mid_period_change_to_permanent_worker_deducts_in_its_first_monthly_period(): void
    {
        $e = $this->employee('day_laborer');
        app(EmployeeService::class)->addTypeChange($e, ['type' => 'permanent_worker', 'effective_from' => '2027-02-10', 'first_month_pay' => 'prorated']);
        $this->manual($e, '2027-02-03', '3000', 3);
        $first = Period::startingAt(EmployeeType::PermanentWorker, '2027-01-26');

        $this->assertSame(['1000.000000', '1000.000000', '1000.000000', '0'], [
            $this->due($e, EmployeeType::DayLaborer, '2027-02-01'), $this->due($e, EmployeeType::PermanentWorker, '2027-01-26'),
            $this->due($e, EmployeeType::PermanentWorker, '2027-02-26'), $this->due($e, EmployeeType::PermanentWorker, '2027-03-26'),
        ]);
        $this->assertSame('2000.000000', app(AdvanceLedger::class)->balanceDueAt($e, $first));   // the most HR may override that month's advances to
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

    public function test_a_due_date_in_a_later_period_starts_the_equal_installments_there_for_each_type(): void
    {
        $office = $this->employee('office');
        $engineer = $this->employee('engineer');
        $day = $this->employee('day_laborer');
        $this->dated($office, '2026-12-01', '2027-01-26', '3000', 3);   // 26th to 25th since December
        $this->dated($engineer, '2026-12-01', '2027-01-26', '3000', 3);
        $this->dated($day, '2026-12-01', '2027-01-16', '3000', 3);

        $this->assertSame(['0', '0', '1000.000000', '1000.000000', '1000.000000', '0'], $this->dueRun($office, EmployeeType::Office, ['2026-11-26', '2026-12-26', '2027-01-26', '2027-02-26', '2027-03-26', '2027-04-26']));
        $this->assertSame(['0', '1000.000000', '1000.000000', '1000.000000', '0'], $this->dueRun($engineer, EmployeeType::Engineer, ['2026-12-26', '2027-01-26', '2027-02-26', '2027-03-26', '2027-04-26']));
        $this->assertSame(['0', '1000.000000', '1000.000000', '1000.000000', '0'], $this->dueRun($day, EmployeeType::DayLaborer, ['2027-01-01', '2027-01-16', '2027-02-01', '2027-02-16', '2027-03-01']));
    }

    public function test_dated_rows_sum_to_the_amount_and_a_repayment_shrinks_the_tail(): void
    {
        $e = $this->employee('engineer');
        $a = $this->dated($e, '2026-12-01', '2027-01-26', '100', 3);   // 33.33, 33.33, 33.34

        $this->assertSame(['33.330000', '33.330000', '33.340000'], AdvanceInstallment::where('advance_id', $a->id)->orderBy('due_date')->pluck('amount')->all());
        $this->repay($a, '2027-02-01', '20');   // before the 2nd installment: the 2nd stays 33.33, the last takes what is left (13.34)

        $this->assertSame(['33.330000', '33.330000', '13.340000', '0'], $this->dueRun($e, EmployeeType::Engineer, ['2027-01-26', '2027-02-26', '2027-03-26', '2027-04-26']));
    }

    public function test_installments_cross_a_year_end(): void
    {
        $e = $this->employee('office');
        $this->manual($e, '2026-11-20', '90', 3);

        $this->assertSame(['30.000000', '30.000000', '30.000000'], [
            $this->due($e, EmployeeType::Office, '2026-10-26'), $this->due($e, EmployeeType::Office, '2026-11-26'), $this->due($e, EmployeeType::Office, '2026-12-26'),
        ]);
    }

    public function test_two_advances_due_in_one_period_sum(): void
    {
        $e = $this->employee('office');
        $this->manual($e, '2026-10-02', '100', 2);
        $this->manual($e, '2026-10-20', '60', 1);

        $this->assertSame(['110.000000', '50.000000'], [$this->due($e, EmployeeType::Office, '2026-09-26'), $this->due($e, EmployeeType::Office, '2026-10-26')]);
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

        $this->assertSame(['40.000000', '40.000000'], $this->dueRun($e, EmployeeType::Office, ['2026-09-26', '2026-10-26']));
    }

    public function test_a_mid_plan_repayment_re_spreads_over_the_remaining_count(): void
    {
        $e = $this->employee('office');
        $a = $this->manual($e, '2026-10-10', '100', 4);
        $this->repay($a, '2026-11-10', '25');

        // Nov: (75 - 25) / 3 = 16.666666, Dec: 33.333334 / 2, Jan the rest; the installments and the repayment sum to 100.
        $this->assertSame(['25.000000', '16.666666', '16.666667', '16.666667', '0'], $this->dueRun($e, EmployeeType::Office, ['2026-09-26', '2026-10-26', '2026-11-26', '2026-12-26', '2027-01-26']));
    }

    public function test_two_repayments(): void
    {
        $e = $this->employee('office');
        $a = $this->manual($e, '2026-10-10', '100', 4);
        $this->repay($a, '2026-11-05', '10');
        $this->repay($a, '2026-11-12', '15');

        $this->assertSame(['25.000000', '16.666666'], $this->dueRun($e, EmployeeType::Office, ['2026-09-26', '2026-10-26']));
    }

    public function test_a_repayment_clearing_the_balance_zeroes_every_later_installment(): void
    {
        $e = $this->employee('office');
        $a = $this->manual($e, '2026-10-10', '100', 3);
        $this->repay($a, '2026-11-02', '66.666667');

        $this->assertSame(['33.333333', '0', '0'], $this->dueRun($e, EmployeeType::Office, ['2026-09-26', '2026-10-26', '2026-11-26']));
    }

    public function test_a_repayment_dated_on_the_last_day_of_a_period_counts_in_that_period(): void
    {
        $e = $this->employee('office');
        $a = $this->manual($e, '2026-10-10', '100', 2);
        $this->repay($a, '2026-10-25', '10');

        $this->assertSame(['45.000000', '45.000000'], $this->dueRun($e, EmployeeType::Office, ['2026-09-26', '2026-10-26']));
    }

    public function test_deleting_a_repayment_restores_the_schedule(): void
    {
        $e = $this->employee('office');
        $a = $this->manual($e, '2026-10-10', '100', 2);
        $r = $this->repay($a, '2026-10-20', '20');
        $r->delete();

        $this->assertSame(['50.000000', '50.000000'], $this->dueRun($e, EmployeeType::Office, ['2026-09-26', '2026-10-26']));
    }

    /** Office and engineers share the 26th→25th periods (owner, 2026-12-20): the plan just carries on in the new type. */
    public function test_engineer_to_office_mid_plan_continues_in_the_same_periods(): void
    {
        $e = $this->employee('engineer');
        app(EmployeeService::class)->addTypeChange($e, ['type' => 'office', 'effective_from' => '2026-10-26']);
        app(EmployeeService::class)->addPayChange($e, ['effective_from' => '2026-10-26', 'salary' => '9000']);
        $this->manual($e, '2026-10-20', '90', 3);

        $this->assertSame(['30.000000'], $this->dueRun($e, EmployeeType::Engineer, ['2026-09-26']));
        $this->assertSame(['30.000000', '30.000000', '0'], $this->dueRun($e, EmployeeType::Office, ['2026-10-26', '2026-11-26', '2026-12-26']));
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

        $this->assertSame(['30.000000', '30.000000', '30.000000'], $this->dueRun($e, EmployeeType::Office, ['2026-09-26', '2026-10-26', '2026-11-26']));
    }

    public function test_override_lower_than_due_re_spreads(): void
    {
        $e = $this->employee('office');
        $this->manual($e, '2026-10-10', '100', 3);
        $this->override($e, EmployeeType::Office, '2026-09-26', '10');

        $this->assertSame(['45.000000', '45.000000'], $this->dueRun($e, EmployeeType::Office, ['2026-10-26', '2026-11-26']));
    }

    public function test_period_p_own_override_is_not_applied_by_due_for_period(): void
    {
        $e = $this->employee('office');
        $this->manual($e, '2026-10-10', '100', 3);
        $this->override($e, EmployeeType::Office, '2026-09-26', '10');

        $this->assertSame('33.333333', $this->due($e, EmployeeType::Office, '2026-09-26'));
    }

    public function test_override_on_last_installment_carries_to_next_period(): void
    {
        $e = $this->employee('office');
        $this->manual($e, '2026-10-10', '100', 2);
        $this->override($e, EmployeeType::Office, '2026-10-26', '20');

        $this->assertSame(['50.000000', '50.000000', '30.000000', '0'], $this->dueRun($e, EmployeeType::Office, ['2026-09-26', '2026-10-26', '2026-11-26', '2026-12-26']));
    }

    public function test_override_across_two_advances_allocates_oldest_first(): void
    {
        $e = $this->employee('office');
        $this->manual($e, '2026-10-02', '100', 2);   // scheduled 50
        $this->manual($e, '2026-10-05', '60', 2);   // scheduled 30
        $this->override($e, EmployeeType::Office, '2026-09-26', '60');   // the older takes its 50, the younger the 10 left

        $this->assertSame('100.000000', $this->due($e, EmployeeType::Office, '2026-10-26'));   // 50 + 50 left on each
    }

    public function test_override_above_total_due_goes_to_oldest_balances(): void
    {
        $e = $this->employee('office');
        $this->manual($e, '2026-10-02', '100', 2);
        $this->manual($e, '2026-10-05', '60', 2);
        $this->override($e, EmployeeType::Office, '2026-09-26', '100');   // 50 + 30 scheduled, the 20 more to the older: 70 and 30

        $this->assertSame('60.000000', $this->due($e, EmployeeType::Office, '2026-10-26'));   // 30 + 30 left
    }

    public function test_balance_counts_overrides_up_to_its_date(): void
    {
        $e = $this->employee('office');
        $this->manual($e, '2026-10-10', '100', 3);
        $this->override($e, EmployeeType::Office, '2026-09-26', '10');

        $this->assertSame('90.000000', app(AdvanceLedger::class)->ledger($e, '2026-10-31')['balance']);
    }

    public function test_balance_as_of_counts_unended_period_as_owed(): void
    {
        $e = $this->employee('office');
        $this->manual($e, '2026-10-10', '100', 3);

        $this->assertSame(['100.000000', '66.666667'], [app(AdvanceLedger::class)->ledger($e, '2026-10-20')['balance'], app(AdvanceLedger::class)->ledger($e, '2026-11-02')['balance']]);
    }

    public function test_ledger_marks_overridden_period_and_shows_deducted_amount(): void
    {
        $e = $this->employee('office');
        $a = $this->manual($e, '2026-10-10', '100', 3);
        $this->override($e, EmployeeType::Office, '2026-09-26', '10');
        $r = $this->repay($a, '2026-10-12', '5');

        $ledger = app(AdvanceLedger::class)->ledger($e, '2026-11-05');

        $advance = $ledger['advances'][0];
        $this->assertSame([$a->id, 'manual', '2026-10-10', '100.000000', 3, 1, '5.000000', '85.000000'], [$advance['id'], $advance['source'], $advance['date'], $advance['amount'], $advance['installments'], $advance['version'], $advance['repaid'], $advance['balance']]);
        $this->assertSame(['2026-09-26', '2026-10-25', '10.000000', true, 'deducted'], [$advance['schedule'][0]['period_start'], $advance['schedule'][0]['period_end'], $advance['schedule'][0]['deducted'], $advance['schedule'][0]['overridden'], $advance['schedule'][0]['status']]);
        $this->assertSame([2, false, 'due'], [$advance['schedule'][1]['n'], $advance['schedule'][1]['overridden'], $advance['schedule'][1]['status']]);
        $this->assertSame([$r->id, '5.000000'], [$ledger['repayments'][0]['id'], $ledger['repayments'][0]['amount']]);
        $this->assertSame(['85.000000', '2026-11-05'], [$ledger['balance'], $ledger['as_of']]);
    }

    public function test_unplanned_day_advance_joins_the_chain_after_an_override(): void
    {
        $e = $this->employee('day_laborer');
        $this->manual($e, '2026-10-02', '100', 1);
        $this->dayAdvance($e, '2026-10-05', '40');
        $this->override($e, EmployeeType::DayLaborer, '2026-10-01', '100');   // the older takes it all, the day's 40 is carried

        $this->assertSame(['40.000000', '0'], $this->dueRun($e, EmployeeType::DayLaborer, ['2026-10-16', '2026-11-01']));
    }

    public function test_balances_lists_only_employees_who_owe(): void
    {
        $owes = $this->employee('office');
        $this->manual($owes, '2026-10-10', '100', 3);
        $this->manual($this->employee('office'), '2026-10-10', '50', 1);   // its one installment is in a period that has ended

        $rows = app(AdvanceLedger::class)->balances(null);

        $this->assertSame([[$owes, '33.333334']], array_map(fn (array $r) => [$r['employee']['id'], $r['balance']], $rows));
    }

    public function test_balance_due_at_is_the_balance_before_the_periods_own_override(): void
    {
        $e = $this->employee('office');
        $a = $this->manual($e, '2026-10-10', '100', 3);
        $this->override($e, EmployeeType::Office, '2026-09-26', '10');
        $this->override($e, EmployeeType::Office, '2026-10-26', '1');
        $this->repay($a, '2026-11-20', '15');

        $this->assertSame(['100.000000', '75.000000'], [
            app(AdvanceLedger::class)->balanceDueAt($e, Period::startingAt(EmployeeType::Office, '2026-09-26')),
            app(AdvanceLedger::class)->balanceDueAt($e, Period::startingAt(EmployeeType::Office, '2026-10-26')),
        ]);
    }

    public function test_remaining_after_counts_the_override_of_the_period_holding_the_date(): void
    {
        $e = $this->employee('office');
        $a = $this->manual($e, '2026-10-10', '100', 3);
        $this->assertSame([['kind' => 'advance_balance', 'id' => $a->id, 'amount' => '66.666667']], app(AdvanceLedger::class)->remainingAfter($e, '2026-10-20'));

        $this->override($e, EmployeeType::Office, '2026-09-26', '10');

        $this->assertSame([['kind' => 'advance_balance', 'id' => $a->id, 'amount' => '90.000000']], app(AdvanceLedger::class)->remainingAfter($e, '2026-10-20'));
    }

    public function test_remaining_after_count1_advance_is_zero(): void
    {
        $e = $this->employee('office');
        $this->manual($e, '2026-10-10', '100', 1);

        $this->assertSame([], app(AdvanceLedger::class)->remainingAfter($e, '2026-10-20'));
    }

    public function test_a_paid_off_advance_has_no_cells_after_its_last_deduction(): void
    {
        $e = $this->employee('office');
        $this->manual($e, '2026-10-10', '90', 3);
        $this->manual($e, '2027-03-05', '40', 1);   // keeps the walk going long after the first is paid

        $ledger = app(AdvanceLedger::class)->ledger($e, '2027-06-01');

        $this->assertSame([3, 1], [count($ledger['advances'][1]['schedule']), count($ledger['advances'][0]['schedule'])]);
    }

    public function test_an_unplanned_day_advance_has_one_schedule_row(): void
    {
        $e = $this->employee('day_laborer');
        $this->dayAdvance($e, '2026-10-20', '75');
        $this->manual($e, '2026-12-20', '40', 1);

        $ledger = app(AdvanceLedger::class)->ledger($e, '2027-01-31');

        $this->assertSame(1, count($ledger['advances'][1]['schedule']));
    }

    public function test_balances_includes_an_archived_employee_and_skips_a_deleted_one(): void
    {
        $archived = $this->employee('office', '2026-01-01', ['termination_date' => '2026-10-31']);
        $this->manual($archived, '2026-10-10', '100', 3);
        $deleted = $this->employee('office');
        $this->manual($deleted, '2026-10-10', '100', 3);
        Employee::find($deleted)->delete();

        $rows = app(AdvanceLedger::class)->balances('2026-10-20');

        $this->assertSame([$archived], array_map(fn (array $r) => $r['employee']['id'], $rows));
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
            app(AdvanceLedger::class)->dueForPeriod(Period::startingAt(EmployeeType::Office, '2026-10-26'), $rows);

            return count(DB::getQueryLog());
        };

        $this->assertSame($count(array_slice($ids, 0, 2)), $count($ids));
    }

    private function manual(string $employeeId, string $date, string $amount, int $installments): EmployeeAdvance
    {
        return EmployeeAdvance::create(['employee_id' => $employeeId, 'source' => 'manual', 'date' => $date, 'amount' => $amount, 'installments' => $installments, 'version' => 1]);
    }

    /** An advance with $n equal dated installments from $due (the rows the writer stores: cents truncated, the last takes the remainder). */
    private function dated(string $employeeId, string $date, string $due, string $amount, int $n): EmployeeAdvance
    {
        $a = $this->manual($employeeId, $date, $amount, $n);
        app(AdvanceWrites::class)->setPlan($employeeId, (string) $a->id, null, $n, 1, $due);

        return $a;
    }

    private function repay(EmployeeAdvance $advance, string $date, string $amount): AdvanceRepayment
    {
        return AdvanceRepayment::create(['employee_id' => $advance->employee_id, 'advance_id' => $advance->id, 'date' => $date, 'amount' => $amount, 'version' => 1]);
    }

    private function override(string $employeeId, EmployeeType $group, string $start, string $amount): void
    {
        PayrollOverride::create([
            'employee_id' => $employeeId, 'employee_type' => $group->value, 'period_start' => $start, 'component' => 'advances',
            'amount' => $amount, 'reason' => 'test', 'computed_at_override' => '0', 'version' => 1,
        ]);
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
