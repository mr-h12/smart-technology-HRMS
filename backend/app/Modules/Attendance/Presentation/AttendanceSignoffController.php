<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Presentation;

use App\Modules\Attendance\Application\AttendanceSignoffs;
use App\Modules\Attendance\Domain\Period;
use App\Modules\Employees\Domain\EmployeeType;
use App\Support\Http\ApiEnvelope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** The site manager's sign-off of their people's period (AttendanceSignoffs). */
final class AttendanceSignoffController
{
    public function __construct(private readonly AttendanceSignoffs $signoffs) {}

    public function show(Request $request): JsonResponse
    {
        $q = $request->validate(['group' => $this->group(), 'period_start' => ['sometimes', 'date_format:Y-m-d']]);
        if (isset($q['period_start']) && Period::containing(EmployeeType::from($q['group']), $q['period_start'])->start !== $q['period_start']) {
            throw ValidationException::withMessages(['period_start' => __('validation.in', ['attribute' => 'period_start'])]);
        }

        return ApiEnvelope::single($request, $this->signoffs->period((string) $request->user()?->getAuthIdentifier(), EmployeeType::from($q['group']), $q['period_start'] ?? null));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'group' => $this->group(),
            'period_start' => ['required', 'date_format:Y-m-d'],
            'employee_ids' => ['required', 'list', 'min:1', 'max:500'],
            'employee_ids.*' => ['required', 'uuid', 'distinct'],
        ]);
        $manager = (string) $request->user()?->getAuthIdentifier();
        $g = EmployeeType::from($data['group']);
        if (Period::containing($g, $data['period_start'])->start !== $data['period_start']) {
            throw ValidationException::withMessages(['period_start' => __('validation.in', ['attribute' => 'period_start'])]);
        }
        $signed = $this->signoffs->sign($manager, $g, $data['period_start'], array_values($data['employee_ids']));

        return ApiEnvelope::single($request, ['signed' => $signed, ...$this->signoffs->period($manager, $g, $data['period_start'])]);
    }

    /** @return list<mixed> */
    private function group(): array
    {
        return ['required', Rule::in(array_map(fn (EmployeeType $t) => $t->value, AttendanceSignoffs::GROUPS))];
    }
}
