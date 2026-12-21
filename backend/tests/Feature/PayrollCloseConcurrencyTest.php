<?php

namespace Tests\Feature;

use App\Modules\Attendance\Application\AttendanceLocks;
use App\Modules\Attendance\Domain\AttendanceRefused;
use App\Modules\Attendance\Domain\Period;
use App\Modules\Attendance\Infrastructure\PeriodGuard;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Payroll\Application\PayrollClose;
use App\Modules\Payroll\Domain\PayrollRefused;
use App\Modules\Payroll\Infrastructure\PayrollGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/** Attendance reopen against payroll freeze (design 2026-11-28, "Locking"). */
class PayrollCloseConcurrencyTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cairo('2026-11-05 10:00');
        $this->signIn('hr');
        $this->leaveTypes();
        $this->employee('engineer');
        $this->relock();
    }

    private function p(): Period
    {
        return Period::startingAt(EmployeeType::Engineer, '2026-09-26');
    }

    private function relock(): void
    {
        app(AttendanceLocks::class)->lock(EmployeeType::Engineer, '2026-09-26', true);
    }

    private function reopen(): void
    {
        app(AttendanceLocks::class)->reopen(EmployeeType::Engineer, '2026-09-26', 'fix');
    }

    private function payroll(): PayrollClose
    {
        return app(PayrollClose::class);
    }

    public function test_attendance_reopen_refused_while_payroll_closed_and_while_approved(): void
    {
        $this->payroll()->close($this->p(), null);
        foreach (['closed', 'approved'] as $state) {
            if ($state === 'approved') {
                $this->payroll()->approve($this->p(), 1);
            }
            try {
                $this->reopen();
                $this->fail('expected a refusal in '.$state);
            } catch (PayrollRefused $e) {
                $this->assertSame('payroll_period_closed', $e->reason->value);
            }
        }
        $this->assertTrue(PeriodGuard::isLocked($this->p()));
    }

    public function test_attendance_reopen_allowed_after_withdraw_refuse_and_reopen(): void
    {
        $this->payroll()->close($this->p(), null);
        $this->payroll()->withdraw($this->p(), 1, null);
        $this->reopen();
        $this->relock();

        $this->payroll()->close($this->p(), 2);
        $this->payroll()->refuse($this->p(), 3, 'no');
        $this->reopen();
        $this->relock();

        $this->payroll()->close($this->p(), 4);
        $this->payroll()->approve($this->p(), 5);
        $this->payroll()->reopen($this->p(), 6, 'again');
        $this->reopen();
        $this->assertFalse(PeriodGuard::isLocked($this->p()));
    }

    /**
     * Proves both orders by sequencing (a blocking advisory wait inside one PHP process would hang), and the contention itself: while
     * this transaction holds a key exclusive, a second connection cannot take it shared, which is what makes the other side wait.
     * It does not run two requests truly in parallel.
     */
    public function test_close_racing_reopen_serializes(): void
    {
        // (a) the reopen commits first: close then sees the lock gone.
        $this->reopen();
        try {
            $this->payroll()->close($this->p(), null);
            $this->fail('expected period_not_locked');
        } catch (AttendanceRefused $e) {
            $this->assertSame('period_not_locked', $e->reason->value);
        }

        // (b) close commits first: the reopen is refused 423.
        $this->relock();
        $this->payroll()->close($this->p(), null);
        try {
            $this->reopen();
            $this->fail('expected payroll_period_closed');
        } catch (PayrollRefused $e) {
            $this->assertSame('payroll_period_closed', $e->reason->value);
        }

        // Contention: keys held exclusive here are refused to a second connection; another period's key is free.
        config(['database.connections.racer' => config('database.connections.'.config('database.default'))]);
        $racer = DB::connection('racer');
        try {
            PeriodGuard::exclusive($this->p());
            PayrollGuard::exclusive($this->p());
            $racer->beginTransaction();
            foreach (['attendance:engineer:2026-09-26', 'payroll:engineer:2026-09-26'] as $key) {
                $this->assertFalse($racer->selectOne('select pg_try_advisory_xact_lock_shared(hashtextextended(?, 0)) as ok', [$key])->ok, $key);
            }
            $this->assertTrue($racer->selectOne("select pg_try_advisory_xact_lock_shared(hashtextextended('attendance:engineer:2026-10-26', 0)) as ok")->ok);
        } finally {
            $racer->rollBack();
            DB::purge('racer');
        }
    }
}
