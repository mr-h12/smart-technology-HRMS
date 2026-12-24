<?php

namespace Tests\Feature;

use App\Modules\Attendance\Application\AttendanceLocks;
use App\Modules\Attendance\Domain\Period;
use App\Modules\Attendance\Infrastructure\Eloquent\AttendanceDay;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Payroll\Application\AdvanceRefused;
use App\Modules\Payroll\Application\AdvanceWrites;
use App\Modules\Payroll\Application\PayrollClose;
use App\Modules\Payroll\Domain\PayrollRefusal;
use App\Modules\Payroll\Domain\PayrollRefused;
use App\Modules\Payroll\Infrastructure\Eloquent\AdvanceRepayment;
use App\Modules\Payroll\Infrastructure\Eloquent\EmployeeAdvance;
use App\Support\Database\ConcurrencyConflict;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/** HR's writes to the advances ledger (spec 2026-11-28, "Write rules"): validation, versions, the freeze, audit. */
class AdvanceWritesTest extends TestCase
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

    private function writes(): AdvanceWrites
    {
        return app(AdvanceWrites::class);
    }

    public function test_add_advance_returns_the_ledger_and_audits_the_creation(): void
    {
        $e = $this->employee('office');

        $ledger = $this->writes()->addAdvance($e, '2026-10-10', '100', 3, 'note');

        $a = $ledger['advances'][0];
        $this->assertSame(['manual', '100.000000', 3, 1, '33.333334'], [$a['source'], $a['amount'], $a['installments'], $a['version'], $ledger['balance']]);
        $audit = DB::table('audit_log')->where('entity_type', 'employee_advances')->where('entity_id', $a['id'])->first();
        $this->assertSame('CREATED', $audit->event);
        $this->assertNull($audit->old_values);
        $this->assertSame(0, bccomp('100', json_decode($audit->new_values, true)['amount'], 6));
    }

    public function test_a_date_outside_the_employment_is_not_employed(): void
    {
        $e = $this->employee('office', '2026-03-01', ['termination_date' => '2026-10-31']);

        foreach (['2026-02-28', '2026-11-01'] as $date) {
            try {
                $this->writes()->addAdvance($e, $date, '100', 1, null);
                $this->fail("{$date} was accepted");
            } catch (AdvanceRefused $r) {
                $this->assertSame('employee_not_employed', $r->reason);
            }
        }
        $this->assertSame(0, EmployeeAdvance::count());
    }

    public function test_a_future_date_is_refused(): void
    {
        $e = $this->employee('office');

        $this->expectException(AdvanceRefused::class);
        $this->expectExceptionMessage('date_out_of_range');
        $this->writes()->addAdvance($e, '2026-12-02', '100', 1, null);
    }

    public function test_plan_on_a_day_advance_creates_the_row_and_one_installment_deletes_it(): void
    {
        $e = $this->employee('day_laborer');
        $this->dayAdvance($e, '2026-10-20', '300');

        $ledger = $this->writes()->setPlan($e, null, '2026-10-20', 3, null);

        $this->assertSame([3, 1], [$ledger['advances'][0]['installments'], $ledger['advances'][0]['version']]);
        $id = $ledger['advances'][0]['id'];
        $this->assertSame('CREATED', DB::table('audit_log')->where('entity_id', $id)->value('event'));

        $ledger = $this->writes()->setPlan($e, $id, null, 1, 1);

        $this->assertNull($ledger['advances'][0]['id']);
        $this->assertSame(['CREATED', 'DELETED'], DB::table('audit_log')->where('entity_id', $id)->orderBy('occurred_at')->orderBy('id')->pluck('event')->all());
    }

    public function test_plan_on_a_day_without_an_advance_is_not_found(): void
    {
        $e = $this->employee('day_laborer');

        $this->expectException(ModelNotFoundException::class);
        $this->writes()->setPlan($e, null, '2026-10-20', 3, null);
    }

    public function test_plan_on_a_manual_advance_changes_installments_and_bumps_the_version(): void
    {
        $e = $this->employee('office');
        $a = $this->writes()->addAdvance($e, '2026-10-10', '100', 3, null)['advances'][0];

        $ledger = $this->writes()->setPlan($e, $a['id'], null, 2, 1);

        $this->assertSame([2, 2], [$ledger['advances'][0]['installments'], $ledger['advances'][0]['version']]);
    }

    public function test_a_stale_version_is_a_conflict(): void
    {
        $e = $this->employee('office');
        $a = $this->writes()->addAdvance($e, '2026-10-10', '100', 3, null)['advances'][0];
        $this->writes()->setPlan($e, $a['id'], null, 2, 1);

        $this->expectException(ConcurrencyConflict::class);
        $this->writes()->setPlan($e, $a['id'], null, 4, 1);
    }

    public function test_the_second_first_plan_on_one_day_advance_loses(): void
    {
        $e = $this->employee('day_laborer');
        $this->dayAdvance($e, '2026-10-20', '300');
        $this->writes()->setPlan($e, null, '2026-10-20', 3, null);

        $this->expectException(ConcurrencyConflict::class);
        $this->writes()->setPlan($e, null, '2026-10-20', 2, null);   // also read the day with no row
    }

    public function test_a_repayment_lowers_the_balance_and_is_audited(): void
    {
        $e = $this->employee('office');
        $a = $this->writes()->addAdvance($e, '2026-10-10', '100', 2, null)['advances'][0];

        $ledger = $this->writes()->addRepayment($e, $a['id'], null, '2026-10-20', '30', 'cash');

        $this->assertSame(['35.000000', '30.000000', '30.000000'], [$ledger['advances'][0]['schedule'][0]['amount'], $ledger['advances'][0]['repaid'], $ledger['repayments'][0]['amount']]);
        $this->assertSame('CREATED', DB::table('audit_log')->where('entity_type', 'advance_repayments')->where('entity_id', $ledger['repayments'][0]['id'])->value('event'));
    }

    public function test_a_repayment_against_a_day_advance_creates_its_plan_row(): void
    {
        $e = $this->employee('day_laborer');
        $this->dayAdvance($e, '2026-10-20', '300');

        $ledger = $this->writes()->addRepayment($e, null, '2026-10-20', '2026-10-25', '50', null);

        $this->assertSame([1, 1, '250.000000', '50.000000'], [$ledger['advances'][0]['installments'], $ledger['advances'][0]['version'], $ledger['advances'][0]['schedule'][0]['amount'], $ledger['advances'][0]['repaid']]);
    }

    public function test_a_repayment_above_the_balance_is_refused_and_writes_nothing(): void
    {
        $e = $this->employee('office');
        $a = $this->writes()->addAdvance($e, '2026-10-10', '100', 2, null)['advances'][0];

        try {
            $this->writes()->addRepayment($e, $a['id'], null, '2026-10-20', '100.000001', null);
            $this->fail('accepted');
        } catch (AdvanceRefused $r) {
            $this->assertSame(['repayment_exceeds_balance', 422], [$r->reason, $r->status]);
        }
        $this->assertSame(0, AdvanceRepayment::count());
    }

    public function test_an_advance_is_not_repaid_twice_by_a_repayment_dated_before_another(): void
    {
        $e = $this->employee('office');
        $a = $this->writes()->addAdvance($e, '2026-11-01', '1000', 1, null)['advances'][0];
        $this->writes()->addRepayment($e, $a['id'], null, '2026-11-20', '700', null);

        // 1000 is owed on the 10th, but 700 of it came in on the 20th
        try {
            $this->writes()->addRepayment($e, $a['id'], null, '2026-11-10', '300.01', null);
            $this->fail('accepted');
        } catch (AdvanceRefused $r) {
            $this->assertSame('repayment_exceeds_balance', $r->reason);
        }
        $this->assertSame(1, AdvanceRepayment::count());

        $ledger = $this->writes()->addRepayment($e, $a['id'], null, '2026-11-10', '300', null);
        $this->assertSame('0.000000', $ledger['balance']);
    }

    public function test_a_later_plan_cannot_raise_the_deductions_above_what_repayments_left(): void
    {
        $e = $this->employee('office');
        $a = $this->writes()->addAdvance($e, '2026-10-10', '1000', 4, null)['advances'][0];
        $this->writes()->addRepayment($e, $a['id'], null, '2026-11-30', '500', null);   // October and November deduct the other 500

        try {
            $this->writes()->setPlan($e, $a['id'], null, 1, $a['version']);
            $this->fail('accepted');
        } catch (AdvanceRefused $r) {
            $this->assertSame('advance_overpaid', $r->reason);
        }
        $this->assertSame(4, EmployeeAdvance::findOrFail($a['id'])->installments);
        // a longer plan deducts less, so it stays free
        $this->assertSame(5, $this->writes()->setPlan($e, $a['id'], null, 5, $a['version'])['advances'][0]['installments']);
    }

    public function test_an_advance_already_overpaid_can_still_be_put_right(): void
    {
        $e = $this->employee('office');
        $a = $this->writes()->addAdvance($e, '2026-11-01', '1000', 1, null)['advances'][0];
        foreach (['2026-11-10' => '1000', '2026-11-20' => '700', '2026-11-21' => '100'] as $date => $amount) {   // as recorded before the rule
            AdvanceRepayment::create(['employee_id' => $e, 'advance_id' => $a['id'], 'date' => $date, 'amount' => $amount, 'version' => 1]);
        }
        $extra = AdvanceRepayment::where('amount', '700')->firstOrFail();

        $this->writes()->deleteRepayment($e, (string) $extra->id, 'x', 1);   // still 100 over, but less than before

        $this->assertSame(2, AdvanceRepayment::count());
    }

    /** A late entry for a period whose payroll is still open: the deduction makes room for the cash. */
    public function test_a_backdated_repayment_still_replaces_an_open_periods_deduction(): void
    {
        $e = $this->employee('office');
        $a = $this->writes()->addAdvance($e, '2026-10-10', '1000', 1, null)['advances'][0];

        $ledger = $this->writes()->addRepayment($e, $a['id'], null, '2026-10-20', '1000', null);

        $this->assertSame(['0.000000', '0.000000'], [$ledger['balance'], $ledger['advances'][0]['schedule'][0]['deducted']]);
    }

    public function test_a_repayment_dated_before_the_advance_or_in_the_future_is_refused(): void
    {
        $e = $this->employee('office');
        $a = $this->writes()->addAdvance($e, '2026-10-10', '100', 2, null)['advances'][0];

        foreach (['2026-10-09', '2026-12-02'] as $date) {
            try {
                $this->writes()->addRepayment($e, $a['id'], null, $date, '10', null);
                $this->fail("{$date} was accepted");
            } catch (AdvanceRefused $r) {
                $this->assertSame('date_out_of_range', $r->reason);
            }
        }
    }

    public function test_an_advance_with_repayments_cannot_be_deleted_until_they_are(): void
    {
        $e = $this->employee('office');
        $a = $this->writes()->addAdvance($e, '2026-10-10', '100', 2, null)['advances'][0];
        $r = $this->writes()->addRepayment($e, $a['id'], null, '2026-10-20', '30', null)['repayments'][0];

        try {
            $this->writes()->deleteAdvance($e, $a['id'], 'mistake', 1);
            $this->fail('deleted');
        } catch (AdvanceRefused $x) {
            $this->assertSame('advance_has_repayments', $x->reason);
        }

        $this->writes()->deleteRepayment($e, $r['id'], 'wrong', 1);
        $ledger = $this->writes()->deleteAdvance($e, $a['id'], 'mistake', 1);

        $this->assertSame([[], '0'], [$ledger['advances'], $ledger['balance']]);
    }

    public function test_deleting_a_repayment_restores_the_schedule_and_audits_the_reason(): void
    {
        $e = $this->employee('office');
        $a = $this->writes()->addAdvance($e, '2026-10-10', '100', 2, null)['advances'][0];
        $r = $this->writes()->addRepayment($e, $a['id'], null, '2026-10-20', '20', null)['repayments'][0];

        $ledger = $this->writes()->deleteRepayment($e, $r['id'], 'entered twice', 1);

        $this->assertSame([[], '50.000000'], [$ledger['repayments'], $ledger['advances'][0]['schedule'][0]['amount']]);
        $events = DB::table('audit_log')->where('entity_id', $r['id'])->orderBy('occurred_at')->orderBy('id')->get();
        $this->assertSame(['CREATED', 'UPDATED', 'DELETED'], $events->pluck('event')->all());
        $this->assertSame('entered twice', json_decode($events[1]->new_values, true)['delete_reason']);
    }

    public function test_a_stale_version_on_a_delete_is_a_conflict(): void
    {
        $e = $this->employee('office');
        $a = $this->writes()->addAdvance($e, '2026-10-10', '100', 2, null)['advances'][0];

        $this->expectException(ConcurrencyConflict::class);
        $this->writes()->deleteAdvance($e, $a['id'], 'x', 7);
    }

    public function test_a_plan_change_altering_a_frozen_periods_installment_is_423_and_writes_nothing(): void
    {
        $e = $this->employee('office');
        $a = $this->writes()->addAdvance($e, '2026-10-10', '90', 3, null)['advances'][0];
        $this->freezeOctober();

        try {
            $this->writes()->setPlan($e, $a['id'], null, 2, 1);   // October's 30 would become 45
            $this->fail('accepted');
        } catch (PayrollRefused $r) {
            $this->assertSame(PayrollRefusal::PeriodClosed, $r->reason);
        }
        $this->assertSame([3, 1], [EmployeeAdvance::find($a['id'])->installments, EmployeeAdvance::find($a['id'])->version]);
    }

    public function test_a_repayment_leaving_the_frozen_periods_untouched_passes(): void
    {
        $e = $this->employee('office');
        $a = $this->writes()->addAdvance($e, '2026-10-10', '90', 3, null)['advances'][0];
        $this->freezeOctober();

        $ledger = $this->writes()->addRepayment($e, $a['id'], null, '2026-11-20', '10', null);

        $this->assertSame('10.000000', $ledger['repayments'][0]['amount']);
    }

    public function test_a_repayment_dated_inside_a_frozen_period_is_423(): void
    {
        $e = $this->employee('office');
        $a = $this->writes()->addAdvance($e, '2026-10-10', '90', 3, null)['advances'][0];
        $this->freezeOctober();

        $this->expectException(PayrollRefused::class);
        $this->writes()->addRepayment($e, $a['id'], null, '2026-10-20', '10', null);
    }

    /** Locks October's attendance and closes its payroll: the ledger's freeze is the payroll lock. */
    private function freezeOctober(): void
    {
        $p = Period::startingAt(EmployeeType::Office, '2026-09-26');
        app(AttendanceLocks::class)->lock($p->group, $p->start, true);
        app(PayrollClose::class)->close($p, null);
    }

    private function dayAdvance(string $employeeId, string $date, string $amount): AttendanceDay
    {
        return AttendanceDay::create([
            'employee_id' => $employeeId, 'date' => $date, 'site_id' => $this->site, 'in_time' => '08:00', 'out_time' => '17:00',
            'source' => 'entered', 'version' => 1, 'advance_amount' => $amount,
        ]);
    }
}
