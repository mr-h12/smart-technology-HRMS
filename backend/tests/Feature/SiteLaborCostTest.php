<?php

namespace Tests\Feature;

use App\Modules\Attendance\Domain\Period;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Payroll\Domain\Money;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollPeriod;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollSnapshot;
use App\Modules\Pdf\Domain\Contracts\PdfRendererInterface;
use App\Modules\Reports\Application\RenderSiteCostPdf;
use App\Modules\Reports\Application\SiteLaborCostPdf;
use App\Modules\Sites\Infrastructure\Eloquent\Site;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use OpenSpout\Reader\XLSX\Reader;
use Tests\PayoutFixtures;
use Tests\TestCase;

/** «ملخص المواقع» (design 2026-12-15, calculations §8): frozen snapshots only, Σ day cost per site and leave type, overrides on the last site. */
class SiteLaborCostTest extends TestCase
{
    use PayoutFixtures;
    use RefreshDatabase;

    /** @var array<string, string> */
    private array $leave;

    protected function setUp(): void
    {
        parent::setUp();
        $this->payoutSetUp();
        $this->leave = $this->leaveTypes();
    }

    /** @param  list<array{0: string, 1: string, 2: ?string, 3: ?string, 4: string}>  $days  [date, state, site_id, leave_code, day_cost] */
    private function line(string $id, int $code, array $days, string $computed = '0', ?string $final = null): array
    {
        return [
            'employee' => ['id' => $id, 'code' => $code, 'name_ar' => "موظف {$code}", 'name_en' => null],
            'components' => ['net' => ['computed' => $computed, 'override' => null, 'final' => $final ?? $computed]],
            'days' => array_map(fn (array $d) => ['date' => $d[0], 'state' => $d[1], 'site_id' => $d[2], 'leave_code' => $d[3], 'day_cost' => $d[4], 'parts' => [], 'flags' => []], $days),
        ];
    }

    /** A period in $state with one current snapshot of $lines (plus a stale older one that must never be read). */
    private function frozen(Period $p, string $state, array $lines): void
    {
        $row = PayrollPeriod::create(['employee_type' => $p->group->value, 'period_start' => $p->start, 'period_end' => $p->end, 'state' => $state]);
        PayrollSnapshot::create(['payroll_period_id' => $row->id, 'number' => 1, 'data' => ['lines' => [$this->line((string) Str::uuid7(), 999, [['2026-01-01', 'work', null, null, '99999']])]], 'stale_at' => now()]);
        PayrollSnapshot::create(['payroll_period_id' => $row->id, 'number' => 2, 'data' => ['lines' => $lines]]);
    }

    public function test_one_period_sums_day_cost_per_site_and_leave_type_and_puts_the_override_on_the_last_site(): void
    {
        [$a, $b] = [$this->workSite('العامرية'), $this->workSite('برج العرب')];
        $p = Period::startingAt(EmployeeType::DayLaborer, '2026-11-01');
        [$e1, $e2, $e3] = [(string) Str::uuid7(), (string) Str::uuid7(), (string) Str::uuid7()];
        $this->frozen($p, 'approved', [
            // worked A, B, then A again: A is the last site, so HR's +500 goes there
            $this->line($e1, 1, [['2026-11-01', 'work', $a, null, '330.5'], ['2026-11-02', 'work', $b, null, '330'], ['2026-11-03', 'open', $a, null, '330'],
                ['2026-11-07', 'leave', $this->leave['friday'], 'friday', '0']], '990.5', '1490.5'),
            $this->line($e2, 2, [['2026-11-01', 'work', $b, null, '100.125'], ['2026-11-04', 'leave', $this->leave['absent'], 'absent', '0'],
                ['2026-11-05', 'not_employed', null, null, '0']]),
            // all leave and an override: nowhere to put it
            $this->line($e3, 3, [['2026-11-02', 'leave', $this->leave['sick'], 'sick', '50']], '50', '20'),
        ]);

        $data = $this->getJson("/api/v1/site-cost?group=day_laborer&period_start={$p->start}")->assertOk()->json('data');

        $this->assertSame([['group' => 'day_laborer', 'start' => '2026-11-01', 'end' => '2026-11-15', 'state' => 'approved', 'included' => true]], $data['periods']);
        $rows = collect($data['rows'])->keyBy('key');
        $this->assertSame(['site:'.$a, 'site:'.$b, 'leave:absent', 'leave:friday', 'leave:sick', 'unallocated'], array_keys(array_intersect_key($rows->all(), array_flip(array_column($data['rows'], 'key')))));
        $this->assertSame(['site', 'العامرية', 2, '1160.500000'], [$rows['site:'.$a]['kind'], $rows['site:'.$a]['name_ar'], $rows['site:'.$a]['days'], $rows['site:'.$a]['cost']]);
        $this->assertSame([['employee_id' => $e1, 'days' => 2, 'cost' => '1160.500000']], $rows['site:'.$a]['people']);
        $this->assertSame([2, '430.125000'], [$rows['site:'.$b]['days'], $rows['site:'.$b]['cost']]);
        $this->assertSame([$e1, $e2], array_column($rows['site:'.$b]['people'], 'employee_id'));   // by cost
        $this->assertSame(['leave', 'friday', 1, '0.000000'], [$rows['leave:friday']['kind'], $rows['leave:friday']['leave_code'], $rows['leave:friday']['days'], $rows['leave:friday']['cost']]);
        $this->assertSame(['50.000000', '-30.000000'], [$rows['leave:sick']['cost'], $rows['unallocated']['cost']]);
        $this->assertSame([0, [['employee_id' => $e3, 'days' => 0, 'cost' => '-30.000000']]], [$rows['unallocated']['days'], $rows['unallocated']['people']]);
        $this->assertSame('1610.625000', $data['total']);   // 1160.5 + 430.125 + 0 + 0 + 50 − 30
        $this->assertSame([1, 2, 3], array_column($data['employees'], 'code'));
    }

    public function test_an_open_period_is_listed_and_never_read(): void
    {
        $p = Period::startingAt(EmployeeType::Engineer, '2026-10-26');
        $this->frozen($p, 'open', [$this->line((string) Str::uuid7(), 1, [['2026-10-26', 'work', $this->workSite(), null, '100']])]);

        $data = $this->getJson("/api/v1/site-cost?group=engineer&period_start={$p->start}")->assertOk()->json('data');

        $this->assertSame([false, 'open'], [$data['periods'][0]['included'], $data['periods'][0]['state']]);
        $this->assertSame([[], [], '0.000000'], [$data['rows'], $data['employees'], $data['total']]);
        // a period with no payroll row at all is open too
        $this->assertSame('open', $this->getJson('/api/v1/site-cost?group=permanent_worker&period_start=2026-10-26')->assertOk()->json('data.periods.0.state'));
    }

    public function test_a_month_adds_the_closed_groups_and_names_the_open_ones(): void
    {
        $site = $this->workSite();
        $e = (string) Str::uuid7();
        $this->frozen(Period::startingAt(EmployeeType::Engineer, '2026-10-26'), 'closed', [$this->line($e, 1, [['2026-11-02', 'work', $site, null, '200']])]);
        $this->frozen(Period::startingAt(EmployeeType::DayLaborer, '2026-11-16'), 'approved', [$this->line((string) Str::uuid7(), 2, [['2026-11-16', 'work', $site, null, '300']])]);
        // a December laborer half is not November's
        $this->frozen(Period::startingAt(EmployeeType::DayLaborer, '2026-12-01'), 'approved', [$this->line((string) Str::uuid7(), 3, [['2026-12-01', 'work', $site, null, '7']])]);

        $data = $this->getJson('/api/v1/site-cost?month=2026-11')->assertOk()->json('data');

        $this->assertSame([
            ['engineer', '2026-10-26', '2026-11-25', 'closed', true],
            ['permanent_worker', '2026-10-26', '2026-11-25', 'open', false],
            ['day_laborer', '2026-11-01', '2026-11-15', 'open', false],
            ['day_laborer', '2026-11-16', '2026-11-30', 'approved', true],
        ], array_map(fn (array $p) => array_values($p), $data['periods']));
        $this->assertSame([2, '500.000000'], [$data['rows'][0]['days'], $data['total']]);
        $this->assertSame([['engineer', 1], ['day_laborer', 2]], array_map(fn (array $x) => [$x['group'], $x['code']], $data['employees']));
    }

    public function test_a_real_close_is_read_from_its_snapshot(): void
    {
        [$p, $id] = $this->payoutPeriod('1000.000000');   // an engineer with no recorded day; HR pinned the net to 1000

        $data = $this->getJson("/api/v1/site-cost?group=engineer&period_start={$p->start}")->assertOk()->json('data');

        $line = PayrollSnapshot::whereNull('stale_at')->latest('number')->firstOrFail()->data['lines'][0];
        $rows = collect($data['rows'])->keyBy('key');
        $this->assertTrue($data['periods'][0]['included']);
        $this->assertSame([$id], array_column($data['employees'], 'id'));
        // every day with a cost lands on a row, and the override's difference on «unallocated» (no work day): the total is the final net's
        // days plus that difference, so nothing is lost or counted twice
        $days = Money::sum('0', ...array_map(fn (array $d) => (string) $d['day_cost'], $line['days']));
        $difference = Money::sub((string) $line['components']['net']['final'], (string) $line['components']['net']['computed']);
        $this->assertSame(Money::round6(Money::add($days, $difference)), $data['total']);
        $this->assertSame(Money::round6($difference), $rows['unallocated']['cost']);
    }

    public function test_the_export_has_the_summary_and_the_sites_by_people_matrix(): void
    {
        $site = $this->workSite('العامرية');
        $p = Period::startingAt(EmployeeType::DayLaborer, '2026-11-01');
        $this->frozen($p, 'approved', [
            $this->line((string) Str::uuid7(), 7, [['2026-11-01', 'work', $site, null, '330.555'], ['2026-11-06', 'leave', $this->leave['friday'], 'friday', '0']]),
        ]);
        Site::where(['kind' => 'leave', 'leave_code' => 'friday'])->update(['name_ar' => 'اجازة الجمعة']);

        $res = $this->get("/api/v1/site-cost/export?group=day_laborer&period_start={$p->start}", ['Accept-Language' => 'ar'])->assertOk();
        $this->assertSame('attachment; filename=site-cost-day_laborer-2026-11-01.xlsx', $res->headers->get('content-disposition'));

        $reader = new Reader;
        $reader->open($res->getFile()->getPathname());
        $sheets = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $sheets[$sheet->getName()][] = $row->toArray();
            }
        }
        $reader->close();

        $summary = $sheets['ملخص المواقع'];
        $this->assertSame('عمال اليومية — من 2026-11-01 إلى 2026-11-15', $summary[0][0]);
        $this->assertSame('محسوب: عمال اليومية من 2026-11-01 إلى 2026-11-15 (معتمدة)', $summary[1][0]);
        $this->assertSame(['الموقع', 'الأيام', 'عدد الأفراد', 'التكلفة'], $summary[2]);
        $this->assertSame(['العامرية', 1, 1, 330.56], $summary[3]);
        $this->assertSame(['اجازة الجمعة', 1, 1, 0], array_map(fn ($v) => is_float($v) && $v == 0.0 ? 0 : $v, $summary[4]));
        $this->assertSame('الإجمالي', $summary[5][0]);
        $matrix = $sheets['المواقع × الأفراد'];
        $this->assertSame(['الموقع', 'موظف 7 (7)', 'الإجمالي'], $matrix[0]);
        $this->assertSame(['العامرية', 330.56, 330.56], $matrix[1]);
    }

    public function test_bad_scopes_are_422(): void
    {
        $this->getJson('/api/v1/site-cost')->assertStatus(422);
        $this->getJson('/api/v1/site-cost?group=office&period_start=2026-11-01')->assertStatus(422)->assertJsonPath('error.details.0.field', 'group');
        $this->getJson('/api/v1/site-cost?group=engineer&period_start=2026-11-01')->assertStatus(422)->assertJsonPath('error.details.0.field', 'period_start');
        $this->getJson('/api/v1/site-cost?month=2026-13')->assertStatus(422);
        $this->getJson('/api/v1/site-cost?month=2026-11&group=engineer&period_start=2026-10-26')->assertStatus(422);
    }

    public function test_hr_the_ceo_and_the_developer_read_it_and_a_site_manager_does_not(): void
    {
        foreach (['hr', 'ceo', 'developer'] as $role) {
            $this->signIn($role);
            $this->getJson('/api/v1/site-cost?month=2026-11')->assertOk();
        }
        $this->actingAs($this->managerOf($this->workSite()), 'api');
        $this->getJson('/api/v1/site-cost?month=2026-11')->assertForbidden();
        $this->get('/api/v1/site-cost/export?month=2026-11')->assertForbidden();
    }

    /** An approved laborer half with one person at one site; returns the query string of its scope. */
    private function pdfScope(string $cost = '330'): string
    {
        $p = Period::startingAt(EmployeeType::DayLaborer, '2026-11-01');
        $this->frozen($p, 'approved', [$this->line((string) Str::uuid7(), 7, [['2026-11-01', 'work', $this->workSite('العامرية'), null, $cost]])]);

        return "group=day_laborer&period_start={$p->start}";
    }

    public function test_the_pdf_is_queued_once_then_ready_and_downloaded(): void
    {
        Queue::fake();
        Storage::fake('local');
        $q = $this->pdfScope();

        $this->getJson("/api/v1/site-cost/pdf?{$q}")->assertOk()->assertJsonPath('data.status', 'none');
        $this->postJson("/api/v1/site-cost/pdf?{$q}")->assertStatus(202)->assertJsonPath('data.status', 'pending');
        $this->postJson("/api/v1/site-cost/pdf?{$q}")->assertStatus(202);   // a second click adds no job
        Queue::assertPushed(RenderSiteCostPdf::class, 1);
        $this->getJson("/api/v1/site-cost/pdf?{$q}")->assertJsonPath('data.status', 'pending');
        $this->get("/api/v1/site-cost/pdf/download?{$q}")->assertNotFound();

        $job = Queue::pushed(RenderSiteCostPdf::class)->first();
        $html = null;
        $renderer = $this->createMock(PdfRendererInterface::class);
        $renderer->expects($this->once())->method('pdf')->willReturnCallback(function (string $h) use (&$html) {
            $html = $h;

            return '%PDF-1.7 fake';
        });
        $job->handle($renderer, app(SiteLaborCostPdf::class));

        // Arabic, the summary and each row's people, and no signature line
        $this->assertStringContainsString('ملخص المواقع', $html);
        $this->assertStringContainsString('عمال اليومية — من 2026-11-01 إلى 2026-11-15', $html);
        $this->assertStringContainsString('العامرية', $html);
        $this->assertStringContainsString('موظف 7', $html);
        $this->assertStringContainsString('330.00', $html);
        $this->assertStringNotContainsString('توقيع', $html);
        $this->getJson("/api/v1/site-cost/pdf?{$q}")->assertJsonPath('data.status', 'ready');
        $this->postJson("/api/v1/site-cost/pdf?{$q}")->assertOk()->assertJsonPath('data.status', 'ready');
        $res = $this->get("/api/v1/site-cost/pdf/download?{$q}")->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertSame('attachment; filename=site-cost-day_laborer-2026-11-01.pdf', $res->headers->get('content-disposition'));
    }

    public function test_changed_figures_make_a_new_pdf_and_the_old_file_is_never_answered(): void
    {
        Queue::fake();
        Storage::fake('local');
        $q = $this->pdfScope();
        $this->postJson("/api/v1/site-cost/pdf?{$q}")->assertStatus(202);
        $renderer = $this->createStub(PdfRendererInterface::class);
        $renderer->method('pdf')->willReturn('%PDF-1.7 fake');
        Queue::pushed(RenderSiteCostPdf::class)->first()->handle($renderer, app(SiteLaborCostPdf::class));
        $this->getJson("/api/v1/site-cost/pdf?{$q}")->assertJsonPath('data.status', 'ready');

        // the period is re-closed with other figures
        PayrollSnapshot::whereNull('stale_at')->update(['data' => ['lines' => [$this->line((string) Str::uuid7(), 7, [['2026-11-01', 'work', Site::where('kind', 'work')->value('id'), null, '400']])]]]);

        $this->getJson("/api/v1/site-cost/pdf?{$q}")->assertJsonPath('data.status', 'none');
        $this->get("/api/v1/site-cost/pdf/download?{$q}")->assertNotFound();
        $this->postJson("/api/v1/site-cost/pdf?{$q}")->assertStatus(202);
        Queue::assertPushed(RenderSiteCostPdf::class, 2);
    }

    public function test_a_failed_render_reads_failed_until_asked_again_and_a_scope_with_no_cost_is_422(): void
    {
        Queue::fake();
        Storage::fake('local');
        $q = $this->pdfScope();
        $this->postJson("/api/v1/site-cost/pdf?{$q}")->assertStatus(202);
        $job = Queue::pushed(RenderSiteCostPdf::class)->first();
        $job->failed(null);
        $this->getJson("/api/v1/site-cost/pdf?{$q}")->assertJsonPath('data.status', 'failed');
        $this->postJson("/api/v1/site-cost/pdf?{$q}")->assertStatus(202)->assertJsonPath('data.status', 'pending');

        $this->postJson('/api/v1/site-cost/pdf?month=2027-03')->assertStatus(422)->assertJsonPath('error.details.0.field', 'scope');
    }

    public function test_the_pdf_routes_need_site_cost_view(): void
    {
        $this->actingAs($this->managerOf($this->workSite()), 'api');
        $this->getJson('/api/v1/site-cost/pdf?month=2026-11')->assertForbidden();
        $this->postJson('/api/v1/site-cost/pdf?month=2026-11')->assertForbidden();
        $this->get('/api/v1/site-cost/pdf/download?month=2026-11')->assertForbidden();
    }
}
