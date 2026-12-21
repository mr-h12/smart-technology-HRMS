<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Payslip PDF (design 2026-11-29): a payslip row belongs to one payroll period, so October's never supersedes September's.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hr_form_exports', function (Blueprint $table): void {
            $table->foreignUuid('payroll_period_id')->nullable()->constrained('payroll_periods')->restrictOnDelete();
            $table->index(['payroll_period_id', 'employee_id']);
        });
        DB::statement("alter table hr_form_exports add constraint hr_form_exports_payslip_period_check check ((form_type = 'payslip') = (payroll_period_id is not null))");
    }

    public function down(): void
    {
        DB::statement('alter table hr_form_exports drop constraint hr_form_exports_payslip_period_check');
        Schema::table('hr_form_exports', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('payroll_period_id');
        });
    }
};
