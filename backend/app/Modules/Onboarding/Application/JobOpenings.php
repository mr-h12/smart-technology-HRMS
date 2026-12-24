<?php

declare(strict_types=1);

namespace App\Modules\Onboarding\Application;

use App\Modules\Onboarding\Infrastructure\Eloquent\Candidate;
use App\Modules\Onboarding\Infrastructure\Eloquent\JobOpening;
use App\Modules\Sites\Infrastructure\Eloquent\Site;
use App\Support\Database\ConcurrencyConflict;
use App\Support\Http\Paginates;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Jobs «الوظائف» (recruitment, owner 2026-12-15): HR opens a job for a number of people and closes or reopens it by hand; reaching
 * the openings closes nothing. A job with candidates is closed, never deleted.
 */
final class JobOpenings
{
    use Paginates;

    /** @return array{data: list<array<string, mixed>>, pagination: array{page: int, per_page: int, total: int, total_pages: int, has_next_page: bool, has_previous_page: bool}} open first, then newest */
    public function list(?string $status, int $perPage): array
    {
        return $this->page(JobOpening::query()->when($status, fn ($q, $s) => $q->where('status', $s))
            ->orderByRaw("status = 'open' desc")->orderByDesc('created_at')->orderByDesc('id'), $perPage, rows: self::rows(...));
    }

    /** @return array<string, mixed> */
    public function find(string $id): array
    {
        return self::rows([JobOpening::findOrFail($id)])[0];
    }

    /**
     * @param  array<string, mixed>  $data  title, employee_type, site_id, openings, note
     * @return array<string, mixed>
     */
    public function add(array $data): array
    {
        self::assertSite($data['site_id'] ?? null);

        return $this->find((string) JobOpening::create([...$data, 'status' => 'open', 'version' => 1])->getKey());
    }

    /**
     * @param  array<string, mixed>  $data  a subset of title, employee_type, site_id, openings, status, note
     * @return array<string, mixed>
     */
    public function change(string $id, int $version, array $data): array
    {
        return DB::transaction(function () use ($id, $version, $data): array {
            $job = self::locked($id, $version);
            if (array_key_exists('site_id', $data)) {
                self::assertSite($data['site_id']);
            }
            $job->fill([...$data, 'version' => $version + 1])->save();

            return $this->find($id);
        });
    }

    public function remove(string $id, int $version): void
    {
        DB::transaction(function () use ($id, $version): void {
            $job = self::locked($id, $version);
            if (Candidate::where('job_opening_id', $id)->exists()) {
                throw ValidationException::withMessages(['job' => __('onboarding.job_has_candidates')]);
            }
            $job->delete();
        });
    }

    /** An open job, for a new candidate or a link. */
    public static function open(string $id): JobOpening
    {
        $job = JobOpening::find($id) ?? throw ValidationException::withMessages(['job_id' => __('onboarding.job_unknown')]);
        if ($job->status !== 'open') {
            throw ValidationException::withMessages(['job_id' => __('onboarding.job_closed')]);
        }

        return $job;
    }

    private static function locked(string $id, int $version): JobOpening
    {
        $job = JobOpening::lockForUpdate()->find($id) ?? throw new ModelNotFoundException;
        if ($job->version !== $version) {
            throw new ConcurrencyConflict;
        }

        return $job;
    }

    private static function assertSite(mixed $siteId): void
    {
        if ($siteId !== null && ! Site::whereKey($siteId)->where('kind', 'work')->exists()) {
            throw ValidationException::withMessages(['site_id' => __('onboarding.job_site')]);
        }
    }

    /**
     * Each job with its site's names and its candidates counted: hired, and still in the pipeline (applied to accepted).
     *
     * @param  list<JobOpening>  $jobs
     * @return list<array<string, mixed>>
     */
    private static function rows(array $jobs): array
    {
        $ids = array_map(fn (JobOpening $j) => (string) $j->getKey(), $jobs);
        $counts = Candidate::whereIn('job_opening_id', $ids)->groupBy('job_opening_id')
            ->selectRaw("job_opening_id, count(*) filter (where status = 'hired') as hired, count(*) filter (where status in ('applied', 'interview', 'offered', 'accepted')) as active, count(*) as total")
            ->get()->keyBy('job_opening_id');
        $sites = Site::withTrashed()->whereKey(array_filter(array_map(fn (JobOpening $j) => $j->site_id, $jobs)))->get(['id', 'name_ar', 'name_en'])->keyBy('id');

        return array_map(function (JobOpening $j) use ($counts, $sites): array {
            $c = $counts->get($j->getKey());
            $site = $j->site_id === null ? null : $sites->get($j->site_id);

            return [
                'id' => $j->id, 'title' => $j->title, 'employee_type' => $j->employee_type, 'site_id' => $j->site_id,
                'site_name_ar' => $site?->name_ar, 'site_name_en' => $site?->name_en, 'openings' => $j->openings, 'status' => $j->status,
                'note' => $j->note, 'hired' => (int) ($c->hired ?? 0), 'active' => (int) ($c->active ?? 0), 'candidates' => (int) ($c->total ?? 0),
                'created_at' => $j->created_at?->toJSON(), 'version' => $j->version,
            ];
        }, $jobs);
    }
}
