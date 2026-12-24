<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Wrong passwords no longer lock an account (owner, 2026-12-24); LoginWait keeps its short count in the cache.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn(['failed_login_attempts', 'locked_until']));   // its check goes with it
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $t): void {
            $t->smallInteger('failed_login_attempts')->default(0);
            $t->timestampTz('locked_until')->nullable();
        });
        DB::statement('alter table users add constraint users_failed_login_attempts_check check (failed_login_attempts >= 0)');
    }
};
