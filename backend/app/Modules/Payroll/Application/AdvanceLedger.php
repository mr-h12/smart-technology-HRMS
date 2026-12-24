<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Application;

use App\Modules\Attendance\Domain\Employment;
use App\Modules\Attendance\Domain\Period;
use App\Modules\Attendance\Infrastructure\Eloquent\AttendanceDay;
use App\Modules\Employees\Application\EmployeeRoster;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Payroll\Domain\AdvanceSchedule;
use App\Modules\Payroll\Infrastructure\Eloquent\AdvanceInstallment;
use App\Modules\Payroll\Infrastructure\Eloquent\AdvanceRepayment;
use App\Modules\Payroll\Infrastructure\Eloquent\EmployeeAdvance;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollOverride;
use App\Support\Money\Decimal;
use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;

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
        $ids = array_map(fn (array $e) => (string) $e['id'], $employees);
        $data = $this->load($ids, $p->end);
        $overrides = $this->overrides($ids);
        $due = [];
        foreach ($employees as $e) {
            $id = (string) $e['id'];
            $sum = '0';
            foreach ($this->walk($e, $data[$id] ?? [], $overrides[$id] ?? [], $p) as $cell) {
                if ($cell['period']->group === $p->group && $cell['period']->start === $p->start) {
                    $sum = bcadd($sum, $cell['scheduled'], 6);
                }
            }
            $due[$id] = bccomp($sum, '0', 6) === 0 ? '0' : $sum;
        }

        return $due;
    }

    /**
     * The employee's advances as of $asOf for the screen: each with its schedule (the amount scheduled, the amount deducted, whether HR's
     * override set it), what was repaid and what is still owed, newest first; the repayments; the employee's balance.
     *
     * @return array{advances: list<array<string, mixed>>, repayments: list<array<string, mixed>>, balance: numeric-string, as_of: string}
     *
     * @throws ModelNotFoundException
     */
    public function ledger(string $employeeId, string $asOf): array
    {
        $employee = $this->roster->find($employeeId, true) ?? throw new ModelNotFoundException;
        $advances = $this->load([$employeeId], $asOf)[$employeeId] ?? [];
        $cells = $this->walk($employee, $advances, $this->overrides([$employeeId])[$employeeId] ?? [], null);
        $rows = [];
        $repayments = [];
        $total = '0';
        foreach ($advances as $a) {
            $mine = array_values(array_filter($cells, fn (array $c) => $c['key'] === $a['key']));
            $owed = self::owed($a, $mine, $asOf);
            $total = bcadd($total, $owed, 6);
            $rows[] = [
                'id' => $a['id'], 'source' => $a['source'], 'date' => $a['date'], 'amount' => bcadd($a['amount'], '0', 6), 'installments' => $a['n'],
                'version' => $a['version'], 'due_date' => $a['rows'][0]['date'] ?? null, 'installments_schedule' => array_map(fn (array $r) => ['date' => $r['date'], 'amount' => $r['amount'], 'deduct_from_salary' => $r['salary']], $a['rows']), 'next_due' => self::nextDue($a, $asOf),
                'schedule' => array_map(fn (array $c) => [
                    'n' => $c['k'], 'period_group' => $c['period']->group->value, 'period_start' => $c['period']->start, 'period_end' => $c['period']->end,
                    'amount' => $c['scheduled'], 'deducted' => $c['deducted'], 'overridden' => $c['overridden'], 'status' => $c['period']->end <= $asOf ? 'deducted' : 'due',
                ], $mine),
                'repaid' => self::repaidBy($a, $asOf), 'balance' => $owed,
            ];
            foreach ($a['repayments'] as $r) {
                $repayments[] = ['id' => $r['id'], 'advance_id' => $a['id'], 'date' => $r['date'], 'amount' => bcadd($r['amount'], '0', 6), 'note' => $r['note'], 'version' => $r['version']];
            }
        }
        usort($repayments, fn (array $x, array $y) => $x['date'] <=> $y['date']);

        return ['advances' => array_reverse($rows), 'repayments' => $repayments, 'balance' => $total, 'as_of' => $asOf];
    }

    /**
     * The employee's advances that are paid more than their amount, by key, and by how much: what the salary deducts in every period plus
     * all the repayments, whatever their dates. A repayment dated before another one fits the balance on its own date and still pays twice.
     *
     * @return array<string, numeric-string>
     *
     * @throws ModelNotFoundException
     */
    public function overpaid(string $employeeId): array
    {
        $employee = $this->roster->find($employeeId, true) ?? throw new ModelNotFoundException;
        $advances = $this->load([$employeeId], null)[$employeeId] ?? [];
        $over = [];
        foreach ($advances as $a) {
            $over[$a['key']] = bcsub(self::repaidBy($a, '9999-12-31'), $a['amount'], 6);
        }
        foreach ($this->walk($employee, $advances, $this->overrides([$employeeId])[$employeeId] ?? [], null) as $c) {
            $over[$c['key']] = bcadd($over[$c['key']], $c['deducted'], 6);
        }

        return array_filter($over, fn (string $x) => bccomp($x, '0', 6) > 0);
    }

    /**
     * A write may not make an advance overpaid, nor more overpaid than it was: one that lowers an old excess passes. Call it inside the
     * write's transaction, after the change.
     *
     * @param  array<string, numeric-string>  $before  overpaid() before the change
     *
     * @throws AdvanceRefused advance_overpaid
     */
    public function assertNotMoreOverpaid(string $employeeId, array $before): void
    {
        foreach ($this->overpaid($employeeId) as $key => $excess) {
            if (bccomp($excess, $before[$key] ?? '0', 6) > 0) {
                throw new AdvanceRefused('advance_overpaid');
            }
        }
    }

    /**
     * Everyone who still owes as of $asOf (today when null), by code.
     *
     * Each carries the next installment: the first period not yet ended and what the employee's advances schedule in it.
     *
     * @return list<array{employee: array{id: string, code: int, name_ar: string, name_en: string|null}, balance: numeric-string, next_installment: array{period_group: string, period_start: string, period_end: string, amount: numeric-string}|null, cash_repayment: array{next_due: string|null}|null}>
     */
    public function balances(?string $asOf): array
    {
        $asOf ??= now('Africa/Cairo')->toDateString();
        $data = $this->load(null, $asOf);
        $employees = $this->roster->findMany(array_keys($data));
        $overrides = $this->overrides(array_keys($data));
        $rows = [];
        foreach ($data as $id => $advances) {
            if (! isset($employees[$id])) {
                continue;   // a deleted employee: findMany leaves them out, and no list row can name them
            }
            $cells = $this->walk($employees[$id], $advances, $overrides[$id] ?? [], null);
            $balance = array_reduce($advances, fn (string $sum, array $a) => bcadd($sum, self::owed($a, array_filter($cells, fn (array $c) => $c['key'] === $a['key']), $asOf), 6), '0');
            if (bccomp($balance, '0', 6) > 0) {
                $e = $employees[$id];
                $rows[] = ['employee' => ['id' => $id, 'code' => $e['code'], 'name_ar' => $e['name_ar'], 'name_en' => $e['name_en']], 'balance' => $balance, 'next_installment' => self::next($cells, $asOf), 'cash_repayment' => self::cash($advances, $asOf)];
            }
        }
        usort($rows, fn (array $x, array $y) => $x['employee']['code'] <=> $y['employee']['code']);

        return $rows;
    }

    /**
     * The cash installments due on or before $asOf that the employee has not yet repaid, for the employees still on the roster (archived
     * and deleted ones are left out). `amount` is what is still unpaid of the installment.
     *
     * @return list<array{employee_id: string, advance_id: string, due_date: string, amount: numeric-string}>
     */
    public function cashDue(string $asOf): array
    {
        $data = $this->load(null, $asOf);
        $employees = $this->roster->findMany(array_keys($data));
        $out = [];
        foreach ($data as $employeeId => $advances) {
            if (! isset($employees[$employeeId]) || $employees[$employeeId]['archived']) {
                continue;
            }
            foreach ($advances as $a) {
                foreach (self::uncoveredCash($a, $asOf) as $r) {
                    if ($a['id'] !== null && $r['date'] <= $asOf) {
                        $out[] = ['employee_id' => (string) $employeeId, 'advance_id' => $a['id'], 'due_date' => $r['date'], 'amount' => $r['amount']];
                    }
                }
            }
        }

        return $out;
    }

    /**
     * What the employee owes by the end of $p, before $p's own override: the advances dated on or before it, less what earlier periods
     * deducted (overrides included) and the repayments up to its last day. The most HR may override $p's advances to.
     *
     * @return numeric-string
     */
    public function balanceDueAt(string $employeeId, Period $p): string
    {
        $employee = $this->roster->find($employeeId, true) ?? throw new ModelNotFoundException;
        $advances = $this->load([$employeeId], $p->end)[$employeeId] ?? [];
        $cells = $this->walk($employee, $advances, $this->overrides([$employeeId])[$employeeId] ?? [], $p);
        $sum = '0';
        foreach ($advances as $a) {
            $before = array_filter($cells, fn (array $c) => $c['key'] === $a['key'] && ! ($c['period']->group === $p->group && $c['period']->start === $p->start));
            $sum = bcadd($sum, self::owed($a, $before, $p->end), 6);
        }

        return $sum;
    }

    /**
     * A ledger write may not leave one of the employee's live Advances overrides above what is owed by its period's end (the rule
     * addOverride applies when the override is made). Call it inside the write's transaction, after the change.
     *
     * @throws AdvanceRefused advances_override_exceeds_balance
     */
    public function assertOverridesWithinBalance(string $employeeId): void
    {
        foreach (PayrollOverride::where(['employee_id' => $employeeId, 'component' => 'advances'])->get(['employee_type', 'period_start', 'amount']) as $o) {
            $p = Period::startingAt(EmployeeType::from((string) $o->employee_type), (string) $o->period_start);
            if (bccomp(Decimal::of((string) $o->amount, 'amount'), $this->balanceDueAt($employeeId, $p), 6) > 0) {
                throw new AdvanceRefused('advances_override_exceeds_balance');
            }
        }
    }

    /**
     * What each advance still leaves unpaid once the employee's last pay period, the one holding $date, has deducted (its override
     * included) and the repayments up to $date: the amounts a termination on $date would leave behind.
     *
     * @return list<array{kind: 'advance_balance', id: string, amount: numeric-string}>
     */
    public function remainingAfter(string $employeeId, string $date): array
    {
        $employee = $this->roster->find($employeeId, true) ?? throw new ModelNotFoundException;
        $type = Employment::typeOn($employee, $date);
        if ($type === null) {
            return [];
        }
        $advances = $this->load([$employeeId], $date)[$employeeId] ?? [];
        $cells = $this->walk($employee, $advances, $this->overrides([$employeeId])[$employeeId] ?? [], Period::containing($type, $date), true);
        $items = [];
        foreach ($advances as $a) {
            $left = self::owed($a, array_filter($cells, fn (array $c) => $c['key'] === $a['key']), $date, true);
            if (bccomp($left, '0', 6) > 0) {
                $items[] = ['kind' => 'advance_balance', 'id' => $a['id'] ?? $a['date'], 'amount' => $left];
            }
        }

        return $items;
    }

    /**
     * What the employee's advances deduct in each period they reach, overrides included: the freeze check compares it before and after a write.
     *
     * @return array<string, array{period: Period, amount: numeric-string}> by "group|period start"
     *
     * @throws ModelNotFoundException
     */
    public function deductionsByPeriod(string $employeeId): array
    {
        $employee = $this->roster->find($employeeId, true) ?? throw new ModelNotFoundException;
        $advances = $this->load([$employeeId], null)[$employeeId] ?? [];
        $out = [];
        foreach ($this->walk($employee, $advances, $this->overrides([$employeeId])[$employeeId] ?? [], null) as $c) {
            $key = "{$c['period']->group->value}|{$c['period']->start}";
            $out[$key] = ['period' => $c['period'], 'amount' => bcadd($out[$key]['amount'] ?? '0', $c['deducted'], 6)];
        }

        return $out;
    }

    /**
     * Calls $assertOpen for every period (but $except) whose deduction differs between two deductionsByPeriod() results; a refusal propagates.
     *
     * @param  array<string, array{period: Period, amount: numeric-string}>  $before
     * @param  array<string, array{period: Period, amount: numeric-string}>  $after
     * @param  Closure(Period): void  $assertOpen
     */
    public static function assertChangedPeriodsOpen(array $before, array $after, Closure $assertOpen, ?Period $except = null): void
    {
        foreach ($before + $after as $key => $unused) {
            $p = ($after[$key] ?? $before[$key])['period'];
            if (bccomp($before[$key]['amount'] ?? '0', $after[$key]['amount'] ?? '0', 6) !== 0 && ! ($p->group === $except?->group && $p->start === $except->start)) {
                $assertOpen($p);
            }
        }
    }

    /**
     * @param  list<array{period: Period, scheduled: numeric-string}>  $cells  every advance's
     * @return array{period_group: string, period_start: string, period_end: string, amount: numeric-string}|null
     */
    private static function next(array $cells, string $asOf): ?array
    {
        $ahead = array_values(array_filter($cells, fn (array $c) => $c['period']->end > $asOf && bccomp($c['scheduled'], '0', 6) > 0));
        if ($ahead === []) {
            return null;
        }
        $first = $ahead[0]['period'];
        foreach ($ahead as $c) {
            $first = $c['period']->start < $first->start ? $c['period'] : $first;
        }
        $sum = '0';
        foreach ($ahead as $c) {
            $sum = $c['period']->group === $first->group && $c['period']->start === $first->start ? bcadd($sum, $c['scheduled'], 6) : $sum;
        }

        return ['period_group' => $first->group->value, 'period_start' => $first->start, 'period_end' => $first->end, 'amount' => $sum];
    }

    /**
     * The earliest uncovered cash installment among the advances: null when none is left, else its date.
     *
     * @param  list<array{key: string, amount: numeric-string, rows: list<array{date: string, amount: numeric-string, salary: bool}>, repayments: list<array{date: string, amount: numeric-string}>}>  $advances
     * @return array{next_due: string|null}|null
     */
    private static function cash(array $advances, string $asOf): ?array
    {
        $dates = array_filter(array_map(fn (array $a) => self::nextDue($a, $asOf), $advances));

        return $dates === [] ? null : ['next_due' => min($dates)];
    }

    /**
     * The date of the first cash installment, in date order, that the cash repaid by $asOf does not fully cover.
     *
     * @param  array{rows: list<array{date: string, amount: numeric-string, salary: bool}>, repayments: list<array{date: string, amount: numeric-string}>}  $advance
     */
    private static function nextDue(array $advance, string $asOf): ?string
    {
        return self::uncoveredCash($advance, $asOf)[0]['date'] ?? null;
    }

    /**
     * Each cash installment, in date order, that the cash repaid by $asOf does not fully cover, with what is still unpaid of it.
     *
     * @param  array{rows: list<array{date: string, amount: numeric-string, salary: bool}>, repayments: list<array{date: string, amount: numeric-string}>}  $advance
     * @return list<array{date: string, amount: numeric-string}>
     */
    private static function uncoveredCash(array $advance, string $asOf): array
    {
        $paid = self::repaidBy($advance, $asOf);
        $out = [];
        foreach ($advance['rows'] as $r) {
            if ($r['salary']) {
                continue;
            }
            $take = bccomp($paid, $r['amount'], 6) < 0 ? $paid : $r['amount'];
            $paid = bcsub($paid, $take, 6);
            if (bccomp($r['amount'], $take, 6) > 0) {
                $out[] = ['date' => $r['date'], 'amount' => bcsub($r['amount'], $take, 6)];
            }
        }

        return $out;
    }

    /**
     * The total of the cash installments (0 without stored rows).
     *
     * @param  array{rows: list<array{amount: numeric-string, salary: bool}>}  $advance
     * @return numeric-string
     */
    private static function cashTotal(array $advance): string
    {
        $sum = '0';
        foreach ($advance['rows'] as $r) {
            $sum = $r['salary'] ? $sum : bcadd($sum, $r['amount'], 6);
        }

        return $sum;
    }

    /**
     * The salary installments dated inside $p, capped at what the salary side still owes ($left); from the period holding the last salary
     * installment on, all of $left (it absorbs repayments and amount changes). Cash repayments settle the cash installments first; any excess shrinks
     * the salary installments from the last backwards. Cash installments are never deducted.
     *
     * @param  array{amount: numeric-string, rows: list<array{date: string, amount: numeric-string, salary: bool}>, repayments: list<array{date: string, amount: numeric-string}>}  $a
     * @param  numeric-string  $left
     * @return numeric-string
     */
    private static function dated(array $a, Period $p, string $left): string
    {
        $salary = array_values(array_filter($a['rows'], fn (array $r) => $r['salary']));
        if ($salary === [] || bccomp($left, '0', 6) <= 0) {
            return '0.000000';
        }
        if ($salary[count($salary) - 1]['date'] <= $p->end) {
            return bcadd($left, '0', 6);
        }
        $excess = bcsub(self::repaidBy($a, $p->end), self::cashTotal($a), 6);
        $sum = '0';
        for ($i = count($salary) - 1; $i >= 0; $i--) {
            $cut = bccomp($excess, '0', 6) <= 0 ? '0' : (bccomp($excess, $salary[$i]['amount'], 6) < 0 ? $excess : $salary[$i]['amount']);
            $excess = bcsub($excess, $cut, 6);
            $sum = $salary[$i]['date'] >= $p->start && $salary[$i]['date'] <= $p->end ? bcadd($sum, bcsub($salary[$i]['amount'], $cut, 6), 6) : $sum;
        }

        return bccomp($sum, $left, 6) > 0 ? bcadd($left, '0', 6) : bcadd($sum, '0', 6);
    }

    /**
     * What an advance still owes on $asOf: its amount less what the periods that ended by then deducted and the repayments dated by then.
     * $anyPeriod counts every cell given whatever its end (the termination check: the last period deducts from the final pay).
     *
     * @param  array{amount: numeric-string, repayments: list<array{date: string, amount: numeric-string}>}  $advance
     * @param  array<array{period: Period, deducted: numeric-string}>  $cells  this advance's
     * @return numeric-string
     */
    private static function owed(array $advance, array $cells, string $asOf, bool $anyPeriod = false): string
    {
        $owed = bcsub($advance['amount'], self::repaidBy($advance, $asOf), 6);
        foreach ($cells as $c) {
            if ($anyPeriod || $c['period']->end <= $asOf) {
                $owed = bcsub($owed, $c['deducted'], 6);
            }
        }

        return bccomp($owed, '0', 6) < 0 ? '0.000000' : $owed;
    }

    /**
     * @param  array{repayments: list<array{date: string, amount: numeric-string}>}  $advance
     * @return numeric-string
     */
    private static function repaidBy(array $advance, string $date): string
    {
        $sum = '0.000000';
        foreach ($advance['repayments'] as $r) {
            if ($r['date'] <= $date) {
                $sum = bcadd($sum, $r['amount'], 6);
            }
        }

        return $sum;
    }

    /**
     * The employees' advances (everyone's when $ids is null) dated by $until, oldest first: manual rows, the day advances that have a plan
     * row (their amount is the day's own) and the rest of the days' advances as one payment each (key 'day:<date>'). Each carries its
     * repayments in date order.
     *
     * @param  list<string>|null  $ids
     * @return array<string, list<array{key: string, id: string|null, source: string, date: string, amount: numeric-string, n: int, version: int|null, created_at: string, rows: list<array{date: string, amount: numeric-string, salary: bool}>, repayments: list<array{id: string, date: string, amount: numeric-string, note: string|null, version: int}>}>>
     */
    private function load(?array $ids, ?string $until): array
    {
        $scope = fn ($q) => $q->when($ids !== null, fn ($q) => $q->whereIn('employee_id', $ids))->when($until !== null, fn ($q) => $q->where('date', '<=', $until));
        $rows = $scope(EmployeeAdvance::query())->get();
        $dayAmount = [];
        foreach ($scope(AttendanceDay::where('advance_amount', '>', 0))->get(['employee_id', 'date', 'advance_amount', 'created_at']) as $d) {
            $dayAmount[(string) $d->employee_id][(string) $d->date] = $d;
        }
        $repaid = [];
        foreach (AdvanceRepayment::when($ids !== null, fn ($q) => $q->whereIn('employee_id', $ids))->orderBy('date')->get() as $r) {
            $repaid[(string) $r->advance_id][] = ['id' => (string) $r->id, 'date' => (string) $r->date, 'amount' => Decimal::of((string) $r->amount, 'amount'), 'note' => $r->note, 'version' => (int) $r->version];
        }

        $installments = [];
        foreach (AdvanceInstallment::when($ids !== null, fn ($q) => $q->whereIn('advance_id', $rows->pluck('id')))->orderBy('due_date')->get() as $i) {
            $installments[(string) $i->advance_id][] = ['date' => (string) $i->due_date, 'amount' => Decimal::of((string) $i->amount, 'amount'), 'salary' => (bool) $i->deduct_from_salary];
        }

        $out = [];
        $planned = [];
        foreach ($rows as $r) {
            $emp = (string) $r->employee_id;
            $day = null;
            if ($r->source === 'day') {
                $day = $dayAmount[$emp][(string) $r->date] ?? null;   // a plan whose day holds no advance is ignored
                if ($day === null) {
                    continue;
                }
                $planned[$emp][(string) $r->date] = true;
            }
            $out[$emp][] = [
                'key' => (string) $r->id, 'id' => (string) $r->id, 'source' => (string) $r->source, 'date' => (string) $r->date,
                'amount' => Decimal::of($day !== null ? (string) $day->advance_amount : (string) $r->amount, 'amount'), 'n' => (int) $r->installments,
                'version' => (int) $r->version, 'created_at' => (string) $r->created_at, 'rows' => $installments[(string) $r->id] ?? [], 'repayments' => $repaid[(string) $r->id] ?? [],
            ];
        }
        foreach ($dayAmount as $emp => $byDate) {
            foreach ($byDate as $date => $d) {
                if (! isset($planned[$emp][$date])) {
                    $out[$emp][] = ['key' => "day:{$date}", 'id' => null, 'source' => 'day', 'date' => $date, 'amount' => Decimal::of((string) $d->advance_amount, 'amount'), 'n' => 1, 'version' => null, 'created_at' => (string) $d->created_at, 'rows' => [], 'repayments' => []];
                }
            }
        }
        foreach ($out as &$list) {
            usort($list, fn (array $a, array $b) => [$a['date'], $a['created_at'], $a['key']] <=> [$b['date'], $b['created_at'], $b['key']]);
        }

        return $out;
    }

    /**
     * The advances these employees were given on the dates, one row each: a day's advance (planned or not) or a manual one.
     *
     * @param  list<string>  $ids
     * @return list<array{key: string, employee_id: string, date: string, amount: numeric-string}>
     */
    public function given(array $ids, string $from, string $to): array
    {
        $out = [];
        $days = AttendanceDay::where('advance_amount', '>', 0)->whereIn('employee_id', $ids)->whereBetween('date', [$from, $to])->get(['id', 'employee_id', 'date', 'advance_amount']);
        foreach ($days as $d) {
            $out[] = ['key' => 'day:'.$d->id, 'employee_id' => (string) $d->employee_id, 'date' => substr((string) $d->date, 0, 10), 'amount' => Decimal::of((string) $d->advance_amount, 'amount')];
        }
        // a row of source `day` is the plan of a day's advance, counted above
        $manual = EmployeeAdvance::where('source', '!=', 'day')->whereIn('employee_id', $ids)->whereBetween('date', [$from, $to])->get(['id', 'employee_id', 'date', 'amount']);
        foreach ($manual as $a) {
            $out[] = ['key' => (string) $a->id, 'employee_id' => (string) $a->employee_id, 'date' => substr((string) $a->date, 0, 10), 'amount' => Decimal::of((string) $a->amount, 'amount')];
        }

        return $out;
    }

    /**
     * HR's live overrides of the Advances component: the amount deducted in that period of that group (step 4).
     *
     * @param  list<string>|null  $ids
     * @return array<string, array<string, numeric-string>> employee id => "group|period start" => amount
     */
    private function overrides(?array $ids): array
    {
        $out = [];
        foreach (PayrollOverride::where('component', 'advances')->when($ids !== null, fn ($q) => $q->whereIn('employee_id', $ids))->get(['employee_id', 'employee_type', 'period_start', 'amount']) as $o) {
            $out[(string) $o->employee_id]["{$o->employee_type}|{$o->period_start}"] = Decimal::of((string) $o->amount, 'amount');
        }

        return $out;
    }

    /**
     * ponytail: each period scans the employee's whole advances list from their first-ever advance, settled ones skipped by a flag, so the
     * cost is periods x advances; upgrade: start the walk at the oldest advance still unsettled instead of the first ever.
     *
     * The employee's periods in order from the one holding their first advance, each advance's installment in each (steps 1 to 4): the
     * scheduled one, and the one deducted, which differs where HR overrode the period. Stops after $stop (the sheet's period, whose own
     * override only counts when $overrideStop) or, with none, once every advance is paid off.
     *
     * @param  array<string, mixed>  $employee
     * @param  list<array{key: string, id: string|null, source: string, date: string, amount: numeric-string, n: int, version: int|null, created_at: string, rows: list<array{date: string, amount: numeric-string, salary: bool}>, repayments: list<array{id: string, date: string, amount: numeric-string, note: string|null, version: int}>}>  $advances  load()'s
     * @param  array<string, numeric-string>  $overrides
     * @return list<array{key: string, k: int, period: Period, scheduled: numeric-string, deducted: numeric-string, overridden: bool}>
     */
    private function walk(array $employee, array $advances, array $overrides, ?Period $stop, bool $overrideStop = false): array
    {
        if ($advances === []) {
            return [];
        }
        $date = $advances[0]['date'];
        $type = Employment::typeOn($employee, $date) ?? EmployeeType::from(end($employee['types'])['type']);
        $period = Period::containing($type, $date);
        /** @var array<string, array{k: int, deducted: numeric-string, settled: bool}> $state */
        $state = [];
        $cells = [];
        for ($i = 0; $i < self::MAX_PERIODS; $i++) {
            // A day laborer's half-month can start inside $stop and come before it (a mid-period change to permanent worker, §10).
            if ($stop !== null && $period->start > $stop->end) {
                break;
            }
            $open = false;
            $round = [];
            foreach ($advances as $a) {
                if ($a['date'] > $period->end) {
                    $open = true;

                    continue;
                }
                if ($state[$a['key']]['settled'] ?? false) {
                    continue;
                }
                if (($a['rows'][0]['date'] ?? '') > $period->end) {
                    $open = true;   // dated installments: nothing falls due before the first

                    continue;
                }
                $s = ['k' => ($state[$a['key']]['k'] ?? 0) + 1, 'deducted' => $state[$a['key']]['deducted'] ?? '0', 'settled' => false];
                $state[$a['key']] = $s;
                // A repayment dated on or before this period's last day lowers this period's installment too (step 3).
                $repaid = self::repaidBy($a, $period->end);
                $balance = bcsub(bcsub($a['amount'], $s['deducted'], 6), $repaid, 6);
                // What the salary side still owes: cash installments (or the cash repaid, if more) are not its to deduct.
                $covered = bccomp($repaid, self::cashTotal($a), 6) > 0 ? $repaid : self::cashTotal($a);
                $round[$a['key']] = ['a' => $a, 'k' => $s['k'], 'balance' => $balance, 'scheduled' => $a['rows'] === [] ? AdvanceSchedule::installment($balance, $a['n'] - $s['k'] + 1) : self::dated($a, $period, bcsub(bcsub($a['amount'], $s['deducted'], 6), $covered, 6)), 'repaid' => $covered, 'until' => self::cashTotal($a) === '0' ? '' : $a['rows'][count($a['rows']) - 1]['date']];
            }
            $isStop = $stop !== null && $period->group === $stop->group && $period->start === $stop->start;
            $override = $isStop && ! $overrideStop ? null : ($overrides["{$period->group->value}|{$period->start}"] ?? null);
            $deducted = $override === null ? array_map(fn (array $r) => $r['scheduled'], $round)
                : AdvanceSchedule::allocate($override, array_values(array_map(fn (array $r) => ['id' => $r['a']['key'], 'scheduled' => $r['scheduled'], 'balance' => $r['balance']], $round)));
            foreach ($round as $key => $r) {
                $state[$key]['deducted'] = bcadd($state[$key]['deducted'], $deducted[$key], 6);
                // with cash installments the walk reaches the period of the last one, so every row has its period
                $state[$key]['settled'] = bccomp(bcsub(bcsub($r['a']['amount'], $state[$key]['deducted'], 6), $r['repaid'], 6), '0', 6) <= 0 && $r['until'] <= $period->end;
                $open = $open || ! $state[$key]['settled'];
                $cells[] = ['key' => $key, 'k' => $r['k'], 'period' => $period, 'scheduled' => $r['scheduled'], 'deducted' => $deducted[$key], 'overridden' => $override !== null];
            }
            if (! $open || $isStop) {
                break;
            }
            $next = $period->next()->start;   // the day after this period, whatever its group
            $type = Employment::typeOn($employee, $next) ?? $type;   // a gap or a leaver keeps the last type held
            $period = Period::containing($type, $next);
        }

        return $cells;
    }
}
