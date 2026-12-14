<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Leave year end (owner, 2026-12-13, F3): HR's per-employee carry / don't carry / cash-out choice for a year, the CEO's decision on a
 * cash-out, and HR's close of the year. New tables only. The settings: the first year that may carry (2027: nothing from 2026 carries),
 * the full years of service a cash-out needs (3), and the day value per monthly type (0 until HR sets it, which refuses a cash-out).
 * `manage` goes to every role holding leave.adjust.all (HR, developer), `approve` to every role holding leave.decide_escalated.all
 * (CEO, developer), as the payroll close permissions did.
 */
return new class extends Migration
{
    private const SETTINGS = [
        'leave_carry_first_year' => '2027',
        'leave_cashout_min_years' => '3',
        'leave_cashout_day_value_office' => '0',
        'leave_cashout_day_value_engineer' => '0',
        'leave_cashout_day_value_permanent_worker' => '0',
    ];

    /** leave_year_end action => the permission whose holders get it */
    private const FROM = ['manage' => ['leave', 'adjust'], 'approve' => ['leave', 'decide_escalated']];

    public function up(): void
    {
        Schema::create('leave_year_decisions', function (Blueprint $t): void {
            $t->standardColumns();
            $t->foreignUuid('employee_id')->constrained('employees')->restrictOnDelete();
            $t->smallInteger('year');
            $t->string('choice', 16);
            $t->integer('days');
            $t->smallInteger('service_years')->nullable();
            $t->string('employee_type', 32)->nullable();
            $t->string('cashout_status', 16)->nullable();
            $t->money('day_value', true);
            $t->money('amount', true);
            $t->date('payroll_period_start')->nullable();
            $t->foreignUuid('requested_by')->constrained('users')->restrictOnDelete();
            $t->foreignUuid('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestampTz('decided_at')->nullable();
            $t->text('decision_reason')->nullable();
            $t->integer('version')->default(1);
        });
        DB::statement("alter table leave_year_decisions add constraint leave_year_decisions_choice_check check (choice in ('carry', 'none', 'cashout'))");
        DB::statement('alter table leave_year_decisions add constraint leave_year_decisions_days_check check (days >= 0)');
        DB::statement("alter table leave_year_decisions add constraint leave_year_decisions_cashout_check check (
            (choice = 'cashout' and cashout_status in ('pending', 'approved', 'refused') and day_value is not null and amount is not null and employee_type is not null)
            or (choice <> 'cashout' and cashout_status is null and amount is null and payroll_period_start is null)
        )");
        DB::statement('create unique index leave_year_decisions_employee_year_unique on leave_year_decisions (employee_id, year) where deleted_at is null');
        DB::statement('create index leave_year_decisions_payroll_index on leave_year_decisions (employee_type, payroll_period_start) where payroll_period_start is not null');

        Schema::create('leave_year_closes', function (Blueprint $t): void {
            $t->standardColumns();
            $t->smallInteger('year');
            $t->boolean('closed')->default(false);
            $t->foreignUuid('closed_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestampTz('closed_at')->nullable();
            $t->foreignUuid('reopened_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestampTz('reopened_at')->nullable();
            $t->text('reopen_reason')->nullable();
            $t->integer('version')->default(1);
        });
        DB::statement('create unique index leave_year_closes_year_unique on leave_year_closes (year) where deleted_at is null');

        $now = now();
        foreach (self::SETTINGS as $key => $value) {
            DB::table('settings')->insert(['id' => (string) Str::uuid7(), 'key' => $key, 'value' => $value, 'created_at' => $now, 'updated_at' => $now]);
        }

        foreach (self::FROM as $action => [$resource, $fromAction]) {
            $id = (string) Str::uuid7();
            DB::table('permissions')->insert(['id' => $id, 'resource' => 'leave_year_end', 'action' => $action, 'scope' => 'all', 'created_at' => $now, 'updated_at' => $now]);
            $holders = DB::table('role_permissions as rp')->join('permissions as p', 'p.id', '=', 'rp.permission_id')
                ->where(['p.resource' => $resource, 'p.action' => $fromAction, 'p.scope' => 'all'])->whereNull('p.deleted_at')
                ->pluck('rp.role_id');
            DB::table('role_permissions')->insert($holders->map(fn ($roleId) => ['role_id' => $roleId, 'permission_id' => $id])->all());
        }
    }

    public function down(): void
    {
        // role_permissions rows go with the permissions (cascadeOnDelete).
        DB::table('permissions')->where('resource', 'leave_year_end')->delete();
        DB::table('settings')->whereIn('key', array_keys(self::SETTINGS))->delete();
        Schema::dropIfExists('leave_year_closes');
        Schema::dropIfExists('leave_year_decisions');
    }
};
