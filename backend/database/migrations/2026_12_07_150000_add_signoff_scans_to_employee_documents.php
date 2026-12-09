<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The attendance sign-off scan (Release 3 item 8): the signed paper sheet of an attendance period is an employee document of kind
 * `attendance_signoff`, carrying the period's first day; no other kind carries one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_documents', function (Blueprint $t): void {
            $t->date('period_start')->nullable();
        });
        DB::statement("alter table employee_documents add constraint employee_documents_period_start_check check ((kind = 'attendance_signoff') = (period_start is not null))");
    }

    public function down(): void
    {
        DB::statement('alter table employee_documents drop constraint if exists employee_documents_period_start_check');
        Schema::table('employee_documents', function (Blueprint $t): void {
            $t->dropColumn('period_start');
        });
    }
};
