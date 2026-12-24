<?php

declare(strict_types=1);

namespace App\Modules\Onboarding\Presentation;

use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Onboarding\Application\JobOpenings;
use App\Support\Http\ApiEnvelope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/** Jobs «الوظائف» (recruitment, owner 2026-12-15): HR opens, edits, closes and reopens them; the CEO reads. */
final class JobController
{
    public function __construct(private readonly JobOpenings $jobs) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['status' => ['sometimes', Rule::in(['open', 'closed'])], 'page' => ['sometimes', 'integer', 'min:1'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $page = $this->jobs->list($data['status'] ?? null, (int) ($data['per_page'] ?? 20));

        return ApiEnvelope::collection($request, $page['data'], $page['pagination']);
    }

    public function show(Request $request, string $job): JsonResponse
    {
        return ApiEnvelope::single($request, $this->jobs->find($job));
    }

    public function store(Request $request): JsonResponse
    {
        return ApiEnvelope::single($request, $this->jobs->add(self::trimmed($request->validate(self::rules('required')))), 201);
    }

    public function update(Request $request, string $job): JsonResponse
    {
        $data = $request->validate([...self::rules('sometimes'), 'status' => ['sometimes', Rule::in(['open', 'closed'])], 'version' => ['required', 'integer', 'min:1']]);
        $version = (int) $data['version'];
        unset($data['version']);

        return ApiEnvelope::single($request, $this->jobs->change($job, $version, self::trimmed($data)));
    }

    public function destroy(Request $request, string $job): Response
    {
        $data = $request->validate(['version' => ['required', 'integer', 'min:1']]);
        $this->jobs->remove($job, (int) $data['version']);

        return response()->noContent();
    }

    /** @return array<string, list<mixed>> */
    private static function rules(string $need): array
    {
        return [
            'title' => [$need, 'string', 'max:80'],
            'employee_type' => [$need, Rule::enum(EmployeeType::class)],
            'site_id' => ['sometimes', 'nullable', 'uuid'],
            'openings' => [$need, 'integer', 'between:1,999'],
            'note' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function trimmed(array $data): array
    {
        foreach (['title', 'note'] as $k) {
            if (isset($data[$k]) && is_string($data[$k])) {
                $data[$k] = trim($data[$k]) === '' && $k === 'note' ? null : trim($data[$k]);
            }
        }

        return $data;
    }
}
