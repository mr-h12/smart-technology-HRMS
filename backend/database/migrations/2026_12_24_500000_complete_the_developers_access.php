<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// The developer's missing access (owner, 2026-12-24): deleting an account, new and theirs alone, and «تواريخ قادمة», until now HR's.
// Signing for HR, the CEO or a site manager stays out on purpose.
return new class extends Migration
{
    private const DELETE = ['resource' => 'user', 'action' => 'delete', 'scope' => 'all'];

    private const REMINDERS = ['resource' => 'reminder', 'action' => 'view', 'scope' => 'all'];

    public function up(): void
    {
        $now = now();
        DB::table('permissions')->insert(['id' => (string) Str::uuid7(), ...self::DELETE, 'created_at' => $now, 'updated_at' => $now]);
        foreach (DB::table('roles')->where('slug', 'developer')->pluck('id') as $role) {
            foreach ([self::DELETE, self::REMINDERS] as $permission) {
                // insertOrIgnore: the developer may have ticked the reminders in the role editor already.
                DB::table('role_permissions')->insertOrIgnore(['role_id' => $role, 'permission_id' => DB::table('permissions')->where($permission)->value('id')]);
            }
        }
    }

    public function down(): void
    {
        // role_permissions rows go with the permission (cascadeOnDelete).
        DB::table('permissions')->where(self::DELETE)->delete();
        DB::table('role_permissions')->whereIn('role_id', DB::table('roles')->where('slug', 'developer')->select('id'))
            ->whereIn('permission_id', DB::table('permissions')->where(self::REMINDERS)->select('id'))->delete();
    }
};
