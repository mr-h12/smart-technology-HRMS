<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Assets «العهد» (design 2026-12-16-assets): each custody item takes a status. `returned_on` stays the day an item was closed, whatever
 * closed it, so every "still held" rule keeps reading `returned_on is null`; the check keeps the two in step.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('custody_items', function (Blueprint $t): void {
            $t->string('status', 20)->default('held');
        });
        DB::table('custody_items')->whereNotNull('returned_on')->update(['status' => 'returned']);
        DB::statement("alter table custody_items add constraint custody_items_status_check check (status in ('held', 'in_repair', 'returned', 'lost', 'retired'))");
        DB::statement("alter table custody_items add constraint custody_items_status_closed_check check ((status in ('held', 'in_repair')) = (returned_on is null))");
        Schema::table('custody_items', function (Blueprint $t): void {
            $t->index(['status', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::table('custody_items', function (Blueprint $t): void {
            $t->dropIndex(['status', 'kind']);
        });
        DB::statement('alter table custody_items drop constraint custody_items_status_closed_check');
        DB::statement('alter table custody_items drop constraint custody_items_status_check');
        Schema::table('custody_items', function (Blueprint $t): void {
            $t->dropColumn('status');
        });
    }
};
