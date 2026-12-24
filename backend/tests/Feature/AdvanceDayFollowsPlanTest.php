<?php

namespace Tests\Feature;

use App\Modules\Payroll\Application\AdvanceLedger;
use App\Modules\Payroll\Application\AdvanceWrites;
use App\Modules\Payroll\Infrastructure\Eloquent\EmployeeAdvance;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollOverride;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/** A day advance's installment plan follows its day (spec 2026-11-28, "The plan follows the day"): through the real day editor endpoints. */
class AdvanceDayFollowsPlanTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    private const DATE = '2026-10-18';

    private string $site;

    private string $e;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cairo('2026-10-27 12:00');
        $this->signIn('hr');
        $this->leaveTypes();
        $this->site = $this->workSite();
        $this->e = $this->employee('engineer');
    }

    private function save(string $amount, ?int $version): TestResponse
    {
        return $this->putDay($this->e, self::DATE, ['version' => $version, 'site_id' => $this->site, 'in_time' => '08:00', 'out_time' => '17:00', 'advance_amount' => $amount]);
    }

    private function bulk(array $row): TestResponse
    {
        return $this->postJson('/api/v1/attendance/days/bulk', ['date' => self::DATE, 'rows' => [['employee_id' => $this->e, ...$row]]]);
    }

    private function clear(int $version): TestResponse
    {
        return $this->deleteJson("/api/v1/attendance/days/{$this->e}/".self::DATE."?version={$version}");
    }

    /** A day advance of 90 in 3 installments, and the repayment of 10 if asked. */
    private function planned(bool $repaid = false): void
    {
        $this->save('90', null)->assertOk();
        app(AdvanceWrites::class)->setPlan($this->e, null, self::DATE, 3, null);
        $repaid && app(AdvanceWrites::class)->addRepayment($this->e, null, self::DATE, '2026-10-20', '10', null);
    }

    private function planRows(): int
    {
        return EmployeeAdvance::where(['employee_id' => $this->e, 'source' => 'day'])->count();
    }

    /** HR overrode the day advance's engineer period to the whole 90. */
    private function overridden(): void
    {
        $this->save('90', null)->assertOk();
        PayrollOverride::create(['employee_id' => $this->e, 'employee_type' => 'engineer', 'period_start' => '2026-09-26', 'component' => 'advances', 'amount' => '90', 'reason' => 'x', 'computed_at_override' => '90']);
    }

    public function test_lowering_a_day_advance_below_its_override_is_422_and_changes_nothing(): void
    {
        $this->overridden();

        $this->save('50', 1)->assertStatus(422)->assertJsonPath('error.code', 'advances_override_exceeds_balance');

        $this->assertSame('90.000000', DB::table('attendance_days')->where('employee_id', $this->e)->value('advance_amount'));
        $this->save('90', 1)->assertOk();
    }

    public function test_clearing_a_day_advance_below_its_override_is_422(): void
    {
        $this->overridden();

        $this->clear(1)->assertStatus(422)->assertJsonPath('error.code', 'advances_override_exceeds_balance');
        $this->assertSame(1, DB::table('attendance_days')->where('employee_id', $this->e)->count());
    }

    public function test_bulk_lowering_below_an_override_is_the_422_not_a_500(): void
    {
        $this->overridden();

        $this->bulk(['version' => 1, 'site_id' => $this->site, 'in_time' => '08:00', 'out_time' => '17:00', 'advance_amount' => '50'])
            ->assertStatus(422)->assertJsonPath('error.code', 'advances_override_exceeds_balance');
    }

    public function test_lowering_a_day_advance_below_what_was_deducted_and_repaid_is_422(): void
    {
        $this->planned();   // 30 is deducted for October
        app(AdvanceWrites::class)->addRepayment($this->e, null, self::DATE, '2026-10-27', '60', null);

        // 60 in 3 deducts 20 for October, and 60 came in after it
        $this->save('60', 1)->assertStatus(422)->assertJsonPath('error.code', 'advance_overpaid');
        $this->assertSame('90.000000', DB::table('attendance_days')->where('employee_id', $this->e)->value('advance_amount'));
    }

    public function test_the_schedule_follows_a_changed_amount(): void
    {
        $this->planned();

        $this->save('120', 1)->assertOk();

        $this->assertSame(1, $this->planRows());
        $this->assertSame('120.000000', app(AdvanceLedger::class)->ledger($this->e, '2026-10-27')['advances'][0]['amount']);
    }

    public function test_clearing_the_day_drops_the_plan_row_and_audits_it(): void
    {
        $this->planned();

        $this->clear(1)->assertOk();

        $this->assertSame(0, $this->planRows());
        $row = DB::table('employee_advances')->where('employee_id', $this->e)->first();
        $this->assertNotNull($row->deleted_at);
        $this->assertSame('حُذفت السلفة من اليوم', $row->delete_reason);
        $this->assertTrue(DB::table('audit_log')->where(['entity_type' => 'employee_advances', 'entity_id' => $row->id, 'event' => 'DELETED'])->exists());
    }

    public function test_emptying_the_advance_on_the_day_drops_the_plan_row(): void
    {
        $this->planned();

        $this->putDay($this->e, self::DATE, ['version' => 1, 'site_id' => $this->site, 'in_time' => '08:00', 'out_time' => '17:00'])->assertOk();

        $this->assertSame(0, $this->planRows());
    }

    public function test_clearing_a_day_whose_plan_has_repayments_is_409_and_changes_nothing(): void
    {
        $this->planned(true);

        $this->clear(1)->assertStatus(409)->assertJsonPath('error.code', 'advance_has_repayments');

        $this->assertSame(1, $this->planRows());
        $this->save('90', 1)->assertOk();   // the day is still there
    }

    public function test_lowering_the_amount_below_the_repayments_is_409_and_above_passes(): void
    {
        $this->planned(true);

        $this->save('5', 1)->assertStatus(409)->assertJsonPath('error.code', 'advance_has_repayments');
        $this->save('10', 1)->assertOk();
        $this->assertSame(1, $this->planRows());
    }

    public function test_emptying_the_advance_with_repayments_is_409(): void
    {
        $this->planned(true);

        $this->putDay($this->e, self::DATE, ['version' => 1, 'site_id' => $this->site, 'in_time' => '08:00', 'out_time' => '17:00'])
            ->assertStatus(409)->assertJsonPath('error.code', 'advance_has_repayments');
    }

    public function test_bulk_aborts_whole_with_the_same_409_and_writes_nothing(): void
    {
        $this->planned(true);
        $other = $this->employee('engineer');

        $this->postJson('/api/v1/attendance/days/bulk', ['date' => self::DATE, 'rows' => [
            ['employee_id' => $other, 'site_id' => $this->site, 'version' => null],
            ['employee_id' => $this->e, 'version' => 1, 'clear' => true],
        ]])->assertStatus(409)->assertJsonPath('error.code', 'advance_has_repayments');

        $this->assertSame(0, DB::table('attendance_days')->where('employee_id', $other)->count());
        $this->assertSame(1, $this->planRows());
    }

    public function test_bulk_and_save_with_a_lowered_amount_reach_the_same_refusal(): void
    {
        $this->planned(true);

        $this->bulk(['version' => 1, 'site_id' => $this->site, 'advance_amount' => '5'])->assertStatus(409)->assertJsonPath('error.code', 'advance_has_repayments');
    }

    public function test_a_day_with_no_plan_never_gets_one_and_clearing_it_is_free(): void
    {
        $this->save('90', null)->assertOk();
        $this->save('50', 1)->assertOk();
        $this->assertSame(0, $this->planRows());

        $this->clear(2)->assertOk();
        $this->assertSame(0, $this->planRows());
    }

    public function test_a_lock_restoring_a_cleared_day_does_not_trip_it(): void
    {
        $friday = '2026-10-02';
        $this->putDay($this->e, $friday, ['version' => null, 'site_id' => $this->site, 'in_time' => '08:00', 'out_time' => '17:00', 'advance_amount' => '40'])->assertOk();
        $this->deleteJson("/api/v1/attendance/days/{$this->e}/{$friday}?version=1")->assertOk();

        $this->postJson('/api/v1/attendance/locks', ['group' => 'engineer', 'period_start' => '2026-09-26', 'confirm_missing' => true])->assertCreated();

        $this->getJson("/api/v1/attendance/days/{$this->e}/{$friday}")->assertJsonPath('data.source', 'derived')->assertJsonPath('data.advance_amount', null);
    }
}
