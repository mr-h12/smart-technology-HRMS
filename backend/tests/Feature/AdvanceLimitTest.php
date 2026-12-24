<?php

namespace Tests\Feature;

use App\Modules\Attendance\Infrastructure\Eloquent\AttendanceDay;
use App\Modules\Attendance\Infrastructure\Eloquent\AttendanceRequest;
use App\Modules\Payroll\Infrastructure\Eloquent\EmployeeAdvance;
use App\Modules\Settings\Application\BusinessRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/** The advance limit (owner, 2026-12-23; calculations §6 "Limit"): a percentage of pay per kind of advance, with what is still owed, and no override. */
class AdvanceLimitTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    private string $site;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cairo('2026-12-20 10:00');
        $this->signIn('hr');
        $this->leaveTypes();
        $this->site = $this->workSite();
    }

    private function limits(string $same, string $installments): void
    {
        app(BusinessRules::class)->update(['advance_limit_percent_same_period' => $same, 'advance_limit_percent_installments' => $installments]);
    }

    /** @param  array<string, mixed>  $extra */
    private function add(string $e, string $amount, int $n = 1, string $date = '2026-12-10', array $extra = [])
    {
        return $this->postJson("/api/v1/advances/employees/{$e}/advances", ['idempotency_key' => fake()->uuid(), 'date' => $date, 'amount' => $amount, 'installments' => $n, ...$extra]);
    }

    public function test_blank_settings_are_no_limit(): void
    {
        $e = $this->employee('engineer');

        $this->add($e, '900000')->assertCreated();
        $this->getJson("/api/v1/advances/employees/{$e}/limit?date=2026-12-10")->assertOk()
            ->assertJsonPath('data.same_period', null)->assertJsonPath('data.installments', null);
    }

    public function test_each_kind_takes_exactly_its_limit_and_not_a_piaster_more(): void
    {
        $this->limits('50', '200');
        [$a, $b] = [$this->employee('engineer'), $this->employee('engineer')];

        $this->add($a, '4500.01')->assertStatus(422)->assertJsonPath('error.code', 'advance_over_limit')
            ->assertJsonPath('error.message', __('errors.advance_over_limit', ['owed' => '4500.01', 'limit' => '4500.00']));
        $this->assertSame(0, EmployeeAdvance::where('employee_id', $a)->count());
        $this->add($a, '4500')->assertCreated();

        $this->add($b, '18000.01', 6)->assertStatus(422)->assertJsonPath('error.code', 'advance_over_limit');
        $this->add($b, '18000', 6)->assertCreated();
    }

    public function test_the_raise_counts_in_the_base(): void
    {
        $this->limits('50', '');
        $e = $this->employee('office', attributes: ['raise' => '1000']);

        $this->add($e, '5000.01')->assertStatus(422);
        $this->add($e, '5000')->assertCreated();
    }

    public function test_what_is_still_owed_counts_and_a_repayment_frees_it(): void
    {
        $this->limits('50', '200');
        $e = $this->employee('engineer');
        $this->add($e, '3000')->assertCreated();

        $this->add($e, '1500.01', date: '2026-12-12')->assertStatus(422);
        $this->add($e, '1500', date: '2026-12-12')->assertCreated();
        $this->add($e, '1', date: '2026-12-13')->assertStatus(422);

        $id = (string) EmployeeAdvance::where(['employee_id' => $e, 'date' => '2026-12-10'])->value('id');
        $this->postJson("/api/v1/advances/employees/{$e}/repayments", ['idempotency_key' => fake()->uuid(), 'advance_id' => $id, 'date' => '2026-12-14', 'amount' => '1000'])->assertCreated();
        $this->add($e, '1000', date: '2026-12-15')->assertCreated();
    }

    public function test_an_advance_already_deducted_by_an_earlier_period_no_longer_counts(): void
    {
        $this->limits('50', '');
        $e = $this->employee('engineer');

        $this->add($e, '4500', date: '2026-11-20')->assertCreated();
        $this->add($e, '4500', date: '2026-11-25')->assertStatus(422); // the period's last day: still the same pay
        $this->add($e, '4500', date: '2026-11-26')->assertCreated();
    }

    public function test_one_payment_due_in_a_later_period_is_the_installments_kind(): void
    {
        $this->limits('50', '100');
        $e = $this->employee('engineer');

        $this->add($e, '9000', extra: ['due_date' => '2026-12-25'])->assertStatus(422);
        $this->add($e, '9000', extra: ['due_date' => '2026-12-26'])->assertCreated();
    }

    public function test_a_plan_cannot_move_to_a_lower_limit_but_can_always_be_spread_out(): void
    {
        $old = $this->employee('engineer');
        $this->add($old, '50000')->assertCreated(); // before any limit
        $this->limits('50', '200');
        $e = $this->employee('engineer');
        $this->add($e, '18000', 6)->assertCreated();

        $plan = fn (string $emp, int $n) => $this->putJson("/api/v1/advances/employees/{$emp}/plan", [
            'advance_id' => (string) EmployeeAdvance::where('employee_id', $emp)->value('id'), 'installments' => $n, 'version' => (int) EmployeeAdvance::where('employee_id', $emp)->value('version'),
        ]);
        $plan($e, 1)->assertStatus(422)->assertJsonPath('error.code', 'advance_over_limit');
        $this->assertSame(6, (int) EmployeeAdvance::where('employee_id', $e)->value('installments'));
        $plan($e, 3)->assertOk();
        $plan($old, 10)->assertOk(); // an older advance above both limits
    }

    public function test_the_installments_edit_cannot_pull_every_row_into_the_same_period(): void
    {
        $this->limits('50', '200');
        $e = $this->employee('engineer');
        $this->add($e, '18000', 2, extra: ['due_date' => '2026-12-20'])->assertCreated();
        $row = EmployeeAdvance::where('employee_id', $e)->firstOrFail();

        $this->putJson("/api/v1/advances/employees/{$e}/advances/{$row->id}/installments", ['version' => $row->version, 'installments' => [
            ['due_date' => '2026-12-20', 'amount' => '9000'], ['due_date' => '2026-12-21', 'amount' => '9000'],
        ]])->assertStatus(422)->assertJsonPath('error.code', 'advance_over_limit');
    }

    public function test_a_day_laborers_limit_is_a_share_of_the_days_worked_so_far(): void
    {
        $this->limits('50', '');
        $e = $this->employee('day_laborer');
        $this->homeSite($e, $this->site, '2026-01-01');
        foreach (['2026-12-15', '2026-12-16', '2026-12-17'] as $d) { // the 15th is the period before
            $this->putDay($e, $d, ['version' => null, 'site_id' => $this->site, 'in_time' => '09:00', 'out_time' => '16:00'])->assertOk();
        }
        $day = fn (string $amount) => $this->putDay($e, '2026-12-18', ['version' => null, 'site_id' => $this->site, 'in_time' => '09:00', 'out_time' => '16:00', 'advance_amount' => $amount]);

        // three days × 330 × 50%, the advance's own day included
        $day('495.01')->assertStatus(422)->assertJsonPath('error.code', 'advance_over_limit');
        $this->assertFalse(AttendanceDay::where(['employee_id' => $e, 'date' => '2026-12-18'])->exists());
        $day('495')->assertOk();
        $this->getJson("/api/v1/advances/employees/{$e}/limit?date=2026-12-18")->assertOk()
            ->assertJsonPath('data.base', '990.000000')->assertJsonPath('data.same_period.limit', '495.00')->assertJsonPath('data.same_period.available', '0.000000');
    }

    public function test_an_old_day_advance_over_the_limit_can_be_kept_or_lowered_but_not_raised(): void
    {
        $e = $this->employee('engineer');
        $body = ['site_id' => $this->site, 'in_time' => '09:00', 'out_time' => '16:00'];
        $v = $this->putDay($e, '2026-12-10', [...$body, 'version' => null, 'advance_amount' => '6000'])->assertOk()->json('data.version');
        $this->limits('50', '');

        $v = $this->putDay($e, '2026-12-10', [...$body, 'version' => $v, 'advance_amount' => '6000', 'note' => 'x'])->assertOk()->json('data.version');
        $v = $this->putDay($e, '2026-12-10', [...$body, 'version' => $v, 'advance_amount' => '5000'])->assertOk()->json('data.version');
        $this->putDay($e, '2026-12-10', [...$body, 'version' => $v, 'advance_amount' => '5500'])->assertStatus(422);
    }

    public function test_a_cleared_day_entered_again_is_a_new_advance(): void
    {
        $e = $this->employee('engineer');
        $body = ['site_id' => $this->site, 'in_time' => '09:00', 'out_time' => '16:00', 'advance_amount' => '6000'];
        $v = $this->putDay($e, '2026-12-10', [...$body, 'version' => null])->assertOk()->json('data.version');
        $this->deleteJson("/api/v1/attendance/days/{$e}/2026-12-10", ['version' => $v])->assertOk();
        $this->limits('50', '');

        $this->putDay($e, '2026-12-10', [...$body, 'version' => null])->assertStatus(422)->assertJsonPath('error.code', 'advance_over_limit');
    }

    public function test_a_managers_request_over_the_limit_is_refused_without_the_amounts(): void
    {
        $this->limits('50', '');
        $e = $this->employee('day_laborer');
        $this->homeSite($e, $this->site, '2026-01-01');
        $this->actingAs($this->managerOf($this->site), 'api');
        $save = fn (string $amount) => $this->postJson('/api/v1/attendance/site-day', ['site_id' => $this->site, 'date' => '2026-12-20', 'rows' => [
            ['employee_id' => $e, 'version' => null, 'site_id' => $this->site, 'in_time' => '09:00', 'out_time' => null, 'advance_request' => $amount],
        ]]);

        $refused = $save('165.01')->assertStatus(422)->assertJsonPath('error.code', 'advance_request_over_limit');
        $this->assertDoesNotMatchRegularExpression('/\d/', $refused->json('error.message'));
        $this->assertSame(0, AttendanceRequest::where('employee_id', $e)->count());
        $save('165')->assertOk();
    }

    public function test_the_percentages_are_whole_numbers_and_may_be_blank(): void
    {
        $this->putJson('/api/v1/settings', ['advance_limit_percent_same_period' => '50.5'])->assertStatus(422);
        $this->putJson('/api/v1/settings', ['advance_limit_percent_same_period' => '-1'])->assertStatus(422);
        $this->putJson('/api/v1/settings', ['advance_limit_percent_same_period' => '50', 'advance_limit_percent_installments' => null])->assertOk()
            ->assertJsonPath('data.advance_limit_percent_same_period', '50')->assertJsonPath('data.advance_limit_percent_installments', '');
    }

    public function test_the_percentages_take_arabic_digits(): void
    {
        $this->putJson('/api/v1/settings', ['advance_limit_percent_same_period' => '٥٠'])->assertOk()->assertJsonPath('data.advance_limit_percent_same_period', '50');
    }

    public function test_the_limit_is_payrolls_to_read(): void
    {
        $e = $this->employee('engineer');
        $this->signIn('manager');
        $this->getJson("/api/v1/advances/employees/{$e}/limit?date=2026-12-10")->assertForbidden();
    }
}
