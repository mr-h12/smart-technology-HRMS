<?php

namespace Tests\Feature;

use App\Modules\Attendance\Application\AttendanceLocks;
use App\Modules\Attendance\Domain\Period;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Payroll\Application\AdvanceWrites;
use App\Modules\Payroll\Application\PayrollClose;
use App\Modules\Payroll\Infrastructure\Eloquent\AdvanceRepayment;
use App\Modules\Payroll\Infrastructure\Eloquent\EmployeeAdvance;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollPeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/** Ledger writes and day-advance edits follow the payroll lock, not the attendance lock (design 2026-11-28, "Write guards"). */
class PayrollFrozenAdvancesTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    private const BASE = '/api/v1/advances';

    private string $site;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cairo('2026-12-05 10:00');
        $this->signIn('hr');
        $this->leaveTypes();
        $this->site = $this->workSite();
    }

    private function freeze(string $start, EmployeeType $type = EmployeeType::Office): Period
    {
        $p = Period::startingAt($type, $start);
        app(AttendanceLocks::class)->lock($p->group, $p->start, true);
        app(PayrollClose::class)->close($p, null);

        return $p;
    }

    private function refusedClosed(TestResponse $r, string $period): void
    {
        $r->assertStatus(423)->assertJsonPath('error.code', 'payroll_period_closed')->assertJsonPath('error.details.0.message', $period);
    }

    /** @return array{string, string, string} employee, advance (90 in 3 from Oct), repayment of 10 dated in Oct */
    private function owing(): array
    {
        $e = $this->employee('office');
        $w = app(AdvanceWrites::class);
        $a = $w->addAdvance($e, '2026-10-10', '90', 3, null)['advances'][0]['id'];
        $r = $w->addRepayment($e, $a, null, '2026-10-20', '10', null)['repayments'][0]['id'];
        $w->addAdvance($e, '2026-10-11', '20', 1, 'plain');   // no repayments: deletable

        return [$e, $a, $r];
    }

    /** @return array<string, array{string}> */
    public static function writes(): array
    {
        return ['add' => ['add'], 'plan' => ['plan'], 'repay' => ['repay'], 'delete advance' => ['deleteAdvance'], 'delete repayment' => ['deleteRepayment']];
    }

    #[DataProvider('writes')]
    public function test_ledger_writes_refused_when_the_altered_period_is_payroll_frozen(string $how): void
    {
        [$e, $a, $r] = $this->owing();
        $this->freeze('2026-09-26');
        $url = self::BASE."/employees/{$e}";
        $plain = EmployeeAdvance::where('note', 'plain')->value('id');
        $before = [EmployeeAdvance::count(), AdvanceRepayment::count()];

        $res = match ($how) {
            'add' => $this->postJson("{$url}/advances", ['idempotency_key' => fake()->uuid(), 'date' => '2026-10-12', 'amount' => '30', 'installments' => 1]),
            'plan' => $this->putJson("{$url}/plan", ['advance_id' => $a, 'installments' => 2, 'version' => 1]),
            'repay' => $this->postJson("{$url}/repayments", ['idempotency_key' => fake()->uuid(), 'advance_id' => $a, 'date' => '2026-10-25', 'amount' => '5']),
            'deleteAdvance' => $this->deleteJson("{$url}/advances/{$plain}", ['reason' => 'x', 'version' => 1]),
            'deleteRepayment' => $this->deleteJson("{$url}/repayments/{$r}", ['reason' => 'x', 'version' => 1]),
        };

        $this->refusedClosed($res, 'office 2026-09-26');
        $this->assertSame($before, [EmployeeAdvance::count(), AdvanceRepayment::count()]);
        $this->assertSame([3, 1], [EmployeeAdvance::find($a)->installments, EmployeeAdvance::find($a)->version]);
    }

    public function test_ledger_write_allowed_when_attendance_is_locked_but_payroll_is_open(): void
    {
        $e = $this->employee('office');
        $a = app(AdvanceWrites::class)->addAdvance($e, '2026-10-10', '90', 3, null)['advances'][0]['id'];
        app(AttendanceLocks::class)->lock(EmployeeType::Office, '2026-09-26', true);

        $this->putJson(self::BASE."/employees/{$e}/plan", ['advance_id' => $a, 'installments' => 2, 'version' => 1])->assertOk();
    }

    public function test_ledger_write_allowed_after_withdraw(): void
    {
        $e = $this->employee('office');
        $a = app(AdvanceWrites::class)->addAdvance($e, '2026-10-10', '90', 3, null)['advances'][0]['id'];
        $p = $this->freeze('2026-09-26');
        app(PayrollClose::class)->withdraw($p, PayrollPeriod::sole()->version, null);

        $this->putJson(self::BASE."/employees/{$e}/plan", ['advance_id' => $a, 'installments' => 2, 'version' => 1])->assertOk();
    }

    private const DATE = '2026-10-18';

    /** An engineer's day advance of 90 in 3 installments (periods starting 09-26, 10-26, 11-26). */
    private function planned(): string
    {
        $e = $this->employee('engineer');
        $this->putDay($e, self::DATE, ['version' => null, 'site_id' => $this->site, 'in_time' => '08:00', 'out_time' => '17:00', 'advance_amount' => '90'])->assertOk();
        app(AdvanceWrites::class)->setPlan($e, null, self::DATE, 3, null);

        return $e;
    }

    private function editDay(string $e, string $amount, int $version): TestResponse
    {
        return $this->putDay($e, self::DATE, ['version' => $version, 'site_id' => $this->site, 'in_time' => '08:00', 'out_time' => '17:00', 'advance_amount' => $amount]);
    }

    public function test_day_advance_amount_edit_with_a_plan_altering_a_later_frozen_period_is_423_naming_it(): void
    {
        $e = $this->planned();
        $this->freeze('2026-10-26', EmployeeType::Engineer);

        $this->refusedClosed($this->editDay($e, '120', 1), 'engineer 2026-10-26');
    }

    public function test_day_edit_without_a_plan_is_unaffected_by_a_frozen_later_period(): void
    {
        $e = $this->employee('engineer');
        $this->putDay($e, self::DATE, ['version' => null, 'site_id' => $this->site, 'in_time' => '08:00', 'out_time' => '17:00', 'advance_amount' => '90'])->assertOk();
        $this->freeze('2026-10-26', EmployeeType::Engineer);

        $this->editDay($e, '120', 1)->assertOk();
    }

    public function test_refused_write_leaves_the_ledger_and_the_day_unchanged(): void
    {
        $e = $this->planned();
        $this->freeze('2026-10-26', EmployeeType::Engineer);

        $this->editDay($e, '120', 1)->assertStatus(423);

        $this->assertSame('90.000000', DB::table('attendance_days')->where('employee_id', $e)->value('advance_amount'));
        $this->assertSame(1, DB::table('attendance_days')->where('employee_id', $e)->value('version'));
        $this->assertSame([3, 1], [EmployeeAdvance::sole()->installments, EmployeeAdvance::sole()->version]);
    }
}
