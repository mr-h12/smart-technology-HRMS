<?php

declare(strict_types=1);

namespace App\Modules\Training\Presentation;

use App\Modules\Training\Application\Training;
use App\Support\Http\ApiEnvelope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** «التدريب» (owner, 2026-12-15): HR (`training.manage.all`) keeps courses and enrolments; the CEO reads (`training.view.all`). */
final class TrainingController
{
    private const CERT_MAX_KB = 10240;

    public function __construct(private readonly Training $training) {}

    public function courses(Request $request): JsonResponse
    {
        $data = $request->validate(['page' => ['sometimes', 'integer', 'min:1'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $page = $this->training->courses((int) ($data['per_page'] ?? 20));

        return ApiEnvelope::collection($request, $page['data'], $page['pagination']);
    }

    public function addCourse(Request $request): JsonResponse
    {
        $data = $request->validate([...self::courseRules('required'), 'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date']]);

        return ApiEnvelope::single($request, $this->training->addCourse(self::trimmed($data)), 201);
    }

    public function changeCourse(Request $request, string $course): JsonResponse
    {
        $data = $request->validate([...self::courseRules('sometimes'), 'end_date' => ['sometimes', 'date_format:Y-m-d'], 'version' => ['required', 'integer', 'min:1']]);
        $version = (int) $data['version'];
        unset($data['version']);

        return ApiEnvelope::single($request, $this->training->changeCourse($course, $version, self::trimmed($data)));
    }

    public function removeCourse(Request $request, string $course): Response
    {
        $this->training->removeCourse($course, self::version($request));

        return response()->noContent();
    }

    public function enrolments(Request $request, string $course): JsonResponse
    {
        return ApiEnvelope::single($request, ['items' => $this->training->enrolments($course)]);
    }

    public function enrol(Request $request, string $course): JsonResponse
    {
        $data = $request->validate(['employee_ids' => ['required', 'array', 'min:1', 'max:200'], 'employee_ids.*' => ['required', 'uuid']]);

        return ApiEnvelope::single($request, ['items' => $this->training->enrol($course, array_values(array_map('strval', $data['employee_ids'])))], 201);
    }

    public function changeEnrolment(Request $request, string $enrolment): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', Rule::in(['enrolled', 'completed', 'absent'])],
            'note' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'version' => ['required', 'integer', 'min:1'],
        ]);
        $version = (int) $data['version'];
        unset($data['version']);

        return ApiEnvelope::single($request, $this->training->changeEnrolment($enrolment, $version, self::trimmed($data)));
    }

    public function removeEnrolment(Request $request, string $enrolment): Response
    {
        $this->training->removeEnrolment($enrolment, self::version($request));

        return response()->noContent();
    }

    public function uploadCertificate(Request $request, string $enrolment): JsonResponse
    {
        $data = $request->validate([
            'file' => ['required', File::types(array_values(Training::CERT_EXT))->max(self::CERT_MAX_KB)],
            'version' => ['required', 'integer', 'min:1'],
        ], ['file.max' => __('errors.document_too_large', ['max' => self::CERT_MAX_KB / 1024])]);
        $file = $request->file('file');
        abort_unless($file instanceof UploadedFile, 422);

        return ApiEnvelope::single($request, $this->training->uploadCertificate($enrolment, (int) $data['version'], $file));
    }

    public function certificate(string $enrolment): StreamedResponse
    {
        $f = $this->training->certificate($enrolment);
        abort_unless(Storage::disk('local')->exists($f['path']), 404);

        return Storage::disk('local')->response($f['path'], $f['name'], ['Content-Type' => $f['mime'], 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function ofEmployee(Request $request, string $employee): JsonResponse
    {
        return ApiEnvelope::single($request, ['items' => $this->training->ofEmployee($employee)]);
    }

    private static function version(Request $request): int
    {
        return (int) $request->validate(['version' => ['required', 'integer', 'min:1']])['version'];
    }

    /** @return array<string, list<string>> */
    private static function courseRules(string $need): array
    {
        return [
            'title' => [$need, 'string', 'max:120'],
            'provider' => ['sometimes', 'nullable', 'string', 'max:120'],
            'start_date' => [$need, 'date_format:Y-m-d'],
            'location' => ['sometimes', 'nullable', 'string', 'max:120'],
            'note' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * Trims the texts; a blank optional one is null, a blank title is refused.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function trimmed(array $data): array
    {
        foreach (['title', 'provider', 'location', 'note'] as $k) {
            if (array_key_exists($k, $data) && is_string($data[$k])) {
                $data[$k] = trim($data[$k]) === '' ? null : trim($data[$k]);
            }
        }
        if (array_key_exists('title', $data) && $data['title'] === null) {
            throw ValidationException::withMessages(['title' => __('training.title')]);
        }

        return $data;
    }
}
