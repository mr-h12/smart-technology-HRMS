<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Presentation;

use App\Modules\Attendance\Application\EffectiveDays;
use App\Modules\Attendance\Application\MissedPunches;
use App\Modules\Identity\Domain\Rbac\AuthorizationRefused;
use App\Modules\Identity\Presentation\RequestScope;
use App\Support\Http\ApiEnvelope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The daily «لم يبصم» list (F5): read with attendance.view, decided with attendance.view and attendance.edit, each at all scope.
 * Office attendance is HR's, so a holder of either at own scope (a site manager) is refused, as the fingerprint import refuses them.
 */
final class MissedPunchController
{
    public function __construct(private readonly MissedPunches $missed) {}

    public function index(Request $request): JsonResponse
    {
        $this->assertAllScope($request, 'attendance.view');
        $q = $request->validate(['date' => ['sometimes', 'date_format:Y-m-d']]);

        return ApiEnvelope::single($request, $this->missed->list((string) ($q['date'] ?? EffectiveDays::today())));
    }

    public function store(Request $request): JsonResponse
    {
        $this->assertAllScope($request, 'attendance.view', 'attendance.edit');
        $q = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'rows' => ['required', 'list', 'min:1', 'max:'.MissedPunches::MAX_ROWS],
            'rows.*.employee_id' => ['required', 'uuid', 'distinct'],
            'rows.*.choice' => ['required', 'string', 'in:'.implode(',', MissedPunches::CHOICES)],
            'rows.*.note' => ['nullable', 'string', 'max:500'],
            'rows.*.version' => ['present', 'nullable', 'integer', 'min:1'],
        ]);
        $date = (string) $q['date'];
        $rows = array_map(fn (array $r) => [
            'employee_id' => (string) $r['employee_id'], 'choice' => (string) $r['choice'],
            'note' => isset($r['note']) ? (string) $r['note'] : null, 'version' => isset($r['version']) ? (int) $r['version'] : null,
        ], array_values((array) $q['rows']));
        $this->missed->decide($date, $rows);

        return ApiEnvelope::single($request, $this->missed->list($date));
    }

    private function assertAllScope(Request $request, string $ability, string ...$more): void
    {
        if (RequestScope::narrowestOwnerId($request, $ability, ...$more) !== null) {
            throw AuthorizationRefused::of($more === [] ? $ability : end($more));
        }
    }
}
