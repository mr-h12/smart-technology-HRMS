<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Whether the overtime a site manager records needs HR's approval, per field type (owner, 2026-12-04, revised س4, then 1أ–4أ). Seeded
 * with today's behaviour, so no figure moves until HR changes one: engineers and day laborers yes, permanent workers no. Office overtime
 * stays HR's monthly total (decision 1ج) and has no setting.
 */
return new class extends Migration
{
    private const VALUES = [
        'overtime_needs_approval_engineer' => '1',
        'overtime_needs_approval_permanent_worker' => '0',
        'overtime_needs_approval_day_laborer' => '1',
    ];

    public function up(): void
    {
        $now = now();
        foreach (self::VALUES as $key => $value) {
            DB::table('settings')->insert(['id' => (string) Str::uuid7(), 'key' => $key, 'value' => $value, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        DB::table('settings')->whereIn('key', array_keys(self::VALUES))->delete();
    }
};
