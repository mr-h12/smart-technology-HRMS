<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ready-made violation texts for a warning (owner 2026-12-09, warnings س1 ب, client question 17): HR keeps the list in Settings;
 * picking one fills the warning's text, which stays free to edit. A template in use is stopped, never deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('warning_templates', function (Blueprint $t): void {
            $t->standardId();
            $t->string('title', 80)->unique();
            $t->text('body');
            $t->boolean('active')->default(true);
            $t->integer('version')->default(1);
            $t->standardAudit();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('warning_templates');
    }
};
