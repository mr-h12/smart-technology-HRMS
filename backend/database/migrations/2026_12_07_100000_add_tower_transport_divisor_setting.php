<?php

declare(strict_types=1);

use App\Modules\Settings\Application\BusinessRules;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// The divisor of the tower transport allowance, formerly the literal 4 in OfficeEngine (owner, 2026-12-05, client question 27).
return new class extends Migration
{
    public function up(): void
    {
        DB::table('settings')->insert(['id' => (string) Str::uuid7(), 'key' => 'tower_transport_divisor', 'value' => '4', 'created_at' => now(), 'updated_at' => now()]);
        BusinessRules::forgetCache();
    }

    public function down(): void
    {
        DB::table('settings')->where('key', 'tower_transport_divisor')->delete();
        BusinessRules::forgetCache();
    }
};
