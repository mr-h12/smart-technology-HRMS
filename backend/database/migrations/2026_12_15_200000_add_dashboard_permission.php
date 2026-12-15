<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// CEO dashboard «لوحة المدير العام» (Release 4, docs/superpowers/specs/2026-12-15-ceo-dashboard-design.md): the CEO and the developer only,
// not HR (owner, 2026-12-15).
return new class extends Migration
{
    private const ROLES = ['ceo', 'developer'];

    public function up(): void
    {
        $now = now();
        $id = (string) Str::uuid7();
        DB::table('permissions')->insert(['id' => $id, 'resource' => 'dashboard', 'action' => 'view', 'scope' => 'all', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('role_permissions')->insert(DB::table('roles')->whereIn('slug', self::ROLES)->pluck('id')
            ->map(fn ($roleId) => ['role_id' => $roleId, 'permission_id' => $id])->all());
    }

    public function down(): void
    {
        // role_permissions rows go with the permission (cascadeOnDelete).
        DB::table('permissions')->where(['resource' => 'dashboard', 'action' => 'view'])->delete();
    }
};
