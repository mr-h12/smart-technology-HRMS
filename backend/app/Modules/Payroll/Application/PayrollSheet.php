<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Application;

use App\Modules\Attendance\Application\AttendanceLocks;
use App\Modules\Attendance\Application\AttendanceSignoffs;
use App\Modules\Attendance\Domain\Employment;
use App\Modules\Attendance\Domain\Period;
use App\Modules\Employees\Application\EmployeeRoster;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Identity\Infrastructure\Eloquent\User;
use App\Modules\Leave\Application\LeaveYearEnds;
use App\Modules\Payroll\Domain\Component;
use App\Modules\Payroll\Domain\DayInput;
use App\Modules\Payroll\Domain\DayLaborerEngine;
use App\Modules\Payroll\Domain\DayLine;
use App\Modules\Payroll\Domain\Line;
use App\Modules\Payroll\Domain\Money;
use App\Modules\Payroll\Domain\MonthlyFieldEngine;
use App\Modules\Payroll\Domain\OfficeEngine;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollEntry;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollOverride;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollPeriod;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollSnapshot;
use App\Modules\Payroll\Infrastructure\PayrollGuard;
use App\Modules\Settings\Application\BusinessRules;
use App\Support\Database\ConcurrencyConflict;
use App\Support\Money\Decimal;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * One group's payroll for one period, computed on read (design 2026-11-09): the engine of the group's type over the assembled days and
 * HR's entry, then HR's overrides, each kept apart from the computed value it replaces (calculations, "Applies everywhere").
 */
final class PayrollSheet
{
    /** HR's entry fields (payroll_entries): amounts, whole minutes or days, and text. Which ones a type uses is the API's validation. */
    public const AMOUNTS = ['bonus', 'deduction', 'negligence', 'insurance_employee', 'insurance_company', 'income_tax'];

    public const COUNTS = ['lateness_exemption_minutes', 'travel_days', 'tower_days', 'ot_minutes'];

    public const FIELDS = [...self::AMOUNTS, ...self::COUNTS, 'deduction_reason', 'note'];

    public function __construct(private readonly EmployeeRoster $roster, private readonly PayrollInputs $inputs, private readonly AdvanceLedger $advances, private readonly BusinessRules $rules, private readonly PayrollPayouts $payouts, private readonly AttendanceSignoffs $signoffs, private readonly LeaveYearEnds $yearEnds, private readonly InsuranceAmounts $insurance) {}

    /**
     * A line per employee employed as the group's type on some day of the period (leavers archived since included), by code, the
     * column totals of the final values, and whether the period's attendance is locked (until then the days may still change).
     *
     * $onlyIds narrows the sheet to those employees (the site filter's employees): the lines, the column totals and the payout block then come from
     * those lines only, open or from the snapshot alike. An employee at several sites is on each site's sheet with the whole line.
     *
     * @param  list<string>|null  $onlyIds
     * @return array{lines: list<array<string, mixed>>, totals: array<string, string>, locked: bool, payroll: array<string, mixed>, payout: array<string, mixed>}
     */
    public function sheet(Period $p, ?array $onlyIds = null): array
    {
        [$payroll, $stored] = $this->status($p);
        $sheet = $stored === null ? $this->compute($p) : self::rekeyed($stored);
        if ($onlyIds !== null) {
            $keep = array_flip($onlyIds);
            $order = array_keys($sheet['totals']);
            $sheet['lines'] = array_values(array_filter($sheet['lines'], fn (array $l) => isset($keep[(string) $l['employee']['id']])));
            $sheet['totals'] = self::totalsOf($sheet['lines'], $order);
        }

        $served = $this->payouts->serve($p, $payroll['state'], array_map(fn (array $l) => array_diff_key($l, ['days' => true]), $sheet['lines']), $onlyIds !== null);

        return [
            'lines' => $served['lines'],
            'totals' => $sheet['totals'],
            'locked' => AttendanceLocks::isLocked($p),
            'payroll' => $payroll,
            'payout' => $served['payout'],
            // close's warning, never a block (owner, 2026-12-02): who no site manager signed, while the period is open
            'unsigned' => $payroll['state'] === 'open' ? $this->signoffs->unsigned($p, array_map(fn (array $l) => $l['employee'], $sheet['lines'])) : [],
        ];
    }

    /**
     * The one compute path: the group's lines (with `days`, leavers archived since included), the column totals of the final values,
     * and what they were computed from: the settings (one BusinessRules::all() read, so the stored array is exactly what the lines
     * used), the group's Rates as an array, and the component keys of a line in engine order (a jsonb round trip loses the order).
     *
     * @return array{lines: list<array<string, mixed>>, totals: array<string, string>, settings: array<string, string>, rates: array<string, mixed>, component_order: list<string>}
     */
    public function compute(Period $p): array
    {
        $settings = $this->rules->all();
        $lines = $this->lines($p, $this->roster->withArchived()->allOfType($p->group, $p->start, $p->end), $settings);

        return [
            'lines' => $lines,
            'totals' => self::totalsOf($lines, []),
            'settings' => $settings,
            'rates' => get_object_vars($this->inputs->rates($p->group, $settings)),
            'component_order' => array_keys($lines[0]['components'] ?? []),
        ];
    }

    /**
     * The column totals of the lines' final values; $order seeds the columns (so no line still has them, at zero).
     *
     * @param  list<array<string, mixed>>  $lines
     * @param  list<string>  $order
     * @return array<string, string>
     */
    private static function totalsOf(array $lines, array $order): array
    {
        $totals = array_fill_keys($order, '0');
        foreach ($lines as $line) {
            foreach ($line['components'] as $c => $v) {
                $totals[$c] = Money::add($totals[$c] ?? '0', $v['final']);
            }
        }

        return array_map(Money::round6(...), $totals);
    }

    /**
     * The employee's line plus its days.
     *
     * @return array{employee: array<string, mixed>, components: array<string, array{computed: numeric-string, override: array{id: string, amount: string, reason: string, inputs_changed: bool}|null, final: numeric-string}>, entry: array<string, mixed>, insurance_fixed?: bool, flags: list<string>, days: list<array<string, mixed>>, payroll: array<string, mixed>, payout: array<string, mixed>}
     *
     * @throws ModelNotFoundException when the employee holds the group's type on no day of the period
     */
    public function employee(Period $p, string $employeeId): array
    {
        [$payroll, $stored] = $this->status($p);
        if ($stored === null) {
            return $this->withPayout($p, $payroll, $this->lines($p, [$this->employeeOn($p, $employeeId)], $this->rules->all())[0]);
        }
        foreach (self::rekeyed($stored)['lines'] as $line) {
            /** @var array{employee: array<string, mixed>, components: array<string, array{computed: numeric-string, override: array{id: string, amount: string, reason: string, inputs_changed: bool}|null, final: numeric-string}>, entry: array<string, mixed>, insurance_fixed?: bool, flags: list<string>, days: list<array<string, mixed>>} $line */
            if ($line['employee']['id'] === $employeeId) {
                return $this->withPayout($p, $payroll, $line);
            }
        }

        throw new ModelNotFoundException;
    }

    /**
     * @param  array<string, mixed>  $payroll
     * @param  array{employee: array<string, mixed>, components: array<string, array{computed: numeric-string, override: array{id: string, amount: string, reason: string, inputs_changed: bool}|null, final: numeric-string}>, entry: array<string, mixed>, insurance_fixed?: bool, flags: list<string>, days: list<array<string, mixed>>}  $line  a line with its components
     * @return array{employee: array<string, mixed>, components: array<string, array{computed: numeric-string, override: array{id: string, amount: string, reason: string, inputs_changed: bool}|null, final: numeric-string}>, entry: array<string, mixed>, insurance_fixed?: bool, flags: list<string>, days: list<array<string, mixed>>, payroll: array<string, mixed>, payout: array<string, mixed>}
     */
    private function withPayout(Period $p, array $payroll, array $line): array
    {
        return [...$line, 'payroll' => $payroll, 'payout' => $this->payouts->lineFor($p, $payroll['state'], $line['employee']['id'], $line['components'][Component::Net->value]['final'])];
    }

    /**
     * The period's `payroll` status block and, while it is closed or approved, the current snapshot's data. A period with no row is
     * open at version null. `number` and the closed/decided fields are the current cycle while frozen, else the last one; `history`
     * lists every cycle without amounts.
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>|null}
     */
    private function status(Period $p): array
    {
        $row = PayrollPeriod::where(['employee_type' => $p->group->value, 'period_start' => $p->start])->first();
        $cycles = $row === null ? collect() : PayrollSnapshot::where('payroll_period_id', $row->getKey())->orderBy('number')
            ->get(['id', 'number', 'closed_by', 'closed_at', 'outcome', 'decided_by', 'decided_at', 'decision_reason', 'stale_at']);
        $frozen = $row !== null && $row->state !== 'open';
        $current = $frozen ? $cycles->firstWhere('stale_at', null) : $cycles->last();
        $names = User::withTrashed()->whereIn('id', array_filter([$current?->closed_by, $current?->decided_by]))->pluck('name', 'id');
        $user = fn (?string $id) => $id === null ? null : ['id' => $id, 'name' => (string) ($names[$id] ?? '')];

        return [[
            'state' => $row->state ?? 'open',
            'version' => $row?->version,
            'number' => $current?->number,
            'closed_by' => $user($current?->closed_by),
            'closed_at' => $current?->closed_at?->toJSON(),
            'decided_by' => $user($current?->decided_by),
            'decided_at' => $current?->decided_at?->toJSON(),
            'decision_reason' => $current?->decision_reason,
            'history' => $cycles->map(fn (PayrollSnapshot $c) => [
                'number' => $c->number, 'closed_at' => $c->closed_at?->toJSON(), 'outcome' => $c->outcome,
                'decision_reason' => $c->decision_reason, 'decided_at' => $c->decided_at?->toJSON(),
            ])->all(),
        ], $frozen && $current !== null ? PayrollSnapshot::whereKey($current->getKey())->firstOrFail()->data : null];
    }

    /**
     * jsonb keeps no object key order and the page builds its columns from the keys of a line's components, so the stored components
     * and totals are put back in the stored engine order.
     *
     * @param  array<string, mixed>  $data  a snapshot's data
     * @return array{lines: list<array<string, mixed>>, totals: array<string, string>}
     */
    public static function rekeyed(array $data): array
    {
        $order = array_flip($data['component_order']);
        $sort = fn (array $m) => array_intersect_key(array_replace($order, $m), $m);

        return ['totals' => $sort($data['totals']), 'lines' => array_map(fn (array $l) => [...$l, 'components' => $sort($l['components'])], array_values($data['lines']))];
    }

    /**
     * HR's inputs for the employee and period, PUT semantics: a field absent from $fields is stored blank. $version is the entry's
     * version as read, null while it has none; a stale one writes nothing. An unchanged entry is not written.
     *
     * @param  array<string, mixed>  $fields  validated by the caller
     * @return array<string, mixed> employee() after the write
     *
     * @throws ConcurrencyConflict|ModelNotFoundException
     */
    public function saveEntry(Period $p, string $employeeId, array $fields, ?int $version): array
    {
        $fixedInsurance = PayrollInputs::fixedInsurance($p, $this->employeeOn($p, $employeeId), $this->insurance->inForce($p)) !== null;
        $key = ['employee_id' => $employeeId, 'employee_type' => $p->group->value, 'period_start' => $p->start];
        try {
            DB::transaction(function () use ($p, $key, $fields, $version, $fixedInsurance): void {
                PayrollGuard::assertOpen($p);
                $row = PayrollEntry::where($key)->lockForUpdate()->first();
                if ($row?->version !== $version) {
                    throw new ConcurrencyConflict;
                }
                // The fixed amount is what is deducted, so a newly typed share would be dropped silently; the stored one may be resent.
                $typed = $fields['insurance_employee'] ?? null;
                $stored = self::engineEntry($row)['insurance_employee'];
                if ($fixedInsurance && $typed !== null && ($stored === null || bccomp(Decimal::of((string) $typed, 'insurance_employee'), $stored, 6) !== 0)) {
                    throw ValidationException::withMessages(['insurance_employee' => __('errors.payroll_insurance_fixed')]);
                }
                $row ??= new PayrollEntry([...$key, 'version' => 0]);
                $row->fill(array_map(fn (string $f) => $fields[$f] ?? null, array_combine(self::FIELDS, self::FIELDS)));
                if ($row->exists && ! $row->isDirty()) {
                    return;
                }
                $row->version = $row->version + 1;
                $row->save();
            });
        } catch (UniqueConstraintViolationException) {
            throw new ConcurrencyConflict;   // a racing first save of the same entry won
        }

        return $this->employee($p, $employeeId);
    }

    /**
     * HR's override of one computed component of the employee's line, with a reason. It keeps the computed value of the moment, so a
     * later change of the inputs shows `inputs_changed`. A component has one live override: revert it to override it again.
     *
     * @param  numeric-string  $amount
     * @return array<string, mixed> employee() after the write
     *
     * @throws ValidationException when the type's line has no such component, or for the insurance share HR types (no fixed amount)
     * @throws ConcurrencyConflict when the component already has a live override
     * @throws AdvanceRefused when an Advances override is above what the employee owes by the period's end, or pays an advance more than its amount
     * @throws ModelNotFoundException
     */
    public function addOverride(Period $p, string $employeeId, string $component, string $amount, string $reason): array
    {
        $refused = fn () => ValidationException::withMessages(['component' => __('validation.in', ['attribute' => __('validation.attributes.component')])]);
        $computed = $this->employee($p, $employeeId)['components'][$component]['computed'] ?? throw $refused();
        if ($component === Component::InsuranceEmployee->value && PayrollInputs::fixedInsurance($p, $this->employeeOn($p, $employeeId), $this->insurance->inForce($p)) === null) {
            throw $refused();
        }
        try {
            DB::transaction(function () use ($p, $employeeId, $component, $amount, $reason, $computed): void {
                // The Advances override is the amount deducted, so it may not exceed what is owed; the lock keeps a ledger write from moving the balance meanwhile.
                // Lock order: the ledger's, then the payroll key.
                $advances = $component === Component::Advances->value;
                $advances && AdvanceWrites::lock($employeeId);
                PayrollGuard::assertOpen($p);
                if ($advances) {
                    if (bccomp(Decimal::of($amount, 'amount'), $this->advances->balanceDueAt($employeeId, $p), 6) > 0) {
                        throw new AdvanceRefused('advances_override_exceeds_balance');
                    }
                    $before = $this->advances->deductionsByPeriod($employeeId);
                    $overpaid = $this->advances->overpaid($employeeId);
                }
                PayrollOverride::create([
                    'employee_id' => $employeeId, 'employee_type' => $p->group->value, 'period_start' => $p->start,
                    'component' => $component, 'amount' => $amount, 'reason' => $reason, 'computed_at_override' => $computed,
                ]);
                if (isset($before, $overpaid)) {
                    $this->advances->assertNotMoreOverpaid($employeeId, $overpaid);
                    $this->assertOtherPeriodsOpen($employeeId, $before, $p);
                }
            });
        } catch (UniqueConstraintViolationException) {
            throw new ConcurrencyConflict;
        }

        return $this->employee($p, $employeeId);
    }

    /**
     * Reverts an override to the computed value: a soft delete with a reason, audited (the reason as an update, then the delete).
     *
     * @return array<string, mixed> employee() after the write
     *
     * @throws ModelNotFoundException when the employee is off the sheet (checked before the write, so a 404 reverts nothing) or has no
     *                                such live override in the period
     */
    public function revertOverride(Period $p, string $employeeId, string $overrideId, string $reason): array
    {
        $this->employeeOn($p, $employeeId);
        DB::transaction(function () use ($p, $employeeId, $overrideId, $reason): void {
            // An Advances override moves the schedule, so its revert takes the ledger's lock as addOverride does (before the row lock, the ledger's order).
            $advances = PayrollOverride::where(['id' => $overrideId, 'employee_id' => $employeeId])->value('component') === Component::Advances->value;
            $advances && AdvanceWrites::lock($employeeId);
            PayrollGuard::assertOpen($p);
            $before = $advances ? $this->advances->deductionsByPeriod($employeeId) : null;
            $overpaid = $advances ? $this->advances->overpaid($employeeId) : [];
            $override = PayrollOverride::where(['id' => $overrideId, 'employee_id' => $employeeId, 'employee_type' => $p->group->value, 'period_start' => $p->start])
                ->lockForUpdate()->firstOrFail();
            $override->revert_reason = $reason;
            $override->version = $override->version + 1;
            $override->save();
            $override->delete();
            if ($before !== null) {
                $this->advances->assertNotMoreOverpaid($employeeId, $overpaid);
                $this->assertOtherPeriodsOpen($employeeId, $before, $p);
            }
        });

        return $this->employee($p, $employeeId);
    }

    /**
     * An Advances override moves later installments: a frozen period other than $p whose deduction changed refuses (423), rolling the write back.
     *
     * @param  array<string, array{period: Period, amount: numeric-string}>  $before
     */
    private function assertOtherPeriodsOpen(string $employeeId, array $before, Period $p): void
    {
        AdvanceLedger::assertChangedPeriodsOpen($before, $this->advances->deductionsByPeriod($employeeId), PayrollGuard::assertOpen(...), $p);
    }

    /**
     * @param  list<array<string, mixed>>  $employees  EmployeeRoster rows
     * @param  array<string, string>  $settings  the one BusinessRules::all() read
     * @return list<array{employee: array<string, mixed>, components: array<string, array{computed: numeric-string, override: array{id: string, amount: string, reason: string, inputs_changed: bool}|null, final: numeric-string}>, entry: array<string, mixed>, insurance_fixed?: bool, flags: list<string>, days: list<array<string, mixed>>}>
     */
    private function lines(Period $p, array $employees, array $settings): array
    {
        $ids = array_column($employees, 'id');
        $key = ['employee_type' => $p->group->value, 'period_start' => $p->start];
        $entries = PayrollEntry::whereIn('employee_id', $ids)->where($key)->get()->keyBy('employee_id');
        $overrides = PayrollOverride::whereIn('employee_id', $ids)->where($key)->get()->groupBy('employee_id');
        $inputs = $this->inputs->forPeriod($p, $employees, $settings);
        $rates = $this->inputs->rates($p->group, $settings);
        $advances = $this->advances->dueForPeriod($p, $employees);
        // approved leave cash-outs land on the sheet the employee is on from Jan 26 of the next year (calculations §7, "Year end")
        $cashouts = $this->yearEnds->approvedCashouts($p, $employees);

        $typeInsurance = $this->insurance->inForce($p);

        $lines = [];
        foreach ($employees as $e) {
            $id = (string) $e['id'];
            $in = $inputs[$id];
            $entry = $entries->get($id);
            // The fixed insurance deduction (the pay's, else the type's) replaces the share typed for the period (calculations §5).
            $typed = self::engineEntry($entry);
            $fixedInsurance = PayrollInputs::fixedInsurance($p, $e, $typeInsurance);
            $values = [...$typed, 'insurance_employee' => $fixedInsurance ?? $typed['insurance_employee'], 'advances' => $advances[$id], 'insured_basic' => $in['insured_basic'], 'first_month_pay' => $in['first_month_pay'], 'leave_cashout' => $cashouts[$id] ?? null];
            $computed = match ($p->group) {
                EmployeeType::Office => OfficeEngine::compute($in['days'], $rates, $values),
                EmployeeType::Engineer, EmployeeType::PermanentWorker => MonthlyFieldEngine::compute($p->group, $in['days'], $rates, $values),
                EmployeeType::DayLaborer => DayLaborerEngine::compute($in['days'], $rates, $values),
            };
            [$components, $flags] = self::withOverrides($computed, $overrides->get($id, collect())->all(), $in['flags']);
            $lines[] = [
                'employee' => ['id' => $id, 'code' => $e['code'], 'name_ar' => $e['name_ar'], 'name_en' => $e['name_en']],
                'components' => $components,
                'entry' => ['version' => $entry?->getAttribute('version'), ...array_combine(self::FIELDS, array_map(fn (string $f) => $entry?->getAttribute($f), self::FIELDS))],
                'insurance_fixed' => $fixedInsurance !== null,
                'flags' => $flags,
                'days' => array_map(fn (DayLine $d, DayInput $i) => [
                    'date' => $d->date, 'state' => $i->state, 'leave_code' => $i->leaveCode, 'site_id' => $d->siteId,
                    'parts' => $d->parts, 'day_cost' => $d->dayCost, 'flags' => $d->flags,
                ], $computed->days, $in['days']),
            ];
        }

        return $lines;
    }

    /**
     * Each component's computed value, override and final value. The final net is the net override, else the net of the final
     * components (Line::net: the computed net moved by each override's change, so a line with none keeps its computed net exactly).
     * Flags: the engine's, the assembler's, `inputs_changed` when an override's computed value moved since it was made, and
     * `negative_net` on the final net.
     *
     * @param  array<PayrollOverride>  $overrides
     * @param  list<string>  $flags  the assembler's
     * @return array{array<string, array{computed: numeric-string, override: array{id: string, amount: string, reason: string, inputs_changed: bool}|null, final: numeric-string}>, list<string>}
     */
    private static function withOverrides(Line $computed, array $overrides, array $flags): array
    {
        $byComponent = [];
        foreach ($overrides as $o) {
            $byComponent[(string) $o->component] = $o;
        }
        $net = Component::Net->value;
        $components = [];
        $changes = [];
        $inputsChanged = false;
        foreach ($computed->components as $c => $amount) {
            $o = $byComponent[$c] ?? null;
            if ($o === null) {
                $components[$c] = ['computed' => $amount, 'override' => null, 'final' => $amount];

                continue;
            }
            $final = Decimal::of((string) $o->amount, 'amount');
            $changed = bccomp($amount, (string) $o->computed_at_override, 6) !== 0;
            $inputsChanged = $inputsChanged || $changed;
            $components[$c] = [
                'computed' => $amount,
                'override' => ['id' => (string) $o->id, 'amount' => $final, 'reason' => (string) $o->reason, 'inputs_changed' => $changed],
                'final' => $final,
            ];
            if ($c !== $net) {
                $changes[$c] = Money::sub($final, $amount);
            }
        }
        if (! isset($byComponent[$net])) {
            $components[$net] = ['computed' => $computed->components[$net], 'override' => null, 'final' => Money::round6(Money::add($computed->components[$net], Line::net($changes)))];
        }
        $flags = array_values(array_unique([...$computed->flags, ...$flags, ...($inputsChanged ? ['inputs_changed'] : [])]));

        return [$components, (new Line(array_map(fn (array $v) => $v['final'], $components), [], $flags))->withNegativeNetFlag()->flags];
    }

    /**
     * The net the final components make, as if HR had typed no net over it.
     *
     * @param  array<string, array{computed: numeric-string, final: numeric-string}>  $components  a line's
     * @return numeric-string
     */
    public static function netOfComponents(array $components): string
    {
        $net = Component::Net->value;
        $changes = array_map(fn (array $v) => Money::sub($v['final'], $v['computed']), array_diff_key($components, [$net => true]));

        return Money::round6(Money::add($components[$net]['computed'], Line::net($changes)));
    }

    /**
     * The entry as the engines read it; blank = 0 there.
     *
     * @return array{bonus: numeric-string|null, deduction: numeric-string|null, negligence: numeric-string|null, insurance_employee: numeric-string|null, insurance_company: numeric-string|null, income_tax: numeric-string|null, lateness_exemption_minutes: int|null, travel_days: int|null, tower_days: int|null, ot_minutes: int|null}
     */
    private static function engineEntry(?PayrollEntry $entry): array
    {
        $amount = fn (string $f) => $entry?->getAttribute($f) === null ? null : Decimal::of((string) $entry->getAttribute($f), $f);
        $count = fn (string $f) => $entry?->getAttribute($f) === null ? null : (int) $entry->getAttribute($f);

        return [
            'bonus' => $amount('bonus'), 'deduction' => $amount('deduction'), 'negligence' => $amount('negligence'),
            'insurance_employee' => $amount('insurance_employee'), 'insurance_company' => $amount('insurance_company'), 'income_tax' => $amount('income_tax'),
            'lateness_exemption_minutes' => $count('lateness_exemption_minutes'), 'travel_days' => $count('travel_days'),
            'tower_days' => $count('tower_days'), 'ot_minutes' => $count('ot_minutes'),
        ];
    }

    /**
     * @return array<string, mixed> the roster row of an employee who holds the group's type on some day of the period
     *
     * @throws ModelNotFoundException
     */
    private function employeeOn(Period $p, string $employeeId): array
    {
        $employee = $this->roster->find($employeeId) ?? throw new ModelNotFoundException;
        foreach ($p->days() as $date) {
            if (Employment::typeOn($employee, $date) === $p->group) {
                return $employee;
            }
        }

        throw new ModelNotFoundException;
    }
}
