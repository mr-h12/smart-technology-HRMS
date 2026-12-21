<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The HR communication center (Release 3 item 3): every message HR sends an employee is logged on the employee's file. WhatsApp goes
 * through a wa.me link HR presses send on (no API, no bulk tool); the log keeps the text and the number it went to.
 */
return new class extends Migration
{
    private const GRANTS = [
        'message.view.all' => ['developer', 'hr', 'ceo'],
        'message.send.all' => ['developer', 'hr'],
    ];

    public function up(): void
    {
        Schema::create('employee_messages', function (Blueprint $t): void {
            $t->standardId();
            $t->foreignUuid('employee_id')->constrained('employees');
            $t->string('kind', 20);
            $t->string('channel', 20);
            $t->string('phone', 20);
            $t->text('body');
            $t->uuid('batch_id')->nullable();
            $t->standardAudit();
            $t->index(['employee_id', 'created_at']);
        });
        DB::statement("alter table employee_messages add constraint employee_messages_kind_check check (kind in ('congratulation', 'condolence', 'alert', 'warning', 'general'))");
        DB::statement("alter table employee_messages add constraint employee_messages_channel_check check (channel in ('whatsapp'))");

        $now = now();
        $roles = DB::table('roles')->pluck('id', 'slug');
        foreach (self::GRANTS as $name => $slugs) {
            [$resource, $action, $scope] = explode('.', $name);
            $id = (string) Str::uuid7();
            DB::table('permissions')->insert(['id' => $id, 'resource' => $resource, 'action' => $action, 'scope' => $scope, 'created_at' => $now, 'updated_at' => $now]);
            DB::table('role_permissions')->insert(array_map(fn (string $slug) => ['role_id' => $roles[$slug], 'permission_id' => $id], array_filter($slugs, fn (string $s) => isset($roles[$s]))));
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::GRANTS) as $name) {
            [$resource, $action, $scope] = explode('.', $name);
            DB::table('permissions')->where(['resource' => $resource, 'action' => $action, 'scope' => $scope])->delete();
        }
        Schema::dropIfExists('employee_messages');
    }
};
