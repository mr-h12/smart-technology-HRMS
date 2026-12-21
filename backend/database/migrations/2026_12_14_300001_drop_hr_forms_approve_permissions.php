<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// System signing replaced the approve step (docs/superpowers/specs/2026-12-14-system-signing-design.md):
// nothing checks these two permissions any more, so the roles screen stops listing them (owner, 2026-12-14).
return new class extends Migration
{
    /** action => the role slugs that held it when it was created */
    private const OLD = ['approve' => ['ceo'], 'approve_leave_request' => ['hr', 'ceo']];

    public function up(): void
    {
        // role_permissions rows go with the permissions (cascadeOnDelete).
        DB::table('permissions')->where('resource', 'hr_forms')->whereIn('action', array_keys(self::OLD))->delete();
    }

    public function down(): void
    {
        $now = now();
        foreach (self::OLD as $action => $slugs) {
            $id = (string) Str::uuid7();
            DB::table('permissions')->insert(['id' => $id, 'resource' => 'hr_forms', 'action' => $action, 'scope' => 'all', 'created_at' => $now, 'updated_at' => $now]);
            DB::table('role_permissions')->insert(DB::table('roles')->whereIn('slug', $slugs)->pluck('id')
                ->map(fn ($roleId) => ['role_id' => $roleId, 'permission_id' => $id])->all());
        }
    }
};
