<?php

namespace Tests\Feature;

use App\Modules\Employees\Infrastructure\Eloquent\Employee;
use App\Modules\Identity\Infrastructure\RolePermissions;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollPayment;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollPeriod;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollSnapshot;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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

    private function migration(): object
    {
        return require database_path('migrations/2026_11_28_200002_add_payroll_pay_permission.php');
    }

    private function holds(string $slug): bool
    {
        return RolePermissions::holds((string) DB::table('roles')->where('slug', $slug)->value('id'), 'payroll.pay');
    }

    public function test_hr_and_developer_hold_pay(): void
    {
        $this->assertTrue($this->holds('hr'));
        $this->assertTrue($this->holds('developer'));
    }

    public function test_ceo_and_site_manager_do_not_hold_pay(): void
    {
        $this->assertFalse($this->holds('ceo'));
        $this->assertFalse($this->holds('manager'));
    }

    public function test_a_role_that_holds_manage_gets_pay_by_the_grant_rule(): void
    {
        $roleId = (string) Str::uuid7();
        DB::table('roles')->insert(['id' => $roleId, 'slug' => 'payroll-clerk', 'name' => 'Payroll clerk', 'name_ar' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('role_permissions')->insert(['role_id' => $roleId, 'permission_id' => DB::table('permissions')->where(['resource' => 'payroll', 'action' => 'manage'])->value('id')]);

        $this->migration()->down();
        $this->migration()->up();
        RolePermissions::forgetAll();

        $this->assertTrue(RolePermissions::holds($roleId, 'payroll.pay'));
    }

    public function test_down_deletes_the_permission(): void
    {
        $this->migration()->down();

        $this->assertSame(0, DB::table('permissions')->where(['resource' => 'payroll', 'action' => 'pay'])->count());
    }
}
