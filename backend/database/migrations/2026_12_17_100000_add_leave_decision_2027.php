<?php

use App\Modules\Settings\Application\BusinessRules;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The company's leave decision of 2026-12-09 «قرار إداري بشأن تنظيم رصيد الإجازات» (owner, 2026-12-15/16;
 * docs/superpowers/specs/2026-12-16-leave-decision-2027-design.md), from the 2027 leave year:
 * - entitlement 15 days under 1 year of service on Jan 1, 21 from 1 year, 7 of them casual (the 2026 settings stay for 2026 and earlier);
 * and, for every request filed from the moment this migration runs (`leave_rules_from`; owner 2026-12-16, whatever the leave year):
 * - an annual leave request filed less than 3 calendar days before its start becomes casual, or is refused;
 * - a sick leave request is approved only with its medical document, and a sick day goes through a request;
 * - a carry-over waits for the CEO as a cash-out does: `cashout_status` now also holds a carry's approval.
 * Forward only: new settings and columns, and the year-end check constraint widened to a carry's status.
 */
return new class extends Migration
{
    private const SETTINGS = [
        // the first leave year under the decision; only a migration changes it (as leave_carry_first_year)
        'leave_decision_first_year' => '2027',
        'leave_days_under_one_year_2027' => '15',
        'leave_days_one_year_plus_2027' => '21',
        'leave_days_casual_2027' => '7',
        'leave_annual_notice_days' => '3',
    ];

    public function up(): void
    {
        $now = now();
        foreach (self::SETTINGS as $key => $value) {
            DB::table('settings')->insert(['id' => (string) Str::uuid7(), 'key' => $key, 'value' => $value, 'created_at' => $now, 'updated_at' => $now]);
        }
        // the notice and medical-document rules bind what is filed from now on; requests filed before keep the old rules (owner, 2026-12-16)
        DB::table('settings')->insert(['id' => (string) Str::uuid7(), 'key' => 'leave_rules_from', 'value' => $now->toIso8601String(), 'created_at' => $now, 'updated_at' => $now]);
        BusinessRules::forgetCache();

        Schema::table('leave_requests', function (Blueprint $t): void {
            $t->uuid('doc_id')->nullable();
            $t->string('doc_mime', 40)->nullable();
            $t->string('doc_original_name', 255)->nullable();
            $t->integer('doc_size_bytes')->nullable();
            $t->foreignUuid('doc_uploaded_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestampTz('doc_uploaded_at')->nullable();
            // the kind asked for when the short-notice rule filed an annual request as casual
            $t->string('requested_kind', 16)->nullable();
        });
        DB::statement('alter table leave_requests add constraint leave_requests_doc_check check ((doc_id is null) = (doc_mime is null))');

        DB::statement('alter table leave_year_decisions drop constraint leave_year_decisions_cashout_check');
        DB::statement("alter table leave_year_decisions add constraint leave_year_decisions_cashout_check check (
            (choice = 'cashout' and cashout_status in ('pending', 'approved', 'refused') and day_value is not null and amount is not null and employee_type is not null)
            or (choice = 'carry' and (cashout_status is null or cashout_status in ('pending', 'approved', 'refused')) and amount is null and payroll_period_start is null)
            or (choice = 'none' and cashout_status is null and amount is null and payroll_period_start is null)
        )");
    }

    public function down(): void
    {
        DB::statement('alter table leave_year_decisions drop constraint leave_year_decisions_cashout_check');
        DB::statement("alter table leave_year_decisions add constraint leave_year_decisions_cashout_check check (
            (choice = 'cashout' and cashout_status in ('pending', 'approved', 'refused') and day_value is not null and amount is not null and employee_type is not null)
            or (choice <> 'cashout' and cashout_status is null and amount is null and payroll_period_start is null)
        )");
        DB::statement('alter table leave_requests drop constraint leave_requests_doc_check');
        Schema::table('leave_requests', function (Blueprint $t): void {
            $t->dropConstrainedForeignId('doc_uploaded_by');
            $t->dropColumn(['doc_id', 'doc_mime', 'doc_original_name', 'doc_size_bytes', 'doc_uploaded_at', 'requested_kind']);
        });
        DB::table('settings')->whereIn('key', [...array_keys(self::SETTINGS), 'leave_rules_from'])->delete();
        BusinessRules::forgetCache();
    }
};
