<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Presentation;

use App\Modules\Attendance\Application\FingerprintDevices;
use App\Modules\Attendance\Application\PullFingerprints;
use App\Modules\Identity\Domain\Rbac\AuthorizationRefused;
use App\Modules\Identity\Presentation\RequestScope;
use App\Support\Http\ApiEnvelope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The fingerprint device link (device link spec): HR's status, «سحب الآن» and waiting list (attendance view and edit at all scope,
 * as the file import), and the Developer's settings (`fingerprint_device.manage`).
 */
final class FingerprintDeviceController
{
    private const DAYS = ['sometimes', 'array'];

    public function __construct(private readonly FingerprintDevices $devices) {}

    public function status(Request $request): JsonResponse
    {
        $this->assertAllScope($request);

        return ApiEnvelope::single($request, $this->devices->status());
    }

    public function pull(Request $request): JsonResponse
    {
        $this->assertAllScope($request);
        PullFingerprints::dispatch();

        return ApiEnvelope::single($request, $this->devices->status());
    }

    public function waiting(Request $request): JsonResponse
    {
        $this->assertAllScope($request);

        return ApiEnvelope::single($request, $this->devices->waiting());
    }

    public function decide(Request $request): JsonResponse
    {
        $this->assertAllScope($request);
        $q = $request->validate([
            'replace' => self::DAYS, 'replace.*.employee_id' => ['required', 'uuid'], 'replace.*.date' => ['required', 'date_format:Y-m-d'], 'replace.*.version' => ['required', 'integer', 'min:1'],
            'keep' => self::DAYS, 'keep.*.employee_id' => ['required', 'uuid'], 'keep.*.date' => ['required', 'date_format:Y-m-d'], 'keep.*.version' => ['required', 'integer', 'min:1'],
        ]);
        $days = fn (string $k) => array_map(fn (array $r) => ['employee_id' => (string) $r['employee_id'], 'date' => (string) $r['date'], 'version' => (int) $r['version']], array_values((array) ($q[$k] ?? [])));

        return ApiEnvelope::single($request, $this->devices->decide($days('replace'), $days('keep')));
    }

    public function settings(Request $request): JsonResponse
    {
        return ApiEnvelope::single($request, $this->devices->settings());
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $q = $request->validate([
            'enabled' => ['required', 'boolean'],
            'host' => ['nullable', 'required_if:enabled,true', 'string', 'max:255', 'regex:/^[A-Za-z0-9.\-]+$/'],
            'port' => ['required', 'integer', 'between:1,65535'],
            'comm_key' => ['sometimes', 'nullable', 'integer', 'between:0,999999'],
            'clear_comm_key' => ['sometimes', 'boolean'],
            'version' => ['required', 'integer', 'min:1'],
        ]);

        return ApiEnvelope::single($request, $this->devices->updateSettings([
            'enabled' => (bool) $q['enabled'], 'host' => $q['host'] ?? null, 'port' => (int) $q['port'],
            'comm_key' => isset($q['comm_key']) ? (string) $q['comm_key'] : null, 'clear_comm_key' => (bool) ($q['clear_comm_key'] ?? false), 'version' => (int) $q['version'],
        ]));
    }

    /** The link writes office days with HR's scope, so a holder of either attendance permission at own scope is refused, as the import is. */
    private function assertAllScope(Request $request): void
    {
        if (RequestScope::narrowestOwnerId($request, 'attendance.view', 'attendance.edit') !== null) {
            throw AuthorizationRefused::of('attendance.edit');
        }
    }
}
