<?php

declare(strict_types=1);

namespace App\Modules\Onboarding\Application;

use App\Modules\Employees\Infrastructure\Eloquent\Employee;
use App\Modules\Onboarding\Domain\CandidateStatus;
use App\Modules\Onboarding\Infrastructure\Eloquent\Candidate;
use App\Support\Database\ConcurrencyConflict;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Candidates «المرشحين» (owner 2026-12-09, onboarding س1 ب, س2 ب): HR records the offer (job, the salary HR types, start date, reply
 * deadline), follows the candidate's answer, and links the employee HR adds from the candidate («تعيين»). A hired candidate is kept
 * as the record of the offer and is not edited or removed.
 */
final class Candidates
{
    /** @return list<array<string, mixed>> open offers first (offered, accepted), then by start date, newest first */
    public function all(?string $status = null): array
    {
        return array_values(Candidate::query()->when($status, fn ($q, $s) => $q->where('status', $s))
            ->orderByRaw("case status when 'offered' then 0 when 'accepted' then 1 else 2 end")->orderByDesc('start_date')->orderBy('name_ar')
            ->get()->map(fn (Candidate $c) => self::row($c))->all());
    }

    /** @return array<string, mixed> */
    public function find(string $id): array
    {
        return self::row(Candidate::findOrFail($id));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function add(array $data): array
    {
        self::assertDates($data);

        return self::row(Candidate::create([...$data, 'status' => CandidateStatus::Offered->value, 'version' => 1])->refresh());
    }

    /**
     * Edit the offer, or record the candidate's answer (offered, accepted, declined). Hiring goes through hired().
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function change(string $id, int $version, array $data): array
    {
        return DB::transaction(function () use ($id, $version, $data): array {
            $c = $this->locked($id, $version);
            $c->fill($data);
            self::assertDates(['start_date' => $c->start_date->format('Y-m-d'), 'reply_by' => $c->reply_by->format('Y-m-d')]);
            $c->version = $version + 1;
            $c->save();

            return self::row($c->refresh());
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
            if ($c->status === CandidateStatus::Declined->value) {
                throw ValidationException::withMessages(['employee_id' => __('onboarding.candidate_declined')]);   // reopen the offer first
            }
            Employee::whereKey($employeeId)->firstOrFail();
            if (Candidate::where('employee_id', $employeeId)->exists()) {
                throw ValidationException::withMessages(['employee_id' => __('onboarding.candidate_employee_taken')]);
            }
            $c->fill(['status' => CandidateStatus::Hired->value, 'employee_id' => $employeeId, 'version' => $version + 1])->save();

            return self::row($c->refresh());
        });
    }

    public function remove(string $id, int $version): void
    {
        DB::transaction(fn () => $this->locked($id, $version)->delete());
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

    /** @param  array<string, mixed>  $data */
    private static function assertDates(array $data): void
    {
        if (isset($data['start_date'], $data['reply_by']) && $data['reply_by'] > $data['start_date']) {
            throw ValidationException::withMessages(['reply_by' => __('onboarding.reply_after_start')]);
        }
    }

    /** @return array<string, mixed> */
    public static function row(Candidate $c): array
    {
        return [
            'id' => $c->id, 'name_ar' => $c->name_ar, 'gender' => $c->gender, 'phone' => $c->phone, 'address' => $c->address,
            'job_title' => $c->job_title, 'salary' => $c->salary, 'start_date' => $c->start_date->format('Y-m-d'),
            'reply_by' => $c->reply_by->format('Y-m-d'), 'status' => $c->status, 'employee_id' => $c->employee_id, 'note' => $c->note,
            'version' => $c->version,
        ];
    }
}
