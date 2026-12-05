<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Presentation;

use App\Modules\Attendance\Application\LatePermissions;
use App\Modules\Identity\Presentation\RequestScope;
use App\Support\Http\ApiEnvelope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The late permission (إذن تأخير): the site manager asks for one, HR records one; HR decides through the attendance requests. */
final class LatePermissionController
{
    public function __construct(private readonly LatePermissions $permissions) {}

    public function store(Request $request): JsonResponse
    {
        /** @var array{employee_id: string, date: string, from: string, to: string, reason?: string|null, site_id?: string|null} $body */
        $body = $request->validate([
            'employee_id' => ['required', 'uuid'],
            'date' => ['required', 'date_format:Y-m-d'],
            'from' => ['required', 'date_format:H:i'],
            'to' => ['required', 'date_format:H:i', 'after:from'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:500'],
            'site_id' => ['sometimes', 'nullable', 'uuid'],
        ]);
        $user = (string) $request->user()?->getAuthIdentifier();

        return ApiEnvelope::single($request, $this->permissions->record($body, $user, RequestScope::ownerId($request)), 201);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $q = $request->validate(['version' => ['required', 'integer', 'min:1']]);
        $user = (string) $request->user()?->getAuthIdentifier();
        $this->permissions->withdraw($id, (int) $q['version'], $user, RequestScope::ownerId($request));

        return ApiEnvelope::single($request, ['id' => $id]);
    }
}
