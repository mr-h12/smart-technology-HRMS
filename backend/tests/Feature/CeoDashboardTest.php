<?php

namespace Tests\Feature;

use App\Modules\Attendance\Domain\Period;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Leave\Infrastructure\Eloquent\LeaveRequest;
use App\Modules\Payroll\Application\PayrollSheet;
use App\Modules\Payroll\Infrastructure\Eloquent\EmployeeAdvance;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollPayment;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollPeriod;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/** «لوحة المدير العام» (design 2026-12-15-ceo-dashboard): snapshots for closed periods, an estimate for open ones, the site filter, today. */
class CeoDashboardTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    /** @var array<string, string> */
    private array $leave;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cairo('2026-11-19 10:00');
        $this->signIn('hr');
        $this->leave = $this->leaveTypes();
    }

    /** @param  list<array{0: string, 1: string, 2: ?string, 3: ?string, 4: string}>  $days */
    private function line(string $id, int $code, array $days, string $net): array
    {
        return [
            'employee' => ['id' => $id, 'code' => $code, 'name_ar' => "موظف {$code}", 'name_en' => null],
            'components' => ['net' => ['computed' => $net, 'override' => null, 'final' => $net]],
            'days' => array_map(fn (array $d) => ['date' => $d[0], 'state' => $d[1], 'site_id' => $d[2], 'leave_code' => $d[3], 'day_cost' => $d[4], 'parts' => [], 'flags' => []], $days),
        ];
    }

    private function frozen(Period $p, array $lines): void
    {
        $row = PayrollPeriod::create(['employee_type' => $p->group->value, 'period_start' => $p->start, 'period_end' => $p->end, 'state' => 'approved']);
        PayrollSnapshot::create(['payroll_period_id' => $row->id, 'number' => 1, 'data' => ['lines' => $lines]]);
    }

    /** @return array<string, array<string, mixed>> */
    private function labor(string $month): array
    {
        return collect($this->dashboard("?month={$month}")['labor'])->keyBy('key')->all();
    }

    private function pay(Period $p, string $employee, string $amount, array $more = []): void
    {
        $row = PayrollPeriod::where(['employee_type' => $p->group->value, 'period_start' => $p->start])->firstOrFail();
        PayrollPayment::create(['payroll_period_id' => $row->id, 'employee_id' => $employee, 'payroll_snapshot_id' => PayrollSnapshot::where('payroll_period_id', $row->id)->value('id'),
            'amount' => $amount, 'paid_on' => '2026-11-02', 'method' => 'cash', ...$more]);
    }

    private function dashboard(string $query = ''): array
    {
        $this->signIn('ceo');

        return $this->getJson('/api/v1/dashboard'.$query)->assertOk()->json('data');
    }

    public function test_an_open_period_is_an_estimate_computed_now_and_today_counts_each_day(): void
    {
        $site = $this->workSite('العامرية');
        $e = $this->employee('engineer');
        $w = $this->employee('permanent_worker');
        $this->employee('permanent_worker');
        $this->putDay($e, '2026-11-19', ['site_id' => $site, 'in_time' => '08:00', 'out_time' => '16:00'])->assertOk();
        $this->putDay($w, '2026-11-19', ['site_id' => $this->leave['absent']])->assertOk();
        $engineers = Period::containing(EmployeeType::Engineer, '2026-11-25');
        $expected = app(PayrollSheet::class)->compute($engineers)['totals']['net'];

        $data = $this->dashboard('?month=2026-11');

        $period = collect($data['periods'])->firstWhere('group', 'engineer');
        $this->assertSame(['open', true, true], [$period['state'], $period['included'], $period['estimate']]);
        $engineer = collect($data['payroll']['groups'])->firstWhere('group', 'engineer');
        $this->assertSame([$expected, true], [$engineer['amount'], $engineer['estimate']]);
        $this->assertSame(3, $data['headcount']['total']);
        $this->assertSame(['site:'.$site], array_map(fn (array $s) => 'site:'.$s['site_id'], $data['top_sites']));
        $today = collect($data['today']['groups'])->keyBy('group');
        $this->assertSame('2026-11-19', $data['today']['date']);
        $this->assertSame([1, 0, 0, 0], [$today['engineer']['present'], $today['engineer']['absent'], $today['engineer']['leave'], $today['engineer']['missing']]);
        $this->assertSame([0, 1, 0, 1], [$today['permanent_worker']['present'], $today['permanent_worker']['absent'], $today['permanent_worker']['leave'], $today['permanent_worker']['missing']]);
    }

    public function test_a_closed_month_reads_snapshots_compares_with_the_month_before_and_has_no_today(): void
    {
        $site = $this->workSite('برج العرب');
        $other = $this->workSite('العامرية');
        $e = (string) Str::uuid7();
        $this->frozen(Period::startingAt(EmployeeType::Engineer, '2026-09-26'), [$this->line($e, 1, [['2026-10-01', 'work', $site, null, '100']], '3000')]);
        $this->frozen(Period::startingAt(EmployeeType::Engineer, '2026-08-26'), [$this->line($e, 1, [['2026-09-01', 'work', $site, null, '100']], '2500')]);
        $d1 = (string) Str::uuid7();
        $this->frozen(Period::startingAt(EmployeeType::DayLaborer, '2026-10-01'), [
            $this->line($d1, 2, [['2026-10-01', 'work', $site, null, '330'], ['2026-10-02', 'work', $other, null, '330']], '660'),
        ]);
        $this->frozen(Period::startingAt(EmployeeType::DayLaborer, '2026-10-16'), [$this->line($d1, 2, [['2026-10-16', 'work', $other, null, '330']], '330')]);

        $data = $this->dashboard('?month=2026-10');

        $this->assertNull($data['today']);
        $this->assertSame('2026-09', $data['previous_month']);
        $groups = collect($data['payroll']['groups'])->keyBy('group');
        $this->assertSame(['3000.000000', '2500.000000', false], [$groups['engineer']['amount'], $groups['engineer']['previous'], $groups['engineer']['estimate']]);
        $this->assertSame('990.000000', $groups['day_laborer']['amount']);   // both halves, one person
        $this->assertSame([1, 2], [collect($data['headcount']['groups'])->firstWhere('group', 'day_laborer')['count'], $data['headcount']['total']]);
        $this->assertSame([$other, $site], array_column($data['top_sites'], 'site_id'));   // by cost: 660, then 430
        $this->assertSame(['1090.000000', '100.000000'], [$data['site_total'], $data['site_total_previous']]);
    }

    public function test_labor_money_shows_each_group_and_the_workers_together_against_the_month_before(): void
    {
        $site = $this->workSite('برج العرب');
        [$d, $w] = [$this->employee('day_laborer'), $this->employee('permanent_worker')];
        $day = fn (string $date) => [[$date, 'work', $site, null, '100']];
        $half = Period::startingAt(EmployeeType::DayLaborer, '2026-10-01');
        $worker = Period::startingAt(EmployeeType::PermanentWorker, '2026-09-26');
        $before = Period::startingAt(EmployeeType::DayLaborer, '2026-09-01');
        // the advances go in before the periods are frozen: two days of October, one of September, and one after the workers' period
        foreach ([[$d, '2026-10-03', '150'], [$w, '2026-10-04', '200'], [$d, '2026-09-05', '100'], [$w, '2026-10-26', '999']] as [$e, $date, $amount]) {
            $this->putDay($e, $date, ['site_id' => $site, 'in_time' => '08:00', 'out_time' => '16:00', 'advance_amount' => $amount])->assertOk();
        }
        EmployeeAdvance::create(['employee_id' => $d, 'source' => 'manual', 'date' => '2026-10-05', 'amount' => '50', 'installments' => 1]);
        EmployeeAdvance::create(['employee_id' => $d, 'source' => 'manual', 'date' => '2026-10-06', 'amount' => '70', 'installments' => 1])->delete();
        EmployeeAdvance::create(['employee_id' => $d, 'source' => 'day', 'date' => '2026-10-03', 'amount' => null, 'installments' => 2]);   // the plan of the 150
        $this->frozen($half, [$this->line($d, 1, $day('2026-10-03'), '3000')]);
        $this->frozen(Period::startingAt(EmployeeType::DayLaborer, '2026-10-16'), []);   // else an estimate takes the plan's second installment
        $this->frozen($worker, [$this->line($w, 2, $day('2026-10-04'), '5000')]);
        $this->frozen($before, [$this->line($d, 1, $day('2026-09-05'), '2000')]);
        $hr = $this->signIn('hr');
        $this->pay($half, $d, '3000');
        $this->pay($half, $d, '400', ['cancelled_at' => now(), 'cancelled_by' => $hr->id, 'cancel_reason' => 'Reason-1']);
        $this->pay($worker, $w, '4000');
        $this->pay($before, $d, '2000');

        $rows = $this->labor('2026-10');

        $this->assertSame(['day_laborer', 'permanent_worker', 'workers', 'engineer', 'office', 'total'], array_keys($rows));
        $this->assertSame(['now' => '3000.000000', 'previous' => '2000.000000', 'change' => '1000.000000'], array_slice($rows['day_laborer']['paid'], 0, 3));
        $this->assertSame(['now' => '200.000000', 'previous' => '100.000000', 'change' => '100.000000'], $rows['day_laborer']['advances']);   // 150 + 50
        $this->assertSame('200.000000', $rows['permanent_worker']['advances']['now']);   // the 999 belongs to the next period
        $this->assertSame(['7000.000000', '400.000000'], [$rows['workers']['paid']['now'], $rows['workers']['advances']['now']]);
        $this->assertSame($rows['workers']['people']['now'], $rows['total']['people']['now']);
        $this->assertSame('8000.000000', $rows['workers']['net']['now']);
    }

    public function test_labor_money_marks_a_group_not_approved_yet_and_is_left_out_with_a_site(): void
    {
        $site = $this->workSite('برج العرب');
        $this->employee('engineer');
        $rows = $this->labor('2026-11');
        $this->assertSame([false, true], [$rows['engineer']['paid']['settled'], $rows['engineer']['estimate']]);
        $this->assertFalse($rows['total']['paid']['settled']);
        $this->assertTrue($rows['office']['paid']['settled']);   // nobody in it: nothing waits
        $this->assertNull($this->dashboard("?month=2026-11&site_id={$site}")['labor']);
    }

    public function test_an_advance_of_someone_whose_type_changed_counts_once_in_the_group_of_its_day(): void
    {
        $site = $this->workSite('برج العرب');
        $e = $this->employee('day_laborer');
        $this->putDay($e, '2026-10-20', ['site_id' => $site, 'in_time' => '08:00', 'out_time' => '16:00', 'advance_amount' => '80'])->assertOk();
        // on both sheets: a permanent worker until the 15th, a day laborer from the 16th
        $this->frozen(Period::startingAt(EmployeeType::PermanentWorker, '2026-09-26'), [$this->line($e, 1, [['2026-10-15', 'work', $site, null, '1'], ['2026-10-20', 'not_employed', null, null, '0']], '10')]);
        $this->frozen(Period::startingAt(EmployeeType::DayLaborer, '2026-10-16'), [$this->line($e, 1, [['2026-10-20', 'work', $site, null, '1']], '10')]);

        $rows = $this->labor('2026-10');

        $this->assertSame(['0.000000', '80.000000', '80.000000'], [$rows['permanent_worker']['advances']['now'], $rows['day_laborer']['advances']['now'], $rows['total']['advances']['now']]);
        $this->assertSame([1, 1, 1], [$rows['permanent_worker']['people']['now'], $rows['day_laborer']['people']['now'], $rows['workers']['people']['now']]);
    }

    public function test_a_site_counts_who_worked_there(): void
    {
        $site = $this->workSite('برج العرب');
        $other = $this->workSite('العامرية');
        [$a, $b] = [(string) Str::uuid7(), (string) Str::uuid7()];
        $this->frozen(Period::startingAt(EmployeeType::DayLaborer, '2026-10-01'), [
            $this->line($a, 1, [['2026-10-01', 'work', $site, null, '330'], ['2026-10-02', 'work', $other, null, '330']], '660'),
            $this->line($b, 2, [['2026-10-01', 'work', $other, null, '330']], '330'),
        ]);

        $data = $this->dashboard("?month=2026-10&site_id={$site}");

        $this->assertSame(['engineer', 'permanent_worker', 'day_laborer'], array_column($data['payroll']['groups'], 'group'));   // no office
        $this->assertSame('330.000000', collect($data['payroll']['groups'])->firstWhere('group', 'day_laborer')['amount']);
        $this->assertSame([1, null, null], [$data['headcount']['total'], $data['headcount']['hired'], $data['headcount']['left']]);
        $this->assertSame([[], '330.000000'], [$data['top_sites'], $data['site_total']]);
    }

    public function test_awaiting_the_ceo_counts_escalated_leave_and_lists_closed_payroll(): void
    {
        $e = $this->employee('office');
        $hr = $this->signIn('hr');
        LeaveRequest::forceCreate(['employee_id' => $e, 'kind' => 'annual', 'from_date' => '2026-11-22', 'to_date' => '2026-11-22', 'days' => 1, 'status' => 'escalated', 'requested_by' => $hr->id]);
        LeaveRequest::forceCreate(['employee_id' => $e, 'kind' => 'annual', 'from_date' => '2026-11-23', 'to_date' => '2026-11-23', 'days' => 1, 'status' => 'pending', 'requested_by' => $hr->id]);

        PayrollPeriod::create(['employee_type' => 'engineer', 'period_start' => '2026-09-26', 'period_end' => '2026-10-25', 'state' => 'closed']);
        PayrollPeriod::create(['employee_type' => 'day_laborer', 'period_start' => '2026-10-16', 'period_end' => '2026-10-31', 'state' => 'closed']);
        PayrollPeriod::create(['employee_type' => 'office', 'period_start' => '2026-10-01', 'period_end' => '2026-10-31', 'state' => 'approved']);
        PayrollPeriod::create(['employee_type' => 'permanent_worker', 'period_start' => '2026-10-26', 'period_end' => '2026-11-25', 'state' => 'open']);

        $this->assertSame(['escalated_leave' => 1, 'pending_cashouts' => 0, 'payroll' => [
            ['group' => 'engineer', 'start' => '2026-09-26', 'end' => '2026-10-25'],
            ['group' => 'day_laborer', 'start' => '2026-10-16', 'end' => '2026-10-31'],
        ]], $this->dashboard()['approvals']);
    }

    public function test_only_the_ceo_and_the_developer_see_it_and_a_future_month_or_unknown_site_is_refused(): void
    {
        $this->signIn('hr');
        $this->getJson('/api/v1/dashboard')->assertForbidden();
        $this->signIn('developer');
        $this->getJson('/api/v1/dashboard')->assertOk()->assertJsonPath('data.month', '2026-11');
        $this->getJson('/api/v1/dashboard?month=2026-12')->assertStatus(422);
        $this->getJson('/api/v1/dashboard?site_id='.Str::uuid7())->assertStatus(422);
        $this->getJson('/api/v1/dashboard?site_id='.$this->leave['friday'])->assertStatus(422);   // a leave row is not a site
    }
}
