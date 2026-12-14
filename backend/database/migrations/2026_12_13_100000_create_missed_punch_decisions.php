<?php

declare(strict_types=1);

use App\Modules\Settings\Application\BusinessRules;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

// The daily «لم يبصم» list (F5, owner 2026-12-13): HR's choice for an office day with no punch or half a punch, and the two
// fractions of a day the «نسي البصمة» choice deducts (calculations §1).
return new class extends Migration
{
    /** One fraction of a day for every «نسي البصمة», 0 until HR sets it (owner, 2026-12-14). */
    private const SETTINGS = ['missed_punch_deduction_days' => '0'];

    public function up(): void
    {
        Schema::create('missed_punch_decisions', function (Blueprint $t): void {
            $t->standardColumns();
            $t->foreignUuid('employee_id')->constrained('employees')->restrictOnDelete();
            $t->date('date');
            $t->string('kind', 10);                         // none: no punch; half: in without out, or the reverse
            $t->string('choice', 10);                       // absent | mission | forgot
            $t->time('punch_in')->nullable();               // the half punch as the fingerprint wrote it, so a changed choice can go back to it
            $t->time('punch_out')->nullable();
            $t->decimal('deduction_days', 18, 6)->default(0);   // the setting's fraction when HR chose forgot, else 0
            $t->text('note')->nullable();
            $t->unsignedInteger('day_version');             // the attendance day's version the choice wrote; a later hand edit voids the choice
            $t->integer('version')->default(1);
        });
        DB::statement("alter table missed_punch_decisions add constraint missed_punch_decisions_kind_check check (kind in ('none', 'half'))");
        DB::statement("alter table missed_punch_decisions add constraint missed_punch_decisions_choice_check check (choice in ('absent', 'mission', 'forgot'))");
        DB::statement('alter table missed_punch_decisions add constraint missed_punch_decisions_deduction_check check (deduction_days >= 0 and deduction_days <= 1)');
        DB::statement('create unique index missed_punch_decisions_live_unique on missed_punch_decisions (employee_id, date) where deleted_at is null');
        DB::statement('create index missed_punch_decisions_date_index on missed_punch_decisions (date)');

        $now = now();
        DB::table('settings')->insert(array_map(
            fn (string $key, string $value) => ['id' => (string) Str::uuid7(), 'key' => $key, 'value' => $value, 'created_at' => $now, 'updated_at' => $now],
            array_keys(self::SETTINGS),
            self::SETTINGS,
        ));
        BusinessRules::forgetCache();
    }

    public function down(): void
    {
        // also the half-punch setting that 2026_12_14_110000's down() puts back, so a full rollback leaves no orphan row
        DB::table('settings')->whereIn('key', [...array_keys(self::SETTINGS), 'half_punch_deduction_days'])->delete();
        Schema::dropIfExists('missed_punch_decisions');
        BusinessRules::forgetCache();
    }
};
