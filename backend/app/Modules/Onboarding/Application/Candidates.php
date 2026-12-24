<?php

declare(strict_types=1);

namespace App\Modules\Onboarding\Application;

use App\Modules\Employees\Infrastructure\Eloquent\Employee;
use App\Modules\Onboarding\Domain\CandidateStatus;
use App\Modules\Onboarding\Infrastructure\Eloquent\Candidate;
use App\Support\Database\ConcurrencyConflict;
use App\Support\Http\Paginates;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Candidates «المرشحين» (owner 2026-12-09, onboarding س1 ب, س2 ب; recruitment, owner 2026-12-15): a candidate applies to an open job,
 * moves forward through the stages (CandidateStatus), gets the offer (the salary HR types, start date, reply deadline) and is linked to
 * the employee HR adds from them («تعيين»). A hired candidate is kept as the record of the offer and is not edited or removed.
 */
final class Candidates
{
    use Paginates;

    /** The CV's accepted types, detected from the content (as employee documents). */
    public const CV_EXT = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    private const OFFER = ['salary', 'start_date', 'reply_by'];

    /** @return array{data: list<array<string, mixed>>, pagination: array{page: int, per_page: int, total: int, total_pages: int, has_next_page: bool, has_previous_page: bool}} the pipeline first (applied to accepted, the furthest first), then hired and closed, newest first */
    public function list(?string $status, ?string $jobId, int $perPage): array
    {
        return $this->page(Candidate::query()->when($status, fn ($q, $s) => $q->where('status', $s))->when($jobId, fn ($q, $j) => $q->where('job_opening_id', $j))
            ->orderByRaw("case status when 'accepted' then 0 when 'offered' then 1 when 'interview' then 2 when 'applied' then 3 when 'hired' then 4 else 5 end")
            ->orderByDesc('created_at')->orderBy('name_ar')->orderBy('id'), $perPage, rows: fn (array $page) => array_map(self::present(...), $page));
    }

    /** @return array<string, mixed> */
    public function find(string $id): array
    {
        return self::present(Candidate::findOrFail($id));
    }

    /**
     * A new candidate on an open job, at «تقدّم»; the job title is the job's.
     *
     * @param  array<string, mixed>  $data  name_ar, gender, phone, address, note, job_id
     * @return array<string, mixed>
     */
    public function add(array $data): array
    {
        $job = JobOpenings::open((string) $data['job_id']);
        unset($data['job_id']);

        return self::present(Candidate::create([...$data, 'job_opening_id' => $job->id, 'job_title' => $job->title, 'status' => CandidateStatus::Applied->value, 'version' => 1])->refresh());
    }

    /**
     * Edits the candidate. The offer fields only once the offer is made; `job_id` moves them to another open job (or links one recorded
     * before jobs), and the job title follows it. Stages move through move().
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function change(string $id, int $version, array $data): array
    {
        return DB::transaction(function () use ($id, $version, $data): array {
            $c = $this->locked($id, $version);
            if (array_intersect(array_keys($data), self::OFFER) !== [] && ! CandidateStatus::from($c->status)->hasOffer()) {
                throw ValidationException::withMessages(['salary' => __('onboarding.offer_not_made')]);
            }
            if (array_key_exists('job_id', $data)) {
                $job = JobOpenings::open((string) $data['job_id']);
                $data = [...$data, 'job_opening_id' => $job->id, 'job_title' => $job->title];
                unset($data['job_id']);
            }
            $c->fill($data);
            self::assertDates($c);
            $c->version = $version + 1;
            $c->save();

            return self::present($c->refresh());
        });
    }

    /**
     * Moves the candidate to the next stage (CandidateStatus::next()). The offer needs its three fields, given here or kept from before;
     * rejected and declined need a reason; reopening at applied clears it.
     *
     * @param  array<string, mixed>  $offer  salary, start_date, reply_by (any of them)
     * @return array<string, mixed>
     */
    public function move(string $id, int $version, CandidateStatus $to, ?string $reason, array $offer): array
    {
        return DB::transaction(function () use ($id, $version, $to, $reason, $offer): array {
            $c = $this->locked($id, $version);
            if (! in_array($to, CandidateStatus::from($c->status)->next(), true)) {
                throw ValidationException::withMessages(['status' => __('onboarding.stage_not_next')]);
            }
            if ($to->closed() && ($reason === null || trim($reason) === '')) {
                throw ValidationException::withMessages(['reason' => __('onboarding.stage_reason')]);
            }
            if ($offer !== [] && $to !== CandidateStatus::Offered) {
                throw ValidationException::withMessages(['salary' => __('onboarding.offer_not_made')]);
            }
            $c->fill([...$offer, 'status' => $to->value, 'reason' => $to->closed() ? trim((string) $reason) : null]);
            if ($to === CandidateStatus::Offered) {
                foreach (self::OFFER as $field) {
                    if ($c->getAttribute($field) === null) {
                        throw ValidationException::withMessages([$field => __('onboarding.offer_fields')]);
                    }
                }
            }
            self::assertDates($c);
            $c->version = $version + 1;
            $c->save();

            return self::present($c->refresh());
        });
    }

    /**
     * Link the employee HR just added from this candidate.
     *
     * @return array<string, mixed>
     */
    public function hired(string $id, int $version, string $employeeId): array
    {
        return DB::transaction(function () use ($id, $version, $employeeId): array {
            $c = $this->locked($id, $version);
            if ($c->status !== CandidateStatus::Accepted->value) {
                throw ValidationException::withMessages(['employee_id' => __('onboarding.candidate_not_accepted')]);   // «تعيين» from accepted only
            }
            Employee::whereKey($employeeId)->firstOrFail();
            if (Candidate::where('employee_id', $employeeId)->exists()) {
                throw ValidationException::withMessages(['employee_id' => __('onboarding.candidate_employee_taken')]);
            }
            $c->fill(['status' => CandidateStatus::Hired->value, 'employee_id' => $employeeId, 'version' => $version + 1])->save();

            return self::present($c->refresh());
        });
    }

    public function remove(string $id, int $version): void
    {
        DB::transaction(fn () => $this->locked($id, $version)->delete());
    }

    /** Refuses a change under a hired candidate (an interview of one), which is kept as it was; locks the candidate row. */
    public static function editable(string $id): void
    {
        $c = Candidate::lockForUpdate()->find($id) ?? throw new ModelNotFoundException;
        if ($c->status === CandidateStatus::Hired->value) {
            throw ValidationException::withMessages(['status' => __('onboarding.candidate_hired')]);
        }
    }

    /** A candidate to change: it exists, has the version given, and is not hired yet. */
    private function locked(string $id, int $version): Candidate
    {
        $c = Candidate::lockForUpdate()->find($id) ?? throw new ModelNotFoundException;
        if ($c->version !== $version) {
            throw new ConcurrencyConflict;
        }
        if ($c->status === CandidateStatus::Hired->value) {
            throw ValidationException::withMessages(['status' => __('onboarding.candidate_hired')]);
        }

        return $c;
    }

    /**
     * Stores the candidate's one CV under a new id and the detected type, then points the row at it; the file it replaces stays on disk
     * (as employee documents). A failure after the write deletes the new file.
     *
     * @return array<string, mixed>
     */
    public function uploadCv(string $id, int $version, UploadedFile $file): array
    {
        $mime = (string) $file->getMimeType();
        $ext = self::CV_EXT[$mime] ?? throw ValidationException::withMessages(['file' => __('errors.document_type')]);
        $cvId = (string) Str::uuid7();
        $path = self::cvPath($id, $cvId, $ext);
        if (Storage::disk('local')->putFileAs(dirname($path), $file, basename($path)) === false) {
            throw new RuntimeException("Could not store {$path}");
        }
        try {
            return DB::transaction(function () use ($id, $version, $file, $mime, $cvId): array {
                $c = $this->locked($id, $version);
                $c->fill(['cv_id' => $cvId, 'cv_mime' => $mime, 'cv_original_name' => self::cleanName($file->getClientOriginalName()), 'cv_size_bytes' => $file->getSize(), 'version' => $version + 1])->save();

                return self::present($c->refresh());
            });
        } catch (Throwable $e) {
            Storage::disk('local')->delete($path);
            throw $e;
        }
    }

    /** @return array{path: string, mime: string, name: string} the download name is the original base name + the detected extension */
    public function cvFile(string $id): array
    {
        $c = Candidate::findOrFail($id);
        if ($c->cv_id === null || $c->cv_mime === null) {
            throw new ModelNotFoundException;
        }
        $ext = self::CV_EXT[$c->cv_mime];

        return ['path' => self::cvPath($id, $c->cv_id, $ext), 'mime' => $c->cv_mime, 'name' => (Str::beforeLast((string) $c->cv_original_name, '.') ?: 'cv').'.'.$ext];
    }

    private static function cvPath(string $candidateId, string $cvId, string $ext): string
    {
        return "candidate-cvs/{$candidateId}/{$cvId}.{$ext}";
    }

    /** Drops control and bidi characters (a U+202E can flip how the extension reads). */
    private static function cleanName(string $name): string
    {
        $clean = mb_substr(preg_replace('/[\p{Cc}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $name) ?? '', 0, 255);

        return $clean === '' ? 'cv' : $clean;
    }

    private static function assertDates(Candidate $c): void
    {
        if ($c->start_date !== null && $c->reply_by !== null && $c->reply_by->format('Y-m-d') > $c->start_date->format('Y-m-d')) {
            throw ValidationException::withMessages(['reply_by' => __('onboarding.reply_after_start')]);
        }
    }

    /** @return array<string, mixed> */
    public static function present(Candidate $c): array
    {
        return [
            'id' => $c->id, 'name_ar' => $c->name_ar, 'gender' => $c->gender, 'phone' => $c->phone, 'address' => $c->address,
            'job_id' => $c->job_opening_id, 'job_title' => $c->job_title, 'salary' => $c->salary, 'start_date' => $c->start_date?->format('Y-m-d'),
            'reply_by' => $c->reply_by?->format('Y-m-d'), 'status' => $c->status, 'reason' => $c->reason, 'employee_id' => $c->employee_id,
            'note' => $c->note, 'cv' => $c->cv_id === null ? null : ['name' => $c->cv_original_name, 'mime' => $c->cv_mime, 'size_bytes' => $c->cv_size_bytes],
            'created_at' => $c->created_at?->toJSON(), 'version' => $c->version,
        ];
    }
}
