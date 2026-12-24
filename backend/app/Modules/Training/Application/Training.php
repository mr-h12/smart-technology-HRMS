<?php

declare(strict_types=1);

namespace App\Modules\Training\Application;

use App\Modules\Employees\Infrastructure\Eloquent\Employee;
use App\Modules\Training\Infrastructure\Eloquent\TrainingCourse;
use App\Modules\Training\Infrastructure\Eloquent\TrainingEnrolment;
use App\Support\Database\ConcurrencyConflict;
use App\Support\Http\Paginates;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Training «التدريب» (owner, 2026-12-15): HR's courses and enrolments. Any employee not archived may be enrolled, day laborers too;
 * completed and absent wait for the course's start; a completed enrolment may carry one certificate. A course anyone completed stays.
 */
final class Training
{
    use Paginates;

    public const CERT_EXT = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    /** @return array{data: list<array<string, mixed>>, pagination: array{page: int, per_page: int, total: int, total_pages: int, has_next_page: bool, has_previous_page: bool}} newest first */
    public function courses(int $perPage): array
    {
        return $this->page(TrainingCourse::query()->orderByDesc('start_date')->orderByDesc('id'), $perPage, rows: function (array $courses): array {
            $counts = TrainingEnrolment::query()->whereIn('course_id', array_map(fn (TrainingCourse $c) => $c->id, $courses))->groupBy('course_id')
                ->selectRaw("course_id, count(*) as enrolled, count(*) filter (where status = 'completed') as completed")->get()->keyBy('course_id');

            return array_map(fn (TrainingCourse $c) => self::course($c, $counts->get($c->getKey())), $courses);
        });
    }

    /**
     * @param  array<string, mixed>  $data  title, provider, start_date, end_date, location, note
     * @return array<string, mixed>
     */
    public function addCourse(array $data): array
    {
        return self::course(TrainingCourse::create([...$data, 'version' => 1]), null);
    }

    /**
     * @param  array<string, mixed>  $data  a subset of the course's fields
     * @return array<string, mixed>
     */
    public function changeCourse(string $id, int $version, array $data): array
    {
        return DB::transaction(function () use ($id, $version, $data): array {
            /** @var TrainingCourse $c */
            $c = self::locked(TrainingCourse::class, $id, $version);
            $c->fill([...$data, 'version' => $version + 1]);
            if ($c->end_date->lt($c->start_date)) {
                throw ValidationException::withMessages(['end_date' => __('training.end_before_start')]);
            }
            // a result waits for the start (owner, 2026-12-15): moving the start past today would leave a result recorded before it
            if (now('Africa/Cairo')->toDateString() < $c->start_date->toDateString()
                && TrainingEnrolment::where('course_id', $id)->where('status', '!=', 'enrolled')->exists()) {
                throw ValidationException::withMessages(['start_date' => __('training.start_after_results')]);
            }
            $c->save();

            return self::course($c, null);
        });
    }

    public function removeCourse(string $id, int $version): void
    {
        DB::transaction(function () use ($id, $version): void {
            $c = self::locked(TrainingCourse::class, $id, $version);
            if (TrainingEnrolment::where(['course_id' => $id, 'status' => 'completed'])->exists()) {
                throw ValidationException::withMessages(['course' => __('training.course_completed')]);
            }
            TrainingEnrolment::where('course_id', $id)->get()->each(fn (TrainingEnrolment $e) => $e->delete());
            $c->delete();
        });
    }

    /** @return list<array<string, mixed>> the course's enrolments, by employee code */
    public function enrolments(string $courseId): array
    {
        TrainingCourse::findOrFail($courseId);

        return self::rows(array_values(TrainingEnrolment::where('course_id', $courseId)->get()->all()), withCourse: false);
    }

    /**
     * @param  list<string>  $employeeIds
     * @return list<array<string, mixed>> the course's enrolments after enrolling them
     */
    public function enrol(string $courseId, array $employeeIds): array
    {
        DB::transaction(function () use ($courseId, $employeeIds): void {
            TrainingCourse::lockForUpdate()->findOrFail($courseId);
            $ids = array_values(array_unique($employeeIds));
            $found = Employee::query()->whereKey($ids)->archived(false)->pluck('id')->map(fn (mixed $id) => (string) $id)->all();
            if (count($found) !== count($ids)) {
                throw ValidationException::withMessages(['employee_ids' => __('training.employee_unknown')]);
            }
            if (TrainingEnrolment::where('course_id', $courseId)->whereIn('employee_id', $ids)->exists()) {
                throw ValidationException::withMessages(['employee_ids' => __('training.already_enrolled')]);
            }
            foreach ($ids as $id) {
                TrainingEnrolment::create(['course_id' => $courseId, 'employee_id' => $id, 'status' => 'enrolled', 'version' => 1]);
            }
        });

        return $this->enrolments($courseId);
    }

    /**
     * @param  array<string, mixed>  $data  status, note
     * @return array<string, mixed>
     */
    public function changeEnrolment(string $id, int $version, array $data): array
    {
        return DB::transaction(function () use ($id, $version, $data): array {
            /** @var TrainingEnrolment $e */
            $e = self::locked(TrainingEnrolment::class, $id, $version);
            if (isset($data['status']) && $data['status'] !== 'enrolled') {
                $start = TrainingCourse::findOrFail($e->course_id)->start_date->toDateString();
                if (now('Africa/Cairo')->toDateString() < $start) {
                    throw ValidationException::withMessages(['status' => __('training.not_started')]);
                }
            }
            $e->fill([...$data, 'version' => $version + 1])->save();

            return self::rows([$e], withCourse: false)[0];
        });
    }

    public function removeEnrolment(string $id, int $version): void
    {
        DB::transaction(function () use ($id, $version): void {
            $e = self::locked(TrainingEnrolment::class, $id, $version);
            if ($e->getAttribute('status') === 'completed') {
                throw ValidationException::withMessages(['enrolment' => __('training.enrolment_completed')]);
            }
            $e->delete();
        });
    }

    /** @return array<string, mixed> */
    public function uploadCertificate(string $id, int $version, UploadedFile $file): array
    {
        $mime = (string) $file->getMimeType();
        $ext = self::CERT_EXT[$mime] ?? throw ValidationException::withMessages(['file' => __('errors.document_type')]);
        $certId = (string) Str::uuid7();
        $path = self::certPath($id, $certId, $ext);
        if (Storage::disk('local')->putFileAs(dirname($path), $file, basename($path)) === false) {
            throw new RuntimeException("Could not store {$path}");
        }
        try {
            return DB::transaction(function () use ($id, $version, $file, $mime, $certId): array {
                /** @var TrainingEnrolment $e */
                $e = self::locked(TrainingEnrolment::class, $id, $version);
                if ($e->getAttribute('status') !== 'completed') {
                    throw ValidationException::withMessages(['file' => __('training.certificate_completed')]);
                }
                $e->fill(['cert_id' => $certId, 'cert_mime' => $mime, 'cert_original_name' => self::cleanName($file->getClientOriginalName()), 'cert_size_bytes' => $file->getSize(), 'version' => $version + 1])->save();

                return self::rows([$e], withCourse: false)[0];
            });
        } catch (Throwable $t) {
            Storage::disk('local')->delete($path);
            throw $t;
        }
    }

    /** @return array{path: string, mime: string, name: string} offered only while the enrolment is completed */
    public function certificate(string $id): array
    {
        $e = TrainingEnrolment::findOrFail($id);
        if ($e->cert_id === null || $e->cert_mime === null || $e->getAttribute('status') !== 'completed') {
            throw new ModelNotFoundException;
        }
        $ext = self::CERT_EXT[$e->cert_mime];

        return ['path' => self::certPath($id, $e->cert_id, $ext), 'mime' => $e->cert_mime, 'name' => (Str::beforeLast((string) $e->cert_original_name, '.') ?: 'certificate').'.'.$ext];
    }

    /** @return list<array<string, mixed>> the employee's enrolments with their courses, newest course first */
    public function ofEmployee(string $employeeId): array
    {
        Employee::findOrFail($employeeId);
        $rows = TrainingEnrolment::query()->where('training_enrolments.employee_id', $employeeId)
            ->join('training_courses as c', 'c.id', '=', 'training_enrolments.course_id')->whereNull('c.deleted_at')
            ->orderByDesc('c.start_date')->select('training_enrolments.*')->get()->values()->all();

        return self::rows(array_values($rows), withCourse: true);
    }

    /**
     * @template T of Model
     *
     * @param  class-string<T>  $class
     * @return T
     */
    private static function locked(string $class, string $id, int $version): Model
    {
        $m = $class::query()->lockForUpdate()->find($id) ?? throw new ModelNotFoundException;
        if ($m->getAttribute('version') !== $version) {
            throw new ConcurrencyConflict;
        }

        return $m;
    }

    private static function certPath(string $enrolmentId, string $certId, string $ext): string
    {
        return "training-certificates/{$enrolmentId}/{$certId}.{$ext}";
    }

    /** Drops control and bidi characters (a U+202E can flip how the extension reads). */
    private static function cleanName(string $name): string
    {
        $clean = mb_substr(preg_replace('/[\p{Cc}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $name) ?? '', 0, 255);

        return $clean === '' ? 'certificate' : $clean;
    }

    /** @return array<string, mixed> */
    private static function course(TrainingCourse $c, ?Model $counts): array
    {
        return [
            'id' => $c->id, 'title' => $c->title, 'provider' => $c->provider, 'start_date' => $c->start_date->toDateString(), 'end_date' => $c->end_date->toDateString(),
            'location' => $c->location, 'note' => $c->note, 'enrolled' => (int) ($counts?->getAttribute('enrolled') ?? 0),
            'completed' => (int) ($counts?->getAttribute('completed') ?? 0), 'version' => $c->version,
        ];
    }

    /**
     * @param  list<TrainingEnrolment>  $enrolments
     * @return list<array<string, mixed>>
     */
    private static function rows(array $enrolments, bool $withCourse): array
    {
        $employees = Employee::withTrashed()->whereKey(array_map(fn (TrainingEnrolment $e) => $e->employee_id, $enrolments))->get(['id', 'code', 'name_ar', 'name_en'])->keyBy('id');
        $courses = $withCourse ? TrainingCourse::whereKey(array_map(fn (TrainingEnrolment $e) => $e->course_id, $enrolments))->get()->keyBy('id') : collect();
        $rows = array_map(function (TrainingEnrolment $e) use ($employees, $courses, $withCourse): array {
            $emp = $employees->get($e->employee_id);
            $course = $courses->get($e->course_id);
            $cert = $e->cert_id !== null && $e->getAttribute('status') === 'completed' ? ['name' => $e->cert_original_name, 'mime' => $e->cert_mime, 'size_bytes' => $e->cert_size_bytes] : null;

            return [
                'id' => $e->id, 'course_id' => $e->course_id, 'status' => $e->getAttribute('status'), 'note' => $e->note, 'certificate' => $cert, 'version' => $e->version,
                'employee' => $emp ? ['id' => $emp->id, 'code' => $emp->code, 'name_ar' => $emp->name_ar, 'name_en' => $emp->name_en] : null,
                ...($withCourse && $course instanceof TrainingCourse ? ['course' => self::course($course, null)] : []),
            ];
        }, $enrolments);
        if (! $withCourse) {
            usort($rows, fn (array $a, array $b) => ($a['employee']['code'] ?? 0) <=> ($b['employee']['code'] ?? 0));
        }

        return $rows;
    }
}
