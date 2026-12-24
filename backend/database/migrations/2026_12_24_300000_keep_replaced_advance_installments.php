<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Replaced installments are soft-deleted (coding standards §7), so only the rows in force need one date each. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('advance_installments', fn (Blueprint $t) => $t->dropUnique(['advance_id', 'due_date']));
        DB::statement('create unique index advance_installments_advance_id_due_date_unique on advance_installments (advance_id, due_date) where deleted_at is null');
    }

    public function down(): void
    {
        DB::statement('drop index advance_installments_advance_id_due_date_unique');
        // The older rule allows one row per date, deleted ones included; the audit log keeps the replaced schedules.
        DB::table('advance_installments')->whereNotNull('deleted_at')->delete();
        Schema::table('advance_installments', fn (Blueprint $t) => $t->unique(['advance_id', 'due_date']));
    }
};
