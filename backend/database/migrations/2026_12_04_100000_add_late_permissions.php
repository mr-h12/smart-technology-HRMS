<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The late permission (إذن تأخير, Release 3 item 1; owner 2026-12-04): a third attendance request type. It holds the permitted window
 * (in_time = from, out_time = to) and its minutes; office staff have no site, so site_id becomes optional for this type only. The two
 * limits are settings, blank = no limit (calculations §12).
 */
return new class extends Migration
{
    private const OLD = "(type = 'overtime' and minutes is not null and minutes between 1 and 960 and amount is null and in_time is not null and out_time is not null)
            or (type = 'advance' and amount is not null and amount > 0 and minutes is null and in_time is null and out_time is null)";

    public function up(): void
    {
        DB::statement('alter table attendance_requests drop constraint '.$this->typeCheck());
        DB::statement('alter table attendance_requests alter column site_id drop not null');
        DB::statement('alter table attendance_requests add constraint attendance_requests_type_check check (
            ('.self::OLD.") and site_id is not null
            or (type = 'late' and minutes is not null and minutes between 1 and 960 and amount is null and in_time is not null and out_time is not null and in_time < out_time)
        )");

        $now = now();
        DB::table('settings')->insert(array_map(fn (string $key) => ['id' => (string) Str::uuid7(), 'key' => $key, 'value' => '', 'created_at' => $now, 'updated_at' => $now],
            ['late_permission_max_minutes', 'late_permission_max_per_month']));
    }

    public function down(): void
    {
        DB::table('settings')->whereIn('key', ['late_permission_max_minutes', 'late_permission_max_per_month'])->delete();
        if (DB::table('attendance_requests')->where('type', 'late')->exists()) {
            throw new RuntimeException('Late permissions exist; keep them or move them aside before rolling back.');
        }
        DB::statement('alter table attendance_requests drop constraint attendance_requests_type_check');
        DB::statement('alter table attendance_requests alter column site_id set not null');
        DB::statement('alter table attendance_requests add check ('.self::OLD.')');
    }

    /** The anonymous check of 2026_11_08_100001 that names the request types. */
    private function typeCheck(): string
    {
        $name = DB::scalar("select conname from pg_constraint where conrelid = 'attendance_requests'::regclass and contype = 'c' and pg_get_constraintdef(oid) like '%overtime%'");

        return '"'.$name.'"';
    }
};
