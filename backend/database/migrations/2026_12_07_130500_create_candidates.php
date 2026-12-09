<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Candidates «المرشحين» (owner 2026-12-09, onboarding س1 ب, س2 ب): the people HR offers a job before they are employees. HR types the
 * salary of each offer; the «خطاب قبول توظيف» prints from the candidate; «تعيين» opens the new-employee form and links the employee.
 */
return new class extends Migration
{
    private const GRANTS = [
        'candidate.view.all' => ['developer', 'hr', 'ceo'],
        'candidate.manage.all' => ['developer', 'hr'],
    ];

    public function up(): void
    {
        Schema::create('candidates', function (Blueprint $t): void {
            $t->standardId();
            $t->string('name_ar', 120);
            $t->string('gender', 6);
            $t->string('phone', 20)->nullable();
            $t->string('address', 255)->nullable();
            $t->string('job_title', 80);
            $t->money('salary');
            $t->date('start_date');
            $t->date('reply_by');
            $t->string('status', 10)->default('offered');
            $t->foreignUuid('employee_id')->nullable()->constrained('employees');
            $t->string('note', 1000)->nullable();
            $t->integer('version')->default(1);
            $t->standardAudit();
        });
        DB::statement("alter table candidates add constraint candidates_gender_check check (gender in ('male', 'female'))");
        DB::statement("alter table candidates add constraint candidates_status_check check (status in ('offered', 'accepted', 'declined', 'hired'))");
        DB::statement("alter table candidates add constraint candidates_hired_check check ((status = 'hired') = (employee_id is not null))");
        DB::statement('alter table candidates add constraint candidates_salary_check check (salary > 0)');
        DB::statement('create unique index candidates_one_per_employee on candidates (employee_id) where employee_id is not null and deleted_at is null');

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
        Schema::dropIfExists('candidates');
    }
};
