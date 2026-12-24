<?php

namespace Tests\Feature;

use App\Modules\Attendance\Domain\Period;
use App\Modules\Employees\Application\EmployeeRoster;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Payroll\Application\AdvanceLedger;
use App\Modules\Payroll\Application\AdvanceWrites;
use App\Modules\Payroll\Infrastructure\Eloquent\EmployeeAdvance;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollOverride;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/** An override of the Advances component is the amount deducted, so it may not exceed what the employee owes (spec 2026-11-28, "Validation the writes share"). */
class AdvanceOverrideTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    private const OCTOBER = '/api/v1/payroll/office/2026-09-26/employees/';

    protected function setUp(): void
    {
        parent::setUp();
        $this->cairo('2026-11-05 10:00');
        $this->signIn('hr');
        $this->leaveTypes();
    }

    public function test_an_override_above_the_balance_is_422_and_writes_nothing(): void
    {
        $e = $this->owing('100', 3);

        $this->postJson(self::OCTOBER."{$e}/overrides", ['component' => 'advances', 'amount' => '100.000001', 'reason' => 'x'])
            ->assertStatus(422)->assertJsonPath('error.code', 'advances_override_exceeds_balance');

        $this->assertSame(0, PayrollOverride::count());
    }

    public function test_an_override_equal_to_the_balance_passes(): void
    {
        $e = $this->owing('100', 3);

        $this->postJson(self::OCTOBER."{$e}/overrides", ['component' => 'advances', 'amount' => '100', 'reason' => 'Settle it'])
            ->assertCreated()->assertJsonPath('data.components.advances.final', '100.000000');
    }

    public function test_an_override_or_its_revert_cannot_take_again_what_was_repaid_later(): void
    {
        $e = $this->employee('office');
        $writes = app(AdvanceWrites::class);
        $a = $writes->addAdvance($e, '2026-10-10', '1000', 2, null)['advances'][0];
        $writes->addRepayment($e, $a['id'], null, '2026-11-05', '500', null);

        // 1000 is owed by October's end, but 500 of it came in on November 5th
        $this->postJson(self::OCTOBER."{$e}/overrides", ['component' => 'advances', 'amount' => '1000', 'reason' => 'x'])
            ->assertStatus(422)->assertJsonPath('error.code', 'advance_overpaid');
        $this->assertSame(0, PayrollOverride::count());

        $this->postJson(self::OCTOBER."{$e}/overrides", ['component' => 'advances', 'amount' => '200', 'reason' => 'x'])->assertCreated();
        $writes->addRepayment($e, $a['id'], null, '2026-11-05', '300', null);
        $id = PayrollOverride::sole()->id;
        $this->deleteJson(self::OCTOBER."{$e}/overrides/{$id}", ['reason' => 'x'])->assertStatus(422)->assertJsonPath('error.code', 'advance_overpaid');
        $this->assertSame(1, PayrollOverride::count());
    }

    public function test_an_employee_with_no_ledger_row_cannot_be_overridden_above_zero(): void
    {
        $e = $this->employee('office');

        $this->postJson(self::OCTOBER."{$e}/overrides", ['component' => 'advances', 'amount' => '1', 'reason' => 'x'])
            ->assertStatus(422)->assertJsonPath('error.code', 'advances_override_exceeds_balance');
        $this->postJson(self::OCTOBER."{$e}/overrides", ['component' => 'advances', 'amount' => '0', 'reason' => 'x'])->assertCreated();
    }

    public function test_another_component_is_not_checked_against_the_balance(): void
    {
        $e = $this->employee('office');

        $this->postJson(self::OCTOBER."{$e}/overrides", ['component' => 'overtime', 'amount' => '500', 'reason' => 'x'])->assertCreated();
    }

    public function test_after_a_valid_override_the_next_period_is_re_spread(): void
    {
        $e = $this->owing('100', 3);
        $this->postJson(self::OCTOBER."{$e}/overrides", ['component' => 'advances', 'amount' => '10', 'reason' => 'Tight month'])->assertCreated();

        $due = app(AdvanceLedger::class)->dueForPeriod(Period::startingAt(EmployeeType::Office, '2026-10-26'), [app(EmployeeRoster::class)->find($e)]);

        $this->assertSame('45.000000', $due[$e]);
    }

    public function test_the_termination_check_counts_the_override(): void
    {
        $e = $this->owing('100', 3);
        $this->assertCount(1, app(AdvanceLedger::class)->remainingAfter($e, '2026-10-20'));

        $this->postJson(self::OCTOBER."{$e}/overrides", ['component' => 'advances', 'amount' => '100', 'reason' => 'Paid off in full'])->assertCreated();

        $this->assertSame([], app(AdvanceLedger::class)->remainingAfter($e, '2026-10-20'));
    }

    public function test_reverting_an_advances_override_takes_the_advances_lock_and_restores_the_schedule(): void
    {
        $e = $this->owing('100', 3);
        $id = $this->postJson(self::OCTOBER."{$e}/overrides", ['component' => 'advances', 'amount' => '10', 'reason' => 'Tight month'])
            ->assertCreated()->json('data.components.advances.override.id');
        $locks = [];
        DB::listen(function ($q) use (&$locks): void {
            if (str_contains($q->sql, 'pg_advisory_xact_lock(')) {
                $locks[] = $q->bindings;
            }
        });
        $this->deleteJson(self::OCTOBER."{$e}/overrides/{$id}", ['reason' => 'Typed in error'])
            ->assertOk()->assertJsonPath('data.components.advances.override', null);

        $this->assertContains(['advances:'.$e], $locks);
    }

    public function test_a_repayment_that_leaves_the_override_above_the_balance_is_422_and_writes_nothing(): void
    {
        $e = $this->owing('100', 1);
        $this->postJson(self::OCTOBER."{$e}/overrides", ['component' => 'advances', 'amount' => '100', 'reason' => 'Settle it'])->assertCreated();

        $this->postJson("/api/v1/advances/employees/{$e}/repayments", ['idempotency_key' => fake()->uuid(), 'advance_id' => EmployeeAdvance::value('id'), 'date' => '2026-10-20', 'amount' => '60'])
            ->assertStatus(422)->assertJsonPath('error.code', 'advances_override_exceeds_balance');

        $this->assertSame(0, DB::table('advance_repayments')->count());
    }

    public function test_deleting_an_advance_under_an_override_is_422(): void
    {
        $e = $this->owing('100', 1);
        $this->postJson(self::OCTOBER."{$e}/overrides", ['component' => 'advances', 'amount' => '100', 'reason' => 'Settle it'])->assertCreated();

        $this->deleteJson("/api/v1/advances/employees/{$e}/advances/".EmployeeAdvance::value('id'), ['reason' => 'Mistake', 'version' => 1])
            ->assertStatus(422)->assertJsonPath('error.code', 'advances_override_exceeds_balance');

        $this->assertSame(1, EmployeeAdvance::count());
    }

    public function test_a_repayment_that_keeps_the_override_within_the_balance_passes(): void
    {
        $e = $this->owing('100', 1);
        $this->postJson(self::OCTOBER."{$e}/overrides", ['component' => 'advances', 'amount' => '40', 'reason' => 'Part'])->assertCreated();

        $this->postJson("/api/v1/advances/employees/{$e}/repayments", ['idempotency_key' => fake()->uuid(), 'advance_id' => EmployeeAdvance::value('id'), 'date' => '2026-10-20', 'amount' => '60'])->assertCreated();
    }

    private function owing(string $amount, int $installments): string
    {
        $e = $this->employee('office');
        EmployeeAdvance::create(['employee_id' => $e, 'source' => 'manual', 'date' => '2026-10-10', 'amount' => $amount, 'installments' => $installments, 'version' => 1]);

        return $e;
    }
}
