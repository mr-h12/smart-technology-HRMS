<?php

namespace Tests\Feature;

use App\Modules\Attendance\Application\AttendanceLocks;
use App\Modules\Attendance\Domain\Period;
use App\Modules\Attendance\Infrastructure\Eloquent\AttendanceDay;
use App\Modules\Employees\Application\EmployeeRoster;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Payroll\Application\AdvanceLedger;
use App\Modules\Payroll\Application\PayrollClose;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/** The per-advance «deduct from salary» switch (B3): off means cash repayment, payroll deducts nothing from the first open period on. */
class AdvanceCashRepaymentTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    private const BASE = '/api/v1/advances';

    protected function setUp(): void
    {
        parent::setUp();
        $this->cairo('2026-12-01 10:00');
        $this->signIn('hr');
        $this->leaveTypes();
        $this->workSite();
    }

    public function test_off_deducts_nothing_in_any_open_period_and_the_balance_is_amount_less_cash(): void
    {
        $e = $this->employee('engineer');
        $a = $this->add($e, ['date' => '2026-11-20', 'amount' => '3000', 'installments' => 3, 'due_date' => '2027-01-26', 'deduct_from_salary' => false])->json('data.advances.0');

        $this->assertFalse($a['deduct_from_salary']);
        $this->assertSame([], $a['schedule']);
        $this->assertSame(['0', '0', '0'], array_map(fn ($s) => $this->due($e, EmployeeType::Engineer, $s), ['2026-12-26', '2027-01-26', '2027-02-26']));
        $r = $this->postJson(self::BASE."/employees/{$e}/repayments", ['advance_id' => $a['id'], 'date' => '2026-12-01', 'amount' => '500'])->assertCreated();
        $this->assertSame('2500.000000', $r->json('data.advances.0.balance'));
    }

    public function test_next_due_is_the_first_unpaid_row_on_or_after_today_when_off_and_null_when_on(): void
    {
        $e = $this->employee('engineer');
        $a = $this->add($e, ['date' => '2026-11-20', 'amount' => '3000', 'installments' => 3, 'due_date' => '2026-12-26', 'deduct_from_salary' => false])->json('data.advances.0');   // 1000 on 26 Dec, 26 Jan, 26 Feb
        $this->assertSame('2026-12-26', $a['next_due']);

        $r = $this->postJson(self::BASE."/employees/{$e}/repayments", ['advance_id' => $a['id'], 'date' => '2026-12-01', 'amount' => '1500'])->assertCreated();
        $this->assertSame('2027-01-26', $r->json('data.advances.0.next_due'));   // the first row is paid, the second half paid

        $open = collect($this->getJson(self::BASE.'/open')->json('data'))->firstWhere('employee.id', $e);
        $this->assertSame(['next_due' => '2027-01-26'], $open['cash_repayment']);

        $r = $this->putJson(self::BASE."/employees/{$e}/plan", ['advance_id' => $a['id'], 'installments' => 3, 'version' => $r->json('data.advances.0.version'), 'deduct_from_salary' => true])->assertOk();
        $this->assertNull($r->json('data.advances.0.next_due'));
        $this->assertTrue($r->json('data.advances.0.deduct_from_salary'));
    }

    public function test_off_after_a_closed_deduction_keeps_that_period_and_stops_from_the_first_open_one_then_on_resumes(): void
    {
        $e = $this->employee('office');
        $a = $this->add($e, ['date' => '2026-10-02', 'amount' => '90', 'installments' => 3, 'due_date' => '2026-10-20'])->json('data.advances.0');   // 30 on 20 Oct, 1 Nov, 1 Dec
        $p = Period::startingAt(EmployeeType::Office, '2026-10-01');
        app(AttendanceLocks::class)->lock($p->group, $p->start, true);
        app(PayrollClose::class)->close($p, null);

        $r = $this->putJson(self::BASE."/employees/{$e}/plan", ['advance_id' => $a['id'], 'installments' => 3, 'version' => $a['version'], 'deduct_from_salary' => false])->assertOk();
        $this->assertSame(['30.000000', '0', '0', '0'], array_map(fn ($s) => $this->due($e, EmployeeType::Office, $s), ['2026-10-01', '2026-11-01', '2026-12-01', '2026-12-26']));
        $this->assertSame('60.000000', $r->json('data.advances.0.balance'));   // the closed 30 counts as repaid; nothing else is deducted

        $r = $this->putJson(self::BASE."/employees/{$e}/plan", ['advance_id' => $a['id'], 'installments' => 3, 'version' => $r->json('data.advances.0.version'), 'deduct_from_salary' => true])->assertOk();
        $this->assertSame(['30.000000', '30.000000', '30.000000'], array_map(fn ($s) => $this->due($e, EmployeeType::Office, $s), ['2026-10-01', '2026-11-01', '2026-12-01']));
        $this->assertSame('30.000000', $r->json('data.advances.0.balance'));   // as of 1 Dec 2026 the Oct and Nov rows are deducted; the Dec one is in a period not yet ended
    }

    public function test_back_on_after_a_closed_period_passed_while_off_resumes_from_the_next_open_period(): void
    {
        $e = $this->employee('office');
        $a = $this->add($e, ['date' => '2026-10-02', 'amount' => '90', 'installments' => 3, 'due_date' => '2026-10-20', 'deduct_from_salary' => false])->json('data.advances.0');
        $this->assertSame('0', $this->due($e, EmployeeType::Office, '2026-11-01'));
        foreach (['2026-10-01', '2026-11-01'] as $start) {   // payroll closes October and November with the advance off: both deduct 0
            $p = Period::startingAt(EmployeeType::Office, $start);
            app(AttendanceLocks::class)->lock($p->group, $p->start, true);
            app(PayrollClose::class)->close($p, null);
        }

        $this->putJson(self::BASE."/employees/{$e}/plan", ['advance_id' => $a['id'], 'installments' => 3, 'version' => $a['version'], 'deduct_from_salary' => true])->assertOk();

        $this->assertSame(['0', '0', '90.000000'], array_map(fn ($s) => $this->due($e, EmployeeType::Office, $s), ['2026-10-01', '2026-11-01', '2026-12-01']));   // closed periods untouched; the tail absorbs the rest
    }

    public function test_a_day_advance_with_no_plan_row_gets_one_to_carry_the_switch(): void
    {
        $e = $this->employee('day_laborer');
        AttendanceDay::create(['employee_id' => $e, 'date' => '2026-11-20', 'site_id' => DB::table('sites')->value('id'), 'in_time' => '08:00', 'out_time' => '17:00', 'source' => 'entered', 'version' => 1, 'advance_amount' => '300']);

        $r = $this->putJson(self::BASE."/employees/{$e}/plan", ['day' => '2026-11-20', 'installments' => 1, 'version' => null, 'deduct_from_salary' => false])->assertOk();

        $this->assertFalse($r->json('data.advances.0.deduct_from_salary'));
        $this->assertSame('0', $this->due($e, EmployeeType::DayLaborer, '2026-12-01'));
        $this->assertSame('300.000000', $r->json('data.advances.0.balance'));
    }

    public function test_the_switch_is_audited_and_needs_payroll_manage(): void
    {
        $e = $this->employee('engineer');
        $a = $this->add($e, ['date' => '2026-11-20', 'amount' => '300', 'installments' => 1])->json('data.advances.0');
        $this->putJson(self::BASE."/employees/{$e}/plan", ['advance_id' => $a['id'], 'installments' => 1, 'version' => 1, 'deduct_from_salary' => false])->assertOk();

        $update = DB::table('audit_log')->where(['entity_type' => 'employee_advances', 'entity_id' => $a['id'], 'event' => 'UPDATED'])->first();
        $this->assertSame([true, false], [json_decode($update->old_values, true)['deduct_from_salary'], json_decode($update->new_values, true)['deduct_from_salary']]);

        $this->actingAs($this->makeUser('ceo'), 'api');
        $this->putJson(self::BASE."/employees/{$e}/plan", ['advance_id' => $a['id'], 'installments' => 1, 'version' => 2, 'deduct_from_salary' => true])->assertForbidden();
    }

    /** @param  array<string, mixed>  $body */
    private function add(string $e, array $body): TestResponse
    {
        return $this->postJson(self::BASE."/employees/{$e}/advances", $body)->assertCreated();
    }

    /** @return array<string, mixed> */
    private function ledger(string $e): array
    {
        return $this->getJson(self::BASE."/employees/{$e}")->json('data');
    }

    private function due(string $e, EmployeeType $group, string $start): string
    {
        return app(AdvanceLedger::class)->dueForPeriod(Period::startingAt($group, $start), [app(EmployeeRoster::class)->find($e)])[$e];
    }
}
