<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

// The fingerprint device link (spec 2026-11-29-fingerprint-device-link-design.md): one device's settings and status, the raw punches
// pulled from it, HR's keeps of waiting days, and the Developer-only permission that sets the device.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fingerprint_devices', function (Blueprint $t): void {
            $t->standardColumns();
            $t->boolean('enabled')->default(false);
            $t->string('host', 255)->nullable();
            $t->unsignedInteger('port')->default(4370);
            $t->text('comm_key')->nullable();            // encrypted by the model; never returned or logged
            $t->unsignedInteger('version')->default(1);
            $t->timestampTz('last_pull_at')->nullable();
            $t->timestampTz('last_success_at')->nullable();
            $t->string('last_error', 64)->nullable();
            $t->unsignedInteger('failures')->default(0);
            $t->boolean('failure_notified')->default(false);
            $t->string('device_time', 19)->nullable();    // the device's clock at the last pull, Y-m-d H:i:s as it reads
        });
        DB::statement('alter table fingerprint_devices add constraint fingerprint_devices_port_check check (port between 1 and 65535)');
        $now = now();
        DB::table('fingerprint_devices')->insert(['id' => (string) Str::uuid7(), 'created_at' => $now, 'updated_at' => $now]);   // one device (owner, 2026-11-29)

        Schema::create('fingerprint_punches', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->unsignedInteger('device_user_id');
            $t->text('device_name');
            $t->date('date');
            $t->time('time');
            $t->timestampTz('pulled_at');
            $t->unique(['device_user_id', 'date', 'time']);
            $t->index(['date']);
        });

        Schema::create('fingerprint_day_keeps', function (Blueprint $t): void {
            $t->standardColumns();
            $t->foreignUuid('employee_id')->constrained('employees')->restrictOnDelete();
            $t->date('date');
            $t->unsignedInteger('kept_version');           // the stored day's version HR kept
            $t->timestampTz('kept_at');
        });
        DB::statement('create unique index fingerprint_day_keeps_live_unique on fingerprint_day_keeps (employee_id, date) where deleted_at is null');

        $id = (string) Str::uuid7();
        DB::table('permissions')->insert(['id' => $id, 'resource' => 'fingerprint_device', 'action' => 'manage', 'scope' => 'all', 'created_at' => $now, 'updated_at' => $now]);
        // Developer only (owner, 2026-11-29); by role slug here once, as migrations seed grants; checks stay by permission name.
        $developer = DB::table('roles')->where('slug', 'developer')->value('id');
        if ($developer !== null) {
            DB::table('role_permissions')->insert(['role_id' => $developer, 'permission_id' => $id]);
        }
    }

    public function down(): void
    {
        DB::table('permissions')->where(['resource' => 'fingerprint_device', 'action' => 'manage'])->delete();
        Schema::dropIfExists('fingerprint_day_keeps');
        Schema::dropIfExists('fingerprint_punches');
        Schema::dropIfExists('fingerprint_devices');
    }
};
