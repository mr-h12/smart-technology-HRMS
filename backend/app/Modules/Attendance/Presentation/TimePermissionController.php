<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Presentation;

use App\Modules\Attendance\Application\EarlyLeavePermissions;
use App\Modules\Attendance\Application\LatePermissions;
use App\Modules\Attendance\Application\TimePermissions;
use App\Modules\Identity\Presentation\RequestScope;
use App\Support\Http\ApiEnvelope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The one-day time permissions, late (إذن تأخير) and early leave (إذن انصراف): the site manager asks for one, HR records one; HR decides
 * through the attendance requests. The route's `kind` default picks the permission.
 */
final class TimePermissionController
{
    /** A base64 PNG data URL a little above PermissionSignatures::MAX_BYTES; the service checks the image itself. */
    private const SIGNATURE = ['sometimes', 'nullable', 'string', 'max:410000'];

    public function __construct(private readonly LatePermissions $late, private readonly EarlyLeavePermissions $early) {}

    public function store(Request $request): JsonResponse
    {
        /** @var array{employee_id: string, date: string, from: string, to: string, reason?: string|null, site_id?: string|null, signature?: string|null} $body */
        $body = $request->validate([
            'employee_id' => ['required', 'uuid'],
            'date' => ['required', 'date_format:Y-m-d'],
            'from' => ['required', 'date_format:H:i'],
            'to' => ['required', 'date_format:H:i', 'after:from'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:500'],
            'site_id' => ['sometimes', 'nullable', 'uuid'],
            'signature' => self::SIGNATURE,
        ]);
        $user = (string) $request->user()?->getAuthIdentifier();

        return ApiEnvelope::single($request, $this->permissions($request)->record($body, $user, RequestScope::ownerId($request)), 201);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $q = $request->validate(['version' => ['required', 'integer', 'min:1']]);
        $user = (string) $request->user()?->getAuthIdentifier();
        $this->permissions($request)->withdraw($id, (int) $q['version'], $user, RequestScope::ownerId($request));

        return ApiEnvelope::single($request, ['id' => $id]);
    }

    /** Adds the employee's signature to an early-leave permission recorded without one (owner, 2026-12-06). */
    public function sign(Request $request, string $id): JsonResponse
    {
        $q = $request->validate(['version' => ['required', 'integer', 'min:1'], 'signature' => ['required', ...array_slice(self::SIGNATURE, 2)]]);
        $user = (string) $request->user()?->getAuthIdentifier();

        return ApiEnvelope::single($request, $this->early->sign($id, (int) $q['version'], (string) $q['signature'], $user, RequestScope::ownerId($request)));
    }

    private function permissions(Request $request): TimePermissions
    {
        return $request->route('kind') === EarlyLeavePermissions::TYPE ? $this->early : $this->late;
    }
}
