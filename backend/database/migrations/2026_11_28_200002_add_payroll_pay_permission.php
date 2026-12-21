<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// Payout (design 2026-11-28, "Permissions"): `pay` goes to every role holding payroll.manage.all (HR, developer), not the CEO.
return new class extends Migration
{
    public function up(): void
    {
        $id = (string) Str::uuid7();
        $now = now();
        DB::table('permissions')->insert(['id' => $id, 'resource' => 'payroll', 'action' => 'pay', 'scope' => 'all', 'created_at' => $now, 'updated_at' => $now]);
        $holders = DB::table('role_permissions as rp')->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where(['p.resource' => 'payroll', 'p.action' => 'manage', 'p.scope' => 'all'])->whereNull('p.deleted_at')
            ->pluck('rp.role_id');
        DB::table('role_permissions')->insert($holders->map(fn ($roleId) => ['role_id' => $roleId, 'permission_id' => $id])->all());
    }

    public function down(): void
    {
        // role_permissions rows go with the permission (cascadeOnDelete).
        DB::table('permissions')->where(['resource' => 'payroll', 'action' => 'pay'])->delete();
    }
};
