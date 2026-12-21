<?php

namespace Tests\Feature;

use App\Modules\Payroll\Domain\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/** GET /payroll/summary (item D2): every group's sheet for the periods ending in a month, and the grand total of net and paid. */
class PayrollSummaryTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    private string $a;

    private string $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cairo('2026-11-05 10:00');
        $this->signIn('hr');
        $this->leaveTypes();
        $this->a = $this->workSite('Site-A');
        $this->b = $this->workSite('Site-B');
        $day = ['in_time' => '08:00', 'out_time' => '17:00'];
        $e1 = $this->employee('engineer');
        $e2 = $this->employee('engineer');
        $d = $this->employee('day_laborer');
        $this->putDay($e1, '2026-10-01', ['site_id' => $this->a, ...$day])->assertOk();
        $this->putDay($e2, '2026-10-01', ['site_id' => $this->b, ...$day])->assertOk();
        $this->putDay($d, '2026-10-02', ['site_id' => $this->a, ...$day])->assertOk();
        $this->putDay($d, '2026-10-20', ['site_id' => $this->b, ...$day])->assertOk();
    }

    /** @return array<string, mixed> */
    private function summary(string $query = 'month=2026-10'): array
    {
        return $this->getJson('/api/v1/payroll/summary?'.$query)->assertOk()->json('data');
    }

    public function test_one_entry_per_period_ending_in_the_month_with_day_laborers_twice(): void
    {
        $data = $this->summary();

        $this->assertSame('2026-10', $data['month']);
        $this->assertSame(
            [['office', '2026-09-26', '2026-10-25'], ['engineer', '2026-09-26', '2026-10-25'], ['permanent_worker', '2026-09-26', '2026-10-25'], ['day_laborer', '2026-10-01', '2026-10-15'], ['day_laborer', '2026-10-16', '2026-10-31']],
            array_map(fn (array $p) => [$p['group'], $p['period_start'], $p['period_end']], $data['periods']),
        );
        foreach ($data['periods'] as $p) {
            $this->assertSame('open', $p['payroll']['state']);
            $this->assertArrayHasKey('version', $p['payroll']);
            $this->assertArrayHasKey('lines', $p);
            $this->assertArrayHasKey('payout', $p);
        }
    }

    public function test_a_period_is_the_sheet_endpoint_figure_for_figure_and_the_grand_total_sums_them(): void
    {
        $data = $this->summary();
        $net = '0';
        foreach ($data['periods'] as $p) {
            $sheet = $this->getJson("/api/v1/payroll/{$p['group']}/{$p['period_start']}")->assertOk()->json('data');
            $this->assertSame($sheet['totals'], $p['totals']);
            $this->assertSame($sheet['lines'], $p['lines']);
            $net = Money::add($net, $p['totals']['net'] ?? '0');
        }

        $this->assertSame('18000.000000', $data['periods'][1]['totals']['net']);
        $this->assertSame(Money::round6($net), $data['totals']['net']);
        $this->assertSame('0.000000', $data['totals']['paid']);
    }

    public function test_the_site_filter_narrows_every_period_as_on_the_sheet(): void
    {
        $data = $this->summary('month=2026-10&site_id='.$this->a);

        $this->assertSame('9000.000000', $data['periods'][1]['totals']['net']);       // engineers: only the one at A
        $this->assertSame([], $data['periods'][0]['lines']);                          // office: no one is listed by site
        $this->assertCount(1, $data['periods'][3]['lines']);                          // day laborer, first half, worked at A
        $this->assertSame([], $data['periods'][4]['lines']);                          // second half: worked at B only
        $net = array_reduce($data['periods'], fn (string $c, array $p) => Money::add($c, $p['totals']['net'] ?? '0'), '0');
        $this->assertSame(Money::round6($net), $data['totals']['net']);
        $this->getJson('/api/v1/payroll/summary?month=2026-10&site_id=nope')->assertUnprocessable();
    }

    public function test_a_month_is_required_and_well_formed(): void
    {
        $this->getJson('/api/v1/payroll/summary')->assertUnprocessable();
        $this->getJson('/api/v1/payroll/summary?month=2026-13')->assertUnprocessable();
    }

    public function test_the_office_period_ending_in_december_starts_on_26_november(): void
    {
        $office = array_values(array_filter($this->summary('month=2026-12')['periods'], fn (array $p) => $p['group'] === 'office'));

        $this->assertSame([['2026-11-26', '2026-12-25']], array_map(fn (array $p) => [$p['period_start'], $p['period_end']], $office));
    }

    public function test_a_site_manager_is_forbidden(): void
    {
        $this->actingAs($this->managerOf($this->a), 'api');

        $this->getJson('/api/v1/payroll/summary?month=2026-10')->assertForbidden()->assertJsonPath('error.code', 'permission_denied');
    }
}
