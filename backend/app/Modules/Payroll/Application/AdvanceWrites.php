<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Application;

use App\Modules\Attendance\Domain\AttendanceRefused;
use App\Modules\Attendance\Domain\Employment;
use App\Modules\Attendance\Domain\Period;
use App\Modules\Attendance\Infrastructure\Eloquent\AttendanceDay;
use App\Modules\Attendance\Infrastructure\PeriodGuard;
use App\Modules\Employees\Application\EmployeeRoster;
use App\Modules\Payroll\Infrastructure\Eloquent\AdvanceRepayment;
use App\Modules\Payroll\Infrastructure\Eloquent\EmployeeAdvance;
use App\Support\Database\ConcurrencyConflict;
use App\Support\Money\Decimal;
use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * HR's writes to the advances ledger (spec 2026-11-28, "Write rules"). Each runs in one transaction under the employee's advisory lock, and
 * a period whose deduction the write changes must be open (the freeze rule). Every method returns AdvanceLedger::ledger() as of today.
 */
final class AdvanceWrites
{
    public function __construct(private readonly AdvanceLedger $ledger, private readonly EmployeeRoster $roster) {}

    /** Call inside the caller's transaction: serialises the employee's plan writes, repayments, override writes and termination check. */
    public static function lock(string $employeeId): void
    {
        DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['advances:'.$employeeId]);
    }

    /** @return array<string, mixed> */
    public function addAdvance(string $employeeId, string $date, string $amount, int $installments, ?string $note): array
    {
        return $this->write($employeeId, function () use ($employeeId, $date, $amount, $installments, $note): void {
            $employee = $this->roster->find($employeeId, true) ?? throw new ModelNotFoundException;
            if (Employment::typeOn($employee, $date) === null) {
                throw new AdvanceRefused('employee_not_employed');
            }
            self::assertPast($date);
            EmployeeAdvance::create(['employee_id' => $employeeId, 'source' => 'manual', 'date' => $date, 'amount' => $amount, 'installments' => $installments, 'note' => $note, 'version' => 1]);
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
    public function setPlan(string $employeeId, ?string $advanceId, ?string $day, int $installments, ?int $version): array
    {
        return $this->write($employeeId, function () use ($employeeId, $advanceId, $day, $installments, $version): void {
            $row = $this->advance($employeeId, $advanceId, $day);
            if ($row?->version !== $version) {
                throw new ConcurrencyConflict;
            }
            if ($row === null) {
                $installments > 1 && $this->createPlan($employeeId, (string) $day, $installments);
            } elseif ($row->source === 'day' && $installments === 1) {
                $row->delete();
            } elseif ($row->installments !== $installments) {
                $row->installments = $installments;
                $row->version = $row->version + 1;
                $row->save();
            }
        });
    }

    /**
     * Cash HR received against an advance (a day's advance gets its plan row first). Not before the advance, not in the future, not above
     * what the advance still owes on that date.
     *
     * @return array<string, mixed>
     */
    public function addRepayment(string $employeeId, ?string $advanceId, ?string $day, string $date, string $amount, ?string $note): array
    {
        return $this->write($employeeId, function () use ($employeeId, $advanceId, $day, $date, $amount, $note): void {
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
            AdvanceRepayment::create(['employee_id' => $employeeId, 'advance_id' => $row->id, 'date' => $date, 'amount' => $amount, 'note' => $note, 'version' => 1]);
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
     * The common frame: lock, apply $change, then require every Advances override to stay within the balance and every period whose deduction it altered to be open. A refusal rolls everything back.
     *
     * @return array<string, mixed>
     */
    private function write(string $employeeId, Closure $change): array
    {
        return DB::transaction(function () use ($employeeId, $change): array {
            self::lock($employeeId);
            $before = $this->ledger->deductionsByPeriod($employeeId);
            $change();
            $after = $this->ledger->deductionsByPeriod($employeeId);
            $this->ledger->assertOverridesWithinBalance($employeeId);
            foreach ($before + $after as $key => $unused) {
                if (bccomp($before[$key]['amount'] ?? '0', $after[$key]['amount'] ?? '0', 6) !== 0) {
                    $this->assertOpen(($after[$key] ?? $before[$key])['period']);
                }
            }

            return $this->ledger->ledger($employeeId, now('Africa/Cairo')->toDateString());
        });
    }

    /** The attendance refusal, with the locked period (its group and start) in the details so the page can name it. */
    private function assertOpen(Period $p): void
    {
        try {
            PeriodGuard::assertOpen($p);
        } catch (AttendanceRefused $r) {
            throw AttendanceRefused::because($r->reason, $r->params, [['field' => 'period', 'code' => $r->reason->value, 'message' => "{$p->group->value} {$p->start}"]]);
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
