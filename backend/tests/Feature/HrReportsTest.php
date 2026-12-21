<?php

namespace Tests\Feature;

use App\Modules\Attendance\Domain\Period;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollPayment;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollPeriod;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollSnapshot;
use App\Modules\Pdf\Domain\Contracts\PdfRendererInterface;
use App\Modules\Reports\Application\HrReportsPdf;
use App\Modules\Reports\Application\HrReportTable;
use App\Modules\Reports\Application\RenderHrReportPdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/** «التقارير» (design 2026-12-16-hr-reports): five reports over a month range, the filters, the Excel export and who reads them. */
class HrReportsTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cairo('2026-11-19 10:00');
        $this->signIn('hr');
    }

    /**
     * @param  list<array{0: string, 1: string, 2: ?string, 3: ?string}>  $days
     * @param  array<string, string>  $components
     */
    private function line(string $id, int $code, array $days, array $components): array
    {
        return [
            'employee' => ['id' => $id, 'code' => $code, 'name_ar' => "موظف {$code}", 'name_en' => null],
            'components' => array_map(fn (string $v) => ['computed' => $v, 'override' => null, 'final' => $v], $components),
            'days' => array_map(fn (array $d) => ['date' => $d[0], 'state' => $d[1], 'site_id' => $d[2], 'leave_code' => $d[3], 'day_cost' => '100', 'parts' => [], 'flags' => []], $days),
        ];
    }

    private function frozen(Period $p, array $lines): PayrollPeriod
    {
        $row = PayrollPeriod::create(['employee_type' => $p->group->value, 'period_start' => $p->start, 'period_end' => $p->end, 'state' => 'approved']);
        PayrollSnapshot::create(['payroll_period_id' => $row->id, 'number' => 1, 'data' => ['lines' => $lines]]);

        return $row;
    }

    public function test_a_closed_month_gives_each_report_from_its_payroll_lines(): void
    {
        $site = $this->workSite('برج العرب');
        $e = $this->employee('engineer', '2020-01-01');
        $period = $this->frozen(Period::startingAt(EmployeeType::Engineer, '2026-09-26'), [
            $this->line($e, 1, [
                ['2026-10-01', 'work', $site, null], ['2026-10-02', 'work', $site, null], ['2026-10-03', 'leave', null, 'annual'],
                ['2026-10-04', 'leave', null, 'absent'], ['2026-10-05', 'leave', null, 'friday'], ['2026-10-06', 'missing', null, null],
            ], ['salary' => '3000', 'overtime' => '200', 'absence' => '100', 'advances' => '50', 'insured_basic' => '2000', 'net' => '3050']),
        ]);
        $snapshot = PayrollSnapshot::where('payroll_period_id', $period->id)->value('id');
        PayrollPayment::create(['payroll_period_id' => $period->id, 'employee_id' => $e, 'payroll_snapshot_id' => $snapshot, 'amount' => '1000', 'paid_on' => '2026-10-27', 'method' => 'cash']);
        PayrollPayment::create(['payroll_period_id' => $period->id, 'employee_id' => $e, 'payroll_snapshot_id' => $snapshot, 'amount' => '500', 'paid_on' => '2026-10-27', 'method' => 'cash', 'cancelled_at' => now(), 'cancelled_by' => $this->signIn('hr')->id, 'cancel_reason' => 'Reason-1']);

        $data = $this->getJson('/api/v1/reports?from=2026-10&to=2026-10&type=engineer')->assertOk()->json('data');

        $this->assertSame(['engineer'], $data['groups']);
        $this->assertSame([1, 1], [$data['headcount'][0]['groups'][0]['count'], $data['headcount'][0]['total']]);
        $att = $data['attendance'][0]['groups'][0];
        $this->assertSame([2, 1, 1, 1, 1], [$att['work'], $att['codes']['annual'], $att['codes']['absent'], $att['codes']['friday'], $att['missing']]);
        $this->assertSame(['annual' => 1, 'casual' => 0, 'sick' => 0, 'unpaid' => 0], array_intersect_key($data['leave']['months'][0]['groups'][0], array_flip(['annual', 'casual', 'sick', 'unpaid'])));
        $pay = $data['payroll']['months'][0]['groups'][0];
        // earnings 3000 + 200; deductions 100 + 50; insured basic is shown only; the cancelled payment does not count
        $this->assertSame(['3200.000000', '150.000000', '3050.000000', '3050.000000', '1000.000000', '2050.000000', false], [$pay['earnings'], $pay['deductions'], $pay['net'], $pay['due'], $pay['paid'], $pay['remaining'], $pay['estimate']]);
        $this->assertSame(2026, $data['leave']['year']);
        $this->assertSame([$e], array_column($data['leave']['balances'], 'id'));
    }

    public function test_the_range_total_sums_the_months_and_headcount_averages_the_months_with_people(): void
    {
        // both start with the October period, so September's open estimate has nobody
        $a = $this->employee('engineer', '2026-09-26');
        $b = $this->employee('engineer', '2026-09-26');
        $this->frozen(Period::startingAt(EmployeeType::Engineer, '2026-09-26'), [
            $this->line($a, 1, [['2026-10-01', 'work', null, null], ['2026-10-02', 'leave', null, 'annual']], ['salary' => '3000', 'net' => '3000']),
            $this->line($b, 2, [['2026-10-01', 'work', null, null]], ['salary' => '1000.5', 'net' => '1000.5']),
        ]);
        $this->frozen(Period::startingAt(EmployeeType::Engineer, '2026-10-26'), [
            $this->line($a, 1, [['2026-10-27', 'work', null, null], ['2026-10-28', 'leave', null, 'annual']], ['salary' => '2000', 'net' => '2000']),
        ]);
        $this->employee('engineer', '2026-10-05');   // hired in October
        $this->employee('engineer', '2026-11-02');   // and in November

        // September is in the range but has nobody, so it is not in the average
        $data = $this->getJson('/api/v1/reports?from=2026-09&to=2026-11&type=engineer')->assertOk()->json('data');
        $totals = $data['totals'];

        $this->assertSame(['months' => 2, 'groups' => [['group' => 'engineer', 'average' => '1.50']], 'average' => '1.50'], $totals['headcount']);
        $this->assertSame([3, 2], [$totals['attendance'][0]['work'], $totals['attendance'][0]['codes']['annual']]);
        $this->assertSame(2, $totals['leave'][0]['annual']);
        $pay = $totals['payroll'][0];
        $this->assertSame(['6000.500000', '6000.500000', null, false], [$pay['net'], $pay['earnings'], $pay['people'], $pay['estimate']]);
        $this->assertSame([4, 0], [$totals['turnover'][0]['hired'], $totals['turnover'][0]['left']]);   // 2 in September, 1 each after

        // Excel and PDF print the same last rows, in bold / shaded
        $table = HrReportTable::build('payroll', $data, 'ar');
        $this->assertSame(['إجمالي الفترة', 'مهندس', null], array_slice($table['sections'][0]['totals'][0], 0, 3));
        $this->assertSame('6,000.50', $table['sections'][0]['totals'][0][5]->display());
        $this->assertSame('متوسط الشهر', HrReportTable::build('headcount', $data, 'ar')['sections'][0]['totals'][0][0]);
    }

    public function test_turnover_counts_hired_and_left_by_the_type_on_that_date(): void
    {
        $this->employee('engineer', '2026-10-05');
        $left = $this->employee('permanent_worker', '2020-01-01');
        DB::table('employees')->where('id', $left)->update(['termination_date' => '2026-10-20']);
        $this->employee('engineer', '2026-11-02');

        $data = $this->getJson('/api/v1/reports?from=2026-10&to=2026-11')->assertOk()->json('data');

        $october = collect($data['turnover'][0]['groups'])->keyBy('group');
        $this->assertSame('2026-10', $data['turnover'][0]['month']);
        $this->assertSame([1, 0, 0, 1], [$october['engineer']['hired'], $october['engineer']['left'], $october['permanent_worker']['hired'], $october['permanent_worker']['left']]);
        $this->assertSame(1, collect($data['turnover'][1]['groups'])->firstWhere('group', 'engineer')['hired']);
    }

    public function test_a_site_keeps_who_worked_there_shows_the_site_cost_and_no_turnover(): void
    {
        $site = $this->workSite('برج العرب');
        $other = $this->workSite('العامرية');
        [$a, $b] = [(string) Str::uuid7(), (string) Str::uuid7()];
        $this->frozen(Period::startingAt(EmployeeType::DayLaborer, '2026-10-01'), [
            $this->line($a, 1, [['2026-10-01', 'work', $site, null], ['2026-10-02', 'work', $other, null]], ['wages' => '200', 'net' => '200']),
            $this->line($b, 2, [['2026-10-01', 'work', $other, null]], ['wages' => '100', 'net' => '100']),
        ]);

        $data = $this->getJson("/api/v1/reports?from=2026-10&to=2026-10&site_id={$site}")->assertOk()->json('data');

        $this->assertSame(['engineer', 'permanent_worker', 'day_laborer'], $data['groups']);   // no office
        $this->assertNull($data['turnover']);
        $this->assertTrue($data['payroll']['site']);
        $laborers = collect($data['payroll']['months'][0]['groups'])->firstWhere('group', 'day_laborer');
        $this->assertSame([1, '100.000000'], [$laborers['people'], $laborers['cost']]);
        $this->assertSame(1, $data['headcount'][0]['total']);
    }

    public function test_an_open_month_is_an_estimate(): void
    {
        $this->employee('engineer', '2020-01-01');

        $data = $this->getJson('/api/v1/reports?from=2026-11&to=2026-11&type=engineer')->assertOk()->json('data');

        $this->assertTrue($data['months'][0]['periods'][0]['estimate']);
        $this->assertTrue($data['payroll']['months'][0]['groups'][0]['estimate']);
        $this->assertTrue($data['totals']['payroll'][0]['estimate']);   // the range total carries «تقديري» too
        $this->assertStringContainsString('(تقديري)', (string) HrReportTable::build('payroll', $data, 'ar')['sections'][0]['totals'][0][1]);
    }

    public function test_the_range_is_checked(): void
    {
        $this->getJson('/api/v1/reports?from=2026-11&to=2026-10')->assertStatus(422)->assertJsonPath('error.details.0.field', 'from');
        $this->getJson('/api/v1/reports?from=2025-10&to=2026-10')->assertStatus(422);   // 13 months
        $this->getJson('/api/v1/reports?from=2026-11&to=2026-12')->assertStatus(422)->assertJsonPath('error.details.0.field', 'to');
        $this->getJson('/api/v1/reports?from=2026-10&to=2026-10&site_id='.Str::uuid7())->assertStatus(422);
    }

    public function test_each_report_exports_as_excel(): void
    {
        $this->employee('engineer', '2026-10-05');
        foreach (['headcount', 'attendance', 'leave', 'payroll', 'turnover'] as $report) {
            $this->get("/api/v1/reports/export?report={$report}&from=2026-10&to=2026-10")->assertOk()
                ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
                ->assertDownload("{$report}-2026-10-2026-10.xlsx");
        }
        $this->get('/api/v1/reports/export?report=nothing&from=2026-10&to=2026-10')->assertStatus(422);
    }

    public function test_a_report_pdf_is_queued_once_then_ready_and_new_figures_make_a_new_file(): void
    {
        Queue::fake();
        Storage::fake('local');
        $this->employee('engineer', '2026-10-05');
        $q = 'report=turnover&from=2026-10&to=2026-10';

        $this->getJson("/api/v1/reports/pdf?{$q}")->assertOk()->assertJsonPath('data.status', 'none');
        $this->postJson("/api/v1/reports/pdf?{$q}")->assertStatus(202)->assertJsonPath('data.status', 'pending');
        $this->postJson("/api/v1/reports/pdf?{$q}")->assertStatus(202);   // a second click adds no job
        Queue::assertPushed(RenderHrReportPdf::class, 1);
        // the page's poll while it renders reads the cache, never the report again (review 2026-12-18)
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson("/api/v1/reports/pdf?{$q}")->assertOk()->assertJsonPath('data.status', 'pending');
        $this->assertSame([], array_filter(DB::getQueryLog(), fn (array $l) => str_contains($l['query'], 'employees')));
        DB::disableQueryLog();
        $this->get("/api/v1/reports/pdf/download?{$q}")->assertNotFound();

        $html = null;
        $renderer = $this->createMock(PdfRendererInterface::class);
        $renderer->expects($this->once())->method('pdf')->willReturnCallback(function (string $h) use (&$html) {
            $html = $h;

            return '%PDF-1.7 fake';
        });
        Queue::pushed(RenderHrReportPdf::class)->first()->handle($renderer, app(HrReportsPdf::class));

        // Arabic, the range, the table, and no signature line
        $this->assertStringContainsString('دوران الموظفين', $html);
        $this->assertStringContainsString('2026-10', $html);
        $this->assertStringContainsString('مهندس', $html);
        $this->assertStringNotContainsString('توقيع', $html);
        $this->getJson("/api/v1/reports/pdf?{$q}")->assertJsonPath('data.status', 'ready');
        $this->postJson("/api/v1/reports/pdf?{$q}")->assertOk()->assertJsonPath('data.status', 'ready');
        $this->get("/api/v1/reports/pdf/download?{$q}")->assertOk()->assertHeader('content-type', 'application/pdf')
            ->assertDownload('turnover-2026-10-2026-10.pdf');

        // one more hire changes the figures: the old file is never answered
        $this->employee('engineer', '2026-10-20');
        $this->getJson("/api/v1/reports/pdf?{$q}")->assertJsonPath('data.status', 'none');
        $this->get("/api/v1/reports/pdf/download?{$q}")->assertNotFound();
    }

    public function test_a_failed_pdf_reads_failed_until_asked_again(): void
    {
        Queue::fake();
        Storage::fake('local');
        $q = 'report=headcount&from=2026-10&to=2026-10';
        $this->postJson("/api/v1/reports/pdf?{$q}")->assertStatus(202);
        Queue::pushed(RenderHrReportPdf::class)->first()->failed(null);
        $this->getJson("/api/v1/reports/pdf?{$q}")->assertJsonPath('data.status', 'failed');
        $this->postJson("/api/v1/reports/pdf?{$q}")->assertStatus(202)->assertJsonPath('data.status', 'pending');
        Queue::assertPushed(RenderHrReportPdf::class, 2);
        $this->getJson('/api/v1/reports/pdf?report=nothing&from=2026-10&to=2026-10')->assertStatus(422);
        $this->signIn('manager');
        $this->postJson("/api/v1/reports/pdf?{$q}")->assertForbidden();
    }

    public function test_hr_and_the_ceo_read_the_reports_and_a_site_manager_does_not(): void
    {
        $this->signIn('ceo');
        $this->getJson('/api/v1/reports?from=2026-10&to=2026-10')->assertOk();
        $this->signIn('manager');
        $this->getJson('/api/v1/reports?from=2026-10&to=2026-10')->assertForbidden();
    }
}
