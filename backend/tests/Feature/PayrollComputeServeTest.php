<?php

namespace Tests\Feature;

use App\Modules\Attendance\Domain\Period;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Payroll\Application\PayrollSheet;
use App\Modules\Settings\Application\BusinessRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/** PayrollSheet::compute, the one compute path a close stores and serves (design 2026-11-28, "Snapshot"): no change to what sheet() returns. */
class PayrollComputeServeTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cairo('2026-11-05 10:00');
        $this->signIn('hr');
        $this->leaveTypes();
        $this->workSite();
    }

    public function test_compute_reads_settings_once(): void
    {
        $this->employee('engineer');
        BusinessRules::forgetCache();
        $reads = 0;
        DB::listen(function ($q) use (&$reads): void {
            $reads += str_contains($q->sql, 'from "settings"') ? 1 : 0;
        });

        app(PayrollSheet::class)->compute($this->period(EmployeeType::Engineer));

        $this->assertSame(1, $reads);
    }

    public function test_compute_returns_the_settings_the_lines_used(): void
    {
        $this->employee('engineer');
        $before = app(BusinessRules::class)->all();

        $out = app(PayrollSheet::class)->compute($this->period(EmployeeType::Engineer));
        app(BusinessRules::class)->update(['month_days' => '31']);

        $this->assertSame($before, $out['settings']);
        $this->assertSame('30', $before['month_days']);
        $this->assertSame('30', $out['rates']['monthDays']);
    }

    public function test_component_order_equals_component_keys_of_a_line(): void
    {
        foreach (['engineer', 'day_laborer', 'office'] as $type) {
            $this->employee($type);
            $out = app(PayrollSheet::class)->compute($this->period(EmployeeType::from($type)));
            $this->assertNotSame([], $out['component_order'], $type);
            $this->assertSame(array_keys($out['lines'][0]['components']), $out['component_order'], $type);
            $this->assertArrayHasKey('days', $out['lines'][0]);
        }

        $empty = app(PayrollSheet::class)->compute($this->period(EmployeeType::PermanentWorker));
        $this->assertSame([], $empty['component_order']);
        $this->assertSame([], $empty['lines']);
    }

    public function test_sheet_output_unchanged(): void
    {
        $this->employee('engineer');
        $p = $this->period(EmployeeType::Engineer);
        $sheet = app(PayrollSheet::class)->sheet($p);
        $out = app(PayrollSheet::class)->compute($p);

        $this->assertSame(['lines', 'totals', 'locked', 'payroll', 'payout', 'unsigned'], array_keys($sheet));
        $this->assertSame($out['totals'], $sheet['totals']);
        $this->assertArrayNotHasKey('days', $sheet['lines'][0]);
        $this->assertSame('9000.000000', $sheet['totals']['net']);
    }

    private function period(EmployeeType $t): Period
    {
        return Period::startingAt($t, $t === EmployeeType::Office || $t === EmployeeType::DayLaborer ? '2026-10-01' : '2026-09-26');
    }
}
