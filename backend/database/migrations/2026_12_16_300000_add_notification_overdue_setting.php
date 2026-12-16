<?php

declare(strict_types=1);

use App\Modules\Settings\Application\BusinessRules;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// The working days a request may wait on its decision before the inbox lists it under «متأخر» (owner, 2026-12-15).
return new class extends Migration
{
    public function up(): void
    {
        DB::table('settings')->insert(['id' => (string) Str::uuid7(), 'key' => 'notification_overdue_working_days', 'value' => '2', 'created_at' => now(), 'updated_at' => now()]);
        BusinessRules::forgetCache();
    }

    public function down(): void
    {
        DB::table('settings')->where('key', 'notification_overdue_working_days')->delete();
        BusinessRules::forgetCache();
    }
};
