<?php

namespace Tests\Feature;

use App\Modules\Attendance\Application\AttendanceLocks;
use App\Modules\Attendance\Domain\Period;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Payroll\Application\PayrollClose;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/** HR edits each installment's date and amount (B2): PUT employees/{id}/advances/{advance}/installments. */
class AdvanceInstallmentsEditTest extends TestCase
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

    public function test_the_ledger_deducts_each_edited_row_in_its_period(): void
    {
        [$e, $a] = $this->advance('engineer', '2026-11-20', '3000', 3, '2027-01-26');

        $r = $this->save($e, $a, [['2027-01-26', '1500.00'], ['2027-02-26', '500.00'], ['2027-03-26', '1000.00']])->assertOk();

        $this->assertSame(
            [['date' => '2027-01-26', 'amount' => '1500.000000', 'deduct_from_salary' => true], ['date' => '2027-02-26', 'amount' => '500.000000', 'deduct_from_salary' => true], ['date' => '2027-03-26', 'amount' => '1000.000000', 'deduct_from_salary' => true]],
            $r->json('data.advances.0.installments_schedule'),
        );
        $this->assertSame(['1500.000000', '500.000000', '1000.000000'], array_column($r->json('data.advances.0.schedule'), 'amount'));
    }

    public function test_two_rows_in_one_period_add_up_and_the_audit_log_records_the_replaced_rows(): void
    {
        [$e, $a] = $this->advance('engineer', '2026-11-20', '3000', 3, '2027-01-26');

        $r = $this->save($e, $a, [['2027-01-26', '1000'], ['2027-02-01', '1000'], ['2027-02-26', '1000']])->assertOk();
        $this->assertSame(['2000.000000', '1000.000000'], array_column($r->json('data.advances.0.schedule'), 'amount'));

        $events = DB::table('audit_log')->where('entity_type', 'advance_installments')->pluck('event')->countBy()->all();
        $this->assertSame(3, $events['DELETED'] ?? 0);
        $this->assertSame(6, $events['CREATED'] ?? 0);   // three from the due date, three from the edit
    }

    public function test_bad_schedules_are_422_with_the_row_field(): void
    {
        [$e, $a] = $this->advance('engineer', '2026-11-20', '3000', 3, '2027-01-26');

        $this->save($e, $a, [['2027-01-26', '1000'], ['2027-02-26', '1000']])->assertStatus(422)->assertJsonPath('error.code', 'validation_failed')->assertJsonPath('error.details.0.field', 'installments');
        $this->save($e, $a, [['2026-11-19', '1500'], ['2027-02-26', '1500']])->assertStatus(422)->assertJsonPath('error.details.0.field', 'installments.0.due_date');
        $this->save($e, $a, [['2027-01-26', '1500'], ['2027-01-26', '1500']])->assertStatus(422)->assertJsonPath('error.details.0.field', 'installments.1.due_date');
        $this->save($e, $a, [])->assertStatus(422)->assertJsonPath('error.details.0.field', 'installments');
        $this->save($e, $a, [['2027-01-26', '0'], ['2027-02-26', '3000']])->assertStatus(422)->assertJsonPath('error.details.0.field', 'installments.0.amount');
        $this->save($e, $a, [['2027-01-26', '-5'], ['2027-02-26', '3005']])->assertStatus(422)->assertJsonPath('error.details.0.field', 'installments.0.amount');
        $this->save($e, $a, [['2027-13-40', '3000']])->assertStatus(422)->assertJsonPath('error.details.0.field', 'installments.0.due_date');
    }

    public function test_a_row_changed_removed_or_added_in_a_closed_period_is_423_and_an_unchanged_one_passes(): void
    {
        [$e, $a] = $this->advance('office', '2026-10-02', '90', 3, '2026-10-20');   // 30 on 20 Oct, 1 Nov, 1 Dec
        $p = Period::startingAt(EmployeeType::Office, '2026-09-26');
        app(AttendanceLocks::class)->lock($p->group, $p->start, true);
        app(PayrollClose::class)->close($p, null);

        $this->save($e, $a, [['2026-10-20', '40'], ['2026-11-01', '20'], ['2026-12-01', '30']])->assertStatus(423)->assertJsonPath('error.code', 'payroll_period_closed');   // changed
        $this->save($e, $a, [['2026-11-01', '60'], ['2026-12-01', '30']])->assertStatus(423);   // removed
        $this->save($e, $a, [['2026-10-20', '30'], ['2026-10-25', '10'], ['2026-11-01', '20'], ['2026-12-01', '30']])->assertStatus(423);   // added
        $this->assertSame(['30.000000', '30.000000', '30.000000'], array_column($this->getJson(self::BASE."/employees/{$e}")->json('data.advances.0.installments_schedule'), 'amount'));

        $this->save($e, $a, [['2026-10-20', '30'], ['2026-11-01', '40'], ['2026-12-01', '20']])->assertOk()->assertJsonPath('data.advances.0.installments_schedule.1.amount', '40.000000');
    }

    public function test_a_stale_version_is_409_and_a_save_raises_the_version(): void
    {
        [$e, $a] = $this->advance('engineer', '2026-11-20', '3000', 3, '2027-01-26');
        $v = $this->getJson(self::BASE."/employees/{$e}")->json('data.advances.0.version');

        $this->save($e, $a, [['2027-01-26', '3000']], $v + 5)->assertStatus(409);
        $this->save($e, $a, [['2027-01-26', '3000']], $v)->assertOk()->assertJsonPath('data.advances.0.version', $v + 1);
        $this->save($e, $a, [['2027-01-26', '3000']], $v)->assertStatus(409);
    }

    public function test_the_replaced_rows_are_kept_as_deleted_and_the_same_dates_save_again(): void
    {
        [$e, $a] = $this->advance('engineer', '2026-11-20', '3000', 3, '2027-01-26');
        $this->save($e, $a, [['2027-01-26', '1000'], ['2027-02-26', '2000']])->assertOk()->assertJsonCount(2, 'data.advances.0.installments_schedule');
        $this->save($e, $a, [['2027-01-26', '3000']])->assertOk()->assertJsonCount(1, 'data.advances.0.installments_schedule');

        $rows = DB::table('advance_installments')->where('advance_id', $a);
        $this->assertSame([1, 5], [(clone $rows)->whereNull('deleted_at')->count(), (clone $rows)->whereNotNull('deleted_at')->count()]);
    }

    public function test_rows_added_into_a_closed_period_to_an_advance_without_rows_are_423(): void
    {
        $e = $this->employee('office');
        $a = $this->postJson(self::BASE."/employees/{$e}/advances", ['idempotency_key' => fake()->uuid(), 'date' => '2026-10-02', 'amount' => '90', 'installments' => 1])->assertCreated()->json('data.advances.0.id');
        $p = Period::startingAt(EmployeeType::Office, '2026-09-26');
        app(AttendanceLocks::class)->lock($p->group, $p->start, true);
        app(PayrollClose::class)->close($p, null);

        $this->save($e, $a, [['2026-10-20', '30'], ['2026-11-01', '60']])->assertStatus(423)->assertJsonPath('error.code', 'payroll_period_closed');
    }

    public function test_a_plan_save_that_regenerates_cash_rows_in_a_closed_period_is_423(): void
    {
        $e = $this->employee('office');
        $a = $this->postJson(self::BASE."/employees/{$e}/advances", ['idempotency_key' => fake()->uuid(), 'date' => '2026-10-02', 'amount' => '90', 'installments' => 3, 'due_date' => '2026-10-20', 'deduct_from_salary' => false])->assertCreated()->json('data.advances.0');
        $p = Period::startingAt(EmployeeType::Office, '2026-09-26');
        app(AttendanceLocks::class)->lock($p->group, $p->start, true);
        app(PayrollClose::class)->close($p, null);

        $this->putJson(self::BASE."/employees/{$e}/plan", ['advance_id' => $a['id'], 'installments' => 2, 'version' => $a['version']])->assertStatus(423)->assertJsonPath('error.code', 'payroll_period_closed');
    }

    public function test_deduct_from_salary_sent_as_zero_makes_cash_rows(): void
    {
        $e = $this->employee('engineer');
        $r = $this->postJson(self::BASE."/employees/{$e}/advances", ['idempotency_key' => fake()->uuid(), 'date' => '2026-11-20', 'amount' => '300', 'installments' => 2, 'due_date' => '2027-01-26', 'deduct_from_salary' => 0])->assertCreated();

        $this->assertSame([false, false], array_column($r->json('data.advances.0.installments_schedule'), 'deduct_from_salary'));
    }

    public function test_a_user_without_payroll_manage_is_403_and_an_unknown_advance_404(): void
    {
        [$e, $a] = $this->advance('engineer', '2026-11-20', '300', 3, '2027-01-26');

        $this->save($e, '0198a7b0-0000-7000-8000-000000000000', [['2027-01-26', '300']])->assertNotFound();
        $this->actingAs($this->makeUser('ceo'), 'api');
        $this->save($e, $a, [['2027-01-26', '300']])->assertForbidden()->assertJsonPath('error.code', 'permission_denied');
    }

    /** @return array{string, string} the employee and the advance */
    private function advance(string $type, string $date, string $amount, int $n, string $due): array
    {
        $e = $this->employee($type);
        $id = $this->postJson(self::BASE."/employees/{$e}/advances", ['idempotency_key' => fake()->uuid(), 'date' => $date, 'amount' => $amount, 'installments' => $n, 'due_date' => $due])->assertCreated()->json('data.advances.0.id');

        return [$e, $id];
    }

    /** @param  list<array{string, string}>  $rows */
    private function save(string $e, string $a, array $rows, ?int $version = null): TestResponse
    {
        $version ??= collect($this->getJson(self::BASE."/employees/{$e}")->json('data.advances'))->firstWhere('id', $a)['version'] ?? 1;

        return $this->putJson(self::BASE."/employees/{$e}/advances/{$a}/installments", ['version' => $version, 'installments' => array_map(fn (array $r) => ['due_date' => $r[0], 'amount' => $r[1]], $rows)]);
    }
}
