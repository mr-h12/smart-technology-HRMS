<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** The most an employee may owe in advances, as a percentage of their pay, per kind of advance (owner, 2026-12-23). Blank = no limit, until HR types one. */
return new class extends Migration
{
    private const KEYS = ['advance_limit_percent_same_period', 'advance_limit_percent_installments'];

    public function up(): void
    {
        $now = now();
        DB::table('settings')->insert(array_map(fn (string $key) => ['id' => (string) Str::uuid7(), 'key' => $key, 'value' => '', 'created_at' => $now, 'updated_at' => $now], self::KEYS));
    }

    public function down(): void
    {
        DB::table('settings')->whereIn('key', self::KEYS)->delete();
    }
};
