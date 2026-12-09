<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** Warnings (إنذار, Release 3 item 2): HR writes each warning's text for its case and prints the company's «نموذج انذار». */
return new class extends Migration
{
    private const GRANTS = [
        'warning.view.all' => ['developer', 'hr', 'ceo'],
        'warning.manage.all' => ['developer', 'hr'],
    ];

    public function up(): void
    {
        Schema::create('employee_warnings', function (Blueprint $t): void {
            $t->standardId();
            $t->foreignUuid('employee_id')->constrained('employees');
            $t->date('issued_on');
            $t->text('body');
            $t->integer('version')->default(1);
            $t->standardAudit();
            $t->index(['employee_id', 'issued_on']);
        });

        $now = now();
        $roles = DB::table('roles')->pluck('id', 'slug');
        foreach (self::GRANTS as $name => $slugs) {
            [$resource, $action, $scope] = explode('.', $name);
            $id = (string) Str::uuid7();
            DB::table('permissions')->insert(['id' => $id, 'resource' => $resource, 'action' => $action, 'scope' => $scope, 'created_at' => $now, 'updated_at' => $now]);
            DB::table('role_permissions')->insert(array_map(fn (string $slug) => ['role_id' => $roles[$slug], 'permission_id' => $id], array_filter($slugs, fn (string $s) => isset($roles[$s]))));
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::GRANTS) as $name) {
            [$resource, $action, $scope] = explode('.', $name);
            DB::table('permissions')->where(['resource' => $resource, 'action' => $action, 'scope' => $scope])->delete();
        }
        Schema::dropIfExists('employee_warnings');
    }
};
