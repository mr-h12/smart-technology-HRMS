<?php

namespace Tests\Feature;

use App\Modules\Attendance\Application\AttendanceLocks;
use App\Modules\Attendance\Domain\Period;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Payroll\Application\PayrollClose;
use App\Modules\Payroll\Application\PayrollPayouts;
use App\Modules\Payroll\Application\PayslipSource;
use App\Modules\Payroll\Domain\PayrollRefusal;
use App\Modules\Payroll\Domain\PayrollRefused;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollPayment;
use App\Support\Database\ConcurrencyConflict;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\PayoutFixtures;
use Tests\TestCase;

/** The Payroll read port of the payslip: the approved snapshot's lines and the active payments, never live data. */
final class PayslipSourceTest extends TestCase
{
    use PayoutFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->payoutSetUp();
    }

    private function source(): PayslipSource
    {
        return app(PayslipSource::class);
    }

    private function wrongState(callable $f): bool
    {
        try {
            $f();
        } catch (PayrollRefused $e) {
            return $e->reason === PayrollRefusal::WrongState;
        }

        return false;
    }

    public function test_open_closed_and_stale_snapshot_are_refused_with_wrong_state(): void
    {
        $id = $this->employee('engineer');
        $p = Period::startingAt(EmployeeType::Engineer, '2026-09-26');
        $this->assertTrue($this->wrongState(fn () => $this->source()->approved($p, 1)), 'open: no row');

        app(AttendanceLocks::class)->lock($p->group, $p->start, true);
        app(PayrollClose::class)->close($p, null);
        $this->assertTrue($this->wrongState(fn () => $this->source()->approved($p, $this->periodVersion($p))), 'closed');

        app(PayrollClose::class)->approve($p, $this->periodVersion($p));
        app(PayrollClose::class)->reopen($p, $this->periodVersion($p), 'fixture');
        app(PayrollClose::class)->close($p, $this->periodVersion($p));
        $this->assertTrue($this->wrongState(fn () => $this->source()->approved($p, $this->periodVersion($p))), 'reopened then closed: the first snapshot is stale');
        $this->assertNull($this->source()->currentNumber($this->periodId($p)));
        $this->assertNotNull($id);
    }

    public function test_version_mismatch_is_a_conflict(): void
    {
        [$p] = $this->payoutPeriod();

        $this->expectException(ConcurrencyConflict::class);
        DB::transaction(fn () => $this->source()->approved($p, $this->periodVersion($p) + 1));
    }

    public function test_returns_the_current_snapshot_lines_not_live_data(): void
    {
        [$p, $id] = $this->payoutPeriod('1234.500000');
        DB::table('employees')->where('id', $id)->update(['name_ar' => 'Changed-After-Approval']);

        $got = DB::transaction(fn () => $this->source()->approved($p, $this->periodVersion($p)));

        $this->assertSame($this->periodId($p), $got['period_id']);
        $this->assertSame(1, $got['number']);
        $this->assertSame(1, $this->source()->currentNumber($got['period_id']));
        $this->assertCount(1, $got['lines']);
        $this->assertSame($id, $got['lines'][0]['employee']['id']);
        $this->assertSame('Engineer-1', $got['lines'][0]['employee']['name_ar']);
        $this->assertSame('1234.500000', $got['lines'][0]['components']['net']['final']);
    }

    public function test_the_second_approval_is_the_current_snapshot(): void
    {
        [$p, $id] = $this->payoutPeriod('1000.000000');
        $this->reapprove($p, $id, '500');

        $got = DB::transaction(fn () => $this->source()->approved($p, $this->periodVersion($p)));

        $this->assertSame(2, $got['number']);
        $this->assertSame('500.000000', $got['lines'][0]['components']['net']['final']);
    }

    public function test_payments_returns_only_non_cancelled_rows_in_date_order_without_the_note(): void
    {
        [$p, $id, $ids] = $this->payoutPeriod('1000.000000', 2);
        $payouts = app(PayrollPayouts::class);
        $v = fn () => $this->periodVersion($p);
        $payouts->record($p, $v(), $id, '100', '2026-11-04', 'cash', 'secret-note-1');
        $payouts->record($p, $v(), $id, '200', '2026-11-02', 'bank_transfer', 'secret-note-2');
        $payouts->record($p, $v(), $id, '300', '2026-11-03', 'cash', 'cancelled-one');
        $payouts->record($p, $v(), $ids[1], '50', '2026-11-01', 'cash', null);
        $payouts->cancel($p, $v(), (string) PayrollPayment::where('note', 'cancelled-one')->value('id'), 'mistake');

        $payments = $this->source()->payments($this->periodId($p), [$id]);

        $this->assertSame([$id => [
            ['method' => 'bank_transfer', 'paid_on' => '2026-11-02'],
            ['method' => 'cash', 'paid_on' => '2026-11-04'],
        ]], $payments);
        $this->assertStringNotContainsString('secret', json_encode($payments));
        $this->assertSame([], $this->source()->payments($this->periodId($p), []));
    }

    public function test_empty_group_returns_no_lines(): void
    {
        $p = Period::startingAt(EmployeeType::Office, '2026-10-01');
        app(AttendanceLocks::class)->lock($p->group, $p->start, true);
        app(PayrollClose::class)->close($p, null);
        app(PayrollClose::class)->approve($p, $this->periodVersion($p));

        $got = DB::transaction(fn () => $this->source()->approved($p, $this->periodVersion($p)));

        $this->assertSame([], $got['lines']);
    }

    private function periodId(Period $p): string
    {
        return (string) DB::table('payroll_periods')->where(['employee_type' => $p->group->value, 'period_start' => $p->start])->value('id');
    }
}
