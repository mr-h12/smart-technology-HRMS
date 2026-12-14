<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * «نسي البصمة» deducts one fraction of a day for everyone, 0 until HR sets it (owner, 2026-12-14). A database that ran the first version
 * of 2026_12_13_100000 (before it reached main) holds a second setting for half a punch and the old 0.5 seed: drop the one, reset the
 * other. On a fresh database both are no-ops.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('settings')->where('key', 'half_punch_deduction_days')->delete();
        DB::table('settings')->where(['key' => 'missed_punch_deduction_days', 'value' => '0.5'])->update(['value' => '0', 'updated_at' => now()]);
    }

    public function down(): void
    {
        if (DB::table('settings')->where('key', 'half_punch_deduction_days')->doesntExist()) {
            DB::table('settings')->insert(['id' => (string) Str::uuid7(), 'key' => 'half_punch_deduction_days', 'value' => '0.25', 'created_at' => now(), 'updated_at' => now()]);
        }
    }
};
