<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Custody kinds become a list HR keeps in Settings (owner 2026-12-09, س5): the seven built-in kinds are seeded, an item names its kind
 * by code, and a kind in use is stopped rather than deleted. Custody is things only (a line, a phone, a laptop…): there is no cash
 * custody and no amount (owner 2026-12-14).
 */
return new class extends Migration
{
    private const KINDS = [
        'mobile_line' => ['خط موبايل', 'Mobile line'],
        'mobile_phone' => ['موبايل', 'Mobile phone'],
        'laptop' => ['لابتوب', 'Laptop'],
        'tool' => ['عدة وأدوات', 'Tools'],
        'vehicle' => ['سيارة', 'Vehicle'],
        'document' => ['مستند', 'Document'],
        'other' => ['أخرى', 'Other'],
    ];

    public function up(): void
    {
        Schema::create('custody_kinds', function (Blueprint $t): void {
            $t->standardId();
            $t->string('code', 40)->unique();
            $t->string('name_ar', 60)->unique();
            $t->string('name_en', 60)->nullable();
            $t->boolean('active')->default(true);
            $t->integer('version')->default(1);
            $t->standardAudit();
        });
        $now = now();
        foreach (self::KINDS as $code => [$ar, $en]) {
            DB::table('custody_kinds')->insert(['id' => (string) Str::uuid7(), 'code' => $code, 'name_ar' => $ar, 'name_en' => $en, 'created_at' => $now, 'updated_at' => $now]);
        }

        DB::statement('alter table custody_items drop constraint custody_items_kind_check');
        Schema::table('custody_items', function (Blueprint $t): void {
            $t->string('kind', 40)->change();
            $t->foreign('kind')->references('code')->on('custody_kinds');
        });
    }

    public function down(): void
    {
        Schema::table('custody_items', function (Blueprint $t): void {
            $t->dropForeign(['kind']);
        });
        DB::statement("alter table custody_items add constraint custody_items_kind_check check (kind in ('mobile_line','mobile_phone','laptop','tool','vehicle','document','other'))");
        Schema::dropIfExists('custody_kinds');
    }
};
