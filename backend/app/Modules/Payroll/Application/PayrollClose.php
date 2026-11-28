<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Application;

use App\Modules\Attendance\Domain\Period;
use App\Modules\Attendance\Infrastructure\PeriodGuard;
use App\Modules\Audit\Infrastructure\AuditLog;
use App\Modules\Payroll\Domain\Component;
use App\Modules\Payroll\Domain\Money;
use App\Modules\Payroll\Domain\PayrollAuditEvents;
use App\Modules\Payroll\Domain\PayrollRefusal;
use App\Modules\Payroll\Domain\PayrollRefused;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollPeriod;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollSnapshot;
use App\Modules\Payroll\Infrastructure\PayrollGuard;
use App\Support\Database\ConcurrencyConflict;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** The state machine of one group's payroll period (design 2026-11-28): open, closed, approved. Transitions return nothing; the caller re-reads the sheet. */
final class PayrollClose
{
    public function __construct(private readonly PayrollSheet $sheet) {}

    /** HR closes an open period: the computed sheet is stored as a new snapshot. `$version` is null while the period has no row. */
    public function close(Period $p, ?int $version): void
    {
        try {
            DB::transaction(function () use ($p, $version): void {
                PeriodGuard::assertLocked($p);
                $this->transition($p, $version, 'open', 'closed', PayrollAuditEvents::CLOSED, function (PayrollPeriod $row) use ($p): array {
                    $sheet = $this->sheet->compute($p);
                    $net = $sheet['totals'][Component::Net->value] ?? Money::round6('0');
                    $count = count($sheet['lines']);
                    $number = (int) PayrollSnapshot::where('payroll_period_id', $row->getKey())->max('number') + 1;
                    PayrollSnapshot::create([
                        'payroll_period_id' => $row->getKey(), 'number' => $number,
                        'data' => [...$sheet, 'line_count' => $count],
                        'closed_by' => Auth::id(), 'closed_at' => now(), 'outcome' => 'pending',
                    ]);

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

    /** The CEO approves a closed period; the snapshot stays current. */
    public function approve(Period $p, int $version): void
    {
        $this->decide($p, $version, 'closed', 'approved', PayrollAuditEvents::APPROVED, 'approved', false, null);
    }

    /** The CEO sends a closed period back to open with a required reason. */
    public function refuse(Period $p, int $version, string $reason): void
    {
        $this->decide($p, $version, 'closed', 'open', PayrollAuditEvents::REFUSED, 'refused', true, $this->required($reason));
    }

    /** HR reopens an approved period with a required reason; the next close writes the next snapshot number. */
    public function reopen(Period $p, int $version, string $reason): void
    {
        $this->decide($p, $version, 'approved', 'open', PayrollAuditEvents::REOPENED, 'reopened', true, $this->required($reason));
    }

    private function required(string $reason): string
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('A reason is required.');
        }

        return trim($reason);
    }

    /** The decision on the period's current snapshot: outcome, decider, reason, and `stale_at` when the snapshot stops being current. */
    private function decide(Period $p, int $version, string $from, string $to, string $event, string $outcome, bool $stale, ?string $reason): void
    {
        $this->transition($p, $version, $from, $to, $event, function (PayrollPeriod $row) use ($outcome, $stale, $reason, $event): array {
            $snapshot = PayrollSnapshot::where('payroll_period_id', $row->getKey())->whereNull('stale_at')->orderByDesc('number')->firstOrFail();
            $snapshot->update([
                'outcome' => $outcome, 'decided_by' => Auth::id(), 'decided_at' => now(), 'decision_reason' => $reason,
                'stale_at' => $stale ? now() : null,
            ]);
            $extra = ['number' => $snapshot->number, ...($reason === null ? [] : ['reason' => $reason])];
            if ($event === PayrollAuditEvents::APPROVED) {
                $extra += ['net' => $snapshot->data['totals'][Component::Net->value] ?? Money::round6('0'), 'line_count' => (string) $snapshot->data['line_count']];
            }

            return $extra;
        });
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
