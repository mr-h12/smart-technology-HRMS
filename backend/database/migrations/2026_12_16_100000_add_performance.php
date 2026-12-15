<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Performance (lite) «تقييم الأداء» (Release 4, docs/superpowers/specs/2026-12-15-performance-design.md, owner 2026-12-15): half-year
 * cycles, HR's criteria scored 1–5, one review per employee and cycle written by the site manager (submitted to HR) or by HR.
 */
return new class extends Migration
{
    private const CRITERIA = [
        ['الالتزام بالمواعيد', 'Punctuality'],
        ['جودة الشغل', 'Quality of work'],
        ['التعاون مع الفريق', 'Teamwork'],
        ['السلامة المهنية', 'Safety'],
        ['الانضباط والسلوك', 'Discipline and conduct'],
    ];

    /** resource.action.scope => the roles that hold it (owner, 2026-12-15) */
    private const PERMISSIONS = [
        'performance.view.all' => ['hr', 'ceo', 'developer'],
        'performance.manage.all' => ['hr', 'developer'],
        'performance.rate.own' => ['manager'],
    ];

    public function up(): void
    {
        Schema::create('performance_criteria', function (Blueprint $t): void {
            $t->standardId();
            $t->string('name_ar', 80);
            $t->string('name_en', 80)->nullable();
            $t->smallInteger('sort')->default(0);
            $t->boolean('active')->default(true);
            $t->integer('version')->default(1);
            $t->standardAudit();
        });

        Schema::create('performance_cycles', function (Blueprint $t): void {
            $t->standardId();
            $t->smallInteger('year');
            $t->smallInteger('half');
            $t->string('status', 6)->default('open');
            $t->integer('version')->default(1);
            $t->standardAudit();
        });
        DB::statement('alter table performance_cycles add constraint performance_cycles_half_check check (half in (1, 2))');
        DB::statement('alter table performance_cycles add constraint performance_cycles_year_check check (year between 2026 and 2100)');
        DB::statement("alter table performance_cycles add constraint performance_cycles_status_check check (status in ('open', 'closed'))");
        DB::statement('create unique index performance_cycles_one on performance_cycles (year, half) where deleted_at is null');

        Schema::create('performance_reviews', function (Blueprint $t): void {
            $t->standardId();
            $t->foreignUuid('cycle_id')->constrained('performance_cycles');
            $t->foreignUuid('employee_id')->constrained('employees');
            $t->foreignUuid('rater_id')->constrained('users');
            $t->string('status', 9);
            $t->jsonb('scores');
            $t->decimal('score', 3, 2);
            $t->string('note', 1000)->nullable();
            $t->string('return_reason', 1000)->nullable();
            $t->string('edit_reason', 1000)->nullable();
            $t->timestampTz('submitted_at')->nullable();
            $t->foreignUuid('approved_by')->nullable()->constrained('users');
            $t->timestampTz('approved_at')->nullable();
            $t->integer('version')->default(1);
            $t->standardAudit();
            $t->index(['cycle_id', 'status']);
        });
        DB::statement("alter table performance_reviews add constraint performance_reviews_status_check check (status in ('draft', 'submitted', 'returned', 'approved'))");
        DB::statement('alter table performance_reviews add constraint performance_reviews_score_check check (score between 1 and 5)');
        DB::statement('create unique index performance_reviews_one on performance_reviews (cycle_id, employee_id) where deleted_at is null');

        $now = now();
        foreach (self::CRITERIA as $i => [$ar, $en]) {
            DB::table('performance_criteria')->insert(['id' => (string) Str::uuid7(), 'name_ar' => $ar, 'name_en' => $en, 'sort' => $i + 1, 'created_at' => $now, 'updated_at' => $now]);
        }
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
        DB::table('permissions')->where('resource', 'performance')->delete();
        Schema::drop('performance_reviews');
        Schema::drop('performance_cycles');
        Schema::drop('performance_criteria');
    }
};
