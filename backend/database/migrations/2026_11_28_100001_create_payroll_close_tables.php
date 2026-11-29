<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Payroll period close (design 2026-11-28): no row means open; a snapshot row per close, kept after withdraw/refuse/reopen.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_periods', function (Blueprint $t): void {
            $t->standardColumns();
            $t->string('employee_type', 20);
            $t->date('period_start');
            $t->date('period_end');
            $t->string('state', 10)->default('open');
            $t->unsignedInteger('version')->default(1);
            $t->unique(['employee_type', 'period_start']);
        });
        DB::statement("alter table payroll_periods add constraint payroll_periods_employee_type_check check (employee_type in ('office', 'engineer', 'permanent_worker', 'day_laborer'))");
        DB::statement("alter table payroll_periods add constraint payroll_periods_state_check check (state in ('open', 'closed', 'approved'))");

        Schema::create('payroll_snapshots', function (Blueprint $t): void {
            $t->standardColumns();
            $t->foreignUuid('payroll_period_id')->constrained('payroll_periods')->restrictOnDelete();
            $t->unsignedInteger('number');
            $t->jsonb('data');
            $t->uuid('closed_by')->nullable();
            $t->timestampTz('closed_at')->nullable();
            $t->string('outcome', 10)->default('pending');
            $t->uuid('decided_by')->nullable();
            $t->timestampTz('decided_at')->nullable();
            $t->text('decision_reason')->nullable();
            $t->timestampTz('stale_at')->nullable();
            $t->unique(['payroll_period_id', 'number']);
        });
        DB::statement("alter table payroll_snapshots add constraint payroll_snapshots_outcome_check check (outcome in ('pending', 'approved', 'refused', 'withdrawn', 'reopened'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_snapshots');
        Schema::dropIfExists('payroll_periods');
    }
};
