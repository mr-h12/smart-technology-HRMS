<?php

namespace Tests\Feature;

use App\Modules\Employees\Infrastructure\Eloquent\Employee;
use App\Modules\Payroll\Application\AdvanceWrites;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/** A termination date waits while an advance still leaves a balance after the employee's last pay period (spec 2026-11-28, "Termination"). */
class AdvanceTerminationTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cairo('2026-12-01 10:00');
        $this->signIn('hr');
        $this->leaveTypes();
    }

    private function advance(string $employeeId, string $amount, int $installments): string
    {
        return app(AdvanceWrites::class)->addAdvance($employeeId, '2026-10-10', $amount, $installments, null)['advances'][0]['id'];
    }

    private function terminate(string $employeeId, string $date): TestResponse
    {
        return $this->patchJson("/api/v1/employees/{$employeeId}", ['termination_date' => $date]);
    }

    public function test_a_balance_after_the_last_period_blocks_the_date_and_the_refusal_lists_it(): void
    {
        $e = $this->employee('office');
        $a = $this->advance($e, '90', 3);   // 30 a period from 26 Sep–25 Oct

        $this->terminate($e, '2026-10-25')->assertStatus(409)->assertJsonPath('error.code', 'employee_has_open_items')
            ->assertJsonPath('error.items', [['kind' => 'advance_balance', 'id' => $a, 'amount' => '60.000000']]);
        $this->assertNull(Employee::whereKey($e)->value('termination_date'));
    }

    public function test_a_one_payment_advance_and_an_installment_due_in_the_final_period_do_not_block(): void
    {
        $one = $this->employee('office');
        $this->advance($one, '100', 1);
        $this->terminate($one, '2026-10-31')->assertOk();

        $two = $this->employee('office');
        $this->advance($two, '60', 2);   // 30 in the period to 25 Oct, 30 in the one to 25 Nov: that one comes out of the final pay
        $this->terminate($two, '2026-11-15')->assertOk();
    }

    public function test_recording_the_repayment_clears_it(): void
    {
        $e = $this->employee('office');
        $a = $this->advance($e, '90', 3);
        $this->terminate($e, '2026-11-25')->assertStatus(409)->assertJsonPath('error.items.0.amount', '30.000000');

        // Owed on the 20th: 90 less October's 30. A repayment in November lowers November's installment itself, so nothing is left.
        app(AdvanceWrites::class)->addRepayment($e, $a, null, '2026-11-20', '60', 'Cash');

        $this->terminate($e, '2026-11-25')->assertOk();
    }

    public function test_an_override_of_the_final_period_counts(): void
    {
        $e = $this->employee('office');
        $this->advance($e, '90', 3);

        $this->postJson("/api/v1/payroll/office/2026-09-26/employees/{$e}/overrides", ['component' => 'advances', 'amount' => '90', 'reason' => 'Took it all'])->assertCreated();

        $this->terminate($e, '2026-10-31')->assertOk();
    }

    public function test_the_items_sit_with_the_leave_ones_and_clearing_a_date_is_never_refused(): void
    {
        $e = $this->employee('office', '2026-01-01', ['termination_date' => '2026-12-31']);
        $this->advance($e, '90', 3);

        $this->terminate($e, '2026-10-31')->assertStatus(409)->assertJsonPath('error.items.0.kind', 'advance_balance');
        $this->patchJson("/api/v1/employees/{$e}", ['termination_date' => null])->assertOk();
    }
}
