<?php

use App\Modules\Settings\Application\BusinessRules;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// Date reminders (docs/superpowers/specs/2026-11-26-date-reminders-design.md): HR only hears and lists them; lead days and the probation length are settings.
return new class extends Migration
{
    private const PERMISSION = ['resource' => 'reminder', 'action' => 'view', 'scope' => 'all'];

    private const SETTINGS = [
        'reminder_days_contract_end' => '30',
        'reminder_days_probation_end' => '14',
        'reminder_days_document_expiry' => '30',
        'probation_days' => '90',
    ];

    public function up(): void
    {
        $now = now();
        $id = (string) Str::uuid7();
        DB::table('permissions')->insert(['id' => $id, ...self::PERMISSION, 'created_at' => $now, 'updated_at' => $now]);
        foreach (DB::table('roles')->where('slug', 'hr')->pluck('id') as $role) {
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $id]);
        }
        DB::table('settings')->insert(array_map(
            fn (string $key, string $value) => ['id' => (string) Str::uuid7(), 'key' => $key, 'value' => $value, 'created_at' => $now, 'updated_at' => $now],
            array_keys(self::SETTINGS),
            self::SETTINGS,
        ));
        BusinessRules::forgetCache();
    }

    public function down(): void
    {
        DB::table('permissions')->where(self::PERMISSION)->delete();
        DB::table('settings')->whereIn('key', array_keys(self::SETTINGS))->delete();
        BusinessRules::forgetCache();
    }
};
