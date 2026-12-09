<?php

declare(strict_types=1);

namespace App\Modules\Onboarding\Presentation;

use App\Modules\Onboarding\Application\ProbationReviews;
use App\Modules\Onboarding\Domain\ProbationOutcome;
use App\Support\Http\ApiEnvelope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/** The employee's probation review: HR decides, corrects and removes it; the CEO reads it. */
final class ProbationController
{
    public function __construct(private readonly ProbationReviews $reviews) {}

    public function show(Request $request, string $employee): JsonResponse
    {
        return ApiEnvelope::single($request, $this->reviews->forEmployee($employee));
    }

    public function store(Request $request, string $employee): JsonResponse
    {
        /** @var array{outcome: string, decided_on: string, extended_to?: string|null, note?: string|null} $data */
        $data = $request->validate(self::rules('required'));

        return ApiEnvelope::single($request, $this->reviews->decide($employee, $data), 201);
    }

    public function update(Request $request, string $employee, string $review): JsonResponse
    {
        /** @var array{outcome?: string, decided_on?: string, extended_to?: string|null, note?: string|null, version: int} $data */
        $data = $request->validate([...self::rules('sometimes'), 'version' => ['required', 'integer', 'min:1']]);
        $version = (int) $data['version'];
        unset($data['version']);

        return ApiEnvelope::single($request, $this->reviews->correct($employee, $review, $version, $data));
    }

    public function destroy(Request $request, string $employee, string $review): Response
    {
        $data = $request->validate(['version' => ['required', 'integer', 'min:1']]);
        $this->reviews->remove($employee, $review, (int) $data['version']);

        return response()->noContent();
    }

    /** @return array<string, list<mixed>> */
    private static function rules(string $need): array
    {
        return [
            'outcome' => [$need, Rule::enum(ProbationOutcome::class)],
            'decided_on' => [$need, 'date_format:Y-m-d', 'before_or_equal:'.now('Africa/Cairo')->toDateString()],
            'extended_to' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'note' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }
}
