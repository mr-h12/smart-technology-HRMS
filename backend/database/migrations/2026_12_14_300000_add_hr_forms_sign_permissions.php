<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// System signing (docs/superpowers/specs/2026-12-14-system-signing-design.md): HR signs the HR line and the CEO the CEO line of a paper.
// The developer role gets neither; the developer console can grant them.
return new class extends Migration
{
    /** action => the role slug that holds it */
    private const GRANTS = ['sign_hr' => 'hr', 'sign_ceo' => 'ceo'];

    public function up(): void
    {
        $now = now();
        foreach (self::GRANTS as $action => $slug) {
            $id = (string) Str::uuid7();
            DB::table('permissions')->insert(['id' => $id, 'resource' => 'hr_forms', 'action' => $action, 'scope' => 'all', 'created_at' => $now, 'updated_at' => $now]);
            DB::table('role_permissions')->insert(DB::table('roles')->where('slug', $slug)->pluck('id')
                ->map(fn ($roleId) => ['role_id' => $roleId, 'permission_id' => $id])->all());
        }
    }

    public function down(): void
    {
        // role_permissions rows go with the permissions (cascadeOnDelete).
        DB::table('permissions')->where('resource', 'hr_forms')->whereIn('action', array_keys(self::GRANTS))->delete();
    }
};
