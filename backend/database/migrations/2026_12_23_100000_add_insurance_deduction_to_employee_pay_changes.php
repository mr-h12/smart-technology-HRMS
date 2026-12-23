<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// The employee's fixed monthly insurance deduction (owner, 2026-12-23), dated with the pay row; null = HR types the period's share by hand.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_pay_changes', function (Blueprint $t): void {
            $t->money('insurance_deduction', true);
        });
    }

    public function down(): void
    {
        Schema::table('employee_pay_changes', fn (Blueprint $t) => $t->dropColumn('insurance_deduction'));
    }
};
