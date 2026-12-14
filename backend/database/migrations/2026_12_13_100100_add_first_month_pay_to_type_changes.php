<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// A day laborer who becomes a permanent worker mid-period: HR's choice of the first monthly period's pay (owner, 2026-12-13, F2;
// calculations §10). Null on every other type change.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_type_changes', function (Blueprint $table): void {
            $table->string('first_month_pay', 10)->nullable();
        });
        DB::statement("ALTER TABLE employee_type_changes ADD CONSTRAINT employee_type_changes_first_month_pay_check
            CHECK (first_month_pay IS NULL OR (type = 'permanent_worker' AND first_month_pay IN ('full', 'prorated')))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE employee_type_changes DROP CONSTRAINT employee_type_changes_first_month_pay_check');
        Schema::table('employee_type_changes', function (Blueprint $table): void {
            $table->dropColumn('first_month_pay');
        });
    }
};
