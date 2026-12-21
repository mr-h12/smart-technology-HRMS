<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// Site labor cost «ملخص المواقع» (Release 4, docs/superpowers/specs/2026-12-15-site-labor-cost-design.md): HR, the CEO and the
// developer read it (owner, 2026-12-14).
return new class extends Migration
{
    private const ROLES = ['hr', 'ceo', 'developer'];

    public function up(): void
    {
        $now = now();
        $id = (string) Str::uuid7();
        DB::table('permissions')->insert(['id' => $id, 'resource' => 'site_cost', 'action' => 'view', 'scope' => 'all', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('role_permissions')->insert(DB::table('roles')->whereIn('slug', self::ROLES)->pluck('id')
            ->map(fn ($roleId) => ['role_id' => $roleId, 'permission_id' => $id])->all());
    }

    public function down(): void
    {
        // role_permissions rows go with the permission (cascadeOnDelete).
        DB::table('permissions')->where(['resource' => 'site_cost', 'action' => 'view'])->delete();
    }
};
