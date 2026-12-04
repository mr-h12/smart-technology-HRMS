<?php

namespace Tests\Feature;

use App\Modules\Attendance\Domain\Period;
use App\Modules\Employees\Application\EmployeeService;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Identity\Infrastructure\Eloquent\User;
use App\Modules\Payroll\Application\PayrollSheet;
use App\Modules\Settings\Application\BusinessRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/**
 * Whether the overtime a site manager records needs HR's approval, a setting per field type (owner, 2026-12-04, revised س4, answers
 * 1أ–4أ). Shift 09:00–16:00, salary 9,000: minute rate 0.625, overtime × 1.5.
 */
class OvertimeApprovalSettingTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    private const DATE = '2026-10-22';

    private string $site;

    private User $manager;

    private User $hr;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cairo(self::DATE.' 19:00');
        $this->hr = $this->signIn('hr');
        $this->leaveTypes();
        $this->site = $this->workSite('Site-1');
        $this->manager = $this->managerOf($this->site);
        DB::table('settings')->where('key', 'worker_shift_start')->update(['value' => '09:00']);
        DB::table('settings')->where('key', 'worker_shift_end')->update(['value' => '16:00']);
        BusinessRules::forgetCache();
    }

    public function test_the_seeded_values_keep_todays_behaviour_and_the_setting_is_a_switch(): void
    {
        $this->getJson('/api/v1/settings')->assertOk()
            ->assertJsonPath('data.overtime_needs_approval_engineer', '1')
            ->assertJsonPath('data.overtime_needs_approval_permanent_worker', '0')
            ->assertJsonPath('data.overtime_needs_approval_day_laborer', '1')
            ->assertJsonMissingPath('data.overtime_needs_approval_office');
        $this->putJson('/api/v1/settings', ['overtime_needs_approval_engineer' => '2'])->assertUnprocessable();
        $this->putJson('/api/v1/settings', ['overtime_needs_approval_engineer' => '0'])->assertOk()
            ->assertJsonPath('data.overtime_needs_approval_engineer', '0');
    }

    public function test_an_engineer_without_approval_gets_the_overtime_at_once(): void
    {
        $this->setting('engineer', '0');
        $engineer = $this->engineer();

        $this->save($engineer, '17:00')->assertOk()->assertJsonPath('data.rows.0.requests.overtime', null);
        $this->assertSame(60, $this->day($engineer)->ot_minutes);
        $this->assertDatabaseCount('attendance_requests', 0);
        $this->assertSame('56.250000', $this->overtime(EmployeeType::Engineer, $engineer));   // 60 × 0.625 × 1.5
    }

    public function test_a_pending_request_from_before_the_change_stays_pending(): void
    {
        $engineer = $this->engineer();
        $this->save($engineer, '17:00')->assertOk()->assertJsonPath('data.rows.0.requests.overtime.status', 'pending');
        $this->setting('engineer', '0');

        $this->assertDatabaseHas('attendance_requests', ['employee_id' => $engineer, 'type' => 'overtime', 'status' => 'pending']);
        $this->assertSame(0, $this->day($engineer)->ot_minutes);
        $this->assertSame('0.000000', $this->overtime(EmployeeType::Engineer, $engineer));
    }

    public function test_a_permanent_worker_with_approval_waits_for_hr_then_hrs_own_change_counts_from_the_times(): void
    {
        $this->setting('permanent_worker', '1');
        $worker = $this->employee('permanent_worker');
        $this->homeSite($worker, $this->site, '2026-01-01');

        $id = $this->save($worker, '17:00')->assertOk()
            ->assertJsonPath('data.rows.0.requests.overtime.status', 'pending')
            ->assertJsonPath('data.rows.0.requests.overtime.minutes', 60)
            ->json('data.rows.0.requests.overtime.id');
        $this->assertSame('0.000000', $this->overtime(EmployeeType::PermanentWorker, $worker));

        $this->actingAs($this->hr, 'api')->postJson("/api/v1/attendance/requests/{$id}/approve", ['version' => 1])->assertOk();
        $this->assertSame('56.250000', $this->overtime(EmployeeType::PermanentWorker, $worker));
        $this->assertSame('entered', $this->day($worker)->source);

        // HR's own entry needs no approval: a later departure counts from the times, 120 minutes.
        $day = $this->day($worker);
        $this->putDay($worker, self::DATE, [
            'version' => $day->version, 'site_id' => $this->site, 'in_time' => '09:00', 'out_time' => '18:00',
            'scheduled_in' => '09:00', 'scheduled_out' => '16:00', 'transport' => 'full',
        ])->assertOk();
        $this->assertSame('112.500000', $this->overtime(EmployeeType::PermanentWorker, $worker));
    }

    public function test_a_permanent_worker_without_approval_keeps_todays_automatic_overtime(): void
    {
        $worker = $this->employee('permanent_worker');
        $this->homeSite($worker, $this->site, '2026-01-01');

        $this->save($worker, '17:00')->assertOk()->assertJsonPath('data.rows.0.requests.overtime', null);
        $this->assertSame('56.250000', $this->overtime(EmployeeType::PermanentWorker, $worker));
    }

    private function engineer(): string
    {
        $engineer = $this->employee('engineer');
        app(EmployeeService::class)->assignManager($engineer, ['manager_id' => $this->manager->id, 'effective_from' => '2026-01-01']);

        return $engineer;
    }

    private function setting(string $type, string $value): void
    {
        $this->actingAs($this->hr, 'api')->putJson('/api/v1/settings', ["overtime_needs_approval_{$type}" => $value])->assertOk();
    }

    private function save(string $employee, string $out): TestResponse
    {
        return $this->actingAs($this->manager, 'api')->postJson('/api/v1/attendance/site-day', [
            'site_id' => $this->site, 'date' => self::DATE,
            'rows' => [['employee_id' => $employee, 'site_id' => $this->site, 'in_time' => '09:00', 'out_time' => $out]],
        ]);
    }

    private function day(string $employee): object
    {
        return DB::table('attendance_days')->where(['date' => self::DATE, 'employee_id' => $employee])->firstOrFail();
    }

    private function overtime(EmployeeType $type, string $employee): string
    {
        $out = app(PayrollSheet::class)->compute(Period::containing($type, self::DATE));
        foreach ($out['lines'] as $line) {
            if ($line['employee']['id'] === $employee) {
                $c = $line['components']['overtime'];

                return is_array($c) ? $c['final'] : $c;
            }
        }
        $this->fail('no line');
    }
}
