<?php

declare(strict_types=1);

namespace App\Modules\Leave\Application;

use App\Modules\Attendance\Domain\Employment;
use App\Modules\Attendance\Domain\Period;
use App\Modules\Employees\Application\EmployeeRoster;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Identity\Application\Rbac\PermissionHolders;
use App\Modules\Identity\Infrastructure\Eloquent\User;
use App\Modules\Leave\Domain\CashoutStatus;
use App\Modules\Leave\Domain\LeaveRefusal;
use App\Modules\Leave\Domain\LeaveRefused;
use App\Modules\Leave\Domain\LeaveYearEnd;
use App\Modules\Leave\Domain\NoLeaveBalance;
use App\Modules\Leave\Domain\YearEndChoice;
use App\Modules\Leave\Infrastructure\Eloquent\LeaveYearClose;
use App\Modules\Leave\Infrastructure\Eloquent\LeaveYearDecision;
use App\Modules\Notifications\Application\Notifier;
use App\Modules\Payroll\Infrastructure\PayrollGuard;
use App\Modules\Settings\Application\BusinessRules;
use App\Support\Database\ConcurrencyConflict;
use App\Support\Money\Decimal;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

/**
 * The leave year end «رصيد آخر السنة» (owner, 2026-12-13; calculations §7, "Year end"): per monthly employee HR carries the year's
 * remaining balance into the next year, lets it lapse, or asks to pay it out (3+ full years of service on Dec 31); the CEO approves
 * the cash-out, which then adds to the employee's first payroll period starting in the next year, and (company decision 2026-12-09)
 * the carry, which counts in the next year once approved; `cashout_status` holds either approval. HR closes the year, and reopens it
 * with a reason. Every write is audited through the models.
 */
final class LeaveYearEnds
{
    public function __construct(
        private readonly EmployeeRoster $roster,
        private readonly LeaveBalances $balances,
        private readonly BusinessRules $rules,
        private readonly Notifier $notifier,
        private readonly PermissionHolders $holders,
    ) {}

    /**
     * The year-end decision ids among $ids whose cash-out still waits for approval: the inbox's overdue check.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    public function cashoutStillPending(array $ids): array
    {
        return array_values(LeaveYearDecision::whereKey($ids)->where('cashout_status', CashoutStatus::Pending->value)->pluck('id')->map(fn (mixed $id) => (string) $id)->all());
    }

    /**
     * The year's close status and the rules the screen applies.
     *
     * @return array<string, mixed>
     */
    public function status(int $year): array
    {
        $this->assertDecidable($year);
        $rules = $this->rules->all();
        $close = LeaveYearClose::where('year', $year)->first();
        $names = User::withTrashed()->whereIn('id', array_filter([$close?->closed_by, $close?->reopened_by]))->pluck('name', 'id');
        $user = fn (?string $id) => $id === null ? null : ['id' => $id, 'name' => (string) ($names[$id] ?? '')];

        return [
            'year' => $year,
            'first_year' => (int) $rules['leave_carry_first_year'],
            'min_years' => (int) $rules['leave_cashout_min_years'],
            'closed' => (bool) $close?->closed,
            'version' => $close?->version,
            'closed_by' => $user($close?->closed_by), 'closed_at' => $close?->closed_at?->toJSON(),
            'reopened_by' => $user($close?->reopened_by), 'reopened_at' => $close?->reopened_at?->toJSON(), 'reopen_reason' => $close?->reopen_reason,
            'pending_cashouts' => LeaveYearDecision::where(['year' => $year, 'cashout_status' => CashoutStatus::Pending->value])->count(),
        ];
    }

    /**
     * The year's monthly employees (as the balances list) with their balance, full years of service on Dec 31 and HR's choice.
     * $pending keeps only the employees whose cash-out waits for the CEO.
     *
     * @return array{data: list<array<string, mixed>>, pagination: array{page: int, per_page: int, total: int, total_pages: int, has_next_page: bool, has_previous_page: bool}}
     */
    public function list(int $year, ?string $type, ?string $q, bool $pending, int $perPage, int $page): array
    {
        $this->assertDecidable($year);
        if ($pending) {
            $ids = LeaveYearDecision::where(['year' => $year, 'cashout_status' => CashoutStatus::Pending->value])->pluck('employee_id')->map(fn (mixed $id) => (string) $id)->all();
            $rows = array_values(array_filter(array_map(fn (string $id) => $this->roster->find($id), $ids)));
            usort($rows, fn (array $a, array $b) => $a['code'] <=> $b['code']);
            $total = count($rows);
            $list = ['data' => array_slice($rows, ($page - 1) * $perPage, $perPage), 'pagination' => [
                'page' => $page, 'per_page' => $perPage, 'total' => $total, 'total_pages' => (int) ceil($total / $perPage),
                'has_next_page' => $page * $perPage < $total, 'has_previous_page' => $page > 1,
            ]];
            $balances = [];
            foreach ($list['data'] as $e) {
                $read = $this->balances->forEmployee((string) $e['id'], $year);
                $balances[] = ['id' => $e['id'], 'code' => $e['code'], 'name_ar' => $e['name_ar'], 'name_en' => $e['name_en'], 'hire_date' => $e['hire_date'], 'type' => $read['type'], ...($read['balance'] ?? [])];
            }
        } else {
            $list = $this->balances->list($year, $type, $q, $perPage, $page, null);
            $balances = $list['data'];
        }
        $decisions = LeaveYearDecision::whereIn('employee_id', array_column($balances, 'id'))->where('year', $year)->get()->keyBy('employee_id');
        $minYears = (int) $this->rules->all()['leave_cashout_min_years'];

        $data = array_map(function (array $b) use ($year, $decisions, $minYears): array {
            $service = LeaveYearEnd::serviceYears($b['hire_date'], $year);
            $d = $decisions->get($b['id']);

            return [
                'id' => $b['id'], 'code' => $b['code'], 'name_ar' => $b['name_ar'], 'name_en' => $b['name_en'], 'type' => $b['type'] ?? null, 'hire_date' => $b['hire_date'],
                'entitlement' => $b['entitlement'] ?? null, 'carried_in' => $b['carried_in'] ?? 0, 'used' => $b['used'] ?? 0, 'remaining' => $b['remaining'] ?? null,
                'service_years' => $service, 'cashout_eligible' => $service !== null && $service >= $minYears,
                'decision' => $d === null ? null : self::decision($d),
                // the balance moved since HR chose (a day edited after): HR chooses again against the new figure
                'stale' => $d !== null && $d->choice !== YearEndChoice::None->value && ($d->balance_days ?? $d->days) !== LeaveYearEnd::days($b['remaining'] ?? null),
            ];
        }, $balances);

        return ['data' => $data, 'pagination' => $list['pagination']];
    }

    /**
     * HR's choices, all or none in one transaction. A carry or a cash-out moves the days HR typed (1 up to the remaining balance) or,
     * with none typed, the whole balance; the rest lapses. A choice on an approved cash-out is refused; a new choice replaces a pending
     * or refused cash-out. A cash-out needs the full years, a remaining balance and a day value for the employee's type, and notifies
     * every holder of leave_year_end.approve.all but HR.
     *
     * @param  list<array{employee_id: string, choice: string, days: ?int, version: ?int}>  $items
     * @return list<array<string, mixed>> the decisions written
     */
    public function decide(int $year, array $items, Authenticatable $by): array
    {
        $this->assertDecidable($year);
        $rules = $this->rules->all();
        $byId = (string) $by->getAuthIdentifier();

        try {
            return DB::transaction(function () use ($year, $items, $rules, $byId): array {
                self::lockYear($year, false);
                $this->assertOpen($year);
                $written = [];
                foreach ($items as $item) {
                    $written[] = $this->decideOne($year, $item['employee_id'], YearEndChoice::from($item['choice']), $item['days'], $item['version'], $rules, $byId);
                }

                return $written;
            });
        } catch (UniqueConstraintViolationException) {
            throw new ConcurrencyConflict;   // a racing first choice for the same employee and year won
        }
    }

    /** @return array<string, mixed> the decision */
    public function approve(string $id, int $version, Authenticatable $by): array
    {
        return DB::transaction(function () use ($id, $version, $by): array {
            $d = $this->pending($id, $version, $by);
            $read = $this->balances->forEmployee((string) $d->employee_id, $d->year);
            if (($d->balance_days ?? $d->days) !== LeaveYearEnd::days($read['balance']['remaining'] ?? null)) {
                // the balance changed since HR chose (leave taken after a December choice): approving would pay days already used, so HR chooses again
                throw new ConcurrencyConflict;
            }
            $start = null;
            if ($d->choice === YearEndChoice::Cashout->value) {
                [$period, $leaver] = self::landing($this->roster->find((string) $d->employee_id, true) ?? throw new ModelNotFoundException, $d->year);
                PayrollGuard::shared($period);
                if (! $leaver || ! PayrollGuard::isFrozen($period)) {
                    PayrollGuard::assertOpen($period);   // refused while the period is closed, except a leaver's: approved unpaid, HR alerted
                    $start = $period->start;
                }
            }
            $d->fill(['cashout_status' => CashoutStatus::Approved->value, 'payroll_period_start' => $start, 'decided_by' => $by->getAuthIdentifier(), 'decided_at' => now(), 'version' => $d->version + 1])->save();
            $this->notifyDecided($d);

            return self::decision($d);
        });
    }

    /** @return array<string, mixed> the decision */
    public function refuse(string $id, int $version, string $reason, Authenticatable $by): array
    {
        return DB::transaction(function () use ($id, $version, $reason, $by): array {
            $d = $this->pending($id, $version, $by);
            $d->fill(['cashout_status' => CashoutStatus::Refused->value, 'decision_reason' => $reason, 'decided_by' => $by->getAuthIdentifier(), 'decided_at' => now(), 'version' => $d->version + 1])->save();
            $this->notifyDecided($d);

            return self::decision($d);
        });
    }

    /**
     * Closes the year's choices (read-only until reopened); refused while a cash-out waits for the CEO.
     *
     * @return array<string, mixed> status()
     */
    public function close(int $year, ?int $version, Authenticatable $by): array
    {
        $this->assertDecidable($year);
        $this->writeClose($year, $version, function (?LeaveYearClose $row) use ($year, $by): array {
            if ($row?->closed) {
                throw new LeaveRefused(LeaveRefusal::YearClosed, ['year' => (string) $year]);
            }
            $pending = LeaveYearDecision::where(['year' => $year, 'cashout_status' => CashoutStatus::Pending->value])->count();
            if ($pending > 0) {
                throw new LeaveRefused(LeaveRefusal::YearHasPendingCashouts, ['count' => (string) $pending]);
            }

            return ['closed' => true, 'closed_by' => $by->getAuthIdentifier(), 'closed_at' => now()];
        });

        return $this->status($year);
    }

    /** @return array<string, mixed> status() */
    public function reopen(int $year, int $version, string $reason, Authenticatable $by): array
    {
        $this->assertDecidable($year);
        $this->writeClose($year, $version, function (?LeaveYearClose $row) use ($reason, $by): array {
            if (! $row?->closed) {
                throw new ConcurrencyConflict;
            }

            return ['closed' => false, 'reopened_by' => $by->getAuthIdentifier(), 'reopened_at' => now(), 'reopen_reason' => $reason];
        });

        return $this->status($year);
    }

    /**
     * Approved cash-outs to add to a payroll period: those whose landing() is this period for the employee as they are now, so a type
     * change or a termination recorded after the approval moves it (both are refused inside a closed period, so a paid one stays put).
     * A cash-out approved with no period (a leaver whose last period was already closed) is paid by no sheet.
     *
     * @param  list<array<string, mixed>>  $employees  EmployeeRoster rows
     * @return array<string, numeric-string> amount by employee id
     */
    public function approvedCashouts(Period $p, array $employees): array
    {
        $byId = array_column($employees, null, 'id');
        $rows = LeaveYearDecision::whereIn('employee_id', array_map('strval', array_keys($byId)))
            ->where(['choice' => YearEndChoice::Cashout->value, 'cashout_status' => CashoutStatus::Approved->value])->whereNotNull('payroll_period_start')
            ->get(['employee_id', 'year', 'amount']);
        $due = [];
        foreach ($rows as $r) {
            $id = (string) $r->employee_id;
            [$land] = self::landing($byId[$id], $r->year);
            if ($land->group === $p->group && $land->start === $p->start) {
                $due[$id] = bcadd($due[$id] ?? '0', Decimal::of((string) $r->amount, 'leave_cashout'), 6);
            }
        }

        return $due;
    }

    /**
     * The payroll period an approved cash-out of $year is paid on (owner, 2026-12-18; calculations §7, "Year end"): the sheet the
     * employee is on in the period starting Jan 26 of $year + 1, whatever their type; a day laborer then, the first day-laborer period
     * starting after Jan 25 (Feb 1–15); someone who leaves before that period, the period of their last day (true).
     *
     * @param  array<string, mixed>  $employee  EmployeeRoster row
     * @return array{Period, bool}
     */
    private static function landing(array $employee, int $year): array
    {
        $jan26 = sprintf('%04d-01-26', $year + 1);
        $last = $employee['termination_date'] ?? null;
        $type = Employment::typeOn($employee, $jan26);
        $period = $type === null ? null : Period::containing($type, $jan26);
        if ($period !== null && $period->start < $jan26) {
            $period = $period->next();   // a day laborer's half holding Jan 26 starts on the 16th: the next one, Feb 1
        }
        if ($period === null || ($last !== null && $last < $period->start)) {
            $on = $last ?? $jan26;

            return [Period::containing(Employment::typeOn($employee, $on) ?? EmployeeType::from(end($employee['types'])['type']), $on), true];
        }
        // a day laborer made a permanent worker on Feb 1 is on the monthly sheet holding it
        $then = Employment::typeOn($employee, $period->start);

        return [$then === null || $then === $period->group ? $period : Period::containing($then, $period->start), false];
    }

    /**
     * @param  array<string, string>  $rules
     * @return array<string, mixed> the decision
     */
    private function decideOne(int $year, string $employeeId, YearEndChoice $choice, ?int $asked, ?int $version, array $rules, string $byId): array
    {
        $read = $this->balances->forEmployee($employeeId, $year);
        if ($read['balance'] === null) {
            throw new NoLeaveBalance;
        }
        $row = LeaveYearDecision::where(['employee_id' => $employeeId, 'year' => $year])->lockForUpdate()->first();
        if ($row?->version !== $version) {
            throw new ConcurrencyConflict;
        }
        if ($row?->cashout_status === CashoutStatus::Approved->value) {
            throw new LeaveRefused(LeaveRefusal::DecisionLocked);
        }
        $balance = LeaveYearEnd::days($read['balance']['remaining']);
        $days = $choice === YearEndChoice::None ? 0 : LeaveYearEnd::moved($asked, $balance);
        if ($days === null) {
            throw new LeaveRefused(LeaveRefusal::DaysOverBalance, ['max' => (string) $balance]);
        }
        $service = LeaveYearEnd::serviceYears($read['hire_date'], $year);
        $values = [
            'choice' => $choice->value, 'days' => $days, 'balance_days' => $choice === YearEndChoice::None ? null : $balance,
            'service_years' => $service, 'employee_type' => $read['type'],
            'cashout_status' => null, 'day_value' => null, 'amount' => null, 'payroll_period_start' => null,
            'requested_by' => $byId, 'decided_by' => null, 'decided_at' => null, 'decision_reason' => null,
        ];
        if ($choice === YearEndChoice::Cashout) {
            if ($service === null || $service < (int) $rules['leave_cashout_min_years']) {
                throw new LeaveRefused(LeaveRefusal::CashoutNotEligible, ['years' => $rules['leave_cashout_min_years']]);
            }
            if ($days === 0) {
                throw new LeaveRefused(LeaveRefusal::CashoutNoDays);
            }
            $dayValue = Decimal::of($rules['leave_cashout_day_value_'.$read['type']] ?? '0', 'leave_cashout_day_value');
            if (bccomp($dayValue, '0', 6) <= 0) {
                throw new LeaveRefused(LeaveRefusal::CashoutNoDayValue);
            }
            $values = [...$values, 'cashout_status' => CashoutStatus::Pending->value, 'day_value' => $dayValue, 'amount' => LeaveYearEnd::cashoutAmount($days, $dayValue)];
        }
        if ($choice === YearEndChoice::Carry && $days > 0) {
            // the leave decision of 2026-12-09: HR proposes a carry and the CEO approves it, as a cash-out
            $values['cashout_status'] = CashoutStatus::Pending->value;
        }

        if ($row === null) {
            $row = LeaveYearDecision::create([...$values, 'employee_id' => $employeeId, 'year' => $year, 'version' => 1]);
        } else {
            $row->fill($values);
            if (! $row->isDirty()) {
                return self::decision($row);
            }
            $row->version = $row->version + 1;
            $row->save();
        }
        if ($values['cashout_status'] === CashoutStatus::Pending->value) {
            foreach (array_diff($this->holders->userIds('leave_year_end.approve.all'), [$byId]) as $userId) {
                $this->notifier->notifyOnce($userId, 'leave_cashout_requested', now('Africa/Cairo')->toDateString(), $this->notice($row), self::noticeRef($row));
            }
        }

        return self::decision($row);
    }

    /** The pending cash-out or carry locked for the CEO's decision; HR never decides their own request (owner, 2026-12-13). */
    private function pending(string $id, int $version, Authenticatable $by): LeaveYearDecision
    {
        $d = LeaveYearDecision::whereKey($id)->lockForUpdate()->first() ?? throw new ModelNotFoundException;
        if ($d->version !== $version || $d->cashout_status !== CashoutStatus::Pending->value) {
            throw new ConcurrencyConflict;
        }
        if ($d->requested_by === (string) $by->getAuthIdentifier()) {
            throw new LeaveRefused(LeaveRefusal::CashoutOwnRequest);
        }

        return $d;
    }

    private function notifyDecided(LeaveYearDecision $d): void
    {
        // an approved cash-out no sheet pays (a leaver whose last period was closed): HR pays it in the settlement (owner, 2026-12-18)
        $unpaid = $d->choice === YearEndChoice::Cashout->value && $d->cashout_status === CashoutStatus::Approved->value && $d->payroll_period_start === null;
        $this->notifier->notifyOnce((string) $d->requested_by, 'leave_cashout_decided', now('Africa/Cairo')->toDateString(), [...$this->notice($d), 'status' => $d->cashout_status, ...($unpaid ? ['unpaid' => true] : [])], self::noticeRef($d));
    }

    /** Per version: the row is reused, so a second request or decision on one day is a notice of its own. */
    private static function noticeRef(LeaveYearDecision $d): string
    {
        return (string) Uuid::uuid5((string) $d->getKey(), (string) $d->version);
    }

    /** @return array{employee_id: string, decision_id: string, year: int, choice: string} ids, the year and the choice only, never an amount (§9) */
    private function notice(LeaveYearDecision $d): array
    {
        return ['employee_id' => (string) $d->employee_id, 'decision_id' => (string) $d->getKey(), 'year' => $d->year, 'choice' => (string) $d->choice];
    }

    /** @param  callable(?LeaveYearClose): array<string, mixed>  $values */
    private function writeClose(int $year, ?int $version, callable $values): void
    {
        try {
            DB::transaction(function () use ($year, $version, $values): void {
                self::lockYear($year, true);
                $row = LeaveYearClose::where('year', $year)->lockForUpdate()->first();
                if ($row?->version !== $version) {
                    throw new ConcurrencyConflict;
                }
                $fill = $values($row);
                $row === null
                    ? LeaveYearClose::create([...$fill, 'year' => $year, 'version' => 1])
                    : $row->fill([...$fill, 'version' => $row->version + 1])->save();
            });
        } catch (UniqueConstraintViolationException) {
            throw new ConcurrencyConflict;
        }
    }

    /** Choices take the year's lock shared, a close or reopen exclusive, so a close waits for every choice in flight. */
    private static function lockYear(int $year, bool $exclusive): void
    {
        DB::select('select '.($exclusive ? 'pg_advisory_xact_lock' : 'pg_advisory_xact_lock_shared').'(hashtextextended(?, 0))', ["leave_year_end:{$year}"]);
    }

    private function assertOpen(int $year): void
    {
        if (LeaveYearClose::where(['year' => $year, 'closed' => true])->exists()) {
            throw new LeaveRefused(LeaveRefusal::YearClosed, ['year' => (string) $year]);
        }
    }

    /** Nothing before the first year that may carry (2027: nothing from 2026 carries, owner 2026-12-13). */
    private function assertDecidable(int $year): void
    {
        $first = (int) $this->rules->all()['leave_carry_first_year'];
        if ($year < $first) {
            throw new LeaveRefused(LeaveRefusal::YearBeforeFirst, ['year' => (string) $first]);
        }
    }

    /** @return array<string, mixed> */
    private static function decision(LeaveYearDecision $d): array
    {
        return [
            'id' => (string) $d->getKey(), 'employee_id' => (string) $d->employee_id, 'year' => $d->year, 'choice' => $d->choice, 'days' => $d->days, 'balance_days' => $d->balance_days,
            'service_years' => $d->service_years, 'cashout_status' => $d->cashout_status, 'day_value' => $d->day_value, 'amount' => $d->amount,
            'payroll_period_start' => $d->payroll_period_start, 'requested_by' => (string) $d->requested_by, 'decided_by' => $d->decided_by,
            'decided_at' => $d->decided_at?->toJSON(), 'decision_reason' => $d->decision_reason, 'version' => $d->version,
        ];
    }
}
