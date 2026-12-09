<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Offboarding (إنهاء الخدمة, Release 3 item 4): one open case per employee from the resignation (or the company's decision) to the
 * clearance «شهادة إخلاء طرف» and the end-of-service bonus «مكافأة نهاية الخدمة».
 */
return new class extends Migration
{
    private const GRANTS = [
        'offboarding.view.all' => ['developer', 'hr', 'ceo'],
        'offboarding.manage.all' => ['developer', 'hr'],
    ];

    public function up(): void
    {
        Schema::create('employee_offboardings', function (Blueprint $t): void {
            $t->standardId();
            $t->foreignUuid('employee_id')->constrained('employees');
            $t->string('kind', 20);
            $t->date('submitted_on');
            $t->date('last_day');
            $t->string('reason', 500)->nullable();
            $t->money('eos_amount', true);
            $t->string('eos_note', 500)->nullable();
            $t->date('cleared_on')->nullable();
            $t->integer('version')->default(1);
            $t->standardAudit();
        });
        DB::statement("alter table employee_offboardings add constraint employee_offboardings_kind_check check (kind in ('resignation', 'termination', 'contract_end'))");
        DB::statement('alter table employee_offboardings add constraint employee_offboardings_last_day_check check (last_day >= submitted_on)');
        DB::statement('alter table employee_offboardings add constraint employee_offboardings_eos_check check (eos_amount is null or eos_amount >= 0)');
        DB::statement('create unique index employee_offboardings_one_per_employee on employee_offboardings (employee_id) where deleted_at is null');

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
        Schema::dropIfExists('employee_offboardings');
    }
};
