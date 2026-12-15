<?php

declare(strict_types=1);

namespace App\Modules\Onboarding\Presentation;

use App\Modules\Onboarding\Application\CandidateInterviews;
use App\Support\Http\ApiEnvelope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/** A candidate's interviews «المقابلات» (recruitment, owner 2026-12-15): HR records them; the CEO reads. */
final class InterviewController
{
    public function __construct(private readonly CandidateInterviews $interviews) {}

    public function index(Request $request, string $candidate): JsonResponse
    {
        return ApiEnvelope::single($request, ['items' => $this->interviews->all($candidate)]);
    }

    public function store(Request $request, string $candidate): JsonResponse
    {
        return ApiEnvelope::single($request, $this->interviews->add($candidate, self::trimmed($request->validate(self::rules('required')))), 201);
    }

    public function update(Request $request, string $candidate, string $interview): JsonResponse
    {
        $data = $request->validate([...self::rules('sometimes'), 'version' => ['required', 'integer', 'min:1']]);
        $version = (int) $data['version'];
        unset($data['version']);

        return ApiEnvelope::single($request, $this->interviews->change($candidate, $interview, $version, self::trimmed($data)));
    }

    public function destroy(Request $request, string $candidate, string $interview): Response
    {
        $data = $request->validate(['version' => ['required', 'integer', 'min:1']]);
        $this->interviews->remove($candidate, $interview, (int) $data['version']);

        return response()->noContent();
    }

    /** @return array<string, list<mixed>> */
    private static function rules(string $need): array
    {
        return [
            'at' => [$need, 'date_format:Y-m-d H:i'],
            'interviewer' => [$need, 'string', 'max:120'],
            'result' => ['sometimes', Rule::in(['pending', 'passed', 'failed'])],
            'note' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function trimmed(array $data): array
    {
        foreach (['interviewer', 'note'] as $k) {
            if (isset($data[$k]) && is_string($data[$k])) {
                $data[$k] = trim($data[$k]) === '' && $k === 'note' ? null : trim($data[$k]);
            }
        }

        return $data;
    }
}
