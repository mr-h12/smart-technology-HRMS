<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// The site manager signs «المدير المسئول» on the papers they print, of employees in reach (owner, 2026-12-23): their own «توقيعي» and
// the new hr_forms.sign_manager.own. The developer role does not get it; the developer console can grant it.
return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        $id = (string) Str::uuid7();
        DB::table('permissions')->insert(['id' => $id, 'resource' => 'hr_forms', 'action' => 'sign_manager', 'scope' => 'own', 'created_at' => $now, 'updated_at' => $now]);
        $permissions = [$id, ...$this->signature()];
        foreach (DB::table('roles')->where('slug', 'manager')->pluck('id') as $role) {
            DB::table('role_permissions')->insertOrIgnore(array_map(fn ($permission) => ['role_id' => $role, 'permission_id' => $permission], $permissions));
        }
    }

    public function down(): void
    {
        // the new permission's role_permissions rows go with it (cascadeOnDelete)
        DB::table('permissions')->where(['resource' => 'hr_forms', 'action' => 'sign_manager'])->delete();
        DB::table('role_permissions')->whereIn('role_id', DB::table('roles')->where('slug', 'manager')->pluck('id'))
            ->whereIn('permission_id', $this->signature())->delete();
    }

    /** @return list<mixed> */
    private function signature(): array
    {
        return DB::table('permissions')->where(['resource' => 'hr_signatures', 'action' => 'manage', 'scope' => 'own'])->pluck('id')->all();
    }
};
