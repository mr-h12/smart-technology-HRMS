<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Application;

use App\Modules\Attendance\Domain\Period;
use App\Modules\Attendance\Infrastructure\PeriodGuard;
use App\Modules\Audit\Infrastructure\AuditLog;
use App\Modules\Identity\Application\Rbac\PermissionHolders;
use App\Modules\Notifications\Application\Notifier;
use App\Modules\Payroll\Domain\Component;
use App\Modules\Payroll\Domain\Money;
use App\Modules\Payroll\Domain\PayrollAuditEvents;
use App\Modules\Payroll\Domain\PayrollRefusal;
use App\Modules\Payroll\Domain\PayrollRefused;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollPeriod;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollSnapshot;
use App\Modules\Payroll\Infrastructure\PayrollGuard;
use App\Support\Database\ConcurrencyConflict;
use App\Support\Money\Decimal;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The state machine of one group's payroll period (design 2026-11-28): open, closed, approved. Approved is final: nothing leaves it
 * (owner, 2026-12-23). Transitions return nothing; the caller re-reads the sheet.
 */
final class PayrollClose
{
    public function __construct(private readonly PayrollSheet $sheet, private readonly Notifier $notifier, private readonly PermissionHolders $holders) {}

    /** HR closes an open period: the computed sheet is stored as a new snapshot. `$version` is null while the period has no row. */
    public function close(Period $p, ?int $version): void
    {
        try {
            DB::transaction(function () use ($p, $version): void {
                PeriodGuard::assertLocked($p);
                $this->transition($p, $version, 'open', 'closed', PayrollAuditEvents::CLOSED, function (PayrollPeriod $row) use ($p): array {
                    self::assertEnded($p);
                    $sheet = $this->sheet->compute($p);
                    self::assertDaysRecorded($p, $sheet['lines']);
                    self::assertNoNegativeNet($sheet['lines']);
                    $net = $sheet['totals'][Component::Net->value] ?? Money::round6('0');
                    $count = count($sheet['lines']);
                    $number = (int) PayrollSnapshot::where('payroll_period_id', $row->getKey())->max('number') + 1;
                    $snapshot = PayrollSnapshot::create([
                        'payroll_period_id' => $row->getKey(), 'number' => $number,
                        'data' => [...$sheet, 'line_count' => $count],
                        'closed_by' => Auth::id(), 'closed_at' => now(), 'outcome' => 'pending',
                    ]);
                    $this->notify('payroll_closed', 'payroll.approve.all', $p, $snapshot);

                    return ['number' => $number, 'net' => $net, 'line_count' => (string) $count];
                });
            });
        } catch (UniqueConstraintViolationException) {
            // A racing first close inserted the period row (or its snapshot number) first.
            throw new ConcurrencyConflict;
        }
    }

    /** HR takes a closed period back to open; the reason is optional. The snapshot is kept, marked stale. */
    public function withdraw(Period $p, int $version, ?string $reason): void
    {
        $this->decide($p, $version, 'closed', 'open', PayrollAuditEvents::WITHDRAWN, 'withdrawn', true, $reason === null || trim($reason) === '' ? null : trim($reason));
    }

    /** The CEO approves a closed period; the snapshot stays current. HR is notified. */
    /**
     * The snapshot ids among $ids still waiting for approval: their period is `closed` and each is its period's latest snapshot. The inbox's overdue check.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    public function stillAwaitingApproval(array $ids): array
    {
        return array_values(PayrollSnapshot::query()->from('payroll_snapshots as s')->join('payroll_periods as p', 'p.id', '=', 's.payroll_period_id')
            ->whereIn('s.id', $ids)->where('p.state', 'closed')
            ->whereRaw('s.number = (select max(x.number) from payroll_snapshots x where x.payroll_period_id = s.payroll_period_id)')
            ->pluck('s.id')->map(fn (mixed $id) => (string) $id)->all());
    }

    public function approve(Period $p, int $version): void
    {
        $this->decide($p, $version, 'closed', 'approved', PayrollAuditEvents::APPROVED, 'approved', false, null, 'payroll_approved');
    }

    /** The CEO sends a closed period back to open with a required reason; HR is notified with it. */
    public function refuse(Period $p, int $version, string $reason): void
    {
        $this->decide($p, $version, 'closed', 'open', PayrollAuditEvents::REFUSED, 'refused', true, $this->required($reason), 'payroll_refused');
    }

    /** The days to come would pay in full unrecorded: a period closes on its last day at the earliest (owner, 2026-12-24). */
    private static function assertEnded(Period $p): void
    {
        if (now('Africa/Cairo')->toDateString() < $p->end) {
            throw PayrollRefused::because(PayrollRefusal::PeriodNotEnded, ['date' => $p->end]);
        }
    }

    /**
     * No net below 0 passes, whatever made it, nor one a typed net hides: HR lowers the deduction itself (owner, 2026-12-24).
     *
     * @param  list<array<string, mixed>>  $lines
     */
    private static function assertNoNegativeNet(array $lines): void
    {
        self::refuseFor(PayrollRefusal::NegativeNet, array_filter($lines, fn (array $l) => bccomp(PayrollSheet::netOfComponents($l['components']), '0', 6) < 0
            || bccomp(Decimal::of((string) $l['components'][Component::Net->value]['final'], 'net'), '0', 6) < 0));
    }

    /**
     * A day with nothing recorded pays monthly staff in full, so each needs a presence, an absence or a leave first (owner, 2026-12-24).
     * It pays a day laborer nothing, so theirs pass.
     *
     * @param  list<array<string, mixed>>  $lines
     */
    private static function assertDaysRecorded(Period $p, array $lines): void
    {
        if ($p->group->isMonthly()) {
            self::refuseFor(PayrollRefusal::DaysMissing, array_filter($lines, fn (array $l) => in_array('missing', $l['flags'], true)));
        }
    }

    /** @param  array<array<string, mixed>>  $lines  the refused ones */
    private static function refuseFor(PayrollRefusal $reason, array $lines): void
    {
        if ($lines !== []) {
            throw PayrollRefused::because($reason, ['codes' => implode('، ', array_map(fn (array $l) => (string) $l['employee']['code'], $lines))]);
        }
    }

    private function required(string $reason): string
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('A reason is required.');
        }

        return trim($reason);
    }

    /** The decision on the period's current snapshot: outcome, decider, reason, and `stale_at` when the snapshot stops being current. */
    private function decide(Period $p, int $version, string $from, string $to, string $event, string $outcome, bool $stale, ?string $reason, ?string $notify = null): void
    {
        $this->transition($p, $version, $from, $to, $event, function (PayrollPeriod $row) use ($p, $outcome, $stale, $reason, $notify, $event): array {
            $snapshot = PayrollSnapshot::where('payroll_period_id', $row->getKey())->whereNull('stale_at')->orderByDesc('number')->firstOrFail();
            $snapshot->update([
                'outcome' => $outcome, 'decided_by' => Auth::id(), 'decided_at' => now(), 'decision_reason' => $reason,
                'stale_at' => $stale ? now() : null,
            ]);
            if ($notify !== null) {
                $this->notify($notify, 'payroll.close.all', $p, $snapshot, $reason === null ? [] : ['reason' => mb_substr($reason, 0, 500)]);
            }
            $extra = ['number' => $snapshot->number, ...($reason === null ? [] : ['reason' => $reason])];
            if ($event === PayrollAuditEvents::APPROVED) {
                $extra += ['net' => $snapshot->data['totals'][Component::Net->value] ?? Money::round6('0'), 'line_count' => (string) $snapshot->data['line_count']];
            }

            return $extra;
        });
    }

    /**
     * In-app notice to every holder of `$permission` except the actor. `data` never carries an amount.
     *
     * @param  array<string, mixed>  $extra
     */
    private function notify(string $type, string $permission, Period $p, PayrollSnapshot $s, array $extra = []): void
    {
        $data = ['group' => $p->group->value, 'period_start' => $p->start, 'number' => $s->number, ...$extra];
        foreach (array_diff($this->holders->userIds($permission), [(string) Auth::id()]) as $userId) {
            $this->notifier->notifyOnce($userId, $type, now('Africa/Cairo')->toDateString(), $data, (string) $s->getKey());
        }
    }

    /**
     * The frame every transition shares: payroll lock (exclusive), the row locked or created, the version (409 conflict), the state
     * (409 payroll_wrong_state), `$apply` (the snapshot work; returns audit extras), state and version + 1, the audit entry. Call it in the
     * caller's transaction, after any shared attendance lock. A period with no row is `open` at version null.
     *
     * @param  Closure(PayrollPeriod): array<string, mixed>  $apply
     */
    private function transition(Period $p, ?int $version, string $from, string $to, string $event, Closure $apply): void
    {
        DB::transaction(function () use ($p, $version, $from, $to, $event, $apply): void {
            PayrollGuard::exclusive($p);
            $key = ['employee_type' => $p->group->value, 'period_start' => $p->start];
            $row = PayrollPeriod::where($key)->lockForUpdate()->first();
            if ($row === null && $from !== 'open') {
                throw PayrollRefused::because(PayrollRefusal::WrongState);   // no row is open at version null: only close can leave it, and it alone creates the row
            }
            if ($row?->version !== $version) {
                throw new ConcurrencyConflict;
            }
            if (($row->state ?? 'open') !== $from) {
                throw PayrollRefused::because(PayrollRefusal::WrongState);
            }
            $row ??= PayrollPeriod::create([...$key, 'period_end' => $p->end, 'state' => 'open', 'version' => 0]);
            $old = ['state' => $row->state, 'version' => $row->version];
            $extra = $apply($row);
            $row->update(['state' => $to, 'version' => $row->version + 1]);
            AuditLog::record($event, 'payroll_periods', (string) $row->getKey(), $old, ['state' => $to, 'version' => $row->version, ...$extra]);
        });
    }
}
