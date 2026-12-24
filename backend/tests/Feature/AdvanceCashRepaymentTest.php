<?php

namespace Tests\Feature;

use App\Modules\Attendance\Application\AttendanceLocks;
use App\Modules\Attendance\Domain\Period;
use App\Modules\Employees\Application\EmployeeRoster;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Payroll\Application\AdvanceLedger;
use App\Modules\Payroll\Application\PayrollClose;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/** Each installment is deducted from salary or repaid in cash (B3): payroll never deducts a cash row; the checkbox on the plan is a shortcut for all. */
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

    public function test_a_mixed_schedule_deducts_only_the_salary_rows_and_next_due_is_the_uncovered_cash_row(): void
    {
        $e = $this->employee('engineer');
        $a = $this->mixed($e);

        $this->assertSame(['1500.000000', '0', '1000.000000'], array_map(fn ($s) => $this->due($e, EmployeeType::Engineer, $s), ['2027-01-26', '2027-02-26', '2027-03-26']));
        $l = $this->getJson(self::BASE."/employees/{$e}?as_of=2027-04-30")->assertOk()->json('data.advances.0');
        $this->assertSame('500.000000', $l['balance']);
        $this->assertSame('2027-02-26', $l['next_due']);
        $this->assertSame([true, false, true], array_column($l['installments_schedule'], 'deduct_from_salary'));
        $this->assertSame(['next_due' => '2027-02-26'], collect($this->getJson(self::BASE.'/open')->json('data'))->firstWhere('employee.id', $e)['cash_repayment']);

        $r = $this->postJson(self::BASE."/employees/{$e}/repayments", ['idempotency_key' => fake()->uuid(), 'advance_id' => $a, 'date' => '2026-12-01', 'amount' => '500'])->assertCreated();
        $this->assertNull($r->json('data.advances.0.next_due'));
        $this->assertSame('2500.000000', $r->json('data.advances.0.balance'));   // as of today nothing has ended
        $this->assertSame('0.000000', $this->getJson(self::BASE."/employees/{$e}?as_of=2027-04-30")->json('data.advances.0.balance'));
        $this->assertSame(['1500.000000', '0', '1000.000000'], array_map(fn ($s) => $this->due($e, EmployeeType::Engineer, $s), ['2027-01-26', '2027-02-26', '2027-03-26']));
    }

    public function test_cash_beyond_the_cash_rows_shrinks_the_salary_rows_from_the_last(): void
    {
        $e = $this->employee('engineer');
        $a = $this->mixed($e);
        $this->postJson(self::BASE."/employees/{$e}/repayments", ['idempotency_key' => fake()->uuid(), 'advance_id' => $a, 'date' => '2026-12-01', 'amount' => '1200'])->assertCreated();   // 500 settles the cash row, 700 shrinks the last

        $this->assertSame(['1500.000000', '0', '300.000000'], array_map(fn ($s) => $this->due($e, EmployeeType::Engineer, $s), ['2027-01-26', '2027-02-26', '2027-03-26']));
    }

    public function test_all_cash_rows_deduct_nothing_and_the_balance_is_amount_less_cash(): void
    {
        $e = $this->employee('engineer');
        $a = $this->add($e, ['date' => '2026-11-20', 'amount' => '3000', 'installments' => 3, 'due_date' => '2027-01-26', 'deduct_from_salary' => false])->json('data.advances.0');

        $this->assertSame([false, false, false], array_column($a['installments_schedule'], 'deduct_from_salary'));
        $this->assertSame(['0', '0', '0'], array_map(fn ($s) => $this->due($e, EmployeeType::Engineer, $s), ['2027-01-26', '2027-02-26', '2027-03-26']));
        $this->postJson(self::BASE."/employees/{$e}/repayments", ['idempotency_key' => fake()->uuid(), 'advance_id' => $a['id'], 'date' => '2026-12-01', 'amount' => '1000'])->assertCreated();
        $this->assertSame('2000.000000', $this->getJson(self::BASE."/employees/{$e}?as_of=2027-04-30")->json('data.advances.0.balance'));
    }

    public function test_saving_the_plan_with_only_the_flag_changed_keeps_the_edited_schedule(): void
    {
        $e = $this->employee('engineer');
        $id = $this->mixed($e);
        $v = $this->getJson(self::BASE."/employees/{$e}")->json('data.advances.0.version');

        $r = $this->putJson(self::BASE."/employees/{$e}/plan", ['advance_id' => $id, 'installments' => 3, 'version' => $v, 'due_date' => '2027-01-26', 'deduct_from_salary' => false])->assertOk();

        $rows = $r->json('data.advances.0.installments_schedule');
        $this->assertSame(['1500.000000', '500.000000', '1000.000000'], array_column($rows, 'amount'));
        $this->assertSame([false, false, false], array_column($rows, 'deduct_from_salary'));

        $v = $r->json('data.advances.0.version');
        $r = $this->putJson(self::BASE."/employees/{$e}/plan", ['advance_id' => $id, 'installments' => 3, 'version' => $v, 'due_date' => '2027-01-26'])->assertOk();   // flag absent: unchanged
        $this->assertSame([false, false, false], array_column($r->json('data.advances.0.installments_schedule'), 'deduct_from_salary'));

        $r = $this->putJson(self::BASE."/employees/{$e}/plan", ['advance_id' => $id, 'installments' => 2, 'version' => $r->json('data.advances.0.version'), 'due_date' => '2027-01-26'])->assertOk();   // a new count regenerates
        $this->assertSame(['1500.000000', '1500.000000'], array_column($r->json('data.advances.0.installments_schedule'), 'amount'));
    }

    public function test_the_shortcut_off_leaves_closed_periods_alone_and_makes_the_later_rows_cash(): void
    {
        $e = $this->employee('office');
        $a = $this->add($e, ['date' => '2026-10-02', 'amount' => '90', 'installments' => 3, 'due_date' => '2026-10-20'])->json('data.advances.0');   // 30 on 20 Oct, 26 Oct, 26 Nov
        $p = Period::startingAt(EmployeeType::Office, '2026-09-26');
        app(AttendanceLocks::class)->lock($p->group, $p->start, true);
        app(PayrollClose::class)->close($p, null);

        $r = $this->putJson(self::BASE."/employees/{$e}/plan", ['advance_id' => $a['id'], 'installments' => 3, 'version' => $a['version'], 'deduct_from_salary' => false])->assertOk();

        $this->assertSame([true, false, false], array_column($r->json('data.advances.0.installments_schedule'), 'deduct_from_salary'));
        $this->assertSame(['30.000000', '0', '0', '0'], array_map(fn ($s) => $this->due($e, EmployeeType::Office, $s), ['2026-09-26', '2026-10-26', '2026-11-26', '2026-12-26']));
        $this->assertSame('2026-10-26', $r->json('data.advances.0.next_due'));
    }

    public function test_flipping_a_row_in_a_closed_period_is_423(): void
    {
        $e = $this->employee('office');
        $a = $this->add($e, ['date' => '2026-10-02', 'amount' => '90', 'installments' => 3, 'due_date' => '2026-10-20'])->json('data.advances.0');
        $p = Period::startingAt(EmployeeType::Office, '2026-09-26');
        app(AttendanceLocks::class)->lock($p->group, $p->start, true);
        app(PayrollClose::class)->close($p, null);

        $rows = [['due_date' => '2026-10-20', 'amount' => '30', 'deduct_from_salary' => false], ['due_date' => '2026-11-01', 'amount' => '30'], ['due_date' => '2026-12-01', 'amount' => '30']];
        $this->putJson(self::BASE."/employees/{$e}/advances/{$a['id']}/installments", ['version' => $a['version'], 'installments' => $rows])->assertStatus(423)->assertJsonPath('error.code', 'payroll_period_closed');
        $rows[0]['deduct_from_salary'] = true;
        $rows[1]['deduct_from_salary'] = false;   // an open period may flip
        $this->putJson(self::BASE."/employees/{$e}/advances/{$a['id']}/installments", ['version' => $a['version'], 'installments' => $rows])->assertOk();
    }

    public function test_cash_without_a_due_date_is_422_on_the_due_date_field(): void
    {
        $e = $this->employee('engineer');
        $this->postJson(self::BASE."/employees/{$e}/advances", ['idempotency_key' => fake()->uuid(), 'date' => '2026-11-20', 'amount' => '300', 'installments' => 1, 'deduct_from_salary' => false])->assertStatus(422)->assertJsonPath('error.details.0.field', 'due_date');

        $a = $this->add($e, ['date' => '2026-11-20', 'amount' => '300', 'installments' => 1])->json('data.advances.0');   // no rows: always from salary
        $this->putJson(self::BASE."/employees/{$e}/plan", ['advance_id' => $a['id'], 'installments' => 1, 'version' => 1, 'deduct_from_salary' => false])->assertStatus(422)->assertJsonPath('error.details.0.field', 'due_date');
        $this->putJson(self::BASE."/employees/{$e}/plan", ['advance_id' => $a['id'], 'installments' => 1, 'version' => 1, 'due_date' => '2027-01-26', 'deduct_from_salary' => false])->assertOk()
            ->assertJsonPath('data.advances.0.installments_schedule.0.deduct_from_salary', false);
    }

    public function test_the_flag_is_audited_and_changing_it_needs_payroll_manage(): void
    {
        $e = $this->employee('engineer');
        $id = $this->mixed($e);
        $row = $this->getJson(self::BASE."/employees/{$e}")->json('data.advances.0');
        $this->putJson(self::BASE."/employees/{$e}/plan", ['advance_id' => $id, 'installments' => 3, 'version' => $row['version'], 'deduct_from_salary' => false])->assertOk();

        $update = DB::table('audit_log')->where(['entity_type' => 'advance_installments', 'event' => 'UPDATED'])->first();
        $this->assertSame([true, false], [json_decode($update->old_values, true)['deduct_from_salary'], json_decode($update->new_values, true)['deduct_from_salary']]);

        $this->actingAs($this->makeUser('ceo'), 'api');
        $this->putJson(self::BASE."/employees/{$e}/plan", ['advance_id' => $id, 'installments' => 3, 'version' => 2, 'deduct_from_salary' => true])->assertForbidden();
    }

    /** 3000 over 1500 (salary) 26 Jan, 500 (cash) 26 Feb, 1000 (salary) 26 Mar 2027; returns the advance id. */
    private function mixed(string $e): string
    {
        $adv = $this->add($e, ['date' => '2026-11-20', 'amount' => '3000', 'installments' => 3, 'due_date' => '2027-01-26'])->json('data.advances.0');
        $id = $adv['id'];
        $this->putJson(self::BASE."/employees/{$e}/advances/{$id}/installments", ['version' => $adv['version'], 'installments' => [
            ['due_date' => '2027-01-26', 'amount' => '1500', 'deduct_from_salary' => true],
            ['due_date' => '2027-02-26', 'amount' => '500', 'deduct_from_salary' => false],
            ['due_date' => '2027-03-26', 'amount' => '1000', 'deduct_from_salary' => true],
        ]])->assertOk();

        return $id;
    }

    /** @param  array<string, mixed>  $body */
    private function add(string $e, array $body): TestResponse
    {
        return $this->postJson(self::BASE."/employees/{$e}/advances", $body + ['idempotency_key' => fake()->uuid()])->assertCreated();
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
