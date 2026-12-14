<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * HR carries or pays out a chosen number of days, not always the whole remaining balance (owner, 2026-12-14). `days` keeps what moves;
 * `balance_days` keeps the remaining balance HR chose against, so a later change of the balance still flags the row «تغيّر الرصيد».
 * Rows written before this moved the whole balance, so their balance is their days.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leave_year_decisions', function (Blueprint $t): void {
            $t->integer('balance_days')->nullable();
        });
        DB::table('leave_year_decisions')->where('choice', '<>', 'none')->update(['balance_days' => DB::raw('days')]);
        DB::statement('alter table leave_year_decisions add constraint leave_year_decisions_balance_days_check check (balance_days is null or days <= balance_days)');
    }

    public function down(): void
    {
        DB::statement('alter table leave_year_decisions drop constraint leave_year_decisions_balance_days_check');
        Schema::table('leave_year_decisions', function (Blueprint $t): void {
            $t->dropColumn('balance_days');
        });
    }
};
