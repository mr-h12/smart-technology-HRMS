<?php

namespace Tests\Feature;

use App\Modules\Identity\Infrastructure\RolePermissions;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollPeriod;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollSnapshot;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class PayrollCloseTablesTest extends TestCase
{
    use RefreshDatabase;

    private function period(array $over = []): PayrollPeriod
    {
        return PayrollPeriod::create($over + ['employee_type' => 'engineer', 'period_start' => '2026-10-26', 'period_end' => '2026-11-25', 'state' => 'open', 'version' => 1]);
    }

    private function snapshot(PayrollPeriod $p, array $over = []): PayrollSnapshot
    {
        return PayrollSnapshot::create($over + ['payroll_period_id' => $p->id, 'number' => 1, 'data' => ['lines' => []], 'outcome' => 'pending']);
    }

    public function test_period_is_unique_per_group_and_start(): void
    {
        $this->period();
        $this->expectException(QueryException::class);
        $this->period();
    }

    public function test_state_check_refuses_an_unknown_state(): void
    {
        $this->expectException(QueryException::class);
        $this->period(['state' => 'archived']);
    }

    public function test_outcome_check_refuses_an_unknown_outcome(): void
    {
        $p = $this->period();
        $this->expectException(QueryException::class);
        $this->snapshot($p, ['outcome' => 'maybe']);
    }

    public function test_snapshot_number_is_unique_per_period(): void
    {
        $p = $this->period();
        $this->snapshot($p);
        $this->expectException(QueryException::class);
        $this->snapshot($p);
    }

    public function test_snapshot_data_round_trips_decimal_strings(): void
    {
        $s = $this->snapshot($this->period(), ['data' => ['lines' => [['net' => '150.000000']]]]);

        $this->assertSame('150.000000', PayrollSnapshot::find($s->id)->data['lines'][0]['net']);
    }

    private function migration(): object
    {
        return require database_path('migrations/2026_11_28_100002_add_payroll_close_permissions.php');
    }

    private function holds(string $slug, string $ability): bool
    {
        return RolePermissions::holds((string) DB::table('roles')->where('slug', $slug)->value('id'), $ability);
    }

    public function test_hr_and_developer_hold_close_and_hr_not_approve(): void
    {
        $this->assertTrue($this->holds('hr', 'payroll.close'));
        $this->assertTrue($this->holds('developer', 'payroll.close'));
        $this->assertFalse($this->holds('hr', 'payroll.approve'));
    }

    public function test_ceo_and_developer_hold_approve_not_close_or_manage(): void
    {
        $this->assertTrue($this->holds('ceo', 'payroll.approve'));
        $this->assertTrue($this->holds('developer', 'payroll.approve'));
        $this->assertFalse($this->holds('ceo', 'payroll.close'));
        $this->assertFalse($this->holds('ceo', 'payroll.manage'));
    }

    public function test_site_manager_holds_neither(): void
    {
        $this->assertFalse($this->holds('manager', 'payroll.close'));
        $this->assertFalse($this->holds('manager', 'payroll.approve'));
    }

    public function test_a_role_that_holds_manage_gets_close_by_the_grant_rule(): void
    {
        $roleId = (string) Str::uuid7();
        DB::table('roles')->insert(['id' => $roleId, 'slug' => 'payroll-clerk', 'name' => 'Payroll clerk', 'name_ar' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('role_permissions')->insert(['role_id' => $roleId, 'permission_id' => DB::table('permissions')->where(['resource' => 'payroll', 'action' => 'manage'])->value('id')]);

        $this->migration()->down();
        $this->migration()->up();
        RolePermissions::forgetAll();

        $this->assertTrue(RolePermissions::holds($roleId, 'payroll.close'));
        $this->assertFalse(RolePermissions::holds($roleId, 'payroll.approve'));
    }

    public function test_down_deletes_both_permissions(): void
    {
        $this->migration()->down();

        $this->assertSame(0, DB::table('permissions')->where('resource', 'payroll')->whereIn('action', ['close', 'approve'])->count());
        $this->assertSame(3, DB::table('permissions')->where('resource', 'payroll')->count());   // view, manage, pay stay
    }
}
