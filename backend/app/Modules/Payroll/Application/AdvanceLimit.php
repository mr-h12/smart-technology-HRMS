<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Application;

use App\Modules\Attendance\Domain\Employment;
use App\Modules\Attendance\Domain\Period;
use App\Modules\Employees\Application\EmployeeRoster;
use App\Modules\Employees\Domain\EffectiveDated;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Payroll\Domain\Money;
use App\Modules\Payroll\Infrastructure\Eloquent\AdvanceInstallment;
use App\Modules\Payroll\Infrastructure\Eloquent\EmployeeAdvance;
use App\Modules\Settings\Application\BusinessRules;
use App\Support\Money\Decimal;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * The most an employee may owe in advances (owner, 2026-12-23; calculations §6 "Limit"): a percentage of their pay, one setting for an
 * advance repaid whole in its own pay period and one for any other. What they still owe counts with the new advance. Nobody goes over it;
 * a blank setting is no limit. Checked when money is handed out or a plan moves to the tighter kind, so older advances stay as they are.
 */
final class AdvanceLimit
{
    public const SAME_PERIOD = 'same_period';

    public const INSTALLMENTS = 'installments';

    public function __construct(
        private readonly AdvanceLedger $ledger,
        private readonly EmployeeRoster $roster,
        private readonly PayrollInputs $inputs,
        private readonly BusinessRules $rules,
    ) {}

    /** @return numeric-string|null the kind's percentage; null = no limit */
    public function percent(string $kind): ?string
    {
        $value = $this->rules->all()["advance_limit_percent_{$kind}"] ?? '';

        return $value === '' ? null : Decimal::of($value, 'percent');
    }

    /**
     * What the employee may owe for an advance dated $date, and what is left of it: `base` is the pay the percentages apply to, `owed` what
     * the advances leave unpaid before the period holding $date deducts. Null when they are not employed on $date.
     *
     * @return array{date: string, base: numeric-string, owed: numeric-string, same_period: array{percent: numeric-string, limit: numeric-string, available: numeric-string}|null, installments: array{percent: numeric-string, limit: numeric-string, available: numeric-string}|null}|null
     */
    public function on(string $employeeId, string $date): ?array
    {
        $employee = $this->roster->find($employeeId, true) ?? throw new ModelNotFoundException;
        $type = Employment::typeOn($employee, $date);
        if ($type === null) {
            return null;
        }
        $period = Period::containing($type, $date);
        $base = $this->base($employee, $type, $period, $date);
        $owed = $this->ledger->balanceDueAt($employeeId, $period);
        $of = function (string $kind) use ($base, $owed): ?array {
            $percent = $this->percent($kind);
            if ($percent === null) {
                return null;
            }
            $limit = Money::round2(Money::div(Money::mul($base, $percent), '100'));
            $left = bcsub($limit, $owed, 6);

            return ['percent' => $percent, 'limit' => $limit, 'available' => bccomp($left, '0', 6) > 0 ? $left : '0.000000'];
        };

        return ['date' => $date, 'base' => Money::round6($base), 'owed' => $owed, 'same_period' => $of(self::SAME_PERIOD), 'installments' => $of(self::INSTALLMENTS)];
    }

    /**
     * What an advance of $kind dated $date puts over the limit, null when it fits. $extra is money not in the ledger yet (a request).
     *
     * @param  numeric-string  $extra
     * @return array{limit: numeric-string, owed: numeric-string}|null
     */
    public function exceeded(string $employeeId, string $date, string $kind, string $extra = '0'): ?array
    {
        if ($this->percent($kind) === null) {
            return null;
        }
        $on = $this->on($employeeId, $date);
        $limit = $on[$kind]['limit'] ?? null;
        if ($on === null || $limit === null) {
            return null;
        }
        $owed = bcadd($on['owed'], $extra, 6);

        return bccomp($owed, $limit, 6) > 0 ? ['limit' => $limit, 'owed' => $owed] : null;
    }

    /** The kind of a stored advance: same-period when all of it falls due in the pay period holding its date. */
    public function kindOf(EmployeeAdvance $advance): string
    {
        $last = AdvanceInstallment::where('advance_id', $advance->id)->max('due_date');
        if ($last === null) {
            return $advance->installments > 1 ? self::INSTALLMENTS : self::SAME_PERIOD;
        }
        $employee = $this->roster->find((string) $advance->employee_id, true) ?? throw new ModelNotFoundException;
        $type = Employment::typeOn($employee, (string) $advance->date) ?? EmployeeType::from(end($employee['types'])['type']);

        return (string) $last <= Period::containing($type, (string) $advance->date)->end ? self::SAME_PERIOD : self::INSTALLMENTS;
    }

    /** Whether moving an advance from $from to $to lowers its limit: the only plan change that is checked, so HR can always spread one out. */
    public function tightens(string $from, string $to): bool
    {
        $new = $from === $to ? null : $this->percent($to);
        $old = $this->percent($from);

        return $new !== null && ($old === null || bccomp($new, $old, 6) < 0);
    }

    /**
     * @param  array{limit: numeric-string, owed: numeric-string}  $over
     * @return array{limit: string, owed: string} the message's placeholders
     */
    public static function params(array $over): array
    {
        return ['limit' => Money::round2($over['limit']), 'owed' => Money::round2($over['owed'])];
    }

    /**
     * Monthly staff: salary + raise in force on $date. A day laborer: the daily wages of the days worked in the period up to $date.
     *
     * @param  array<string, mixed>  $employee
     * @return numeric-string
     */
    private function base(array $employee, EmployeeType $type, Period $period, string $date): string
    {
        if ($type !== EmployeeType::DayLaborer) {
            $pay = EffectiveDated::at($employee['pays'], $date);

            return Money::add(Decimal::of((string) ($pay['salary'] ?? '0'), 'salary'), Decimal::of((string) ($pay['raise'] ?? '0'), 'raise'));
        }
        $sum = '0';
        foreach ($this->inputs->forPeriod($period, [$employee])[(string) $employee['id']]['days'] as $day) {
            if ($day->date <= $date && in_array($day->state, ['work', 'open'], true)) {
                $sum = Money::add($sum, $day->wage ?? '0');
            }
        }

        return $sum;
    }
}
