<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** A payslip «مفردات المرتب» sent on WhatsApp is logged as its own message kind (owner, 2026-12-16). */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table employee_messages drop constraint employee_messages_kind_check');
        DB::statement("alter table employee_messages add constraint employee_messages_kind_check check (kind in ('congratulation', 'condolence', 'alert', 'warning', 'general', 'payslip'))");
    }

    public function down(): void
    {
        DB::statement('alter table employee_messages drop constraint employee_messages_kind_check');
        DB::statement("alter table employee_messages add constraint employee_messages_kind_check check (kind in ('congratulation', 'condolence', 'alert', 'warning', 'general'))");
    }
};
