<?php

namespace Tests\Feature;

use App\Modules\Attendance\Domain\Period;
use App\Modules\Attendance\Infrastructure\Eloquent\AttendanceDay;
use App\Modules\Employees\Application\EmployeeService;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Payroll\Application\PayrollSheet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/**
 * A day laborer becomes a permanent worker on any day (owner, 2026-12-13, F2; calculations §10). The worker earns 330 a day as a day
 * laborer and 6000 a month (day rate 6000 ÷ 30 = 200) as a permanent worker from Sunday 2026-12-20. His permanent-worker period is
 * 2026-11-26 → 2026-12-25 (30 days; Nov 26 – Dec 19 = 24 days before the change, Dec 20–25 = 6 days from it); his day-laborer
 * half-month is 2026-12-16 → 2026-12-31 and pays him to Dec 19.
 */
class MidPeriodTypeChangeTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    private string $site;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cairo('2027-02-01 10:00');
        $this->signIn('hr');
        $this->leaveTypes();
        $this->site = $this->workSite();
    }

    public function test_full_pays_the_whole_salary_and_the_days_before_are_neither_absence_nor_deducted(): void
    {
        $id = $this->changedOn('2026-12-20', 'full');

        $line = $this->sheet()->employee(Period::startingAt(EmployeeType::PermanentWorker, '2026-11-26'), $id);

        // full: the monthly salary, 6000; nothing deducted for Nov 26 – Dec 19.
        $this->assertSame('6000.000000', $line['components']['salary']['final']);
        $this->assertSame('0.000000', $line['components']['not_employed']['final']);
        $this->assertSame('0.000000', $line['components']['absence']['final']);
        // Dec 21 worked at the site: the day rate 200 is its day cost; the days before the change cost nothing here (no غ, no leave code).
        $states = array_column($line['days'], 'state', 'date');
        $this->assertSame(array_fill(0, 24, 'not_employed'), array_values(array_slice($states, 0, 24)));
        $this->assertSame([null], array_values(array_unique(array_column(array_slice($line['days'], 0, 24), 'leave_code'))));
        $this->assertSame(['0.000000'], array_values(array_unique(array_column(array_slice($line['days'], 0, 24), 'day_cost'))));
        $this->assertSame('work', $states['2026-12-21']);
        $this->assertSame('200.000000', array_column($line['days'], 'day_cost', 'date')['2026-12-21']);
    }

    public function test_prorated_pays_the_days_from_the_change_to_the_period_end(): void
    {
        $id = $this->changedOn('2026-12-20', 'prorated');

        $line = $this->sheet()->employee(Period::startingAt(EmployeeType::PermanentWorker, '2026-11-26'), $id);

        // prorated: 6000 ÷ 30 × 6 days (Dec 20–25, both counted) = 1200; no not-employed deduction on top.
        $this->assertSame('1200.000000', $line['components']['salary']['final']);
        $this->assertSame('0.000000', $line['components']['not_employed']['final']);
        $this->assertSame('0.000000', $line['components']['absence']['final']);
    }

    public function test_prorated_counts_days_at_salary_over_30_in_a_31_day_period(): void
    {
        // Period 2026-12-26 → 2027-01-25 (31 days); change on 2027-01-20: 6000 ÷ 30 × 6 (Jan 20–25) = 1200 (the mid-period hire rule
        // would give 6000 − 25 × 200 = 1000). full still pays 6000.
        $prorated = $this->changedOn('2027-01-20', 'prorated');
        $full = $this->changedOn('2027-01-20', 'full');
        $p = Period::startingAt(EmployeeType::PermanentWorker, '2026-12-26');

        $this->assertSame('1200.000000', $this->sheet()->employee($p, $prorated)['components']['salary']['final']);
        $this->assertSame('6000.000000', $this->sheet()->employee($p, $full)['components']['salary']['final']);
        $this->assertSame('0.000000', $this->sheet()->employee($p, $full)['components']['not_employed']['final']);
    }

    public function test_the_day_laborer_half_month_ends_the_day_before_the_change_so_no_day_is_paid_twice(): void
    {
        $id = $this->changedOn('2026-12-20', 'full');

        $line = $this->sheet()->employee(Period::startingAt(EmployeeType::DayLaborer, '2026-12-16'), $id);

        // Worked Dec 16, 17 and 19 as a day laborer (Dec 18 is a Friday): 3 × 330 = 990. Dec 20–31 belong to the monthly line.
        $this->assertSame('990.000000', $line['components']['wages']['final']);
        $states = array_column($line['days'], 'state', 'date');
        $this->assertSame(array_fill(0, 12, 'not_employed'), array_values(array_slice($states, 4)));
        $this->assertSame('2026-12-20', array_key_first(array_slice($states, 4)));
        $this->assertSame('0.000000', array_column($line['days'], 'day_cost', 'date')['2026-12-21']);
        $this->assertSame('330.000000', array_column($line['days'], 'day_cost', 'date')['2026-12-19']);
    }

    public function test_api_lets_only_a_day_laborer_to_permanent_worker_change_start_mid_period_and_needs_the_first_month_pay(): void
    {
        $laborer = $this->employee('day_laborer');
        $url = "/api/v1/employees/{$laborer}/type-changes";
        $this->withHeader('Accept-Language', 'en')->postJson($url, ['type' => 'permanent_worker', 'effective_from' => '2026-12-20'])
            ->assertStatus(422)->assertJsonPath('error.details.0.field', 'first_month_pay')->assertJsonPath('error.details.0.message', "Choose the first month's pay: full or prorated.");
        $this->postJson($url, ['type' => 'permanent_worker', 'effective_from' => '2026-12-20', 'first_month_pay' => 'monthly'])->assertStatus(422);
        $this->postJson($url, ['type' => 'permanent_worker', 'effective_from' => '2026-12-20', 'first_month_pay' => 'prorated'])->assertCreated()
            ->assertJsonPath('data.type_changes.1.first_month_pay', 'prorated');
        // The choice is audited with the change.
        $audit = DB::table('audit_log')->where(['entity_type' => 'employee_type_changes', 'event' => 'CREATED'])->orderByDesc('id')->first();
        $this->assertSame('prorated', json_decode((string) $audit?->new_values, true)['first_month_pay']);

        // Every other change keeps the period-start rule: the other direction, another new type, another old type.
        $worker = $this->employee('permanent_worker');
        $this->withHeader('Accept-Language', 'en')->postJson("/api/v1/employees/{$worker}/type-changes", ['type' => 'day_laborer', 'effective_from' => '2026-12-20', 'first_month_pay' => 'full'])
            ->assertStatus(422)->assertJsonPath('error.details.0.field', 'effective_from')
            ->assertJsonPath('error.details.0.message', 'A type change must start on the first day of a period of the new type.');
        $other = $this->employee('day_laborer');
        $this->postJson("/api/v1/employees/{$other}/type-changes", ['type' => 'engineer', 'effective_from' => '2026-12-20', 'first_month_pay' => 'full'])->assertStatus(422);
        $office = $this->employee('office');
        $this->postJson("/api/v1/employees/{$office}/type-changes", ['type' => 'permanent_worker', 'effective_from' => '2026-12-20', 'first_month_pay' => 'full'])->assertStatus(422);

        // At a period start nothing is prorated, so the choice is not stored.
        $this->postJson("/api/v1/employees/{$other}/type-changes", ['type' => 'permanent_worker', 'effective_from' => '2026-12-26', 'first_month_pay' => 'full'])->assertCreated()
            ->assertJsonPath('data.type_changes.1.first_month_pay', null);
    }

    /** A day laborer (hired 2026-01-01 at 330 a day) who becomes a permanent worker at 6000 on $date, with a few worked days around it. */
    private function changedOn(string $date, string $firstMonthPay): string
    {
        $id = $this->employee('day_laborer');
        app(EmployeeService::class)->addTypeChange($id, ['type' => 'permanent_worker', 'effective_from' => $date, 'first_month_pay' => $firstMonthPay]);
        app(EmployeeService::class)->addPayChange($id, ['effective_from' => $date, 'salary' => '6000']);
        foreach (['2026-12-16', '2026-12-17', '2026-12-19', '2026-12-21'] as $day) {
            AttendanceDay::create([
                'employee_id' => $id, 'date' => $day, 'site_id' => $this->site, 'in_time' => '08:00', 'out_time' => '17:00', 'source' => 'entered', 'version' => 1,
            ]);
        }

        return $id;
    }

    private function sheet(): PayrollSheet
    {
        return app(PayrollSheet::class);
    }
}
