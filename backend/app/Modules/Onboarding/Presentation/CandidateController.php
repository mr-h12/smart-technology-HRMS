<?php

declare(strict_types=1);

namespace App\Modules\Onboarding\Presentation;

use App\Modules\Onboarding\Application\Candidates;
use App\Modules\Onboarding\Domain\CandidateStatus;
use App\Support\Http\ApiEnvelope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/** Candidates «المرشحين»: HR keeps them; the CEO reads. */
final class CandidateController
{
    public function __construct(private readonly Candidates $candidates) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['status' => ['sometimes', Rule::enum(CandidateStatus::class)]]);

        return ApiEnvelope::single($request, ['items' => $this->candidates->all($data['status'] ?? null)]);
    }

    public function show(Request $request, string $candidate): JsonResponse
    {
        return ApiEnvelope::single($request, $this->candidates->find($candidate));
    }

    public function store(Request $request): JsonResponse
    {
        return ApiEnvelope::single($request, $this->candidates->add(self::trimmed($request->validate(self::rules('required')))), 201);
    }

    public function update(Request $request, string $candidate): JsonResponse
    {
        $data = $request->validate([
            ...self::rules('sometimes'),
            'status' => ['sometimes', Rule::in([CandidateStatus::Offered->value, CandidateStatus::Accepted->value, CandidateStatus::Declined->value])],
            'version' => ['required', 'integer', 'min:1'],
        ]);
        $version = (int) $data['version'];
        unset($data['version']);

        return ApiEnvelope::single($request, $this->candidates->change($candidate, $version, self::trimmed($data)));
    }

    public function hired(Request $request, string $candidate): JsonResponse
    {
        $data = $request->validate(['employee_id' => ['required', 'uuid'], 'version' => ['required', 'integer', 'min:1']]);

        return ApiEnvelope::single($request, $this->candidates->hired($candidate, (int) $data['version'], (string) $data['employee_id']));
    }

    public function destroy(Request $request, string $candidate): Response
    {
        $data = $request->validate(['version' => ['required', 'integer', 'min:1']]);
        $this->candidates->remove($candidate, (int) $data['version']);

        return response()->noContent();
    }

    /** @return array<string, list<mixed>> */
    private static function rules(string $need): array
    {
        return [
            'name_ar' => [$need, 'string', 'max:120'],
            'gender' => [$need, Rule::in(['male', 'female'])],
            'phone' => ['sometimes', 'nullable', 'string', 'max:20'],
            'address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'job_title' => [$need, 'string', 'max:80'],
            'salary' => [$need, 'decimal:0,2', 'gt:0', 'max:9999999'],
            'start_date' => [$need, 'date_format:Y-m-d'],
            'reply_by' => [$need, 'date_format:Y-m-d'],
            'note' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function trimmed(array $data): array
    {
        foreach (['name_ar', 'phone', 'address', 'job_title', 'note'] as $k) {
            if (isset($data[$k]) && is_string($data[$k])) {
                $data[$k] = trim($data[$k]) === '' && $k !== 'name_ar' && $k !== 'job_title' ? null : trim($data[$k]);
            }
        }

        return $data;
    }
}
