<?php

namespace Tests\Feature;

use App\Modules\Employees\Infrastructure\Eloquent\Employee;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollPayment;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollPeriod;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollSnapshot;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PayrollPaymentsTableTest extends TestCase
{
    use RefreshDatabase;

    private PayrollPeriod $period;

    private function payment(array $over = []): PayrollPayment
    {
        $this->period ??= PayrollPeriod::create(['employee_type' => 'engineer', 'period_start' => '2026-10-26', 'period_end' => '2026-11-25', 'state' => 'approved', 'version' => 1]);
        $snapshot = PayrollSnapshot::where('payroll_period_id', $this->period->id)->first()
            ?? PayrollSnapshot::create(['payroll_period_id' => $this->period->id, 'number' => 1, 'data' => ['lines' => []], 'outcome' => 'approved']);
        $employee = Employee::first() ?? Employee::create(['code' => 1, 'name_ar' => 'x', 'gender' => 'male', 'hire_date' => '2026-01-01']);

        return PayrollPayment::create($over + [
            'payroll_period_id' => $this->period->id, 'employee_id' => $employee->id, 'payroll_snapshot_id' => $snapshot->id,
            'amount' => '100.50', 'paid_on' => '2026-11-26', 'method' => 'cash',
        ]);
    }

    public function test_amount_must_be_positive(): void
    {
        $this->expectException(QueryException::class);
        $this->payment(['amount' => '0']);
    }

    public function test_method_check_refuses_an_unknown_method(): void
    {
        $this->expectException(QueryException::class);
        $this->payment(['method' => 'cheque']);
    }

    public function test_cancel_columns_are_all_null_or_all_set(): void
    {
        $this->expectException(QueryException::class);
        $this->payment(['cancelled_at' => now()]);
    }

    public function test_amount_round_trips_as_a_decimal_string(): void
    {
        $p = $this->payment(['amount' => '100.500000']);

        $this->assertSame('100.500000', PayrollPayment::find($p->id)->amount);
    }

    public function test_period_delete_is_restricted_while_a_payment_exists(): void
    {
        $this->payment();
        $this->expectException(QueryException::class);
        $this->period->forceDelete();
    }
}
