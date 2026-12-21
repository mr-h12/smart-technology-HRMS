<?php

use App\Modules\Sites\Domain\FareRequestStatus;
use App\Modules\Sites\Infrastructure\Eloquent\FareChangeRequest;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// HR alone sets transport fares; a site manager no longer asks for a change (owner, 2026-12-15). Every request still pending is refused
// with a fixed reason (through the model, so each one writes its audit row), and fare.request.own goes. The table keeps the history.
return new class extends Migration
{
    private const REASON = 'توقفت طلبات المواصلات من مدير الموقع؛ الموارد البشرية وحدها تحدد المواصلات.';

    public function up(): void
    {
        DB::transaction(function (): void {
            FareChangeRequest::where('status', FareRequestStatus::Pending)->lockForUpdate()->get()
                ->each(fn (FareChangeRequest $r) => $r->fill([
                    'status' => FareRequestStatus::Refused, 'refusal_reason' => self::REASON, 'decided_at' => now(), 'version' => $r->version + 1,
                ])->save());
            // role_permissions rows go with the permission (cascadeOnDelete).
            DB::table('permissions')->where(['resource' => 'fare', 'action' => 'request', 'scope' => 'own'])->delete();
        });
    }

    public function down(): void
    {
        // The permission comes back on the manager role; the refused requests stay refused.
        $id = (string) Str::uuid7();
        DB::table('permissions')->insert(['id' => $id, 'resource' => 'fare', 'action' => 'request', 'scope' => 'own', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('role_permissions')->insert(DB::table('roles')->where('slug', 'manager')->pluck('id')
            ->map(fn ($roleId) => ['role_id' => $roleId, 'permission_id' => $id])->all());
    }
};
