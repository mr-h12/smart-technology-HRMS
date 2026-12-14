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
        $p = Period::startingAt(EmployeeType::Office, '2026-10-01');
        app(AttendanceLocks::class)->lock($p->group, $p->start, true);
        app(PayrollClose::class)->close($p, null);

        $this->save($e, $a, [['2026-10-20', '40'], ['2026-11-01', '20'], ['2026-12-01', '30']])->assertStatus(423)->assertJsonPath('error.code', 'payroll_period_closed');   // changed
        $this->save($e, $a, [['2026-11-01', '60'], ['2026-12-01', '30']])->assertStatus(423);   // removed
        $this->save($e, $a, [['2026-10-20', '30'], ['2026-10-25', '10'], ['2026-11-01', '20'], ['2026-12-01', '30']])->assertStatus(423);   // added
        $this->assertSame(['30.000000', '30.000000', '30.000000'], array_column($this->getJson(self::BASE."/employees/{$e}")->json('data.advances.0.installments_schedule'), 'amount'));

        $this->save($e, $a, [['2026-10-20', '30'], ['2026-11-01', '40'], ['2026-12-01', '20']])->assertOk()->assertJsonPath('data.advances.0.installments_schedule.1.amount', '40.000000');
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
        $id = $this->postJson(self::BASE."/employees/{$e}/advances", ['date' => $date, 'amount' => $amount, 'installments' => $n, 'due_date' => $due])->assertCreated()->json('data.advances.0.id');

        return [$e, $id];
    }

    /** @param  list<array{string, string}>  $rows */
    private function save(string $e, string $a, array $rows): TestResponse
    {
        return $this->putJson(self::BASE."/employees/{$e}/advances/{$a}/installments", ['installments' => array_map(fn (array $r) => ['due_date' => $r[0], 'amount' => $r[1]], $rows)]);
    }
}
