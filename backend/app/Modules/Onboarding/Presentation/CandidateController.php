<?php

declare(strict_types=1);

namespace App\Modules\Onboarding\Presentation;

use App\Modules\Onboarding\Application\Candidates;
use App\Modules\Onboarding\Domain\CandidateStatus;
use App\Support\Http\ApiEnvelope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Candidates «المرشحين» (recruitment, owner 2026-12-15): HR keeps them, their stages and CVs; the CEO reads. */
final class CandidateController
{
    private const CV_MAX_KB = 10240;

    public function __construct(private readonly Candidates $candidates) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['status' => ['sometimes', Rule::enum(CandidateStatus::class)], 'job_id' => ['sometimes', 'uuid'], 'page' => ['sometimes', 'integer', 'min:1'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $page = $this->candidates->list($data['status'] ?? null, $data['job_id'] ?? null, (int) ($data['per_page'] ?? 20));

        return ApiEnvelope::collection($request, $page['data'], $page['pagination']);
    }

    public function show(Request $request, string $candidate): JsonResponse
    {
        return ApiEnvelope::single($request, $this->candidates->find($candidate));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([...self::rules('required'), 'job_id' => ['required', 'uuid']]);

        return ApiEnvelope::single($request, $this->candidates->add(self::trimmed($data)), 201);
    }

    public function update(Request $request, string $candidate): JsonResponse
    {
        $data = $request->validate([...self::rules('sometimes'), ...self::offerRules('sometimes'), 'job_id' => ['sometimes', 'uuid'], 'version' => ['required', 'integer', 'min:1']]);
        $version = (int) $data['version'];
        unset($data['version']);

        return ApiEnvelope::single($request, $this->candidates->change($candidate, $version, self::trimmed($data)));
    }

    /** Moves the stage; the offer fields come with the move to «عرض», a reason with rejected or declined. */
    public function stage(Request $request, string $candidate): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(array_map(fn (CandidateStatus $s) => $s->value, array_filter(CandidateStatus::cases(), fn (CandidateStatus $s) => $s !== CandidateStatus::Hired)))],
            'reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
            ...self::offerRules('sometimes'),
            'version' => ['required', 'integer', 'min:1'],
        ]);
        $offer = array_intersect_key($data, array_flip(['salary', 'start_date', 'reply_by']));

        return ApiEnvelope::single($request, $this->candidates->move($candidate, (int) $data['version'], CandidateStatus::from($data['status']), $data['reason'] ?? null, $offer));
    }

    public function uploadCv(Request $request, string $candidate): JsonResponse
    {
        $data = $request->validate([
            'file' => ['required', File::types(array_values(Candidates::CV_EXT))->max(self::CV_MAX_KB)],
            'version' => ['required', 'integer', 'min:1'],
        ], ['file.max' => __('errors.document_too_large', ['max' => self::CV_MAX_KB / 1024])]);
        $file = $request->file('file');
        abort_unless($file instanceof UploadedFile, 422);

        return ApiEnvelope::single($request, $this->candidates->uploadCv($candidate, (int) $data['version'], $file));
    }

    public function cv(string $candidate): StreamedResponse
    {
        $f = $this->candidates->cvFile($candidate);
        abort_unless(Storage::disk('local')->exists($f['path']), 404);

        return Storage::disk('local')->response($f['path'], $f['name'], ['Content-Type' => $f['mime'], 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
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
            'note' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }

    /** @return array<string, list<mixed>> */
    private static function offerRules(string $need): array
    {
        return [
            'salary' => [$need, 'decimal:0,2', 'gt:0', 'max:9999999'],
            'start_date' => [$need, 'date_format:Y-m-d'],
            'reply_by' => [$need, 'date_format:Y-m-d'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function trimmed(array $data): array
    {
        foreach (['name_ar', 'phone', 'address', 'note'] as $k) {
            if (isset($data[$k]) && is_string($data[$k])) {
                $data[$k] = trim($data[$k]) === '' && $k !== 'name_ar' ? null : trim($data[$k]);
            }
        }

        return $data;
    }
}
