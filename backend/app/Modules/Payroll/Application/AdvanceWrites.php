<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Application;

use App\Modules\Attendance\Application\AttendanceDays;
use App\Modules\Attendance\Domain\Employment;
use App\Modules\Attendance\Domain\Period;
use App\Modules\Attendance\Infrastructure\Eloquent\AttendanceDay;
use App\Modules\Employees\Application\EmployeeRoster;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Payroll\Infrastructure\Eloquent\AdvanceInstallment;
use App\Modules\Payroll\Infrastructure\Eloquent\AdvanceRepayment;
use App\Modules\Payroll\Infrastructure\Eloquent\EmployeeAdvance;
use App\Modules\Payroll\Infrastructure\PayrollGuard;
use App\Support\Database\ConcurrencyConflict;
use App\Support\Database\IdempotencyKey;
use App\Support\Money\Decimal;
use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * HR's writes to the advances ledger (spec 2026-11-28, "Write rules"). Each runs in one transaction under the employee's advisory lock, and
 * a period whose deduction the write changes must not be payroll-frozen (PayrollGuard). Every method returns AdvanceLedger::ledger() as of today.
 */
final class AdvanceWrites
{
    public function __construct(private readonly AdvanceLedger $ledger, private readonly EmployeeRoster $roster, private readonly AdvanceLimit $limit) {}

    /** Call inside the caller's transaction: serialises the employee's plan writes, repayments, override writes and termination check. */
    public static function lock(string $employeeId): void
    {
        DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['advances:'.$employeeId]);
    }

    /**
     * @param  string|null  $key  the request's idempotency key: a retry adds nothing and answers the ledger
     * @return array<string, mixed>
     */
    public function addAdvance(string $employeeId, string $date, string $amount, int $installments, ?string $note, ?string $dueDate = null, bool $deduct = true, ?string $key = null): array
    {
        return $this->write($employeeId, function () use ($employeeId, $date, $amount, $installments, $note, $dueDate, $deduct, $key): void {
            if (IdempotencyKey::replays(EmployeeAdvance::class, $key, ['employee_id' => $employeeId, 'date' => $date, 'amount' => $amount])) {
                return;
            }
            $employee = $this->roster->find($employeeId, true) ?? throw new ModelNotFoundException;
            if (Employment::typeOn($employee, $date) === null) {
                throw new AdvanceRefused('employee_not_employed');
            }
            self::assertPast($date);
            ! $deduct && $dueDate === null && throw ValidationException::withMessages(['due_date' => __('errors.due_date_required_for_cash')]);
            $row = EmployeeAdvance::create(['employee_id' => $employeeId, 'source' => 'manual', 'date' => $date, 'amount' => $amount, 'installments' => $installments, 'note' => $note, 'version' => 1, 'idempotency_key' => $key]);
            $dueDate !== null && $this->storeInstallments($employee, $row, $dueDate, Decimal::of($amount, 'amount'), $deduct);
            $this->assertWithinLimit($row);
        });
    }

    /**
     * Sets how many installments an advance is paid in: of a manual advance or an existing plan row ($advanceId), or of a day's advance ($day).
     * $version is the row's as read, null while a day advance has no row. One installment on a day advance deletes its plan row.
     *
     * @return array<string, mixed>
     *
     * @throws ConcurrencyConflict
     * @throws ModelNotFoundException
     */
    public function setPlan(string $employeeId, ?string $advanceId, ?string $day, int $installments, ?int $version, ?string $dueDate = null, ?bool $deduct = null): array
    {
        return $this->write($employeeId, function () use ($employeeId, $advanceId, $day, $installments, $version, $dueDate, $deduct): void {
            $row = $this->advance($employeeId, $advanceId, $day);
            if ($row?->version !== $version) {
                throw new ConcurrencyConflict;
            }
            $was = $row === null ? AdvanceLimit::SAME_PERIOD : $this->limit->kindOf($row);
            $stored = $row === null ? 0 : AdvanceInstallment::where('advance_id', $row->id)->count();
            $first = $row === null ? null : AdvanceInstallment::where('advance_id', $row->id)->min('due_date');
            $due = $dueDate ?? $first;
            $deduct === false && $due === null && throw ValidationException::withMessages(['due_date' => __('errors.due_date_required_for_cash')]);
            if ($row === null && $installments === 1 && $due === null) {
                return;
            }
            $row ??= $this->createPlan($employeeId, (string) $day, $installments);
            if ($due !== null && (string) $due < $row->date) {
                throw new AdvanceRefused('due_date_before_advance');
            }
            if ($row->source === 'day' && $installments === 1 && $due === null) {
                $row->delete();

                return;
            }
            if ($row->installments !== $installments || $dueDate !== null) {
                $row->installments = $installments;
                $row->version = $row->version + 1;
                $row->save();
            }
            if ($due === null) {
                $this->assertPlanWithinLimit($row, $was);

                return;
            }
            $employee = $this->roster->find($employeeId, true) ?? throw new ModelNotFoundException;
            // Rows are regenerated only when their count or first date changes: an edited schedule survives a change of the flag alone.
            if ($stored === $installments && (string) $first === (string) $due) {
                $deduct !== null && $this->setFlags($employee, $row, $deduct);
            } else {
                $amount = $row->amount ?? AttendanceDay::where(['employee_id' => $employeeId, 'date' => $row->date])->value('advance_amount');
                $this->storeInstallments($employee, $row, (string) $due, Decimal::of((string) $amount, 'amount'), $deduct);
            }
            $this->assertPlanWithinLimit($row, $was);
        });
    }

    /**
     * Replaces the advance's stored installments with HR's own dates and amounts. They must sum to the advance's amount, none before its date,
     * no two on one date. Any row removed, changed or added (by date, amount and salary flag) inside a closed or approved period of the employee is refused (423),
     * also when the advance had no rows yet. Needs the advance's current $version (409 when stale) and bumps it.
     * $dayAmount (a day advance only, #187) sets the day's advance amount in the same write: the rows then sum to it, the day's attendance
     * period must be open (423), and the day's own rules still apply (AdvanceDayPlans: not below what was repaid).
     *
     * @param  list<array{due_date: string, amount: string, deduct_from_salary?: bool}>  $rows
     * @return array<string, mixed>
     *
     * @throws ValidationException
     * @throws ConcurrencyConflict
     * @throws ModelNotFoundException
     */
    public function setInstallments(string $employeeId, string $advanceId, array $rows, int $version, ?string $dayAmount = null): array
    {
        // The attendance locks come before the ledger's, in the order a day edit takes them, so the two never wait for each other.
        return DB::transaction(function () use ($employeeId, $advanceId, $rows, $version, $dayAmount): array {
            $day = $dayAmount === null ? null : $this->dayOf($employeeId, $advanceId, $version);

            return $this->replaceInstallments($employeeId, $advanceId, $rows, $version, $dayAmount, $day);
        });
    }

    /** The day of a day advance, locked while its attendance period is open; null when it is not one or $version is stale (the caller refuses both). */
    private function dayOf(string $employeeId, string $advanceId, int $version): ?AttendanceDay
    {
        $advance = EmployeeAdvance::where('employee_id', $employeeId)->findOrFail($advanceId);
        if ($advance->source !== 'day' || $advance->version !== $version) {
            return null;
        }

        return AttendanceDays::lockAdvanceDay($this->roster->find($employeeId, true) ?? throw new ModelNotFoundException, (string) $advance->date)
            ?? throw new AdvanceRefused('employee_not_employed');
    }

    /**
     * @param  list<array{due_date: string, amount: string, deduct_from_salary?: bool}>  $rows
     * @return array<string, mixed>
     */
    private function replaceInstallments(string $employeeId, string $advanceId, array $rows, int $version, ?string $dayAmount, ?AttendanceDay $day): array
    {
        return $this->write($employeeId, function () use ($employeeId, $advanceId, $rows, $version, $dayAmount, $day): void {
            $advance = EmployeeAdvance::where('employee_id', $employeeId)->lockForUpdate()->findOrFail($advanceId);
            $advance->version !== $version && throw new ConcurrencyConflict;
            $was = $this->limit->kindOf($advance);
            if ($dayAmount !== null && $advance->source !== 'day') {
                throw ValidationException::withMessages(['day_amount' => __('errors.day_amount_day_advance_only')]);
            }
            $total = Decimal::of($dayAmount ?? (string) ($advance->amount ?? AttendanceDay::where(['employee_id' => $employeeId, 'date' => $advance->date])->value('advance_amount')), 'amount');
            $new = [];
            $sum = '0';
            $seen = [];
            foreach ($rows as $i => $r) {
                $date = $r['due_date'];
                $date < (string) $advance->date && throw ValidationException::withMessages(["installments.{$i}.due_date" => __('errors.due_date_before_advance')]);
                isset($seen[$date]) && throw ValidationException::withMessages(["installments.{$i}.due_date" => __('errors.installment_date_taken')]);
                $seen[$date] = true;
                $amount = bcadd(Decimal::of($r['amount'], 'amount'), '0', 6);
                $new[] = ['date' => $date, 'amount' => $amount, 'salary' => $r['deduct_from_salary'] ?? true];
                $sum = bcadd($sum, $amount, 6);
            }
            bccomp($sum, $total, 6) !== 0 && throw ValidationException::withMessages(['installments' => __('errors.installments_sum')]);

            $old = AdvanceInstallment::where('advance_id', $advance->id)->get();
            $employee = $this->roster->find($employeeId, true) ?? throw new ModelNotFoundException;
            $this->assertRowsOpen($employee, $old, $new);
            $advance->installments = count($new);
            $advance->version = $advance->version + 1;
            $advance->save();
            foreach ($old as $o) {
                $o->delete();
            }
            foreach ($new as $n) {
                AdvanceInstallment::create(['advance_id' => $advance->id, 'due_date' => $n['date'], 'amount' => $n['amount'], 'deduct_from_salary' => $n['salary']]);
            }
            // After the rows: AdvanceDayPlans then finds them summing to the new amount.
            $day !== null && AttendanceDays::setAdvanceAmount($day, $total);
            $this->assertPlanWithinLimit($advance, $was);
        });
    }

    /**
     * Cash HR received against an advance (a day's advance gets its plan row first). Not before the advance, not in the future, not above
     * what the advance still owes on that date.
     *
     * @param  string|null  $key  the request's idempotency key: a retry adds nothing and answers the ledger
     * @return array<string, mixed>
     */
    public function addRepayment(string $employeeId, ?string $advanceId, ?string $day, string $date, string $amount, ?string $note, ?string $key = null): array
    {
        return $this->write($employeeId, function () use ($employeeId, $advanceId, $day, $date, $amount, $note, $key): void {
            if (IdempotencyKey::replays(AdvanceRepayment::class, $key, ['employee_id' => $employeeId, 'date' => $date, 'amount' => $amount])) {
                return;
            }
            $row = $this->advance($employeeId, $advanceId, $day) ?? $this->createPlan($employeeId, (string) $day, 1);
            if ($date < $row->date) {
                throw new AdvanceRefused('date_out_of_range');
            }
            self::assertPast($date);
            $owed = '0';
            foreach ($this->ledger->ledger($employeeId, $date)['advances'] as $a) {
                $owed = $a['id'] === (string) $row->id ? $a['balance'] : $owed;
            }
            if (bccomp(Decimal::of($amount, 'amount'), $owed, 6) > 0) {
                throw new AdvanceRefused('repayment_exceeds_balance');
            }
            AdvanceRepayment::create(['employee_id' => $employeeId, 'advance_id' => $row->id, 'date' => $date, 'amount' => $amount, 'note' => $note, 'version' => 1, 'idempotency_key' => $key]);
            if (isset($this->ledger->overpaid($employeeId)[(string) $row->id])) {
                throw new AdvanceRefused('repayment_exceeds_balance');
            }
        });
    }

    /**
     * Deletes a manual advance (a day's amount is cleared on the day, not here) with HR's reason.
     *
     * @return array<string, mixed>
     *
     * @throws AdvanceRefused advance_has_repayments
     */
    public function deleteAdvance(string $employeeId, string $advanceId, string $reason, int $version): array
    {
        return $this->write($employeeId, function () use ($employeeId, $advanceId, $reason, $version): void {
            $row = EmployeeAdvance::where(['id' => $advanceId, 'employee_id' => $employeeId, 'source' => 'manual'])->lockForUpdate()->firstOrFail();
            if ($row->version !== $version) {
                throw new ConcurrencyConflict;
            }
            if (AdvanceRepayment::where('advance_id', $row->id)->exists()) {
                throw new AdvanceRefused('advance_has_repayments');
            }
            self::remove($row, $reason);
        });
    }

    /** @return array<string, mixed> */
    public function deleteRepayment(string $employeeId, string $repaymentId, string $reason, int $version): array
    {
        return $this->write($employeeId, function () use ($employeeId, $repaymentId, $reason, $version): void {
            $row = AdvanceRepayment::where(['id' => $repaymentId, 'employee_id' => $employeeId])->lockForUpdate()->firstOrFail();
            if ($row->version !== $version) {
                throw new ConcurrencyConflict;
            }
            self::remove($row, $reason);
        });
    }

    /**
     * The common frame: lock, apply $change, then require every Advances override to stay within the balance, no advance to be paid more than its amount and every period whose deduction it altered to be open. A refusal rolls everything back.
     *
     * @return array<string, mixed>
     */
    private function write(string $employeeId, Closure $change): array
    {
        return DB::transaction(function () use ($employeeId, $change): array {
            self::lock($employeeId);
            $before = $this->ledger->deductionsByPeriod($employeeId);
            $overpaid = $this->ledger->overpaid($employeeId);
            $change();
            $after = $this->ledger->deductionsByPeriod($employeeId);
            $this->ledger->assertOverridesWithinBalance($employeeId);
            $this->ledger->assertNotMoreOverpaid($employeeId, $overpaid);
            AdvanceLedger::assertChangedPeriodsOpen($before, $after, PayrollGuard::assertOpen(...));

            return $this->ledger->ledger($employeeId, now('Africa/Cairo')->toDateString());
        });
    }

    private function assertPlanWithinLimit(EmployeeAdvance $advance, string $was): void
    {
        if ($this->limit->tightens($was, $this->limit->kindOf($advance))) {
            $this->assertWithinLimit($advance);
        }
    }

    /** @throws AdvanceRefused advance_over_limit */
    private function assertWithinLimit(EmployeeAdvance $advance): void
    {
        $over = $this->limit->exceeded((string) $advance->employee_id, (string) $advance->date, $this->limit->kindOf($advance));
        if ($over !== null) {
            throw new AdvanceRefused('advance_over_limit', params: AdvanceLimit::params($over));
        }
    }

    /** The advance named by id, or the day's plan row (null while the day has none); a day that holds no advance is a 404. */
    private function advance(string $employeeId, ?string $advanceId, ?string $day): ?EmployeeAdvance
    {
        if ($advanceId !== null) {
            return EmployeeAdvance::where('employee_id', $employeeId)->lockForUpdate()->findOrFail($advanceId);
        }
        if (! AttendanceDay::where(['employee_id' => $employeeId, 'date' => $day])->where('advance_amount', '>', 0)->exists()) {
            throw new ModelNotFoundException;
        }

        return EmployeeAdvance::where(['employee_id' => $employeeId, 'source' => 'day', 'date' => $day])->lockForUpdate()->first();
    }

    /**
     * Replaces the advance's installments with equal ones, cents truncated and the last taking the remainder so they sum to the amount: the
     * first dated $dueDate, each next at the start of the following period of the employee's type on that day.
     * A row takes $deduct (the salary flag; true when null) unless its period is closed or approved, where it keeps the flag of the old row at its place.
     *
     * @param  array<string, mixed>  $employee
     * @param  numeric-string  $amount
     */
    private function storeInstallments(array $employee, EmployeeAdvance $advance, string $dueDate, string $amount, ?bool $deduct): void
    {
        if ($dueDate < (string) $advance->date) {
            throw new AdvanceRefused('due_date_before_advance');
        }
        $olds = AdvanceInstallment::where('advance_id', $advance->id)->orderBy('due_date')->get();
        $flags = $olds->map(fn ($o) => (bool) $o->deduct_from_salary)->all();
        $n = $advance->installments;
        $each = bcdiv($amount, (string) $n, 2);
        $left = bcadd($amount, '0', 6);
        $date = $dueDate;
        $type = EmployeeType::from(end($employee['types'])['type']);
        $new = [];
        for ($k = 1; $k <= $n; $k++) {
            $type = Employment::typeOn($employee, $date) ?? $type;
            $part = $k === $n ? $left : bcadd($each, '0', 6);
            $flag = $deduct === null || PayrollGuard::isFrozen(Period::containing($type, $date)) ? ($flags[$k - 1] ?? true) : $deduct;
            $new[] = ['date' => $date, 'amount' => $part, 'salary' => $flag];
            $left = bcsub($left, $part, 6);
            $date = Period::containing($type, $date)->next()->start;
        }
        $this->assertRowsOpen($employee, $olds, $new);
        foreach ($olds as $old) {
            $old->delete();
        }
        foreach ($new as $r) {
            AdvanceInstallment::create(['advance_id' => $advance->id, 'due_date' => $r['date'], 'amount' => $r['amount'], 'deduct_from_salary' => $r['salary']]);
        }
    }

    /**
     * Refuses (423) a change of rows, by date, amount and salary flag, whose date falls in a closed or approved period: every old row not kept
     * and every new row not already stored counts, so cash rows and rows a payroll override hides are guarded too.
     *
     * @param  array<string, mixed>  $employee
     * @param  iterable<AdvanceInstallment>  $old
     * @param  list<array{date: string, amount: string, salary: bool}>  $new
     */
    private function assertRowsOpen(array $employee, iterable $old, array $new): void
    {
        $was = [];
        $now = [];
        foreach ($old as $o) {
            $was[$o->due_date.'|'.bcadd((string) $o->amount, '0', 6).'|'.(int) $o->deduct_from_salary] = (string) $o->due_date;
        }
        foreach ($new as $n) {
            $now[$n['date'].'|'.$n['amount'].'|'.(int) $n['salary']] = $n['date'];
        }
        $type = EmployeeType::from(end($employee['types'])['type']);
        foreach (array_unique([...array_values(array_diff_key($was, $now)), ...array_values(array_diff_key($now, $was))]) as $date) {
            PayrollGuard::assertOpen(Period::containing(Employment::typeOn($employee, $date) ?? $type, $date));
        }
    }

    /**
     * The shortcut: sets the salary flag of every stored installment of $advance dated in a period still open.
     *
     * @param  array<string, mixed>  $employee
     */
    private function setFlags(array $employee, EmployeeAdvance $advance, bool $deduct): void
    {
        $type = EmployeeType::from(end($employee['types'])['type']);
        foreach (AdvanceInstallment::where('advance_id', $advance->id)->get() as $r) {
            $date = (string) $r->due_date;
            if ((bool) $r->deduct_from_salary !== $deduct && ! PayrollGuard::isFrozen(Period::containing(Employment::typeOn($employee, $date) ?? $type, $date))) {
                $r->update(['deduct_from_salary' => $deduct]);
            }
        }
    }

    private function createPlan(string $employeeId, string $day, int $installments): EmployeeAdvance
    {
        return EmployeeAdvance::create(['employee_id' => $employeeId, 'source' => 'day', 'date' => $day, 'installments' => $installments, 'version' => 1]);
    }

    /** The reason goes in the update that precedes the soft delete, so the audit log keeps it (as PayrollSheet::revertOverride). */
    public static function remove(EmployeeAdvance|AdvanceRepayment $row, string $reason): void
    {
        $row->delete_reason = $reason;
        $row->version = $row->version + 1;
        $row->save();
        $row->delete();
    }

    private static function assertPast(string $date): void
    {
        if ($date > now('Africa/Cairo')->toDateString()) {
            throw new AdvanceRefused('date_out_of_range');
        }
    }
}
