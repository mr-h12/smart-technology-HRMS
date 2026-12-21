<?php

declare(strict_types=1);

use App\Modules\Settings\Application\BusinessRules;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// The company's social insurance number printed on every payslip (design 2026-11-29).
return new class extends Migration
{
    public function up(): void
    {
        DB::table('settings')->insert(['id' => (string) Str::uuid7(), 'key' => 'company_insurance_number', 'value' => '2836522', 'created_at' => now(), 'updated_at' => now()]);
        BusinessRules::forgetCache();
    }

    public function down(): void
    {
        DB::table('settings')->where('key', 'company_insurance_number')->delete();
        BusinessRules::forgetCache();
    }
};
