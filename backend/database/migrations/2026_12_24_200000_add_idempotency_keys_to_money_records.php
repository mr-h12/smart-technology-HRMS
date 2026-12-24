<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A retried save of an advance, a cash repayment or a payment answers the first one (coding standards §8). Older rows have no key. */
return new class extends Migration
{
    private const TABLES = ['employee_advances', 'advance_repayments', 'payroll_payments'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->uuid('idempotency_key')->nullable()->unique());
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('idempotency_key'));
        }
    }
};
