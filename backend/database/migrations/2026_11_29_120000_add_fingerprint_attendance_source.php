<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// The fingerprint import (FP-4): the `fingerprint` source (and room for it), so a later file refreshes the days an earlier one wrote (decision 2).
return new class extends Migration
{
    public function up(): void
    {
        // `fingerprint` is 11 characters; the column was varchar(10). Widening keeps every stored value.
        DB::statement('alter table attendance_days alter column source type varchar(20)');
        $this->sourceCheck(['entered', 'imported', 'derived', 'leave', 'manager', 'fingerprint']);
    }

    public function down(): void
    {
        // A day the import wrote keeps its meaning as HR-entered once the source is gone.
        DB::table('attendance_days')->where('source', 'fingerprint')->update(['source' => 'entered']);
        $this->sourceCheck(['entered', 'imported', 'derived', 'leave', 'manager']);
        DB::statement('alter table attendance_days alter column source type varchar(10)');
    }

    /** @param  list<string>  $sources */
    private function sourceCheck(array $sources): void
    {
        DB::statement('alter table attendance_days drop constraint attendance_days_source_check');
        DB::statement("alter table attendance_days add constraint attendance_days_source_check check (source in ('".implode("', '", $sources)."'))");
    }
};
