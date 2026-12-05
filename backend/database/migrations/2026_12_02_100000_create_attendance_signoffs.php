<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// The site manager's «تم التوقيع» (owner, 2026-11-29 and 2026-12-02): one row per field employee per period of their type. A row is never
// removed: after it only HR edits the period, and it is never sent back to the site manager.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_signoffs', function (Blueprint $t): void {
            $t->standardColumns();
            $t->foreignUuid('employee_id')->constrained('employees')->restrictOnDelete();
            $t->string('employee_type', 20);
            $t->date('period_start');
            $t->date('period_end');
            $t->uuid('signed_by');
            $t->timestampTz('signed_at');
            $t->unique(['employee_id', 'employee_type', 'period_start']);
            $t->index(['employee_type', 'period_start']);
        });
        DB::statement("alter table attendance_signoffs add constraint attendance_signoffs_employee_type_check check (employee_type in ('engineer', 'permanent_worker', 'day_laborer'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_signoffs');
    }
};
