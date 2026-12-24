<?php

namespace Tests\Feature;

use App\Modules\Attendance\Application\AttendanceDays;
use App\Modules\Employees\Application\EmployeeService;
use App\Modules\Identity\Infrastructure\Eloquent\User;
use App\Modules\Notifications\Infrastructure\Eloquent\Notification;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollPeriod;
use App\Modules\Settings\Application\BusinessRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/** Leave year end «رصيد آخر السنة» (owner, 2026-12-13, F3): carry-over, cash-out with the CEO's approval, the payroll addition, the close. */
class LeaveYearEndTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    private const BASE = '/api/v1/leave/year-end';

    private User $hr;

    private User $ceo;

    /** @var array<string, string> */
    private array $leave;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cairo('2027-12-20 12:00');
        $this->hr = $this->signIn('hr');
        $this->ceo = $this->makeUser('ceo');
        $this->leave = $this->leaveTypes();
        app(BusinessRules::class)->update(['leave_cashout_day_value_office' => '300.5', 'leave_cashout_day_value_engineer' => '400']);
    }

    /** @param  array<string, string|null>  $choices  employee id => choice; the version is read from the screen */
    private function decide(int $year, array $choices): TestResponse
    {
        $versions = [];
        foreach ($choices as $id => $_) {
            $versions[$id] = DB::table('leave_year_decisions')->where(['employee_id' => $id, 'year' => $year])->whereNull('deleted_at')->value('version');
        }

        return $this->putJson(self::BASE."/{$year}/decisions", ['decisions' => array_map(
            fn (string $id, string $choice) => ['employee_id' => $id, 'choice' => $choice, 'version' => $versions[$id]], array_keys($choices), $choices,
        )]);
    }

    /** The CEO approves the employee's pending carry or cash-out of $year, then HR is back at the keyboard. */
    private function approveAsCeo(string $employeeId, int $year): void
    {
        $d = DB::table('leave_year_decisions')->where(['employee_id' => $employeeId, 'year' => $year])->whereNull('deleted_at')->first();
        $this->actingAs($this->ceo, 'api');
        $this->postJson(self::BASE."/decisions/{$d->id}/approve", ['version' => $d->version])->assertOk()->assertJsonPath('data.cashout_status', 'approved');
        $this->actingAs($this->hr, 'api');
    }

    private function balance(string $employeeId, int $year): TestResponse
    {
        return $this->getJson("/api/v1/employees/{$employeeId}/leave?year={$year}");
    }

    private function annualDay(string $employeeId, string $date): void
    {
        app(AttendanceDays::class)->save($employeeId, $date, ['site_id' => $this->leave['annual']]);
    }

    private function row(string $employeeId, int $year = 2027): array
    {
        $rows = $this->getJson(self::BASE."/{$year}/employees?per_page=100")->assertOk()->json('data');

        return collect($rows)->firstWhere('id', $employeeId);
    }

    public function test_2026_is_refused_nothing_from_it_carries(): void
    {
        $e = $this->employee('office', '2020-01-01');
        $this->getJson(self::BASE.'/2026')->assertStatus(422)->assertJsonPath('error.code', 'leave_year_before_first');
        $this->getJson(self::BASE.'/2026/employees')->assertStatus(422);
        $this->decide(2026, [$e => 'carry'])->assertStatus(422)->assertJsonPath('error.code', 'leave_year_before_first');
        $this->assertSame(0, DB::table('leave_year_decisions')->count());
        $this->balance($e, 2027)->assertJsonPath('data.balance.carried_in', 0)->assertJsonPath('data.balance.remaining', 21);
    }

    public function test_the_screen_lists_the_balance_and_full_years_of_service_on_december_31(): void
    {
        $e = $this->employee('office', '2024-12-31');
        $two = $this->employee('engineer', '2025-01-01');
        $this->employee('day_laborer', '2020-01-01');
        $this->annualDay($e, '2027-03-02');

        $this->getJson(self::BASE.'/2027')->assertOk()->assertJsonPath('data.first_year', 2027)->assertJsonPath('data.min_years', 3)->assertJsonPath('data.closed', false);
        $rows = $this->getJson(self::BASE.'/2027/employees')->assertOk()->json('data');
        $this->assertCount(2, $rows);   // monthly types only
        $row = $this->row($e);
        $this->assertSame([21, 0, 1, 20, 3, true, null], [$row['entitlement'], $row['carried_in'], $row['used'], $row['remaining'], $row['service_years'], $row['cashout_eligible'], $row['decision']]);
        $this->assertSame([2, false], [$this->row($two)['service_years'], $this->row($two)['cashout_eligible']]);
    }

    public function test_carried_days_are_their_own_line_next_year_and_carry_again(): void
    {
        $e = $this->employee('office', '2020-01-01');
        $this->annualDay($e, '2027-03-02');
        $this->decide(2027, [$e => 'carry'])->assertOk()->assertJsonPath('data.decisions.0.choice', 'carry')->assertJsonPath('data.decisions.0.days', 20)
            ->assertJsonPath('data.decisions.0.cashout_status', 'pending');
        $this->balance($e, 2028)->assertJsonPath('data.balance.carried_in', 0);   // the CEO has not approved it yet
        $this->approveAsCeo($e, 2027);

        $this->balance($e, 2028)->assertJsonPath('data.balance.carried_in', 20)->assertJsonPath('data.balance.entitlement', 21)->assertJsonPath('data.balance.remaining', 41)
            ->assertJsonPath('data.balance.casual_remaining', 7);   // the casual cap stays the year's own (7 from 2027, the leave decision)

        $this->cairo('2028-12-20 12:00');
        $this->annualDay($e, '2028-03-02');
        $this->decide(2028, [$e => 'carry'])->assertOk()->assertJsonPath('data.decisions.0.days', 40);   // no cap
        $this->approveAsCeo($e, 2028);
        $this->balance($e, 2029)->assertJsonPath('data.balance.carried_in', 40)->assertJsonPath('data.balance.remaining', 61);
    }

    public function test_undecided_and_dont_carry_carry_nothing(): void
    {
        $undecided = $this->employee('office', '2020-01-01');
        $none = $this->employee('engineer', '2020-01-01');
        $this->decide(2027, [$none => 'none'])->assertOk()->assertJsonPath('data.decisions.0.days', 0);
        $this->balance($undecided, 2028)->assertJsonPath('data.balance.carried_in', 0)->assertJsonPath('data.balance.remaining', 21);
        $this->balance($none, 2028)->assertJsonPath('data.balance.carried_in', 0)->assertJsonPath('data.balance.remaining', 21);
    }

    /** One choice with the days HR typed (owner, 2026-12-14). */
    private function decideDays(int $year, string $employeeId, string $choice, ?int $days): TestResponse
    {
        $version = DB::table('leave_year_decisions')->where(['employee_id' => $employeeId, 'year' => $year])->whereNull('deleted_at')->value('version');

        return $this->putJson(self::BASE."/{$year}/decisions", ['decisions' => [['employee_id' => $employeeId, 'choice' => $choice, 'days' => $days, 'version' => $version]]]);
    }

    public function test_hr_carries_a_chosen_number_of_days_and_the_rest_lapses(): void
    {
        $e = $this->employee('office', '2020-01-01');
        $this->annualDay($e, '2027-03-02');
        $this->decideDays(2027, $e, 'carry', 7)->assertOk()
            ->assertJsonPath('data.decisions.0.days', 7)->assertJsonPath('data.decisions.0.balance_days', 20);
        $this->assertFalse($this->row($e)['stale']);
        $this->approveAsCeo($e, 2027);
        $this->balance($e, 2028)->assertJsonPath('data.balance.carried_in', 7)->assertJsonPath('data.balance.remaining', 28);   // 21 + 7; 13 lapsed

        // the whole balance is the most; with no number typed the whole balance moves, as before
        // an approved carry is locked, as an approved cash-out
        $this->decideDays(2027, $e, 'carry', 20)->assertStatus(409)->assertJsonPath('error.code', 'leave_decision_locked');
        $other = $this->employee('office', '2020-01-01');
        $this->decideDays(2027, $other, 'carry', 22)->assertStatus(422)->assertJsonPath('error.code', 'leave_year_days_over_balance');
        $this->decideDays(2027, $other, 'carry', 21)->assertOk()->assertJsonPath('data.decisions.0.days', 21);
        $this->decideDays(2027, $other, 'carry', null)->assertOk()->assertJsonPath('data.decisions.0.days', 21);
    }

    public function test_a_carry_waits_for_the_ceo_who_may_refuse_it(): void
    {
        $e = $this->employee('office', '2020-01-01');
        $this->decide(2027, [$e => 'carry'])->assertOk()->assertJsonPath('data.decisions.0.cashout_status', 'pending');
        $n = Notification::where('type', 'leave_cashout_requested')->sole();
        $id = $n->data['decision_id'];
        $this->assertEquals(['employee_id' => $e, 'decision_id' => $id, 'year' => 2027, 'choice' => 'carry'], $n->data);
        $this->getJson(self::BASE.'/2027')->assertJsonPath('data.pending_cashouts', 1);
        $this->postJson(self::BASE.'/2027/close', ['version' => null])->assertStatus(409)->assertJsonPath('error.code', 'leave_year_pending_cashouts');

        $this->actingAs($this->ceo, 'api');
        $this->postJson(self::BASE."/decisions/{$id}/refuse", ['version' => 1, 'reason' => 'Reason-1'])->assertOk()
            ->assertJsonPath('data.cashout_status', 'refused')->assertJsonPath('data.payroll_period_start', null);
        $this->balance($e, 2028)->assertJsonPath('data.balance.carried_in', 0);
        $this->assertSame(['choice' => 'carry', 'status' => 'refused'], array_intersect_key(Notification::where('type', 'leave_cashout_decided')->sole()->data, ['choice' => 1, 'status' => 1]));

        // a carry with nothing to move has nothing to approve
        $this->actingAs($this->hr, 'api');
        $used = $this->employee('office', '2020-01-01');
        foreach (['2027-03-01', '2027-03-02', '2027-03-03', '2027-03-04', '2027-03-07', '2027-03-08', '2027-03-09', '2027-03-10', '2027-03-11', '2027-03-14',
            '2027-03-15', '2027-03-16', '2027-03-17', '2027-03-18', '2027-03-21', '2027-03-22', '2027-03-23', '2027-03-24', '2027-03-25', '2027-03-28', '2027-03-29'] as $date) {
            $this->annualDay($used, $date);
        }
        $this->decide(2027, [$used => 'carry'])->assertOk()->assertJsonPath('data.decisions.0.days', 0)->assertJsonPath('data.decisions.0.cashout_status', null);
    }

    public function test_days_are_refused_with_dont_carry_and_must_be_at_least_one(): void
    {
        $e = $this->employee('office', '2020-01-01');
        $this->decideDays(2027, $e, 'none', 3)->assertStatus(422)->assertJsonPath('error.details.0.field', 'decisions.0.days');
        $this->decideDays(2027, $e, 'carry', 0)->assertStatus(422)->assertJsonPath('error.details.0.field', 'decisions.0.days');
        $this->assertSame(0, DB::table('leave_year_decisions')->count());
    }

    public function test_hr_pays_out_a_chosen_number_of_days(): void
    {
        $e = $this->employee('office', '2020-01-01');
        $this->decideDays(2027, $e, 'cashout', 5)->assertOk()->assertJsonPath('data.decisions.0.cashout_status', 'pending')
            ->assertJsonPath('data.decisions.0.days', 5)->assertJsonPath('data.decisions.0.amount', '1502.500000');   // 5 × 300.5
    }

    public function test_a_partial_carry_is_flagged_when_the_balance_changes_after(): void
    {
        $e = $this->employee('office', '2020-01-01');
        $this->decideDays(2027, $e, 'carry', 7)->assertOk();
        $this->annualDay($e, '2027-03-02');   // 21 → 20: the 7 still fit, but HR chose against 21
        $row = $this->row($e);
        $this->assertTrue($row['stale']);
        $this->assertSame(7, $row['decision']['days']);
    }

    public function test_a_cash_out_needs_three_full_years_on_december_31(): void
    {
        $two = $this->employee('office', '2025-01-01');
        $three = $this->employee('office', '2024-12-31');
        $this->decide(2027, [$two => 'cashout'])->assertStatus(422)->assertJsonPath('error.code', 'leave_cashout_not_eligible');
        $this->decide(2027, [$three => 'cashout'])->assertOk()->assertJsonPath('data.decisions.0.cashout_status', 'pending')
            ->assertJsonPath('data.decisions.0.days', 21)->assertJsonPath('data.decisions.0.amount', '6310.500000');   // 21 × 300.5
    }

    public function test_a_cash_out_needs_the_day_value_of_the_type(): void
    {
        $e = $this->employee('permanent_worker', '2020-01-01');
        $this->decide(2027, [$e => 'cashout'])->assertStatus(422)->assertJsonPath('error.code', 'leave_cashout_no_day_value');
    }

    public function test_the_ceo_approves_and_the_amount_is_added_to_the_first_payroll_period_of_next_year(): void
    {
        $e = $this->employee('office', '2020-01-01');
        $this->annualDay($e, '2027-03-02');
        $id = $this->decide(2027, [$e => 'cashout'])->assertOk()->json('data.decisions.0.id');
        $n = Notification::where('type', 'leave_cashout_requested')->sole();
        $this->assertSame($this->ceo->id, $n->user_id);
        $this->assertEquals(['employee_id' => $e, 'decision_id' => $id, 'year' => 2027, 'choice' => 'cashout'], $n->data);   // no amount

        $this->actingAs($this->ceo, 'api');
        $this->decide(2027, [$e => 'none'])->assertForbidden();   // the CEO decides cash-outs, not choices
        $this->postJson(self::BASE."/decisions/{$id}/approve", ['version' => 1])->assertOk()
            ->assertJsonPath('data.cashout_status', 'approved')->assertJsonPath('data.payroll_period_start', '2028-01-26')->assertJsonPath('data.decided_by', $this->ceo->id);
        $this->assertSame($this->hr->id, Notification::where('type', 'leave_cashout_decided')->sole()->user_id);

        $this->cairo('2028-02-27 12:00');   // office runs 26th → 25th since Dec 2026: the first period starting in 2028 is Jan 26
        $this->actingAs($this->hr, 'api');
        $line = $this->getJson("/api/v1/payroll/office/2028-01-26/employees/{$e}")->assertOk()->json('data');
        $this->assertSame('6010.000000', $line['components']['leave_cashout']['final']);   // 20 × 300.5
        $without = $this->getJson("/api/v1/payroll/office/2027-12-26/employees/{$e}")->assertOk()->json('data');
        $this->assertSame('0.000000', $without['components']['leave_cashout']['final']);
        $this->assertSame('6010.000000', bcsub($line['components']['net']['final'], $without['components']['net']['final'], 6));   // the same salary, plus the cash-out

        // an approved cash-out is final
        $this->cairo('2027-12-21 12:00');
        $this->decide(2027, [$e => 'carry'])->assertStatus(409)->assertJsonPath('error.code', 'leave_decision_locked');
    }

    public function test_a_cash_out_is_not_approved_once_the_balance_changed(): void
    {
        $e = $this->employee('office', '2020-01-01');
        $id = $this->decide(2027, [$e => 'cashout'])->assertOk()->json('data.decisions.0.id');
        $this->annualDay($e, '2027-12-15');   // leave taken after HR's choice: one of the 21 days is gone
        $this->actingAs($this->ceo, 'api');
        $this->postJson(self::BASE."/decisions/{$id}/approve", ['version' => 1])->assertStatus(409);
        $this->assertSame('pending', DB::table('leave_year_decisions')->where('id', $id)->value('cashout_status'));
    }

    public function test_an_engineers_cash_out_goes_to_the_period_starting_january_26(): void
    {
        $e = $this->employee('engineer', '2020-01-01');
        $id = $this->decide(2027, [$e => 'cashout'])->json('data.decisions.0.id');
        $this->actingAs($this->ceo, 'api');
        $this->postJson(self::BASE."/decisions/{$id}/approve", ['version' => 1])->assertOk()->assertJsonPath('data.payroll_period_start', '2028-01-26');
    }

    /** The approved amount of $e's cash-out of 2027 on the sheet of $type starting $start (as HR, in Feb 2028). */
    private function cashoutOn(string $e, string $type, string $start): TestResponse
    {
        $this->cairo('2028-02-27 12:00');
        $this->actingAs($this->hr, 'api');

        return $this->getJson("/api/v1/payroll/{$type}/{$start}/employees/{$e}");
    }

    /** Owner, 2026-12-18: an approved cash-out is paid on whatever sheet the employee is on in the period starting Jan 26. */
    public function test_a_cash_out_follows_a_type_change_made_after_approval(): void
    {
        $e = $this->employee('office', '2020-01-01');
        $this->approveAsCeo($this->decide(2027, [$e => 'cashout'])->assertOk()->json('data.decisions.0.employee_id'), 2027);
        $this->postJson("/api/v1/employees/{$e}/type-changes", ['type' => 'engineer', 'effective_from' => '2028-01-26'])->assertCreated();

        $this->cashoutOn($e, 'engineer', '2028-01-26')->assertOk()->assertJsonPath('data.components.leave_cashout.final', '6310.500000');   // 21 × 300.5, the office day value of 2027
        $this->cashoutOn($e, 'office', '2028-01-26')->assertNotFound();
    }

    /** Owner, 2026-12-18 (1أ): a leaver before Jan 26 is paid on their last payroll period while it is open. */
    public function test_a_leaver_before_january_26_is_paid_on_their_last_period(): void
    {
        $e = $this->employee('office', '2020-01-01');
        $this->approveAsCeo($this->decide(2027, [$e => 'cashout'])->assertOk()->json('data.decisions.0.employee_id'), 2027);
        app(EmployeeService::class)->update($e, ['termination_date' => '2028-01-10']);

        $this->cashoutOn($e, 'office', '2027-12-26')->assertOk()->assertJsonPath('data.components.leave_cashout.final', '6310.500000');
        $this->cashoutOn($e, 'office', '2028-01-26')->assertNotFound();
    }

    /** …and when that period is already closed at approval, the cash-out is approved, paid by no sheet, and HR is alerted. */
    public function test_a_leaver_whose_last_period_is_closed_is_approved_unpaid_and_hr_is_alerted(): void
    {
        $e = $this->employee('office', '2020-01-01', ['termination_date' => '2027-11-30']);
        $id = $this->decide(2027, [$e => 'cashout'])->assertOk()->json('data.decisions.0.id');
        PayrollPeriod::create(['employee_type' => 'office', 'period_start' => '2027-11-26', 'period_end' => '2027-12-25', 'state' => 'closed']);
        $this->actingAs($this->ceo, 'api');
        $this->postJson(self::BASE."/decisions/{$id}/approve", ['version' => 1])->assertOk()
            ->assertJsonPath('data.cashout_status', 'approved')->assertJsonPath('data.payroll_period_start', null);
        $n = Notification::where('type', 'leave_cashout_decided')->sole();
        $this->assertSame([$this->hr->id, true], [$n->user_id, $n->data['unpaid'] ?? null]);
    }

    /** Owner, 2026-12-18 (2أ): a day laborer before Jan 26 is paid on the first day-laborer period starting after Jan 25. */
    public function test_a_cash_out_of_someone_who_became_a_day_laborer_lands_on_february_1(): void
    {
        $e = $this->employee('engineer', '2020-01-01');
        $this->approveAsCeo($this->decide(2027, [$e => 'cashout'])->assertOk()->json('data.decisions.0.employee_id'), 2027);
        $this->postJson("/api/v1/employees/{$e}/type-changes", ['type' => 'day_laborer', 'effective_from' => '2028-01-01'])->assertCreated();

        $this->cashoutOn($e, 'day_laborer', '2028-02-01')->assertOk()->assertJsonPath('data.components.leave_cashout.final', '8400.000000');   // 21 × 400
        $this->cashoutOn($e, 'day_laborer', '2028-01-16')->assertOk()->assertJsonPath('data.components.leave_cashout.final', '0.000000');
    }

    public function test_the_requester_cannot_approve_their_own_cash_out(): void
    {
        $dev = $this->signIn('developer');   // holds both manage and approve
        $e = $this->employee('office', '2020-01-01');
        $id = $this->decide(2027, [$e => 'cashout'])->json('data.decisions.0.id');
        $this->postJson(self::BASE."/decisions/{$id}/approve", ['version' => 1])->assertForbidden()->assertJsonPath('error.code', 'leave_cashout_own_request');
        $this->assertSame([$this->ceo->id], Notification::where('type', 'leave_cashout_requested')->pluck('user_id')->all());   // not the requester

        $this->actingAs($this->hr, 'api');
        $this->postJson(self::BASE."/decisions/{$id}/approve", ['version' => 1])->assertForbidden();   // HR holds no approve
        $this->actingAs($this->ceo, 'api');
        $this->postJson(self::BASE."/decisions/{$id}/refuse", ['version' => 1])->assertStatus(422);   // a reason is required
        $this->postJson(self::BASE."/decisions/{$id}/refuse", ['version' => 1, 'reason' => 'Reason-1'])->assertOk()->assertJsonPath('data.cashout_status', 'refused');
        $this->assertSame($dev->id, Notification::where('type', 'leave_cashout_decided')->sole()->user_id);

        // a refused cash-out leaves HR free to choose again
        $this->actingAs($this->hr, 'api');
        $this->decide(2027, [$e => 'carry'])->assertOk()->assertJsonPath('data.decisions.0.cashout_status', 'pending')->assertJsonPath('data.decisions.0.amount', null);
    }

    public function test_a_closed_year_is_read_only_until_hr_reopens_it_with_a_reason(): void
    {
        $e = $this->employee('office', '2020-01-01');
        $pending = $this->employee('office', '2020-01-01');
        $this->decide(2027, [$pending => 'cashout'])->assertOk();
        $this->postJson(self::BASE.'/2027/close', ['version' => null])->assertStatus(409)->assertJsonPath('error.code', 'leave_year_pending_cashouts');

        $this->decide(2027, [$pending => 'none'])->assertOk();
        $this->postJson(self::BASE.'/2027/close', ['version' => null])->assertOk()->assertJsonPath('data.closed', true)->assertJsonPath('data.closed_by.id', $this->hr->id);
        $this->decide(2027, [$e => 'carry'])->assertStatus(423)->assertJsonPath('error.code', 'leave_year_closed');

        $this->postJson(self::BASE.'/2027/reopen', ['version' => 1])->assertStatus(422);
        $this->postJson(self::BASE.'/2027/reopen', ['version' => 1, 'reason' => 'Reason-1'])->assertOk()->assertJsonPath('data.closed', false)->assertJsonPath('data.reopen_reason', 'Reason-1');
        $this->decide(2027, [$e => 'carry'])->assertOk();

        $this->assertSame(['CREATED', 'UPDATED'], DB::table('audit_log')->where('entity_type', 'leave_year_closes')->orderBy('occurred_at')->orderBy('id')->pluck('event')->all());
    }

    public function test_every_choice_is_audited_and_a_bulk_choice_is_all_or_nothing(): void
    {
        $a = $this->employee('office', '2020-01-01');
        $b = $this->employee('office', '2025-06-01');
        $this->decide(2027, [$a => 'carry', $b => 'cashout'])->assertStatus(422);   // b has under 3 years
        $this->assertSame(0, DB::table('leave_year_decisions')->count());

        $this->decide(2027, [$a => 'carry', $b => 'carry'])->assertOk()->assertJsonCount(2, 'data.decisions');
        $this->decide(2027, [$a => 'none'])->assertOk();
        $rows = DB::table('audit_log')->where('entity_type', 'leave_year_decisions')->orderBy('occurred_at')->orderBy('id')->get();
        $this->assertSame(['CREATED', 'CREATED', 'UPDATED'], $rows->pluck('event')->all());
        $this->assertEquals(['choice' => 'carry', 'days' => 21, 'version' => 1], array_intersect_key(json_decode($rows[2]->old_values, true), ['choice' => 1, 'days' => 1, 'version' => 1]));

        // a stale version is a conflict
        $this->putJson(self::BASE.'/2027/decisions', ['decisions' => [['employee_id' => $a, 'choice' => 'carry', 'version' => 1]]])->assertStatus(409);
    }

    public function test_a_site_manager_gets_403_and_the_ceo_only_reads(): void
    {
        $e = $this->employee('engineer', '2020-01-01');
        $this->actingAs($this->makeUser('manager'), 'api');
        $this->getJson(self::BASE.'/2027')->assertForbidden();
        $this->getJson(self::BASE.'/2027/employees')->assertForbidden();
        $this->decide(2027, [$e => 'carry'])->assertForbidden();
        $this->postJson(self::BASE.'/2027/close', ['version' => null])->assertForbidden();

        $this->actingAs($this->ceo, 'api');
        $this->getJson(self::BASE.'/2027/employees?pending=1')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson(self::BASE.'/2027/close', ['version' => null])->assertForbidden();
    }

    public function test_the_permissions_are_seeded_by_name(): void
    {
        $holders = fn (string $action) => DB::table('roles as r')->join('role_permissions as rp', 'rp.role_id', '=', 'r.id')->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where(['p.resource' => 'leave_year_end', 'p.action' => $action, 'p.scope' => 'all'])->orderBy('r.slug')->pluck('r.slug')->all();
        $this->assertSame(['developer', 'hr'], $holders('manage'));
        $this->assertSame(['ceo', 'developer'], $holders('approve'));
    }

    public function test_the_ceo_lists_the_pending_cash_outs(): void
    {
        $e = $this->employee('office', '2020-01-01');
        $this->employee('office', '2020-01-01');
        $this->decide(2027, [$e => 'cashout'])->assertOk();
        $this->actingAs($this->ceo, 'api');
        $this->getJson(self::BASE.'/2027')->assertJsonPath('data.pending_cashouts', 1);
        $rows = $this->getJson(self::BASE.'/2027/employees?pending=1')->assertOk()->json('data');
        $this->assertSame([$e], array_column($rows, 'id'));
        $this->assertSame('pending', $rows[0]['decision']['cashout_status']);
    }
}
