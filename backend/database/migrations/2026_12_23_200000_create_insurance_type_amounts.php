<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The monthly insurance deduction of an employee type (owner, 2026-12-23; docs/calculations.md §5): dated from the first day of a payroll
 * period, for the insured employees with no amount of their own in their pay. It starts empty: HR types the amounts.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('insurance_type_amounts', function (Blueprint $t): void {
            $t->standardColumns();
            $t->string('employee_type', 20);
            $t->date('effective_from');
            $t->money('amount');
        });
        DB::statement('create unique index insurance_type_amounts_live_unique on insurance_type_amounts (employee_type, effective_from) where deleted_at is null');
        DB::statement("alter table insurance_type_amounts add constraint insurance_type_amounts_employee_type_check check (employee_type in ('office', 'engineer', 'permanent_worker'))");
        DB::statement('alter table insurance_type_amounts add constraint insurance_type_amounts_amount_check check (amount >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('insurance_type_amounts');
    }
};
