<?php

declare(strict_types=1);

namespace App\Modules\Offboarding\Application;

use App\Modules\Custody\Application\CustodyRegister;
use App\Modules\Employees\Application\EmployeeOpenItems;
use App\Modules\Employees\Application\EmployeeService;
use App\Modules\Employees\Infrastructure\Eloquent\Employee;
use App\Modules\Offboarding\Domain\EndOfServiceBonus;
use App\Modules\Offboarding\Domain\OffboardingKind;
use App\Modules\Offboarding\Infrastructure\Eloquent\EmployeeOffboarding;
use App\Support\Database\ConcurrencyConflict;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The employee's offboarding (إنهاء الخدمة, Release 3 item 4): one case per employee from the resignation (or the company's decision,
 * or the contract's end) to the last day. Its summary gathers what must be settled first: custody still held, open leave requests
 * and an advance balance left after the last day, the service length and the suggested end-of-service bonus. The clearance waits
 * until every custody item is back; the termination date goes through the employee's own save, so its open-items checks still apply.
 */
final class Offboardings
{
    public function __construct(private readonly CustodyRegister $custody, private readonly EmployeeService $employees) {}

    /** @return array{case: array<string, mixed>|null, summary: array<string, mixed>|null} */
    public function forEmployee(string $employeeId): array
    {
        $case = EmployeeOffboarding::where('employee_id', $employeeId)->first();

        return ['case' => $case ? self::row($case) : null, 'summary' => $case ? $this->summary($case) : null];
    }

    /**
     * @param  array{kind: string, submitted_on: string, last_day: string, reason?: string|null}  $data
     * @return array<string, mixed>
     */
    public function open(string $employeeId, array $data): array
    {
        return DB::transaction(function () use ($employeeId, $data): array {
            Employee::whereKey($employeeId)->lockForUpdate()->firstOrFail();
            if (EmployeeOffboarding::where('employee_id', $employeeId)->exists()) {
                throw new ConcurrencyConflict;
            }

            return self::row(EmployeeOffboarding::create([...$data, 'employee_id' => $employeeId, 'version' => 1]));
        });
    }

    /**
     * @param  array<string, mixed>  $data  any of kind, submitted_on, last_day, reason, eos_amount, eos_note
     * @return array<string, mixed>
     */
    public function correct(string $employeeId, string $id, int $version, array $data): array
    {
        return DB::transaction(function () use ($employeeId, $id, $version, $data): array {
            $case = $this->locked($employeeId, $id, $version);
            $case->fill($data);
            if ($case->eos_amount !== null && trim((string) $case->eos_note) === '') {
                // HR overrides a computed value only with a reason (CLAUDE.md): an amount other than the suggestion needs its note
                /** @var numeric-string $amount */
                $amount = (string) $case->eos_amount;
                $suggested = $this->summary($case)['eos_suggested'];
                if ($suggested === null || bccomp(bcround($amount, 2), $suggested, 2) !== 0) {
                    throw ValidationException::withMessages(['eos_note' => __('offboarding.eos_note_required')]);
                }
            }
            if ($case->last_day->lt($case->submitted_on)) {
                throw ValidationException::withMessages(['last_day' => __('offboarding.last_day_before_submitted')]);
            }
            if ($case->cleared_on !== null && $case->cleared_on->lt($case->submitted_on)) {
                throw ValidationException::withMessages(['submitted_on' => __('offboarding.cleared_before_submitted')]);
            }
            $case->fill(['version' => $version + 1])->save();

            return self::row($case);
        });
    }

    /**
     * The clearance «إخلاء طرف»: refused while the employee still holds a custody item.
     *
     * @return array<string, mixed>
     */
    public function clear(string $employeeId, string $id, int $version, string $on): array
    {
        return DB::transaction(function () use ($employeeId, $id, $version, $on): array {
            $case = $this->locked($employeeId, $id, $version);
            if ($case->cleared_on !== null) {
                throw new ConcurrencyConflict;
            }
            if (($held = count($this->custody->held($employeeId))) > 0) {
                throw ValidationException::withMessages(['cleared_on' => trans_choice('offboarding.custody_held', $held, ['count' => $held])]);
            }
            if ($on < $case->submitted_on->format('Y-m-d')) {
                throw ValidationException::withMessages(['cleared_on' => __('offboarding.cleared_before_submitted')]);
            }
            $case->fill(['cleared_on' => $on, 'version' => $version + 1])->save();

            return self::row($case);
        });
    }

    /** @return array<string, mixed> */
    public function unclear(string $employeeId, string $id, int $version): array
    {
        return DB::transaction(function () use ($employeeId, $id, $version): array {
            $case = $this->locked($employeeId, $id, $version);
            if ($case->cleared_on === null) {
                throw new ConcurrencyConflict;
            }
            $case->fill(['cleared_on' => null, 'version' => $version + 1])->save();

            return self::row($case);
        });
    }

    /**
     * Saves the case's last day as the employee's termination date through the employee's own update, which refuses while open items
     * remain and archives the employee (deactivating their account) once the day has passed.
     *
     * @return array<string, mixed> the employee as the profile shows it
     */
    public function terminate(string $employeeId, string $id, int $version): array
    {
        $case = EmployeeOffboarding::where('employee_id', $employeeId)->find($id) ?? throw new ModelNotFoundException;
        if ($case->version !== $version) {
            throw new ConcurrencyConflict;
        }
        $reason = OffboardingKind::from((string) $case->kind)->arabic().($case->reason ? ' — '.$case->reason : '');

        return $this->employees->update($employeeId, ['termination_date' => $case->last_day->format('Y-m-d'), 'termination_reason' => $reason]);
    }

    public function remove(string $employeeId, string $id, int $version): void
    {
        DB::transaction(fn () => $this->locked($employeeId, $id, $version)->delete());
    }

    /** @return array<string, mixed> */
    private function summary(EmployeeOffboarding $case): array
    {
        $employeeId = (string) $case->employee_id;
        $lastDay = $case->last_day->format('Y-m-d');
        $open = DB::transaction(fn () => array_merge(...array_values(array_filter(event(new EmployeeOpenItems($employeeId, $lastDay)) ?? [], 'is_array'))));
        $hire = Employee::query()->withTrashed()->whereKey($employeeId)->value('hire_date');
        $service = $hire ? EndOfServiceBonus::service(substr((string) $hire, 0, 10), $lastDay) : null;
        $wage = self::lastMonthlyWage($employeeId, $lastDay);

        return [
            'custody_held' => $this->custody->held($employeeId),
            'open_items' => array_values(array_filter($open, fn ($i) => ($i['kind'] ?? null) !== 'custody')),   // custody has its own line above
            'hire_date' => $hire ? substr((string) $hire, 0, 10) : null,
            'service' => $service,
            'last_wage' => $wage,
            // to the piastre, half up (bcround), as the PDF compares it: HR's amount is typed with 2 decimals
            'eos_suggested' => $service && $wage !== null ? bcround(EndOfServiceBonus::suggest($service['years'], $wage), 2) : null,
        ];
    }

    /**
     * The total monthly wage (salary + raise) in force on the last day; null for a day laborer, whose bonus basis is open ⚑.
     *
     * @return numeric-string|null
     */
    public static function lastMonthlyWage(string $employeeId, string $lastDay): ?string
    {
        // a day laborer gets no bonus (docs/calculations.md): an imported pay row may still carry a salary from another type
        $type = DB::table('employee_type_changes')->where('employee_id', $employeeId)->whereNull('deleted_at')->where('effective_from', '<=', $lastDay)
            ->orderByDesc('effective_from')->value('type');
        if ($type === 'day_laborer') {
            return null;
        }
        $pay = DB::table('employee_pay_changes')->where('employee_id', $employeeId)->whereNull('deleted_at')->where('effective_from', '<=', $lastDay)
            ->orderByDesc('effective_from')->first(['salary', 'raise']);
        if ($pay === null || $pay->salary === null) {
            return null;
        }

        /** @var numeric-string $salary */
        $salary = (string) $pay->salary;
        /** @var numeric-string $raise */
        $raise = (string) ($pay->raise ?? '0');

        return bcadd($salary, $raise, 6);
    }

    private function locked(string $employeeId, string $id, int $version): EmployeeOffboarding
    {
        $case = EmployeeOffboarding::where('employee_id', $employeeId)->lockForUpdate()->find($id) ?? throw new ModelNotFoundException;
        if ($case->version !== $version) {
            throw new ConcurrencyConflict;
        }

        return $case;
    }

    /** @return array<string, mixed> */
    private static function row(EmployeeOffboarding $c): array
    {
        return [
            'id' => $c->id, 'employee_id' => $c->employee_id, 'kind' => $c->kind, 'submitted_on' => $c->submitted_on->format('Y-m-d'),
            'last_day' => $c->last_day->format('Y-m-d'), 'reason' => $c->reason, 'eos_amount' => $c->eos_amount, 'eos_note' => $c->eos_note,
            'cleared_on' => $c->cleared_on?->format('Y-m-d'), 'version' => $c->version,
        ];
    }
}
