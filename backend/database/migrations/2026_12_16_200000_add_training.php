<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Training (lite) «التدريب» (Release 4, docs/superpowers/specs/2026-12-15-training-design.md, owner 2026-12-15): courses, HR's
 * enrolments with their result (enrolled, completed, absent) and an optional certificate.
 */
return new class extends Migration
{
    /** resource.action.scope => the roles that hold it (owner, 2026-12-15) */
    private const PERMISSIONS = [
        'training.view.all' => ['hr', 'ceo', 'developer'],
        'training.manage.all' => ['hr', 'developer'],
    ];

    public function up(): void
    {
        Schema::create('training_courses', function (Blueprint $t): void {
            $t->standardId();
            $t->string('title', 120);
            $t->string('provider', 120)->nullable();
            $t->date('start_date');
            $t->date('end_date');
            $t->string('location', 120)->nullable();
            $t->string('note', 1000)->nullable();
            $t->integer('version')->default(1);
            $t->standardAudit();
            $t->index('start_date');
        });
        DB::statement('alter table training_courses add constraint training_courses_dates_check check (end_date >= start_date)');

        Schema::create('training_enrolments', function (Blueprint $t): void {
            $t->standardId();
            $t->foreignUuid('course_id')->constrained('training_courses');
            $t->foreignUuid('employee_id')->constrained('employees');
            $t->string('status', 9)->default('enrolled');
            $t->string('note', 1000)->nullable();
            $t->uuid('cert_id')->nullable();
            $t->string('cert_mime', 40)->nullable();
            $t->string('cert_original_name', 255)->nullable();
            $t->integer('cert_size_bytes')->nullable();
            $t->integer('version')->default(1);
            $t->standardAudit();
            $t->index('employee_id');
        });
        DB::statement("alter table training_enrolments add constraint training_enrolments_status_check check (status in ('enrolled', 'completed', 'absent'))");
        DB::statement('alter table training_enrolments add constraint training_enrolments_cert_check check ((cert_id is null) = (cert_mime is null))');
        DB::statement('create unique index training_enrolments_one on training_enrolments (course_id, employee_id) where deleted_at is null');

        $now = now();
        foreach (self::PERMISSIONS as $triple => $roles) {
            [$resource, $action, $scope] = explode('.', $triple);
            $id = (string) Str::uuid7();
            DB::table('permissions')->insert(['id' => $id, 'resource' => $resource, 'action' => $action, 'scope' => $scope, 'created_at' => $now, 'updated_at' => $now]);
            DB::table('role_permissions')->insert(DB::table('roles')->whereIn('slug', $roles)->pluck('id')
                ->map(fn ($roleId) => ['role_id' => $roleId, 'permission_id' => $id])->all());
        }
    }

    public function down(): void
    {
        // role_permissions rows go with the permission (cascadeOnDelete).
        DB::table('permissions')->where('resource', 'training')->delete();
        Schema::drop('training_enrolments');
        Schema::drop('training_courses');
    }
};
