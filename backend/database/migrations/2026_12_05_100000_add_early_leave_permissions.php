<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The early-leave permission (إذن انصراف, Release 3 item 1; owner 2026-12-05): a fourth attendance request type, shaped as the late
 * permission (in_time = from, out_time = to, its minutes; site_id optional for office staff). Its two limits are settings, blank = no
 * limit (calculations §12).
 */
return new class extends Migration
{
    private const BEFORE = "(type = 'overtime' and minutes is not null and minutes between 1 and 960 and amount is null and in_time is not null and out_time is not null)
            or (type = 'advance' and amount is not null and amount > 0 and minutes is null and in_time is null and out_time is null)";

    private const KEYS = ['early_leave_permission_max_minutes', 'early_leave_permission_max_per_month'];

    public function up(): void
    {
        $this->check("'late', 'early'");

        $now = now();
        DB::table('settings')->insert(array_map(fn (string $key) => ['id' => (string) Str::uuid7(), 'key' => $key, 'value' => '', 'created_at' => $now, 'updated_at' => $now],
            self::KEYS));
    }

    public function down(): void
    {
        if (DB::table('attendance_requests')->where('type', 'early')->exists()) {
            throw new RuntimeException('Early-leave permissions exist; keep them or move them aside before rolling back.');
        }
        DB::table('settings')->whereIn('key', self::KEYS)->delete();
        $this->check("'late'");
    }

    /** The type check of 2026_12_04_100000 with the time-permission types given. */
    private function check(string $timeTypes): void
    {
        DB::statement('alter table attendance_requests drop constraint attendance_requests_type_check');
        DB::statement('alter table attendance_requests add constraint attendance_requests_type_check check (
            ('.self::BEFORE.") and site_id is not null
            or (type in ({$timeTypes}) and minutes is not null and minutes between 1 and 960 and amount is null and in_time is not null and out_time is not null and in_time < out_time)
        )");
    }
};
