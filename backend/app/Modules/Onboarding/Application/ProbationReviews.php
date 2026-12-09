<?php

declare(strict_types=1);

namespace App\Modules\Onboarding\Application;

use App\Modules\Employees\Infrastructure\Eloquent\Employee;
use App\Modules\Offboarding\Application\Offboardings;
use App\Modules\Offboarding\Infrastructure\Eloquent\EmployeeOffboarding;
use App\Modules\Onboarding\Infrastructure\Eloquent\ProbationReview;
use App\Modules\Settings\Application\BusinessRules;
use App\Support\Database\ConcurrencyConflict;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The 90-day probation review (Release 3 item 6): the probation ends on the hire date + the `probation_days` setting (as the date
 * reminders count it); HR records one decision — confirmed, extended to a date, or ended — and may correct or remove it. An «ended»
 * decision opens the employee's offboarding case (termination, last day = the decision date) unless one is open already (owner
 * 2026-12-09, onboarding س3 ب); the answer says so in `offboarding_opened`. Removing or changing the decision leaves that case to HR.
 */
final class ProbationReviews
{
    public function __construct(private readonly BusinessRules $rules, private readonly Offboardings $offboardings) {}

    /** @return array{hire_date: string|null, ends_on: string|null, review: array<string, mixed>|null} */
    public function forEmployee(string $employeeId): array
    {
        $hire = Employee::query()->withTrashed()->whereKey($employeeId)->value('hire_date');
        $review = ProbationReview::where('employee_id', $employeeId)->first();

        return [
            'hire_date' => $hire ? substr((string) $hire, 0, 10) : null,
            'ends_on' => $hire ? $this->endsOn(substr((string) $hire, 0, 10)) : null,
            'review' => $review ? self::row($review) : null,
        ];
    }

    /**
     * @param  array{outcome: string, decided_on: string, extended_to?: string|null, note?: string|null}  $data
     * @return array<string, mixed>
     */
    public function decide(string $employeeId, array $data): array
    {
        return DB::transaction(function () use ($employeeId, $data): array {
            $hire = Employee::whereKey($employeeId)->lockForUpdate()->firstOrFail()->hire_date;
            if (ProbationReview::where('employee_id', $employeeId)->exists()) {
                throw new ConcurrencyConflict;
            }
            self::assertAfterHire($hire, $data['decided_on']);

            $review = ProbationReview::create([...self::shape($data), 'employee_id' => $employeeId, 'version' => 1]);

            return [...self::row($review), 'offboarding_opened' => $this->openCaseIfEnded($employeeId, $review)];
        });
    }

    /**
     * @param  array{outcome?: string, decided_on?: string, extended_to?: string|null, note?: string|null}  $data
     * @return array<string, mixed>
     */
    public function correct(string $employeeId, string $id, int $version, array $data): array
    {
        return DB::transaction(function () use ($employeeId, $id, $version, $data): array {
            $review = $this->locked($employeeId, $id, $version);
            $merged = [...self::row($review), ...$data];
            self::assertAfterHire(Employee::query()->withTrashed()->whereKey($employeeId)->value('hire_date'), (string) $merged['decided_on']);
            $wasEnded = $review->outcome === 'ended';
            $review->fill([...self::shape($merged), 'version' => $version + 1])->save();

            return [...self::row($review), 'offboarding_opened' => ! $wasEnded && $this->openCaseIfEnded($employeeId, $review)];
        });
    }

    public function remove(string $employeeId, string $id, int $version): void
    {
        DB::transaction(fn () => $this->locked($employeeId, $id, $version)->delete());
    }

    private function endsOn(string $hire): string
    {
        return Carbon::parse($hire)->addDays((int) ($this->rules->all()['probation_days'] ?? 90))->toDateString();
    }

    /**
     * An extension date belongs to the extended outcome only, and comes after the decision.
     *
     * @param  array<string, mixed>  $data
     * @return array{outcome: string, decided_on: string, extended_to: string|null, note: string|null}
     */
    private static function shape(array $data): array
    {
        $extended = $data['outcome'] === 'extended';
        $to = $extended ? ($data['extended_to'] ?? null) : null;
        if ($extended && ($to === null || $to <= $data['decided_on'])) {
            throw ValidationException::withMessages(['extended_to' => __('onboarding.extended_to')]);
        }

        return ['outcome' => (string) $data['outcome'], 'decided_on' => (string) $data['decided_on'], 'extended_to' => $to, 'note' => $data['note'] ?? null];
    }

    /** An «ended» decision opens a termination case whose last day is the decision date, when the employee has none yet. */
    private function openCaseIfEnded(string $employeeId, ProbationReview $review): bool
    {
        if ($review->outcome !== 'ended' || EmployeeOffboarding::where('employee_id', $employeeId)->exists()) {
            return false;
        }
        $on = $review->decided_on->format('Y-m-d');
        $this->offboardings->open($employeeId, ['kind' => 'termination', 'submitted_on' => $on, 'last_day' => $on, 'reason' => __('onboarding.ended_case_reason', [], 'ar')]);

        return true;
    }

    private static function assertAfterHire(mixed $hire, string $decidedOn): void
    {
        if ($hire !== null && $decidedOn < substr((string) $hire, 0, 10)) {
            throw ValidationException::withMessages(['decided_on' => __('onboarding.before_hire')]);
        }
    }

    private function locked(string $employeeId, string $id, int $version): ProbationReview
    {
        $review = ProbationReview::where('employee_id', $employeeId)->lockForUpdate()->find($id) ?? throw new ModelNotFoundException;
        if ($review->version !== $version) {
            throw new ConcurrencyConflict;
        }

        return $review;
    }

    /** @return array<string, mixed> */
    private static function row(ProbationReview $r): array
    {
        return ['id' => $r->id, 'outcome' => $r->outcome, 'decided_on' => $r->decided_on->format('Y-m-d'), 'extended_to' => $r->extended_to?->format('Y-m-d'),
            'note' => $r->note, 'version' => $r->version];
    }
}
