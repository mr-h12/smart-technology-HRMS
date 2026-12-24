<?php

namespace Tests\Feature;

use App\Modules\Attendance\Domain\Period;
use App\Modules\Attendance\Infrastructure\Eloquent\AttendanceDay;
use App\Modules\Employees\Application\EmployeeService;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Payroll\Application\PayrollClose;
use App\Modules\Payroll\Application\PayrollSheet;
use App\Modules\Settings\Application\BusinessRules;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/** A closed or approved period is served from its snapshot (design 2026-11-28, "Serving it"), with the `payroll` status block. */
class PayrollSnapshotServeTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    private string $site;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cairo('2026-11-05 10:00');
        $this->signIn('hr');
        $this->leaveTypes();
        $this->site = $this->workSite();
    }

    private function period(EmployeeType $t): Period
    {
        return Period::containing($t, '2026-10-10');
    }

    private function day(string $id, string $date, array $values = []): void
    {
        AttendanceDay::create(['employee_id' => $id, 'date' => $date, 'site_id' => $this->site, 'in_time' => '08:00', 'out_time' => '17:00', 'source' => 'entered', 'version' => 1, ...$values]);
    }

    private function close(Period $p, ?int $version = null): void
    {
        $this->lockRecorded($p->group, $p->start);
        app(PayrollClose::class)->close($p, $version);
    }

    /** @return array<string, mixed> without the payroll block, and the attendance lock, which differ by design */
    private function plain(array $r): array
    {
        unset($r['payroll'], $r['locked'], $r['unsigned']);   // state, not pay: the sign-off warning shows only while open

        return $r;
    }

    public function test_served_sheet_equals_the_live_sheet_before_close_for_each_type(): void
    {
        foreach (['engineer', 'day_laborer', 'office'] as $type) {
            $id = $this->employee($type);
            $this->employee($type);
            $this->day($id, '2026-10-01', ['ot_minutes' => 60]);
            $this->day($id, '2026-10-02', ['in_time' => '08:30']);
            $p = $this->period(EmployeeType::from($type));
            $this->lockRecorded($p->group, $p->start);
            $live = app(PayrollSheet::class)->sheet($p);

            app(PayrollClose::class)->close($p, null);
            $served = app(PayrollSheet::class)->sheet($p);

            $this->assertSame('closed', $served['payroll']['state']);
            $this->assertEquals($this->plain($live), $this->plain($served), $type);
            $this->assertSame(array_keys($live['totals']), array_keys($served['totals']));
            foreach ($live['lines'] as $i => $line) {
                $this->assertSame(array_keys($line['components']), array_keys($served['lines'][$i]['components']));
            }
        }
    }

    public function test_served_sheet_ignores_a_later_settings_edit(): void
    {
        $this->employee('engineer');
        $p = $this->period(EmployeeType::Engineer);
        $this->close($p);
        $before = app(PayrollSheet::class)->sheet($p);

        app(BusinessRules::class)->update(['overtime_multiplier' => '3', 'month_days' => '28']);

        $this->assertEquals($before, app(PayrollSheet::class)->sheet($p));
    }

    public function test_served_sheet_ignores_a_later_wage_or_entry_change_in_live_tables(): void
    {
        $id = $this->employee('engineer');
        $this->day($id, '2026-10-01');
        $p = $this->period(EmployeeType::Engineer);
        $this->close($p);
        $before = app(PayrollSheet::class)->sheet($p);

        DB::table('employee_pay_changes')->update(['salary' => '12000']);
        AttendanceDay::where('employee_id', $id)->update(['ot_minutes' => 120]);
        DB::table('payroll_entries')->insert(['id' => (string) Str::uuid7(), 'employee_id' => $id, 'employee_type' => 'engineer', 'period_start' => $p->start, 'bonus' => '500', 'version' => 1, 'created_at' => now(), 'updated_at' => now()]);

        $this->assertEquals($before, app(PayrollSheet::class)->sheet($p));
    }

    public function test_employee_endpoint_serves_days_from_the_snapshot(): void
    {
        $id = $this->employee('engineer');
        $this->day($id, '2026-10-01');
        $p = $this->period(EmployeeType::Engineer);
        $this->lockRecorded($p->group, $p->start);
        $live = app(PayrollSheet::class)->employee($p, $id);
        app(PayrollClose::class)->close($p, null);
        AttendanceDay::where('employee_id', $id)->update(['ot_minutes' => 120]);

        $served = app(PayrollSheet::class)->employee($p, $id);

        $this->assertNotEmpty($served['days']);
        $this->assertEquals($this->plain($live), $this->plain($served));
        $this->assertSame('closed', $served['payroll']['state']);
        $this->expectException(ModelNotFoundException::class);
        app(PayrollSheet::class)->employee($p, (string) Str::uuid());
    }

    public function test_payroll_block_is_open_with_null_version_and_empty_history_without_a_row(): void
    {
        $id = $this->employee('engineer');
        $p = $this->period(EmployeeType::Engineer);
        $expected = ['state' => 'open', 'version' => null, 'number' => null, 'closed_by' => null, 'closed_at' => null, 'decided_by' => null, 'decided_at' => null, 'decision_reason' => null, 'history' => []];

        $this->assertSame($expected, app(PayrollSheet::class)->sheet($p)['payroll']);
        $this->assertSame($expected, app(PayrollSheet::class)->employee($p, $id)['payroll']);
    }

    public function test_payroll_block_after_close_names_closer_and_number(): void
    {
        $this->employee('engineer');
        $p = $this->period(EmployeeType::Engineer);
        $hr = $this->signIn('hr');
        $this->close($p);

        $b = app(PayrollSheet::class)->sheet($p)['payroll'];

        $this->assertSame(['closed', 1, 1], [$b['state'], $b['version'], $b['number']]);
        $this->assertSame(['id' => (string) $hr->id, 'name' => (string) $hr->name], $b['closed_by']);
        $this->assertNotNull($b['closed_at']);
        $this->assertSame([null, null, null], [$b['decided_by'], $b['decided_at'], $b['decision_reason']]);
        $this->assertSame([['number' => 1, 'closed_at' => $b['closed_at'], 'outcome' => 'pending', 'decision_reason' => null, 'decided_at' => null]], $b['history']);
    }

    public function test_leaver_archived_after_close_stays_on_the_served_sheet(): void
    {
        $leaver = $this->employee('engineer');
        $p = $this->period(EmployeeType::Engineer);
        $this->close($p);
        app(EmployeeService::class)->update($leaver, ['termination_date' => '2026-11-04']);

        $sheet = app(PayrollSheet::class)->sheet($p);

        $this->assertSame([$leaver], array_column(array_column($sheet['lines'], 'employee'), 'id'));
        $this->assertSame($leaver, app(PayrollSheet::class)->employee($p, $leaver)['employee']['id']);
    }
}
