<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

// The advances ledger (spec 2026-11-28, "Data" and "Office data migration"): manual advances and day-advance plans, repayments, and the move
// of office staff's typed payroll_entries.advances into manual advances. It ships with the code that reads the ledger.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_advances', function (Blueprint $t): void {
            $t->standardColumns();
            $t->foreignUuid('employee_id')->constrained('employees')->restrictOnDelete();
            $t->string('source', 10);
            $t->date('date');
            $t->money('amount', true);
            $t->smallInteger('installments');
            $t->text('note')->nullable();
            $t->uuid('legacy_entry_id')->nullable();
            $t->text('delete_reason')->nullable();   // HR's reason, saved in the update that precedes the soft delete (as payroll_overrides.revert_reason)
            $t->integer('version')->default(1);
            $t->index(['employee_id', 'date']);
        });
        DB::statement("alter table employee_advances add constraint employee_advances_source_amount_check check ((source = 'manual' and amount is not null and amount > 0) or (source = 'day' and amount is null))");
        DB::statement('alter table employee_advances add constraint employee_advances_installments_check check (installments between 1 and 120)');
        DB::statement('alter table employee_advances add constraint employee_advances_version_check check (version >= 1)');
        DB::statement("alter table employee_advances add constraint employee_advances_source_check check (source in ('manual', 'day'))");
        DB::statement("create unique index employee_advances_day_unique on employee_advances (employee_id, date) where source = 'day' and deleted_at is null");

        Schema::create('advance_repayments', function (Blueprint $t): void {
            $t->standardColumns();
            $t->foreignUuid('employee_id')->constrained('employees')->restrictOnDelete();
            $t->foreignUuid('advance_id')->constrained('employee_advances')->restrictOnDelete();
            $t->date('date');
            $t->money('amount');
            $t->text('note')->nullable();
            $t->text('delete_reason')->nullable();
            $t->integer('version')->default(1);
            $t->index(['employee_id', 'date']);
        });
        DB::statement('alter table advance_repayments add constraint advance_repayments_amount_check check (amount > 0)');
        DB::statement('alter table advance_repayments add constraint advance_repayments_version_check check (version >= 1)');

        $this->moveOfficeAdvances();
        DB::statement('alter table payroll_entries drop constraint payroll_entries_advances_check');
        Schema::table('payroll_entries', fn (Blueprint $t) => $t->dropColumn('advances'));
    }

    public function down(): void
    {
        Schema::table('payroll_entries', fn (Blueprint $t) => $t->money('advances', true));
        DB::statement('alter table payroll_entries add constraint payroll_entries_advances_check check (advances is null or advances >= 0)');
        DB::statement('update payroll_entries set advances = a.amount from employee_advances a where a.legacy_entry_id = payroll_entries.id and a.deleted_at is null');
        Schema::dropIfExists('advance_repayments');
        Schema::dropIfExists('employee_advances');
    }

    /** The API refused advances on a non-office entry, so one is unexpected: abort and name it rather than drop it. */
    private function moveOfficeAdvances(): void
    {
        $stray = DB::table('payroll_entries')->whereNull('deleted_at')->where('employee_type', '<>', 'office')->where('advances', '>', 0)->value('id');
        if ($stray !== null) {
            throw new RuntimeException("payroll_entries row {$stray} is not office but holds advances; resolve it before this migration.");
        }
        $now = now();
        $rows = DB::table('payroll_entries as p')->join('employees as e', 'e.id', '=', 'p.employee_id')
            ->whereNull('p.deleted_at')->where('p.employee_type', 'office')->where('p.advances', '>', 0)
            ->get(['p.*', DB::raw('greatest(p.period_start, e.hire_date) as moved_date')]);
        foreach ($rows as $r) {
            $row = [
                'id' => (string) Str::uuid7(), 'employee_id' => $r->employee_id, 'source' => 'manual', 'date' => $r->moved_date,
                'amount' => $r->advances, 'installments' => 1, 'note' => 'منقول من مدخلات المرتبات', 'legacy_entry_id' => $r->id,
                'version' => 1, 'created_by' => $r->created_by, 'updated_by' => $r->updated_by, 'created_at' => $now, 'updated_at' => $now,
            ];
            DB::table('employee_advances')->insert($row);
            // The rows are HR's data, so the move audits each as a creation, like the earlier data migrations (the Audited trait skips these columns).
            DB::table('audit_log')->insert([
                'id' => (string) Str::uuid7(), 'user_id' => null, 'event' => 'CREATED', 'entity_type' => 'employee_advances', 'entity_id' => $row['id'],
                'old_values' => null,
                'new_values' => json_encode(array_diff_key($row, array_flip(['created_at', 'updated_at', 'created_by', 'updated_by'])), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'occurred_at' => $now,
            ]);
        }
    }
};
