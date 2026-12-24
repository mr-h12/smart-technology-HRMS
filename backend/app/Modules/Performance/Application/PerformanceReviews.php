<?php

declare(strict_types=1);

namespace App\Modules\Performance\Application;

use App\Modules\Employees\Application\EmployeeReach;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Employees\Infrastructure\Eloquent\Employee;
use App\Modules\Identity\Application\Rbac\PermissionHolders;
use App\Modules\Identity\Infrastructure\Eloquent\User;
use App\Modules\Notifications\Application\Notifier;
use App\Modules\Performance\Infrastructure\Eloquent\PerformanceCriterion;
use App\Modules\Performance\Infrastructure\Eloquent\PerformanceCycle;
use App\Modules\Performance\Infrastructure\Eloquent\PerformanceReview;
use App\Support\Database\ConcurrencyConflict;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;

/**
 * Reviews «تقييم الأداء» (owner, 2026-12-15). A site manager rates the engineers and permanent workers they reach on the cycle's
 * reference date, saves drafts and submits them; HR approves or returns them with a reason. HR rates anyone rated in the cycle (office
 * staff too) and its review is approved at once; HR may change any review, an approved one with a reason. Day laborers are not
 * rated. The review changes no amount.
 */
final class PerformanceReviews
{
    /** the types rated in a cycle: every type but day laborers */
    private const RATED = [EmployeeType::Office, EmployeeType::Engineer, EmployeeType::PermanentWorker];

    public function __construct(private readonly PermissionHolders $holders, private readonly Notifier $notifier) {}

    /**
     * Who is rated in the cycle with their review. HR and the CEO ($all) read every one; a site manager the employees they reach and
     * the reviews they wrote (an employee another rater reviewed shows no review, only `rated_by_other`).
     *
     * @return array{cycle: array<string, mixed>, items: list<array<string, mixed>>}
     */
    public function roster(string $cycleId, string $userId, bool $all): array
    {
        $cycle = PerformanceCycle::findOrFail($cycleId);
        $ref = PerformanceCatalog::referenceDate($cycle);
        $reviews = PerformanceReview::where('cycle_id', $cycleId)->get()->keyBy('employee_id');
        $q = self::rated($ref);
        if (! $all) {
            $mine = $reviews->filter(fn (PerformanceReview $r) => $r->rater_id === $userId)->keys()->all();
            $q->where(fn (Builder $w) => $w->whereIn('employees.id', EmployeeReach::ids($userId, $ref))->orWhereIn('employees.id', $mine));
        }
        $employees = $q->orderBy('employees.code')->get();
        $raters = User::withTrashed()->whereKey($reviews->pluck('rater_id')->unique()->values()->all())->pluck('name', 'id');

        $items = $employees->map(function (Employee $e) use ($reviews, $raters, $all, $userId): array {
            $r = $reviews->get($e->getKey());
            $shown = $r !== null && ($all || $r->rater_id === $userId);

            return [
                'employee' => ['id' => $e->id, 'code' => $e->code, 'name_ar' => $e->name_ar, 'name_en' => $e->name_en, 'type' => $e->getAttribute('type_on')],
                'review' => $shown ? self::row($r, (string) ($raters[$r->rater_id] ?? '')) : null,
                'rated_by_other' => $r !== null && ! $shown,
            ];
        });
        [$start, $end] = PerformanceCatalog::dates($cycle);

        return [
            'cycle' => ['id' => $cycle->id, 'year' => $cycle->year, 'half' => $cycle->half, 'start' => $start, 'end' => $end, 'reference_date' => $ref, 'status' => $cycle->status, 'version' => $cycle->version],
            'items' => array_values($items->all()),
        ];
    }

    /**
     * Creates or edits the employee's review. A site manager's is a draft until submitted; HR's is approved.
     *
     * @param  array<string, int>  $scores  criterion id => 1..5, one per active criterion
     * @return array<string, mixed>
     */
    public function save(string $cycleId, string $employeeId, array $scores, ?string $note, ?int $version, ?string $editReason, string $userId, bool $hr): array
    {
        try {
            return $this->write($cycleId, $employeeId, $scores, $note, $version, $editReason, $userId, $hr);
        } catch (UniqueConstraintViolationException) {
            // the first review of an employee has no row to lock: two raters saving it at once both insert, and the loser is a stale write
            throw new ConcurrencyConflict;
        }
    }

    /**
     * @param  array<string, int>  $scores
     * @return array<string, mixed>
     */
    private function write(string $cycleId, string $employeeId, array $scores, ?string $note, ?int $version, ?string $editReason, string $userId, bool $hr): array
    {
        return DB::transaction(function () use ($cycleId, $employeeId, $scores, $note, $version, $editReason, $userId, $hr): array {
            $cycle = self::openCycle($cycleId);
            $ref = PerformanceCatalog::referenceDate($cycle);
            $rated = self::rated($ref)->whereKey($employeeId);
            if (! ($hr ? $rated : $rated->whereIn('employees.id', EmployeeReach::ids($userId, $ref)))->exists()) {
                throw ValidationException::withMessages(['employee' => __('performance.not_rated')]);
            }
            $scored = self::scored($scores);
            $r = PerformanceReview::where(['cycle_id' => $cycleId, 'employee_id' => $employeeId])->lockForUpdate()->first();
            if ($r === null) {
                $r = new PerformanceReview(['cycle_id' => $cycleId, 'employee_id' => $employeeId, 'rater_id' => $userId, 'version' => 0]);
            } elseif ($r->version !== $version) {
                throw new ConcurrencyConflict;
            } elseif (! $hr) {
                self::assertDraftOf($r, $userId);
            } elseif ($r->status === 'approved' && ($editReason === null || $editReason === '')) {
                throw ValidationException::withMessages(['edit_reason' => __('performance.edit_reason')]);
            }
            $approvedEdit = $hr && $r->exists && $r->status === 'approved';
            $r->fill([
                'scores' => $scored, 'score' => self::average($scored), 'note' => $note, 'version' => $r->version + 1,
                ...($hr ? ['status' => 'approved', 'approved_by' => $userId, 'approved_at' => now(), 'return_reason' => null] : ['status' => $r->status ?? 'draft']),
                ...($approvedEdit ? ['edit_reason' => $editReason] : []),
            ])->save();

            return self::row($r, self::raterName($r->rater_id));
        });
    }

    /** @return array<string, mixed> the site manager hands their draft or returned review to HR */
    public function submit(string $id, int $version, string $userId): array
    {
        $r = DB::transaction(function () use ($id, $version, $userId): PerformanceReview {
            $r = self::locked($id, $version);
            self::assertDraftOf($r, $userId);
            $r->fill(['status' => 'submitted', 'submitted_at' => now(), 'version' => $version + 1])->save();

            return $r;
        });
        $today = now('Africa/Cairo')->toDateString();
        foreach ($this->holders->userIds('performance.manage.all') as $hrId) {
            $this->notifier->notifyOnce($hrId, 'performance_submitted', $today, ['employee_id' => $r->employee_id, 'cycle_id' => $r->cycle_id, 'review_id' => $r->id], self::noticeRef($r));
        }

        return self::row($r, self::raterName($r->rater_id));
    }

    /** Per version: a review returned and handed in again on one day is a notice of its own. */
    private static function noticeRef(PerformanceReview $r): string
    {
        return (string) Uuid::uuid5((string) $r->id, (string) $r->version);
    }

    /** @return array<string, mixed> */
    public function approve(string $id, int $version, string $hrId): array
    {
        return DB::transaction(function () use ($id, $version, $hrId): array {
            $r = self::submitted($id, $version);
            $r->fill(['status' => 'approved', 'approved_by' => $hrId, 'approved_at' => now(), 'version' => $version + 1])->save();

            return self::row($r, self::raterName($r->rater_id));
        });
    }

    /** @return array<string, mixed> HR hands it back to the site manager with a reason */
    public function sendBack(string $id, int $version, string $reason): array
    {
        $r = DB::transaction(function () use ($id, $version, $reason): PerformanceReview {
            $r = self::submitted($id, $version);
            $r->fill(['status' => 'returned', 'return_reason' => $reason, 'version' => $version + 1])->save();

            return $r;
        });
        if (in_array($r->rater_id, $this->holders->userIds('performance.rate.own'), true)) {
            $this->notifier->notifyOnce($r->rater_id, 'performance_returned', now('Africa/Cairo')->toDateString(), ['employee_id' => $r->employee_id, 'cycle_id' => $r->cycle_id, 'review_id' => $r->id], self::noticeRef($r));
        }

        return self::row($r, self::raterName($r->rater_id));
    }

    /** the reviews waiting on HR */
    public function pendingCount(): int
    {
        return PerformanceReview::where('status', 'submitted')->count();
    }

    /** @return Builder<Employee> the employees rated in a cycle with reference date $ref, each with `type_on` */
    private static function rated(string $ref): Builder
    {
        $types = array_map(fn (EmployeeType $t) => $t->value, self::RATED);

        return Employee::query()->select('employees.*')->selectRaw(Employee::TYPE_ON.' as type_on', [$ref])
            ->whereRaw(Employee::TYPE_ON.' in ('.implode(',', array_fill(0, count($types), '?')).')', [$ref, ...$types])
            ->where(fn (Builder $q) => $q->whereNull('employees.hire_date')->orWhere('employees.hire_date', '<=', $ref))
            ->where(fn (Builder $q) => $q->whereNull('employees.termination_date')->orWhere('employees.termination_date', '>=', $ref));
    }

    /**
     * @param  array<array-key, int>  $scores  criterion id (a UUID) => score
     * @return list<array{criterion_id: string, name_ar: string, name_en: string|null, score: int}> in the criteria's order
     */
    private static function scored(array $scores): array
    {
        $criteria = PerformanceCriterion::where('active', true)->orderBy('sort')->orderBy('id')->get();
        $ids = $criteria->pluck('id')->map(fn (mixed $id) => (string) $id)->all();
        if (count($scores) !== count($ids) || array_diff($ids, array_keys($scores)) !== []) {
            throw ValidationException::withMessages(['scores' => __('performance.scores')]);
        }

        $scored = [];
        foreach ($criteria as $c) {
            $id = (string) $c->id;
            $nameEn = $c->name_en;
            $scored[] = ['criterion_id' => $id, 'name_ar' => (string) $c->name_ar, 'name_en' => $nameEn === null ? null : (string) $nameEn, 'score' => $scores[$id]];
        }

        return $scored;
    }

    /**
     * The average to 2 decimals, half up, as the dialog shows it live (14 / 3 is 4.67, not 4.66). Every score is positive.
     *
     * @param  list<array{score: int}>  $scored
     */
    private static function average(array $scored): string
    {
        return bcadd(bcdiv((string) array_sum(array_column($scored, 'score')), (string) count($scored), 3), '0.005', 2);
    }

    private static function openCycle(string $cycleId): PerformanceCycle
    {
        $cycle = PerformanceCycle::lockForUpdate()->find($cycleId) ?? throw new ModelNotFoundException;
        if ($cycle->status !== 'open') {
            throw ValidationException::withMessages(['cycle' => __('performance.cycle_closed')]);
        }

        return $cycle;
    }

    private static function locked(string $id, int $version): PerformanceReview
    {
        $r = PerformanceReview::lockForUpdate()->find($id) ?? throw new ModelNotFoundException;
        if ($r->version !== $version) {
            throw new ConcurrencyConflict;
        }
        self::openCycle($r->cycle_id);

        return $r;
    }

    private static function submitted(string $id, int $version): PerformanceReview
    {
        $r = self::locked($id, $version);
        if ($r->status !== 'submitted') {
            throw ValidationException::withMessages(['review' => __('performance.not_submitted')]);
        }

        return $r;
    }

    private static function assertDraftOf(PerformanceReview $r, string $userId): void
    {
        if ($r->rater_id !== $userId) {
            throw ValidationException::withMessages(['review' => __('performance.rated_by_other')]);
        }
        if (! in_array($r->status, ['draft', 'returned'], true)) {
            throw ValidationException::withMessages(['review' => __('performance.review_locked')]);
        }
    }

    private static function raterName(string $userId): string
    {
        return (string) User::withTrashed()->whereKey($userId)->value('name');
    }

    /** @return array<string, mixed> */
    private static function row(PerformanceReview $r, string $rater): array
    {
        return [
            'id' => $r->id, 'employee_id' => $r->employee_id, 'status' => $r->status, 'scores' => $r->scores, 'score' => $r->score, 'note' => $r->note,
            'return_reason' => $r->return_reason, 'edit_reason' => $r->edit_reason, 'rater_id' => $r->rater_id, 'rater_name' => $rater,
            'submitted_at' => $r->submitted_at?->toJSON(), 'approved_at' => $r->approved_at?->toJSON(), 'version' => $r->version,
        ];
    }
}
