<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Application;

use App\Modules\Attendance\Domain\Period;
use App\Modules\Payroll\Domain\PayrollRefusal;
use App\Modules\Payroll\Domain\PayrollRefused;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollPayment;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollPeriod;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollSnapshot;
use App\Modules\Payroll\Infrastructure\PayrollGuard;
use App\Support\Database\ConcurrencyConflict;

/** The only way Pdf reads Payroll: the approved snapshot's lines and the active payments, as plain arrays (payslip design, 2026-11-29). */
final class PayslipSource
{
    /**
     * Inside the caller's transaction: the shared payroll lock and the period row locked; the lines of the current approved snapshot.
     *
     * `closed_by` (HR) and `decided_by` (the CEO) are the payslip's two signature stamps (owner, 2026-12-18).
     *
     * @return array{period_id: string, number: int, lines: list<array<string, mixed>>, closed_by: ?string, decided_by: ?string}
     *
     * @throws ConcurrencyConflict a stale version
     * @throws PayrollRefused wrong state: no row, not approved, or no current approved snapshot
     */
    public function approved(Period $p, int $version): array
    {
        PayrollGuard::shared($p);
        $row = PayrollPeriod::where(['employee_type' => $p->group->value, 'period_start' => $p->start])->lockForUpdate()->first()
            ?? throw PayrollRefused::because(PayrollRefusal::WrongState);
        if ($row->version !== $version) {
            throw new ConcurrencyConflict;
        }
        PayrollGuard::assertApproved($p);
        $snapshot = PayrollSnapshot::where('payroll_period_id', $row->getKey())->whereNull('stale_at')->where('outcome', 'approved')->first()
            ?? throw PayrollRefused::because(PayrollRefusal::WrongState);

        return [
            'period_id' => (string) $row->getKey(), 'number' => $snapshot->number,
            'lines' => PayrollSheet::rekeyed($snapshot->data)['lines'],
            'closed_by' => $snapshot->closed_by === null ? null : (string) $snapshot->closed_by,
            'decided_by' => $snapshot->decided_by === null ? null : (string) $snapshot->decided_by,
        ];
    }

    /**
     * The period's id and current approved snapshot number, without locks, or null when it is not approved (the read side of the payslip list).
     *
     * @return array{id: string, number: int}|null
     */
    public function current(Period $p): ?array
    {
        $id = PayrollPeriod::where(['employee_type' => $p->group->value, 'period_start' => $p->start])->value('id');
        $number = $id === null ? null : $this->currentNumber((string) $id);

        return $number === null ? null : ['id' => (string) $id, 'number' => $number];
    }

    /** The approved snapshot's number, or null when the period is not approved. */
    public function currentNumber(string $periodId): ?int
    {
        $number = PayrollSnapshot::where('payroll_period_id', $periodId)->whereNull('stale_at')->where('outcome', 'approved')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('payroll_periods')->whereColumn('payroll_periods.id', 'payroll_snapshots.payroll_period_id')->where('payroll_periods.state', 'approved'))
            ->value('number');

        return $number === null ? null : (int) $number;
    }

    /**
     * The approved snapshot's lines, or null when the period is not approved (no locks: the bundle's readiness check).
     *
     * @return list<array<string, mixed>>|null
     */
    public function currentLines(string $periodId): ?array
    {
        $number = $this->currentNumber($periodId);
        $snapshot = $number === null ? null : PayrollSnapshot::where('payroll_period_id', $periodId)->where('number', $number)->first();

        return $snapshot === null ? null : PayrollSheet::rekeyed($snapshot->data)['lines'];
    }

    /**
     * The period's payments that were not cancelled, by employee, oldest first. The free note stays in Payroll.
     *
     * @param  list<string>  $employeeIds
     * @return array<string, list<array{method: string, paid_on: string}>>
     */
    public function payments(string $periodId, array $employeeIds): array
    {
        $out = [];
        foreach (PayrollPayment::where('payroll_period_id', $periodId)->whereIn('employee_id', $employeeIds)->whereNull('cancelled_at')
            ->orderBy('paid_on')->orderBy('created_at')->get(['employee_id', 'method', 'paid_on']) as $payment) {
            $out[(string) $payment->employee_id][] = ['method' => (string) $payment->method, 'paid_on' => $payment->paid_on->toDateString()];
        }

        return $out;
    }
}
