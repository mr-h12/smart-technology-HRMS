<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// The stored installments of an advance (owner 2026-12-14): one row per installment, dated, so HR can later move or edit each. An advance with no rows
// keeps the older rule (the first installment in its own period); old advances are not backfilled.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('advance_installments', function (Blueprint $t): void {
            $t->standardColumns();
            $t->foreignUuid('advance_id')->constrained('employee_advances')->cascadeOnDelete();
            $t->date('due_date');
            $t->money('amount');
            $t->unique(['advance_id', 'due_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('advance_installments');
    }
};
