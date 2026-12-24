<?php

namespace Tests\Feature;

use App\Modules\Attendance\Application\AttendanceLocks;
use App\Modules\Attendance\Domain\Period;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Payroll\Application\PayrollClose;
use App\Modules\Payroll\Domain\Money;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollPeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/** The payroll sheet's `site_id` filter (item D1): the employees with a worked day at the site, totals and paid figures from those lines. */
class PayrollSiteFilterTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    private const URL = '/api/v1/payroll/engineer/2026-09-26';

    private string $a;

    private string $b;

    /** @var array{0: string, 1: string, 2: string} an engineer at A only, at B only, and at both */
    private array $e;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cairo('2026-11-05 10:00');
        $this->signIn('hr');
        $this->leaveTypes();
        $this->a = $this->workSite('Site-A');
        $this->b = $this->workSite('Site-B');
        $this->e = [$this->employee('engineer'), $this->employee('engineer'), $this->employee('engineer')];
        $day = ['in_time' => '08:00', 'out_time' => '17:00'];
        $this->putDay($this->e[0], '2026-10-01', ['site_id' => $this->a, ...$day])->assertOk();
        $this->putDay($this->e[1], '2026-10-01', ['site_id' => $this->b, ...$day])->assertOk();
        $this->putDay($this->e[2], '2026-10-01', ['site_id' => $this->a, ...$day])->assertOk();
        $this->putDay($this->e[2], '2026-10-02', ['site_id' => $this->b, ...$day])->assertOk();
    }

    /** @return list<string> */
    private function ids(array $query = []): array
    {
        return array_column(array_column($this->getJson(self::URL.'?'.http_build_query($query))->assertOk()->json('data.lines'), 'employee'), 'id');
    }

    private function freeze(): void
    {
        $p = Period::startingAt(EmployeeType::Engineer, '2026-09-26');
        app(AttendanceLocks::class)->lock($p->group, $p->start, true);
        app(PayrollClose::class)->close($p, null);
        app(PayrollClose::class)->approve($p, 1);
    }

    /** The filtered sheet's totals are the column sums of its own lines. */
    private function assertTotalsAreLineSums(array $data): void
    {
        $this->assertNotEmpty($data['totals']);
        foreach ($data['totals'] as $component => $total) {
            $sum = Money::round6(Money::sum(...array_map(fn (array $l) => $l['components'][$component]['final'], $data['lines'])));
            $this->assertSame($sum, $total, $component);
        }
    }

    public function test_only_who_worked_at_the_site_and_the_employee_at_two_sites_is_under_both(): void
    {
        $this->assertEqualsCanonicalizing($this->e, $this->ids());
        $this->assertEqualsCanonicalizing([$this->e[0], $this->e[2]], $this->ids(['site_id' => $this->a]));
        $this->assertEqualsCanonicalizing([$this->e[1], $this->e[2]], $this->ids(['site_id' => $this->b]));
    }

    public function test_totals_follow_the_filtered_lines_and_the_unfiltered_sheet_is_unchanged(): void
    {
        $all = $this->getJson(self::URL)->assertOk()->json('data');
        $only = $this->getJson(self::URL.'?site_id='.$this->a)->assertOk()->json('data');

        $this->assertCount(3, $all['lines']);
        $this->assertCount(2, $only['lines']);
        $this->assertTotalsAreLineSums($all);
        $this->assertTotalsAreLineSums($only);
        $this->assertSame(array_keys($all['totals']), array_keys($only['totals']));
        $this->assertSame('27000.000000', $all['totals']['net']);
        $this->assertSame('18000.000000', $only['totals']['net']);
    }

    public function test_a_site_nobody_worked_at_gives_an_empty_sheet_with_zero_totals(): void
    {
        $data = $this->getJson(self::URL.'?site_id='.$this->workSite('Site-C'))->assertOk()->json('data');

        $this->assertSame([], $data['lines']);
        $this->assertSame('0.000000', $data['totals']['net']);
    }

    public function test_an_office_employee_with_that_optional_site_is_not_listed_on_the_filtered_office_sheet(): void
    {
        $office = $this->employee('office');
        $this->homeSite($office, $this->a, '2026-10-01');
        $url = '/api/v1/payroll/office/2026-09-26';
        $ids = fn (string $q) => array_column(array_column($this->getJson($url.$q)->assertOk()->json('data.lines'), 'employee'), 'id');

        $this->assertContains($office, $ids(''));
        $this->assertSame([], $ids('?site_id='.$this->a));
    }

    public function test_an_unknown_or_malformed_site_is_422(): void
    {
        $this->getJson(self::URL.'?site_id=00000000-0000-4000-8000-000000000000')->assertUnprocessable();
        $this->getJson(self::URL.'?site_id=nope')->assertUnprocessable();
    }

    public function test_an_approved_snapshot_is_filtered_the_same_way_with_paid_figures_of_the_filtered_lines(): void
    {
        $this->freeze();
        $version = PayrollPeriod::sole()->version;
        foreach ([[$this->e[0], '1000'], [$this->e[1], '500']] as [$id, $amount]) {
            $this->postJson(self::URL.'/payments', ['idempotency_key' => fake()->uuid(), 'version' => $version, 'employee_id' => $id, 'amount' => $amount, 'paid_on' => '2026-11-05', 'method' => 'cash'])->assertOk();
        }

        $all = $this->getJson(self::URL)->assertOk()->json('data');
        $a = $this->getJson(self::URL.'?site_id='.$this->a)->assertOk()->json('data');

        $this->assertSame('approved', $a['payroll']['state']);
        $this->assertEqualsCanonicalizing([$this->e[0], $this->e[2]], array_column(array_column($a['lines'], 'employee'), 'id'));
        $this->assertTotalsAreLineSums($a);
        $this->assertSame('18000.000000', $a['totals']['net']);
        $this->assertSame('1500.000000', $all['payout']['paid']);
        $this->assertSame('1000.000000', $a['payout']['paid']);
        $this->assertSame('1000.000000', $a['payout']['by_method']['cash']);
        $this->assertSame('17000.000000', $a['payout']['remaining']);
        $this->assertSame(2, $a['payout']['lines_unpaid'] + $a['payout']['lines_partial']);
        $this->assertCount(2, $a['lines']);   // no stray line for the payment of someone filtered out
    }

    public function test_the_filter_does_not_widen_access(): void
    {
        $this->actingAs($this->managerOf($this->a), 'api');

        $this->getJson(self::URL.'?site_id='.$this->a)->assertForbidden()->assertJsonPath('error.code', 'permission_denied');
    }
}
