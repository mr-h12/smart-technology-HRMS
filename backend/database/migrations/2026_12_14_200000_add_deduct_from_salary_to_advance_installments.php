<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// B3 (owner 2026-12-14): each installment is either deducted from salary or repaid in cash. Every stored row stays a salary row.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('advance_installments', function (Blueprint $t): void {
            $t->boolean('deduct_from_salary')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('advance_installments', function (Blueprint $t): void {
            $t->dropColumn('deduct_from_salary');
        });
    }
};
