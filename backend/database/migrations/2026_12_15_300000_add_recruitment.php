<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Recruitment (lite) «التوظيف» (Release 4, docs/superpowers/specs/2026-12-15-recruitment-design.md, owner 2026-12-15): jobs, the
 * candidate stages applied → interview → offered → accepted → hired with rejected / declined, interviews, and one CV per candidate.
 * The offer fields become required from the offer on; the candidates recorded before (offered, accepted, declined, hired) keep them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('job_openings', function (Blueprint $t): void {
            $t->standardId();
            $t->string('title', 80);
            $t->string('employee_type', 20);
            $t->foreignUuid('site_id')->nullable()->constrained('sites');
            $t->smallInteger('openings');
            $t->string('status', 6)->default('open');
            $t->string('note', 1000)->nullable();
            $t->integer('version')->default(1);
            $t->standardAudit();
        });
        DB::statement("alter table job_openings add constraint job_openings_type_check check (employee_type in ('office', 'engineer', 'permanent_worker', 'day_laborer'))");
        DB::statement("alter table job_openings add constraint job_openings_status_check check (status in ('open', 'closed'))");
        DB::statement('alter table job_openings add constraint job_openings_openings_check check (openings between 1 and 999)');

        Schema::table('candidates', function (Blueprint $t): void {
            $t->foreignUuid('job_opening_id')->nullable()->constrained('job_openings');
            $t->string('reason', 1000)->nullable();
            $t->uuid('cv_id')->nullable();
            $t->string('cv_mime', 40)->nullable();
            $t->string('cv_original_name', 255)->nullable();
            $t->integer('cv_size_bytes')->nullable();
            $t->index('job_opening_id');
        });
        DB::statement('alter table candidates alter column salary drop not null, alter column start_date drop not null, alter column reply_by drop not null');
        DB::statement('alter table candidates drop constraint candidates_status_check, drop constraint candidates_salary_check');
        DB::statement("alter table candidates alter column status set default 'applied', alter column status type varchar(10)");
        DB::statement("alter table candidates add constraint candidates_status_check check (status in ('applied', 'interview', 'offered', 'accepted', 'hired', 'rejected', 'declined'))");
        DB::statement('alter table candidates add constraint candidates_salary_check check (salary is null or salary > 0)');
        DB::statement("alter table candidates add constraint candidates_offer_check check (status not in ('offered', 'accepted', 'hired') or (salary is not null and start_date is not null and reply_by is not null))");
        DB::statement('alter table candidates add constraint candidates_cv_check check ((cv_id is null) = (cv_mime is null))');

        Schema::create('candidate_interviews', function (Blueprint $t): void {
            $t->standardId();
            $t->foreignUuid('candidate_id')->constrained('candidates');
            $t->timestampTz('at');
            $t->string('interviewer', 120);
            $t->string('result', 8)->default('pending');
            $t->string('note', 1000)->nullable();
            $t->integer('version')->default(1);
            $t->standardAudit();
            $t->index(['candidate_id', 'at']);
        });
        DB::statement("alter table candidate_interviews add constraint candidate_interviews_result_check check (result in ('pending', 'passed', 'failed'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('candidate_interviews');
        DB::statement('alter table candidates drop constraint candidates_cv_check, drop constraint candidates_offer_check, drop constraint candidates_salary_check, drop constraint candidates_status_check');
        Schema::table('candidates', function (Blueprint $t): void {
            $t->dropConstrainedForeignId('job_opening_id');
            $t->dropColumn(['reason', 'cv_id', 'cv_mime', 'cv_original_name', 'cv_size_bytes']);
        });
        // a candidate added after this migration may have no offer fields: down() refuses rather than invent them
        DB::statement("alter table candidates alter column status set default 'offered'");
        DB::statement("alter table candidates add constraint candidates_status_check check (status in ('offered', 'accepted', 'declined', 'hired'))");
        DB::statement('alter table candidates add constraint candidates_salary_check check (salary > 0)');
        DB::statement('alter table candidates alter column salary set not null, alter column start_date set not null, alter column reply_by set not null');
        Schema::dropIfExists('job_openings');
    }
};
