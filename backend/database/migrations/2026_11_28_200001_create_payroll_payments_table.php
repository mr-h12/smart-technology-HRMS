<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Payout (design 2026-11-28): one row per payment, cancelled rows stay. Remaining = snapshot due minus live payments.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_payments', function (Blueprint $t): void {
            $t->standardColumns();
            $t->foreignUuid('payroll_period_id')->constrained('payroll_periods')->restrictOnDelete();
            $t->foreignUuid('employee_id')->constrained('employees')->restrictOnDelete();
            $t->foreignUuid('payroll_snapshot_id')->constrained('payroll_snapshots')->restrictOnDelete();
            $t->decimal('amount', 18, 6);
            $t->date('paid_on');
            $t->string('method', 20);
            $t->text('note')->nullable();
            $t->timestampTz('cancelled_at')->nullable();
            $t->uuid('cancelled_by')->nullable();
            $t->text('cancel_reason')->nullable();
            $t->index(['payroll_period_id', 'employee_id']);
        });
        DB::statement('alter table payroll_payments add constraint payroll_payments_amount_check check (amount > 0)');
        DB::statement("alter table payroll_payments add constraint payroll_payments_method_check check (method in ('cash', 'bank_transfer'))");
        DB::statement('alter table payroll_payments add constraint payroll_payments_cancel_check check ((cancelled_at is null) = (cancelled_by is null) and (cancelled_at is null) = (cancel_reason is null))');
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_payments');
    }
};
