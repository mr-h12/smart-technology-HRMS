<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The custody register (عهدة, Release 3 item 5): what each employee holds, handed over and returned. Clearance waits until every item
 * is back. HR keeps it; the CEO reads it.
 */
return new class extends Migration
{
    private const GRANTS = [
        'custody.view.all' => ['developer', 'hr', 'ceo'],
        'custody.manage.all' => ['developer', 'hr'],
    ];

    public function up(): void
    {
        Schema::create('custody_items', function (Blueprint $t): void {
            $t->standardId();
            $t->foreignUuid('employee_id')->constrained('employees');
            $t->string('kind', 20);
            $t->string('description', 255);
            $t->string('identifier', 100)->nullable();
            $t->date('handed_on');
            $t->date('returned_on')->nullable();
            $t->text('return_note')->nullable();
            $t->text('note')->nullable();
            $t->integer('version')->default(1);
            $t->standardAudit();
            $t->index(['employee_id', 'returned_on']);
        });
        DB::statement("alter table custody_items add constraint custody_items_kind_check check (kind in ('mobile_line','mobile_phone','laptop','tool','vehicle','money','document','other'))");
        DB::statement("alter table custody_items add constraint custody_items_line_number_check check (kind <> 'mobile_line' or identifier is not null)");
        DB::statement('alter table custody_items add constraint custody_items_returned_after_handed check (returned_on is null or returned_on >= handed_on)');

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
        Schema::dropIfExists('custody_items');
    }
};
