<?php

declare(strict_types=1);

use App\Modules\Settings\Application\BusinessRules;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// How far before its start an arrival still belongs to a shift that crosses midnight (owner, 2026-12-06, client question 28).
return new class extends Migration
{
    public function up(): void
    {
        DB::table('settings')->insert(['id' => (string) Str::uuid7(), 'key' => 'night_shift_window_minutes', 'value' => '240', 'created_at' => now(), 'updated_at' => now()]);
        BusinessRules::forgetCache();
    }

    public function down(): void
    {
        DB::table('settings')->where('key', 'night_shift_window_minutes')->delete();
        BusinessRules::forgetCache();
    }
};
