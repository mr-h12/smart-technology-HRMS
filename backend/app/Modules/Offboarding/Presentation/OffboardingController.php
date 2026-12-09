<?php

declare(strict_types=1);

namespace App\Modules\Offboarding\Presentation;

use App\Modules\Offboarding\Application\Offboardings;
use App\Modules\Offboarding\Domain\OffboardingKind;
use App\Support\Http\ApiEnvelope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/** The employee's offboarding case (إنهاء الخدمة): HR opens, corrects, clears and closes it; the CEO reads it. */
final class OffboardingController
{
    public function __construct(private readonly Offboardings $offboardings) {}

    public function show(Request $request, string $employee): JsonResponse
    {
        return ApiEnvelope::single($request, $this->offboardings->forEmployee($employee));
    }

    public function store(Request $request, string $employee): JsonResponse
    {
        /** @var array{kind: string, submitted_on: string, last_day: string, reason?: string|null} $data */
        $data = $request->validate([
            'kind' => ['required', Rule::enum(OffboardingKind::class)],
            'submitted_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.self::today()],
            'last_day' => ['required', 'date_format:Y-m-d', 'after_or_equal:submitted_on'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        return ApiEnvelope::single($request, $this->offboardings->open($employee, $data), 201);
    }

    public function update(Request $request, string $employee, string $case): JsonResponse
    {
        $data = $request->validate([
            'kind' => ['sometimes', Rule::enum(OffboardingKind::class)],
            'submitted_on' => ['sometimes', 'date_format:Y-m-d', 'before_or_equal:'.self::today()],
            'last_day' => ['sometimes', 'date_format:Y-m-d'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:500'],
            'eos_amount' => ['sometimes', 'nullable', 'decimal:0,2', 'min:0', 'max:9999999'],
            'eos_note' => ['sometimes', 'nullable', 'string', 'max:500'],
            'version' => ['required', 'integer', 'min:1'],
        ]);
        $version = (int) $data['version'];
        unset($data['version']);

        return ApiEnvelope::single($request, $this->offboardings->correct($employee, $case, $version, $data));
    }

    public function clear(Request $request, string $employee, string $case): JsonResponse
    {
        $data = $request->validate([
            'cleared_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.self::today()],
            'version' => ['required', 'integer', 'min:1'],
        ]);

        return ApiEnvelope::single($request, $this->offboardings->clear($employee, $case, (int) $data['version'], (string) $data['cleared_on']));
    }

    public function unclear(Request $request, string $employee, string $case): JsonResponse
    {
        $data = $request->validate(['version' => ['required', 'integer', 'min:1']]);

        return ApiEnvelope::single($request, $this->offboardings->unclear($employee, $case, (int) $data['version']));
    }

    public function terminate(Request $request, string $employee, string $case): JsonResponse
    {
        $data = $request->validate(['version' => ['required', 'integer', 'min:1']]);

        return ApiEnvelope::single($request, $this->offboardings->terminate($employee, $case, (int) $data['version']));
    }

    public function destroy(Request $request, string $employee, string $case): Response
    {
        $data = $request->validate(['version' => ['required', 'integer', 'min:1']]);
        $this->offboardings->remove($employee, $case, (int) $data['version']);

        return response()->noContent();
    }

    private static function today(): string
    {
        return now('Africa/Cairo')->toDateString();
    }
}
