<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Application;

use App\Modules\Attendance\Domain\Period;
use App\Modules\Employees\Application\EmployeeRoster;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Payroll\Infrastructure\Eloquent\InsuranceTypeAmount;
use App\Modules\Payroll\Infrastructure\PayrollGuard;
use App\Support\Money\Decimal;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/** The monthly insurance deduction per employee type (calculations §5), dated from the first day of a payroll period. */
final class InsuranceAmounts
{
    public const TYPES = [EmployeeType::Office, EmployeeType::Engineer, EmployeeType::PermanentWorker];

    public function __construct(private readonly EmployeeRoster $roster) {}

    /** @return numeric-string|null the type's amount in force for the period; null before the first one */
    public function inForce(Period $p): ?string
    {
        $amount = InsuranceTypeAmount::where('employee_type', $p->group->value)->where('effective_from', '<=', $p->start)
            ->orderByDesc('effective_from')->first()?->getAttribute('amount');

        return $amount === null ? null : Decimal::of((string) $amount, 'amount');
    }

    /**
     * Each type's amounts, newest first, and its employees today: how many have an insurance number (they take the amount, unless their
     * pay has its own) and how many have none (nothing is deducted by type).
     *
     * @return list<array{type: string, insured: int, uninsured: int, amounts: list<array{effective_from: string, amount: string}>}>
     */
    public function all(): array
    {
        $today = now('Africa/Cairo')->toDateString();
        $rows = InsuranceTypeAmount::orderByDesc('effective_from')->get()->groupBy('employee_type');

        return array_map(function (EmployeeType $type) use ($today, $rows): array {
            $insured = array_column($this->roster->allOfType($type, $today, $today), 'insured');

            return [
                'type' => $type->value,
                'insured' => count(array_filter($insured)),
                'uninsured' => count($insured) - count(array_filter($insured)),
                'amounts' => array_values($rows->get($type->value, collect())->map(fn (InsuranceTypeAmount $r) => [
                    'effective_from' => (string) $r->getAttribute('effective_from'), 'amount' => (string) $r->getAttribute('amount'),
                ])->all()),
            ];
        }, self::TYPES);
    }

    /**
     * Sets the type's amount from the payroll period starting on $from, until its next dated amount; the same period again replaces it.
     * A closed payroll it would change refuses (423), so a reopened month never recomputes with an amount set after its close.
     *
     * @param  numeric-string  $amount
     *
     * @throws ValidationException when $from is not the start of a period from PayrollInputs::FIXED_INSURANCE_FROM on
     */
    public function set(EmployeeType $type, string $from, string $amount): void
    {
        try {
            $p = Period::startingAt($type, $from);
        } catch (InvalidArgumentException) {
            $p = null;
        }
        if ($p === null || $from < PayrollInputs::FIXED_INSURANCE_FROM) {
            throw ValidationException::withMessages(['effective_from' => __('errors.insurance_from_not_period_start')]);
        }
        $save = fn () => DB::transaction(function () use ($type, $p, $from, $amount): void {
            $rows = fn () => InsuranceTypeAmount::where('employee_type', $type->value);
            $next = $rows()->where('effective_from', '>', $from)->min('effective_from');
            $today = now('Africa/Cairo')->toDateString();
            for ($q = $p; $q->start <= $today && ($next === null || $q->start < $next); $q = $q->next()) {
                PayrollGuard::assertOpen($q);
            }
            $row = $rows()->where('effective_from', $from)->lockForUpdate()->first() ?? new InsuranceTypeAmount(['employee_type' => $type->value, 'effective_from' => $from]);
            $row->setAttribute('amount', $amount);
            $row->save();
        });
        try {
            $save();
        } catch (UniqueConstraintViolationException) {
            $save();   // a racing first save of the same period won: this one updates it
        }
    }
}
