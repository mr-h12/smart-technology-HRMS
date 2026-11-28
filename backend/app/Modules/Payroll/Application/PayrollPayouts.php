<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Application;

use App\Modules\Attendance\Domain\Period;
use App\Modules\Employees\Application\EmployeeRoster;
use App\Modules\Identity\Infrastructure\Eloquent\User;
use App\Modules\Payroll\Domain\Component;
use App\Modules\Payroll\Domain\Money;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollPayment;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollPeriod;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollSnapshot;
use App\Support\Money\Decimal;
use Illuminate\Support\Collection;

/**
 * Payout, read side (design 2026-11-28-payout): each line's paid, remaining and status, derived on read from `payroll_payments`
 * and the current snapshot, never stored. PayrollSheet calls it, so it never calls PayrollSheet.
 */
final class PayrollPayouts
{
    public function __construct(private readonly EmployeeRoster $roster) {}

    /**
     * What the employee is owed for a final net: the net rounded half-up to 2 decimals, never below zero (decisions 7 and 11).
     *
     * @param  numeric-string  $net
     * @return numeric-string
     */
    public static function dueOf(string $net): string
    {
        $due = Money::round2($net);

        return Money::round6(bccomp($due, '0', 2) > 0 ? $due : '0');
    }

    /**
     * Employee id to due, from the period's current snapshot.
     *
     * @return array<string, numeric-string>
     */
    public function dues(Period $p): array
    {
        $row = $this->row($p);
        $data = $row === null ? null : PayrollSnapshot::where('payroll_period_id', $row->getKey())->whereNull('stale_at')->value('data');

        return $data === null ? [] : self::duesOf($data);
    }

    /**
     * Attaches `payout` to each line and appends a synthetic `not_in_sheet` line for every employee with an active payment who is not a
     * line of the sheet; the sheet's block totals them (decisions 9 and 13).
     *
     * @param  list<array<string, mixed>>  $lines  the sheet's lines, each with `employee.id` and `components.net.final`
     * @return array{lines: list<array<string, mixed>>, payout: array<string, mixed>}
     */
    public function serve(Period $p, string $state, array $lines): array
    {
        $approved = $state === 'approved';
        $row = $this->row($p);
        $context = $this->context($row, null, $approved);
        $out = [];
        $blocks = [];
        foreach ($lines as $line) {
            $id = (string) $line['employee']['id'];
            $line['payout'] = $blocks[] = $this->block($context, $id, $approved ? self::dueOf(Decimal::of((string) $line['components'][Component::Net->value]['final'], 'net')) : null);
            $out[] = $line;
        }
        $onSheet = array_flip(array_map(fn (array $l) => (string) $l['employee']['id'], $lines));
        $strays = $context['rows']->filter(fn (Collection $rows, string $id) => ! isset($onSheet[$id]) && $rows->contains(fn (PayrollPayment $r) => $r->cancelled_at === null));
        $employees = $strays->isEmpty() ? [] : $this->roster->withArchived()->findMany(array_values($strays->keys()->all()));
        $synthetic = [];
        foreach ($strays->keys() as $id) {
            $e = $employees[$id] ?? ['id' => $id, 'code' => 0, 'name_ar' => '', 'name_en' => null];
            $payout = $blocks[] = $this->block($context, (string) $id, $approved ? Money::round6('0') : null, true);
            $synthetic[] = ['employee' => ['id' => $id, 'code' => $e['code'], 'name_ar' => $e['name_ar'], 'name_en' => $e['name_en']], 'not_in_sheet' => true, 'payout' => $payout];
        }
        usort($synthetic, fn (array $a, array $b) => $a['employee']['code'] <=> $b['employee']['code']);

        return ['lines' => [...$out, ...$synthetic], 'payout' => $this->totals($context, $blocks, $approved)];
    }

    /**
     * One line's payout block (the employee endpoint).
     *
     * @return array<string, mixed>
     */
    public function lineFor(Period $p, string $state, string $employeeId, string $net): array
    {
        $approved = $state === 'approved';

        return $this->block($this->context($this->row($p), $employeeId, $approved), $employeeId, $approved ? self::dueOf(Decimal::of($net, 'net')) : null);
    }

    private function row(Period $p): ?PayrollPeriod
    {
        return PayrollPeriod::where(['employee_type' => $p->group->value, 'period_start' => $p->start])->first();
    }

    /**
     * The one payments query (grouped by employee, in paid order), the names and snapshot numbers it needs, and, while approved, the
     * due each earlier snapshot holding an active payment gave (each snapshot's data is read once).
     *
     * @return array<string, mixed> rows (Collection of payments by employee), numbers, names, current, earlier
     */
    private function context(?PayrollPeriod $row, ?string $employeeId, bool $approved): array
    {
        $payments = $row === null ? new Collection : PayrollPayment::where('payroll_period_id', $row->getKey())
            ->when($employeeId !== null, fn ($q) => $q->where('employee_id', $employeeId))
            ->orderBy('paid_on')->orderBy('created_at')->get();
        $snapshots = $payments->pluck('payroll_snapshot_id')->unique()->values()->all();
        $current = $approved && $snapshots !== [] ? PayrollSnapshot::where('payroll_period_id', $row?->getKey())->whereNull('stale_at')->value('id') : null;
        $earlierIds = $current === null ? [] : array_values(array_filter(array_unique($payments->whereNull('cancelled_at')->pluck('payroll_snapshot_id')->all()), fn ($id) => $id !== $current));
        $earlier = [];
        foreach ($earlierIds === [] ? [] : PayrollSnapshot::whereIn('id', $earlierIds)->get(['id', 'data']) as $s) {
            $earlier[(string) $s->id] = self::duesOf($s->data);
        }

        return [
            'rows' => $payments->groupBy('employee_id'),
            'numbers' => $snapshots === [] ? new Collection : PayrollSnapshot::whereIn('id', $snapshots)->pluck('number', 'id'),
            'names' => User::withTrashed()->whereIn('id', $payments->pluck('created_by')->merge($payments->pluck('cancelled_by'))->filter()->unique()->all())->pluck('name', 'id'),
            'current' => $current === null ? null : (string) $current,
            'earlier' => $earlier,
        ];
    }

    /**
     * @param  array<string, mixed>  $data  a snapshot's data
     * @return array<string, numeric-string>
     */
    private static function duesOf(array $data): array
    {
        $dues = [];
        foreach ($data['lines'] as $l) {
            $dues[(string) $l['employee']['id']] = self::dueOf(Decimal::of((string) $l['components'][Component::Net->value]['final'], 'net'));
        }

        return $dues;
    }

    /**
     * @param  array<string, mixed>  $c  context()
     * @param  numeric-string|null  $due  null outside approved
     * @return array<string, mixed>
     */
    private function block(array $c, string $employeeId, ?string $due, bool $notInSheet = false): array
    {
        /** @var Collection<int, PayrollPayment> $rows */
        $rows = $c['rows']->get($employeeId, new Collection);
        $active = $rows->whereNull('cancelled_at');
        $paid = Money::round6(Money::sum(...$active->map(fn (PayrollPayment $r) => Decimal::of((string) $r->amount, 'amount'))->all()));
        $user = fn (?string $id) => $id === null ? null : ['id' => $id, 'name' => (string) ($c['names'][$id] ?? '')];
        $payments = $rows->map(fn (PayrollPayment $r) => [
            'id' => (string) $r->id, 'amount' => Money::round6((string) $r->amount), 'paid_on' => $r->paid_on->toDateString(), 'method' => (string) $r->method, 'note' => $r->note,
            'snapshot_number' => (int) $c['numbers'][$r->payroll_snapshot_id], 'created_by' => $user($r->getAttribute('created_by')), 'created_at' => $r->getAttribute('created_at')?->toJSON(),
            'cancelled_at' => $r->cancelled_at?->toJSON(), 'cancelled_by' => $user($r->cancelled_by), 'cancel_reason' => $r->cancel_reason,
        ])->values()->all();
        if ($due === null) {
            return ['due' => null, 'paid' => $paid, 'remaining' => null, 'overpaid' => null, 'status' => null, 'has_difference' => false, 'payments' => $payments];
        }
        $cmp = bccomp(Money::round2($paid), Money::round2($due), 2);
        $status = match (true) {
            $cmp === 0 => 'paid',
            $cmp > 0 => 'overpaid',
            bccomp($paid, '0', 2) === 0 => 'unpaid',
            default => 'partial',
        };
        $difference = $notInSheet || ($status !== 'paid' && $active->contains(
            fn (PayrollPayment $r) => (string) $r->payroll_snapshot_id !== $c['current']
                && bccomp(Money::round2($c['earlier'][(string) $r->payroll_snapshot_id][$employeeId] ?? '0'), Money::round2($due), 2) !== 0,
        ));

        return [
            'due' => $due, 'paid' => $paid,
            'remaining' => Money::round6($cmp < 0 ? Money::sub($due, $paid) : '0'),
            'overpaid' => Money::round6($cmp > 0 ? Money::sub($paid, $due) : '0'),
            'status' => $status, 'has_difference' => $difference, 'payments' => $payments,
        ];
    }

    /**
     * @param  array<string, mixed>  $c  context()
     * @param  list<array<string, mixed>>  $blocks  every line's block, synthetic ones included
     * @return array<string, mixed>
     */
    private function totals(array $c, array $blocks, bool $approved): array
    {
        $sum = fn (string $key) => Money::round6(Money::sum(...array_column($blocks, $key)));
        $byMethod = ['cash' => '0', 'bank_transfer' => '0'];
        foreach ($c['rows']->flatten(1)->whereNull('cancelled_at') as $r) {
            $byMethod[(string) $r->method] = Money::add($byMethod[(string) $r->method], Decimal::of((string) $r->amount, 'amount'));
        }
        $count = fn (string $status) => count(array_filter($blocks, fn (array $b) => $b['status'] === $status));

        return [
            'due' => $approved ? $sum('due') : null, 'paid' => $sum('paid'), 'remaining' => $approved ? $sum('remaining') : null, 'overpaid' => $approved ? $sum('overpaid') : null,
            'by_method' => array_map(Money::round6(...), $byMethod),
            'lines_unpaid' => $approved ? $count('unpaid') : null, 'lines_partial' => $approved ? $count('partial') : null,
            'lines_difference' => $approved ? count(array_filter($blocks, fn (array $b) => $b['has_difference'])) : null,
        ];
    }
}
