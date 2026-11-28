<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Application;

use App\Modules\Attendance\Domain\Employment;
use App\Modules\Attendance\Domain\Period;
use App\Modules\Attendance\Infrastructure\Eloquent\AttendanceDay;
use App\Modules\Employees\Application\EmployeeRoster;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Payroll\Domain\AdvanceSchedule;
use App\Modules\Payroll\Infrastructure\Eloquent\AdvanceRepayment;
use App\Modules\Payroll\Infrastructure\Eloquent\EmployeeAdvance;

/**
 * The only code that knows what a period deducts for advances (spec 2026-11-28, "The reader"). Reads only; HR's writes are AdvanceWrites.
 * Per employee it walks the periods of their type from their first advance, all advances together, oldest first.
 */
final class AdvanceLedger
{
    /** Stops a walk that cannot end (a day laborer has 24 periods a year, so this is 25 years). */
    private const MAX_PERIODS = 600;

    public function __construct(private readonly EmployeeRoster $roster) {}

    /**
     * What the advances deduct in $p, before HR's override of $p itself (the sheet applies that), per employee id: '0' when none.
     * One query per table for all the employees.
     *
     * @param  list<array<string, mixed>>  $employees  EmployeeRoster rows
     * @return array<string, numeric-string>
     */
    public function dueForPeriod(Period $p, array $employees): array
    {
        $data = $this->load(array_map(fn (array $e) => (string) $e['id'], $employees), $p->end);
        $due = [];
        foreach ($employees as $e) {
            $id = (string) $e['id'];
            $sum = '0';
            foreach ($this->walk($e, $data[$id] ?? [], $p) as $cell) {
                if ($cell['period']->group === $p->group && $cell['period']->start === $p->start) {
                    $sum = bcadd($sum, $cell['scheduled'], 6);
                }
            }
            $due[$id] = bccomp($sum, '0', 6) === 0 ? '0' : $sum;
        }

        return $due;
    }

    /**
     * The employees' advances, oldest first: manual rows, the day advances that have a plan row (their amount is the day's own) and the
     * rest of the days' advances as one payment each (key 'day:<date>').
     *
     * Each carries its repayments, dated, in date order.
     *
     * @param  list<string>  $ids
     * @return array<string, list<array{key: string, id: string|null, source: string, date: string, amount: numeric-string, n: int, created_at: string, repayments: list<array{date: string, amount: numeric-string}>}>>
     */
    private function load(array $ids, ?string $until): array
    {
        $rows = EmployeeAdvance::whereIn('employee_id', $ids)->when($until !== null, fn ($q) => $q->where('date', '<=', $until))->get();
        $days = AttendanceDay::whereIn('employee_id', $ids)->where('advance_amount', '>', 0)
            ->when($until !== null, fn ($q) => $q->where('date', '<=', $until))->get(['employee_id', 'date', 'advance_amount', 'created_at']);
        $dayAmount = [];
        foreach ($days as $d) {
            $dayAmount[(string) $d->employee_id][(string) $d->date] = $d;
        }

        $repaid = [];
        foreach (AdvanceRepayment::whereIn('employee_id', $ids)->orderBy('date')->get(['advance_id', 'date', 'amount']) as $r) {
            $repaid[(string) $r->advance_id][] = ['date' => (string) $r->date, 'amount' => (string) $r->amount];
        }

        $out = [];
        $planned = [];
        foreach ($rows as $r) {
            $emp = (string) $r->employee_id;
            if ($r->source === 'day') {
                $day = $dayAmount[$emp][(string) $r->date] ?? null;   // a plan whose day holds no advance is ignored
                if ($day === null) {
                    continue;
                }
                $planned[$emp][(string) $r->date] = true;
            }
            $out[$emp][] = [
                'key' => (string) $r->id, 'id' => (string) $r->id, 'source' => (string) $r->source, 'date' => (string) $r->date,
                'amount' => $r->source === 'day' ? (string) $day->advance_amount : (string) $r->amount, 'n' => (int) $r->installments,
                'created_at' => (string) $r->created_at, 'repayments' => $repaid[(string) $r->id] ?? [],
            ];
        }
        foreach ($dayAmount as $emp => $byDate) {
            foreach ($byDate as $date => $d) {
                if (! isset($planned[$emp][$date])) {
                    $out[$emp][] = ['key' => "day:{$date}", 'id' => null, 'source' => 'day', 'date' => $date, 'amount' => (string) $d->advance_amount, 'n' => 1, 'created_at' => (string) $d->created_at, 'repayments' => []];
                }
            }
        }
        foreach ($out as &$list) {
            usort($list, fn (array $a, array $b) => [$a['date'], $a['created_at'], $a['key']] <=> [$b['date'], $b['created_at'], $b['key']]);
        }

        return $out;
    }

    /**
     * The employee's periods in order from the one holding their first advance, each advance's scheduled installment in each (steps 1 to 3).
     * Stops after $stop (the sheet's period) or, with none, once every advance is paid off.
     *
     * @param  array<string, mixed>  $employee
     * @param  list<array{key: string, id: string|null, source: string, date: string, amount: numeric-string, n: int, created_at: string, repayments: list<array{date: string, amount: numeric-string}>}>  $advances
     * @return list<array{key: string, k: int, period: Period, scheduled: numeric-string}>
     */
    private function walk(array $employee, array $advances, ?Period $stop): array
    {
        if ($advances === []) {
            return [];
        }
        $date = $advances[0]['date'];
        $type = Employment::typeOn($employee, $date) ?? EmployeeType::from(end($employee['types'])['type']);
        $period = Period::containing($type, $date);
        $state = [];
        $cells = [];
        for ($i = 0; $i < self::MAX_PERIODS; $i++) {
            if ($stop !== null && $period->start > $stop->start) {
                break;
            }
            $open = false;
            foreach ($advances as $a) {
                if ($a['date'] > $period->end) {
                    $open = true;

                    continue;
                }
                $s = $state[$a['key']] ??= ['k' => 0, 'deducted' => '0'];
                $s['k']++;
                // A repayment dated on or before this period's last day lowers this period's installment too (step 3).
                $repaid = array_reduce($a['repayments'], fn (string $sum, array $r) => $r['date'] <= $period->end ? bcadd($sum, $r['amount'], 6) : $sum, '0');
                $scheduled = AdvanceSchedule::installment(bcsub(bcsub($a['amount'], $s['deducted'], 6), $repaid, 6), $a['n'] - $s['k'] + 1);
                $s['deducted'] = bcadd($s['deducted'], $scheduled, 6);
                $state[$a['key']] = $s;
                $open = $open || bccomp(bcsub($a['amount'], $s['deducted'], 6), $repaid, 6) > 0;
                $cells[] = ['key' => $a['key'], 'k' => $s['k'], 'period' => $period, 'scheduled' => $scheduled];
            }
            if (! $open) {
                break;
            }
            $next = $period->next()->start;   // the day after this period, whatever its group
            $type = Employment::typeOn($employee, $next) ?? $type;   // a gap or a leaver keeps the last type held
            $period = Period::containing($type, $next);
        }

        return $cells;
    }
}
