<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Payslips by email (owner, 2026-12-16): an optional email HR types on the employee, and an email channel on the message log. An email
 * message carries the address, the payslip export it attaches and its delivery status (queued, sent, failed); a WhatsApp one carries the
 * number and no status.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', fn (Blueprint $t) => $t->string('email', 255)->nullable());
        Schema::table('employee_messages', function (Blueprint $t): void {
            $t->string('phone', 20)->nullable()->change();
            $t->string('email', 255)->nullable();
            $t->string('status', 10)->nullable();
            $t->string('failure', 40)->nullable();
            $t->timestampTz('delivered_at')->nullable();
            $t->foreignUuid('export_id')->nullable()->constrained('hr_form_exports');
        });
        DB::statement('alter table employee_messages drop constraint employee_messages_channel_check');
        DB::statement("alter table employee_messages add constraint employee_messages_channel_check check (
            (channel = 'whatsapp' and phone is not null and status is null)
            or (channel = 'email' and email is not null and status in ('queued', 'sent', 'failed')))");
    }

    public function down(): void
    {
        DB::statement('alter table employee_messages drop constraint employee_messages_channel_check');
        DB::table('employee_messages')->where('channel', 'email')->delete();
        Schema::table('employee_messages', function (Blueprint $t): void {
            $t->dropConstrainedForeignId('export_id');
            $t->dropColumn(['email', 'status', 'failure', 'delivered_at']);
            $t->string('phone', 20)->nullable(false)->change();
        });
        DB::statement("alter table employee_messages add constraint employee_messages_channel_check check (channel in ('whatsapp'))");
        Schema::table('employees', fn (Blueprint $t) => $t->dropColumn('email'));
    }
};
