<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Application;

use App\Modules\Attendance\Domain\Period;
use App\Modules\Audit\Infrastructure\AuditLog;
use App\Modules\Employees\Application\EmployeeRoster;
use App\Modules\Identity\Infrastructure\Eloquent\User;
use App\Modules\Payroll\Domain\Component;
use App\Modules\Payroll\Domain\Money;
use App\Modules\Payroll\Domain\PayrollAuditEvents;
use App\Modules\Payroll\Domain\PayrollRefusal;
use App\Modules\Payroll\Domain\PayrollRefused;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollPayment;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollPeriod;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollSnapshot;
use App\Modules\Payroll\Infrastructure\PayrollGuard;
use App\Support\Database\ConcurrencyConflict;
use App\Support\Database\IdempotencyKey;
use App\Support\Money\Decimal;
use Closure;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Payout (design 2026-11-28-payout). Read side: each line's paid, remaining and status, derived on read from `payroll_payments`
 * and the current snapshot, never stored (`serve`, `lineFor`, `dues`). PayrollSheet calls it, so it never calls PayrollSheet.
 * Write side: `record`, `recordBulk` and `cancel` insert or cancel payment rows inside `locked()`, which audits each one.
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
     * @param  bool  $onlyLines  count only these lines' payments (no strays)
     * @return array{lines: list<array<string, mixed>>, payout: array<string, mixed>}
     */
    public function serve(Period $p, string $state, array $lines, bool $onlyLines = false): array
    {
        $approved = $state === 'approved';
        $row = $this->row($p);
        $context = $this->context($row, null, $approved);
        if ($onlyLines) { // a filtered sheet: the paid figures, the method split and the strays follow its lines only
            $keep = array_flip(array_map(fn (array $l) => (string) $l['employee']['id'], $lines));
            $context['rows'] = $context['rows']->filter(fn (Collection $rows, string $id) => isset($keep[$id]));
        }
        $out = [];
        $blocks = [];
        foreach ($lines as $line) {
            $id = (string) $line['employee']['id'];
            $line['payout'] = $blocks[] = $this->block($context, $id, $approved ? self::dueOf(Decimal::of((string) $line['components'][Component::Net->value]['final'], 'net')) : null);
            $out[] = $line;
        }
        $onSheet = array_flip(array_map(fn (array $l) => (string) $l['employee']['id'], $lines));
        $strays = $context['rows']->filter(fn (Collection $rows, string $id) => ! isset($onSheet[$id]) && $rows->contains(fn (PayrollPayment $r) => $r->cancelled_at === null));
        $employees = $strays->isEmpty() ? [] : $this->roster->withArchived()->findMany(array_values($strays->keys()->all()), withTrashed: true);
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

    /**
     * Records one payment against the employee's line while the period is approved. The remaining is read after the period row is locked,
     * so two payers cannot overshoot; a retry with the same $key records nothing. Refusals: 404 (not a line of the current snapshot), `payment_exceeds_remaining`, `payroll_wrong_state`.
     *
     * @throws ValidationException
     */
    public function record(Period $p, ?int $version, string $employeeId, string $amount, string $paidOn, string $method, ?string $note, ?string $key = null): void
    {
        $this->locked($p, $version, true, function (PayrollPeriod $row) use ($p, $employeeId, $amount, $paidOn, $method, $note, $key): void {
            $this->validate($p, $amount, $paidOn, $method, $note);
            if (IdempotencyKey::replays(PayrollPayment::class, $key, ['payroll_period_id' => (string) $row->getKey(), 'employee_id' => $employeeId, 'amount' => $amount, 'paid_on' => $paidOn, 'method' => $method])) {
                return;
            }
            $due = $this->dues($p)[$employeeId] ?? throw new ModelNotFoundException;
            $remaining = $this->remaining($row, $employeeId, $due);
            $amount = Decimal::of($amount, 'amount');
            if (bccomp($amount, $remaining, 2) > 0 || bccomp($remaining, '0', 2) === 0) {
                throw PayrollRefused::because(PayrollRefusal::PaymentExceedsRemaining, [], [
                    ['field' => 'amount', 'code' => PayrollRefusal::PaymentExceedsRemaining->value, 'message' => 'employee_id='.$employeeId.' remaining='.$remaining],
                ]);
            }
            $this->insert($row, $this->currentSnapshot($row), $employeeId, $amount, $paidOn, $method, $note, $key);
        });
    }

    /**
     * Pays each listed employee's full remaining in one transaction (duplicates once). An id that is not a line of the current snapshot
     * refuses the whole call with 404, as every other refusal does; nothing is written then. Lines with nothing remaining are returned.
     *
     * @param  list<string>  $employeeIds
     * @return list<array{employee_id: string, reason: 'nothing_remaining'}>
     *
     * @throws ValidationException
     */
    public function recordBulk(Period $p, ?int $version, array $employeeIds, string $paidOn, string $method, ?string $note): array
    {
        $skipped = [];
        $this->locked($p, $version, true, function (PayrollPeriod $row) use ($p, $employeeIds, $paidOn, $method, $note, &$skipped): void {
            $this->validate($p, null, $paidOn, $method, $note);
            $dues = $this->dues($p);
            $snapshot = $this->currentSnapshot($row);
            $ids = array_values(array_unique($employeeIds));
            foreach ($ids as $id) {
                isset($dues[$id]) || throw new ModelNotFoundException;
            }
            foreach ($ids as $id) {
                $remaining = $this->remaining($row, $id, $dues[$id]);
                if (bccomp($remaining, '0', 2) === 0) {
                    $skipped[] = ['employee_id' => $id, 'reason' => 'nothing_remaining'];

                    continue;
                }
                $this->insert($row, $snapshot, $id, $remaining, $paidOn, $method, $note);
            }
        });

        return $skipped;
    }

    /**
     * What is still owed on a line, at 2 decimals: its due minus its active payments, never below zero.
     *
     * @param  numeric-string  $due
     * @return numeric-string
     */
    private function remaining(PayrollPeriod $row, string $employeeId, string $due): string
    {
        $paid = Money::sum(...PayrollPayment::where(['payroll_period_id' => $row->getKey(), 'employee_id' => $employeeId])->whereNull('cancelled_at')->pluck('amount')->map(fn ($a) => Decimal::of((string) $a, 'amount'))->all());

        return Money::round2(bccomp(Money::round2($due), Money::round2($paid), 2) > 0 ? Money::sub($due, $paid) : '0');
    }

    private function currentSnapshot(PayrollPeriod $row): PayrollSnapshot
    {
        return PayrollSnapshot::where('payroll_period_id', $row->getKey())->whereNull('stale_at')->firstOrFail();
    }

    /** @param  numeric-string  $amount */
    private function insert(PayrollPeriod $row, PayrollSnapshot $snapshot, string $employeeId, string $amount, string $paidOn, string $method, ?string $note, ?string $key = null): void
    {
        $payment = PayrollPayment::create([
            'payroll_period_id' => $row->getKey(), 'employee_id' => $employeeId, 'payroll_snapshot_id' => $snapshot->getKey(),
            'amount' => Money::round6($amount), 'paid_on' => $paidOn, 'method' => $method, 'note' => $note, 'idempotency_key' => $key,
        ]);
        AuditLog::record(PayrollAuditEvents::PAYMENT_RECORDED, 'payroll_payments', (string) $payment->getKey(), null, [
            'employee_id' => $employeeId, 'payroll_period_id' => (string) $row->getKey(), 'snapshot_number' => (string) $snapshot->number,
            'amount' => Money::round6($amount), 'paid_on' => $paidOn, 'method' => $method, 'note' => $note,
        ]);
    }

    /**
     * Cancels a payment of this period in any state: the row stays, the three cancel columns are set. Never bumps the period version.
     *
     * @throws ValidationException
     */
    public function cancel(Period $p, ?int $version, string $paymentId, string $reason): void
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => __('validation.between.string', ['attribute' => 'reason', 'min' => 1, 'max' => 500])]);
        }
        $this->locked($p, $version, false, function (PayrollPeriod $row) use ($paymentId, $reason): void {
            $payment = PayrollPayment::where('payroll_period_id', $row->getKey())->findOrFail($paymentId);
            if ($payment->cancelled_at !== null) {
                throw PayrollRefused::because(PayrollRefusal::PaymentCancelled);
            }
            $at = now();
            $payment->update(['cancelled_at' => $at, 'cancelled_by' => Auth::id(), 'cancel_reason' => $reason]);
            AuditLog::record(PayrollAuditEvents::PAYMENT_CANCELLED, 'payroll_payments', (string) $payment->getKey(), ['cancelled_at' => null], [
                'cancelled_at' => $at->toJSON(), 'cancelled_by' => (string) Auth::id(), 'cancel_reason' => $reason,
            ]);
        });
    }

    /**
     * The frame of every payment write, in one transaction: the shared payroll lock, the period row locked, the version (409 conflict),
     * then, for a record, the state (409 payroll_wrong_state; no row is wrong_state too). A cancel on a period with no row is 404.
     *
     * @param  Closure(PayrollPeriod): void  $work
     */
    private function locked(Period $p, ?int $version, bool $approvedOnly, Closure $work): void
    {
        DB::transaction(function () use ($p, $version, $approvedOnly, $work): void {
            PayrollGuard::shared($p);
            $row = PayrollPeriod::where(['employee_type' => $p->group->value, 'period_start' => $p->start])->lockForUpdate()->first();
            if ($row?->version !== $version) {
                throw new ConcurrencyConflict;
            }
            if ($approvedOnly) {
                PayrollGuard::assertApproved($p);
            }
            $row ?? throw new ModelNotFoundException;
            $work($row);
        });
    }

    private function validate(Period $p, ?string $amount, string $paidOn, string $method, ?string $note): void
    {
        $errors = [];
        if ($amount !== null && (preg_match('/^\d+(\.\d{1,2})?\z/', $amount) !== 1 || ! is_numeric($amount) || bccomp($amount, '0', 2) <= 0)) {
            $errors['amount'] = __('validation.regex', ['attribute' => 'amount']);
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $paidOn);
        if ($date === false || $date->format('Y-m-d') !== $paidOn || $paidOn < $p->start || $paidOn > now('Africa/Cairo')->toDateString()) {
            $errors['paid_on'] = __('validation.date', ['attribute' => 'paid_on']);
        }
        if (! in_array($method, ['cash', 'bank_transfer'], true)) {
            $errors['method'] = __('validation.in', ['attribute' => 'method']);
        }
        if ($note !== null && mb_strlen($note) > 500) {
            $errors['note'] = __('validation.max.string', ['attribute' => 'note', 'max' => 500]);
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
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
