<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// B3 (owner 2026-12-14): an advance may be repaid in cash instead of deducted from salary. Off from cash_from (the first open period then) on; back on,
// the skipped closed periods stay skipped until cash_to. Every existing advance stays on. Lives on employee_advances, which also holds a day advance's plan row.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_advances', function (Blueprint $t): void {
            $t->boolean('deduct_from_salary')->default(true);
            $t->date('cash_from')->nullable();
            $t->date('cash_to')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('employee_advances', function (Blueprint $t): void {
            $t->dropColumn(['deduct_from_salary', 'cash_from', 'cash_to']);
        });
    }
};
