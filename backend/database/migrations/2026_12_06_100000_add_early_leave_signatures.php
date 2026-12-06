<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The employee's signature on an early-leave permission (owner, 2026-12-06): drawn on the site manager's phone for a field employee,
 * or by HR for office staff when the setting lets HR sign; optional, and it may be added later while the permission is not refused.
 * The image is a private file; the row keeps its path, checksum, who drew it and when.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_requests', function (Blueprint $t) {
            $t->text('employee_signature_path')->nullable();
            $t->string('employee_signature_checksum', 64)->nullable();
            $t->uuid('employee_signed_by')->nullable();
            $t->timestampTz('employee_signed_at')->nullable();
        });
        DB::statement("alter table attendance_requests add constraint attendance_requests_employee_signature_check check (
            (employee_signature_path is null and employee_signature_checksum is null and employee_signed_by is null and employee_signed_at is null)
            or (type = 'early' and employee_signature_path is not null and employee_signature_checksum is not null and employee_signed_by is not null and employee_signed_at is not null)
        )");

        $now = now();
        DB::table('settings')->insert(['id' => (string) Str::uuid7(), 'key' => 'early_leave_hr_signs_office', 'value' => '1', 'created_at' => $now, 'updated_at' => $now]);
    }

    public function down(): void
    {
        if (DB::table('attendance_requests')->whereNotNull('employee_signature_path')->exists()) {
            throw new RuntimeException('Signed early-leave permissions exist; keep them or move their signatures aside before rolling back.');
        }
        DB::table('settings')->where('key', 'early_leave_hr_signs_office')->delete();
        DB::statement('alter table attendance_requests drop constraint attendance_requests_employee_signature_check');
        Schema::table('attendance_requests', function (Blueprint $t) {
            $t->dropColumn(['employee_signature_path', 'employee_signature_checksum', 'employee_signed_by', 'employee_signed_at']);
        });
    }
};
