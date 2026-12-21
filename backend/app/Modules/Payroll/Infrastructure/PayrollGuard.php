<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Infrastructure;

use App\Modules\Attendance\Domain\Period;
use App\Modules\Payroll\Domain\PayrollRefusal;
use App\Modules\Payroll\Domain\PayrollRefused;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollPeriod;
use Illuminate\Support\Facades\DB;

/** Writes that would change a closed payroll take the period's advisory lock shared; a transition takes it exclusive. */
final class PayrollGuard
{
    /** The shared lock alone: a payment write that needs a state check of its own. Released at the caller's commit. */
    public static function shared(Period $p): void
    {
        DB::select('select pg_advisory_xact_lock_shared(hashtextextended(?, 0))', [self::key($p)]);
    }

    /** Call inside the caller's transaction: the lock is released at its commit. */
    public static function assertOpen(Period $p): void
    {
        self::shared($p);
        if (self::isFrozen($p)) {
            throw PayrollRefused::because(PayrollRefusal::PeriodClosed, [], [
                ['field' => 'period', 'code' => PayrollRefusal::PeriodClosed->value, 'message' => $p->group->value.' '.$p->start],
            ]);
        }
    }

    /** Payments are recorded only while approved: shared lock, then a fresh query; any other state, or no row, is `payroll_wrong_state`. */
    public static function assertApproved(Period $p): void
    {
        self::shared($p);
        if (! PayrollPeriod::where(['employee_type' => $p->group->value, 'period_start' => $p->start, 'state' => 'approved'])->exists()) {
            throw PayrollRefused::because(PayrollRefusal::WrongState);
        }
    }

    /** The transition's form: waits for every open write on the period and blocks new ones until the caller's transaction ends. */
    public static function exclusive(Period $p): void
    {
        DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [self::key($p)]);
    }

    /** Closed or approved; a fresh query, never cached. */
    public static function isFrozen(Period $p): bool
    {
        return PayrollPeriod::where(['employee_type' => $p->group->value, 'period_start' => $p->start])->whereIn('state', ['closed', 'approved'])->exists();
    }

    private static function key(Period $p): string
    {
        return 'payroll:'.$p->group->value.':'.$p->start;
    }
}
