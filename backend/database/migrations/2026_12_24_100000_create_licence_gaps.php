<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Since when a server has run the system without a licence (owner, 2026-12-24; docs/deployment.md, "Licence"). One open row per server. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('licence_gaps', function (Blueprint $t): void {
            $t->standardColumns();
            $t->string('server_code', 19);
        });
        DB::statement('create unique index licence_gaps_server_code_unique on licence_gaps (server_code) where deleted_at is null');
    }

    public function down(): void
    {
        Schema::dropIfExists('licence_gaps');
    }
};
