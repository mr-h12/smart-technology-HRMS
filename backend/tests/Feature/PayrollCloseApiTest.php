<?php

namespace Tests\Feature;

use App\Modules\Attendance\Application\AttendanceLocks;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Payroll\Application\AdvanceLedger;
use App\Modules\Payroll\Application\AdvanceWrites;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/** The period close API (design 2026-11-28, "API"). */
class PayrollCloseApiTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    private const URL = '/api/v1/payroll/engineer/2026-09-26';

    private string $employee;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cairo('2026-11-05 10:00');
        $this->signIn('hr');
        $this->leaveTypes();
        $this->employee = $this->employee('engineer');
        app(AttendanceLocks::class)->lock(EmployeeType::Engineer, '2026-09-26', true);
    }

    private function as(string $role): void
    {
        $this->actingAs($this->makeUser($role), 'api');
    }

    public function test_each_route_403s_without_its_permission_and_for_a_site_manager(): void
    {
        $writes = [
            'close' => ['version' => null], 'withdraw' => ['version' => 1],
            'approve' => ['version' => 1], 'refuse' => ['version' => 1, 'reason' => 'x'],
        ];
        $this->as('hr');
        foreach (['approve', 'refuse'] as $r) {
            $this->postJson(self::URL."/$r", $writes[$r])->assertForbidden();
        }
        $this->as('ceo');
        foreach (['close', 'withdraw'] as $r) {
            $this->postJson(self::URL."/$r", $writes[$r])->assertForbidden();
        }
        $this->putJson(self::URL."/employees/{$this->employee}/entry", ['note' => 'x'])->assertForbidden();
        $this->actingAs($this->managerOf($this->workSite()), 'api');
        foreach ($writes as $r => $body) {
            $this->postJson(self::URL."/$r", $body)->assertForbidden()->assertJsonPath('error.code', 'permission_denied');
        }
    }

    public function test_ceo_can_get_the_sheet_and_the_employee_while_frozen(): void
    {
        $this->postJson(self::URL.'/close', ['version' => null])->assertOk();
        $this->as('ceo');

        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.payroll.state', 'closed');
        $this->getJson(self::URL."/employees/{$this->employee}")->assertOk();
    }

    public function test_close_returns_the_sheet_with_payroll_state_closed(): void
    {
        $this->postJson(self::URL.'/close', ['version' => null])->assertOk()
            ->assertJsonPath('data.payroll.state', 'closed')
            ->assertJsonPath('data.locked', true)
            ->assertJsonPath('data.totals.net', '9000.000000');
        $this->postJson(self::URL.'/close', [])->assertStatus(422);   // `version` must be present, even as null
    }

    public function test_refuse_without_reason_422(): void
    {
        $this->postJson(self::URL.'/close', ['version' => null])->assertOk();
        $this->as('ceo');
        $this->postJson(self::URL.'/refuse', ['version' => 1])->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    }

    public function test_reason_of_500_chars_ok_501_and_blank_422(): void
    {
        $this->postJson(self::URL.'/close', ['version' => null])->assertOk();
        $this->as('ceo');
        $this->postJson(self::URL.'/refuse', ['version' => 1, 'reason' => str_repeat('خ', 501)])->assertStatus(422);
        foreach (['', '   ', "\n\t "] as $blank) {
            $this->postJson(self::URL.'/refuse', ['version' => 1, 'reason' => $blank])->assertStatus(422);
        }
        $this->postJson(self::URL.'/refuse', ['version' => 1, 'reason' => str_repeat('خ', 500)])->assertOk()
            ->assertJsonPath('data.payroll.state', 'open');
    }

    public function test_withdraw_reason_optional(): void
    {
        $this->postJson(self::URL.'/close', ['version' => null])->assertOk();
        $this->postJson(self::URL.'/withdraw', ['version' => 1])->assertOk()->assertJsonPath('data.payroll.state', 'open');
        $this->postJson(self::URL.'/close', ['version' => 2])->assertOk();
        $this->postJson(self::URL.'/withdraw', ['version' => 3, 'reason' => 'typo'])->assertOk();
        $this->postJson(self::URL.'/close', ['version' => 4])->assertOk();
        $this->postJson(self::URL.'/withdraw', ['version' => 5, 'reason' => str_repeat('a', 501)])->assertStatus(422);
    }

    public function test_stale_version_409_conflict(): void
    {
        $this->postJson(self::URL.'/close', ['version' => null])->assertOk();
        $this->postJson(self::URL.'/withdraw', ['version' => 0])->assertStatus(409)->assertJsonPath('error.code', 'concurrency_conflict');
    }

    public function test_wrong_state_409_payroll_wrong_state(): void
    {
        $this->as('ceo');
        $this->postJson(self::URL.'/approve', ['version' => 0])->assertStatus(409)->assertJsonPath('error.code', 'payroll_wrong_state');
    }

    public function test_unknown_group_422(): void
    {
        $this->postJson('/api/v1/payroll/manager/2026-09-26/close', ['version' => null])->assertStatus(422);
        $this->postJson('/api/v1/payroll/engineer/2026-09-27/close', ['version' => null])->assertStatus(422);
    }

    public function test_full_cycle_over_http_shows_the_refusal_reason_on_the_open_sheet(): void
    {
        $this->postJson(self::URL.'/close', ['version' => null])->assertOk();
        $this->as('ceo');
        $this->postJson(self::URL.'/refuse', ['version' => 1, 'reason' => 'Check overtime'])->assertOk();
        $this->as('hr');
        $this->getJson(self::URL)->assertOk()
            ->assertJsonPath('data.payroll.state', 'open')
            ->assertJsonPath('data.payroll.decision_reason', 'Check overtime');
        $this->postJson(self::URL.'/close', ['version' => 2])->assertOk()->assertJsonPath('data.payroll.state', 'closed');
        $this->as('ceo');
        $this->postJson(self::URL.'/approve', ['version' => 3])->assertOk()->assertJsonPath('data.payroll.state', 'approved');
        $this->as('hr');
        // Approved is final (owner, 2026-12-23): no way back, for HR or anyone.
        $this->postJson(self::URL.'/reopen', ['version' => 4, 'reason' => 'Late fix'])->assertNotFound();
        $this->postJson(self::URL.'/withdraw', ['version' => 4])->assertStatus(409)->assertJsonPath('error.code', 'payroll_wrong_state');
        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.payroll.state', 'approved');
    }

    public function test_close_is_refused_while_an_advance_takes_more_than_the_pay(): void
    {
        // 9,000 of pay and 20,000 due: the close would pay 0 and write off 11,000 (owner, 2026-12-23).
        $writes = app(AdvanceWrites::class);
        $writes->addAdvance($this->employee, '2026-10-10', '20000', 1, null);
        $code = (string) DB::table('employees')->where('id', $this->employee)->value('code');

        $this->postJson(self::URL.'/close', ['version' => null])->assertStatus(422)
            ->assertJsonPath('error.code', 'payroll_advance_exceeds_net')
            ->assertJsonPath('error.message', __('errors.payroll_advance_exceeds_net', ['codes' => $code]));
        $this->getJson(self::URL)->assertJsonPath('data.payroll.state', 'open');

        // HR takes what the pay covers; the rest stays owed.
        $this->postJson(self::URL."/employees/{$this->employee}/overrides", ['component' => 'advances', 'amount' => '9000', 'reason' => 'x'])->assertCreated();
        $this->postJson(self::URL.'/close', ['version' => null])->assertOk()->assertJsonPath('data.totals.net', '0.000000');
        $this->assertSame('11000.000000', app(AdvanceLedger::class)->ledger($this->employee, '2026-10-25')['balance']);
    }

    public function test_a_negative_net_without_an_advance_still_closes(): void
    {
        $this->putJson(self::URL."/employees/{$this->employee}/entry", ['version' => null, 'deduction' => '9500', 'deduction_reason' => 'x'])->assertOk();
        $this->postJson(self::URL.'/close', ['version' => null])->assertOk()->assertJsonPath('data.totals.net', '-500.000000');
    }
}
