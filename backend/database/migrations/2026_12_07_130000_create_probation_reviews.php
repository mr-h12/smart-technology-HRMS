<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** Onboarding (التعيين, Release 3 item 6): HR's decision at the end of the 90-day probation, one per employee. */
return new class extends Migration
{
    private const GRANTS = [
        'probation.view.all' => ['developer', 'hr', 'ceo'],
        'probation.decide.all' => ['developer', 'hr'],
    ];

    public function up(): void
    {
        Schema::create('probation_reviews', function (Blueprint $t): void {
            $t->standardId();
            $t->foreignUuid('employee_id')->constrained('employees');
            $t->string('outcome', 20);
            $t->date('decided_on');
            $t->date('extended_to')->nullable();
            $t->string('note', 1000)->nullable();
            $t->integer('version')->default(1);
            $t->standardAudit();
        });
        DB::statement("alter table probation_reviews add constraint probation_reviews_outcome_check check (outcome in ('confirmed', 'extended', 'ended'))");
        DB::statement("alter table probation_reviews add constraint probation_reviews_extended_check check ((outcome = 'extended') = (extended_to is not null))");
        DB::statement('alter table probation_reviews add constraint probation_reviews_extended_after_check check (extended_to is null or extended_to > decided_on)');
        DB::statement('create unique index probation_reviews_one_per_employee on probation_reviews (employee_id) where deleted_at is null');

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
        Schema::dropIfExists('probation_reviews');
    }
};
