<?php

namespace Tests\Feature;

use App\Modules\Attendance\Domain\Period;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Identity\Infrastructure\Eloquent\User;
use App\Modules\Payroll\Application\PayrollSheet;
use App\Modules\Settings\Application\BusinessRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/** The late permission (إذن تأخير; owner 2026-12-04, answers 1أ and س1–س4 أ). */
class LatePermissionTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    private const DATE = '2026-11-10';

    private string $site;

    private string $worker;

    private User $manager;

    private User $hr;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cairo(self::DATE.' 12:00');
        $this->hr = $this->signIn('hr');
        $this->leaveTypes();
        $this->site = $this->workSite('Site-1');
        $this->manager = $this->managerOf($this->site);
        $this->homeSite($this->worker = $this->employee('permanent_worker', '2026-01-01', ['salary' => '9000']), $this->site, '2026-01-01');
        DB::table('settings')->where('key', 'worker_shift_start')->update(['value' => '09:00']);
        DB::table('settings')->where('key', 'worker_shift_end')->update(['value' => '16:00']);
        BusinessRules::forgetCache();
    }

    public function test_the_site_manager_asks_hr_approves_and_payroll_counts_lateness_after_its_end(): void
    {
        $this->actingAs($this->manager, 'api');
        $this->postJson('/api/v1/attendance/site-day', ['site_id' => $this->site, 'date' => self::DATE, 'rows' => [
            ['employee_id' => $this->worker, 'site_id' => $this->site, 'in_time' => '10:40', 'out_time' => '16:00'],
        ]])->assertOk();
        $id = $this->ask()->assertCreated()
            ->assertJsonPath('data.status', 'pending')->assertJsonPath('data.minutes', 90)->assertJsonPath('data.to', '10:30')
            ->json('data.id');
        $this->getJson('/api/v1/attendance/site-day?site_id='.$this->site.'&date='.self::DATE)->assertOk()
            ->assertJsonPath('data.rows.0.requests.late.status', 'pending');
        $this->assertDatabaseHas('notifications', ['user_id' => $this->hr->id, 'type' => 'attendance_request_created']);

        // Pending: payroll still deducts 100 − 15 = 85 minutes × 0.625 × 2.
        $this->assertSame('106.250000', $this->lateness());

        $this->actingAs($this->hr, 'api');
        $this->getJson('/api/v1/attendance/requests?type=late')->assertOk()
            ->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.in_time', '09:00:00');
        $this->postJson("/api/v1/attendance/requests/{$id}/approve", ['version' => 1])->assertOk()->assertJsonPath('data.status', 'approved');

        // In at 10:40, permission until 10:30: 10 minutes, inside the grace.
        $this->assertSame('0.000000', $this->lateness());
        $this->assertDatabaseHas('notifications', ['user_id' => $this->manager->id, 'type' => 'attendance_request_decided']);
        $this->assertDatabaseHas('audit_log', ['entity_id' => $id]);
    }

    public function test_hr_records_an_office_permission_approved_at_once(): void
    {
        $office = $this->employee('office');
        $this->postJson('/api/v1/attendance/late-permissions', ['employee_id' => $office, 'date' => self::DATE, 'from' => '09:00', 'to' => '11:00', 'reason' => 'Doctor'])
            ->assertCreated()->assertJsonPath('data.status', 'approved')->assertJsonPath('data.site_id', null);
        $this->assertDatabaseMissing('notifications', ['type' => 'attendance_request_created']);
    }

    public function test_the_site_manager_reaches_only_their_own_field_people(): void
    {
        $office = $this->employee('office');
        $other = $this->workSite('Site-2');
        $stranger = $this->employee('permanent_worker');
        $this->homeSite($stranger, $other, '2026-01-01');
        $this->actingAs($this->manager, 'api');

        $this->ask(['employee_id' => $office])->assertStatus(422)->assertJsonPath('error.code', 'site_not_in_reach');
        $this->ask(['employee_id' => $stranger])->assertStatus(422)->assertJsonPath('error.code', 'site_not_in_reach');
        $this->ask(['site_id' => $other])->assertStatus(422)->assertJsonPath('error.code', 'site_not_in_reach');
        $this->ask(['to' => '08:30'])->assertStatus(422);   // the end must follow the start
    }

    public function test_one_permission_a_day_and_a_refused_one_can_be_asked_again(): void
    {
        $this->actingAs($this->manager, 'api');
        $id = $this->ask()->assertCreated()->json('data.id');
        $this->ask()->assertStatus(409)->assertJsonPath('error.code', 'late_permission_exists');

        $this->actingAs($this->hr, 'api');
        $this->postJson("/api/v1/attendance/requests/{$id}/refuse", ['version' => 1, 'reason' => 'No'])->assertOk();
        $this->actingAs($this->manager, 'api');
        $this->ask(['to' => '10:00'])->assertCreated()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.version', 3);
    }

    public function test_the_limits_are_settings_and_blank_means_none(): void
    {
        $this->putJson('/api/v1/settings', ['late_permission_max_minutes' => '60', 'late_permission_max_per_month' => '1'])->assertOk()
            ->assertJsonPath('data.late_permission_max_minutes', '60');
        $this->actingAs($this->manager, 'api');
        $this->ask()->assertStatus(422)->assertJsonPath('error.code', 'late_permission_too_long');
        $this->ask(['to' => '10:00'])->assertCreated();
        $this->ask(['date' => '2026-11-09', 'to' => '10:00'])->assertStatus(422)->assertJsonPath('error.code', 'late_permission_month_limit');

        $this->actingAs($this->hr, 'api');
        $this->putJson('/api/v1/settings', ['late_permission_max_minutes' => '', 'late_permission_max_per_month' => null])->assertOk()
            ->assertJsonPath('data.late_permission_max_minutes', '')->assertJsonPath('data.late_permission_max_per_month', '');
        $this->actingAs($this->manager, 'api');
        $this->ask(['date' => '2026-11-09'])->assertCreated();
    }

    public function test_the_monthly_limit_counts_within_the_attendance_period(): void
    {
        $this->putJson('/api/v1/settings', ['late_permission_max_per_month' => '1'])->assertOk();
        $this->actingAs($this->manager, 'api');
        $this->ask(['date' => '2026-11-20', 'to' => '10:00'])->assertCreated();
        $this->ask(['date' => '2026-11-27', 'to' => '10:00'])->assertCreated();   // the 26th starts a new period for a permanent worker
        $this->ask(['date' => '2026-11-28', 'to' => '10:00'])->assertStatus(422)->assertJsonPath('error.code', 'late_permission_month_limit');
    }

    public function test_none_in_a_locked_period(): void
    {
        $this->actingAs($this->manager, 'api');
        $id = $this->ask(['date' => '2026-10-20'])->assertCreated()->json('data.id');
        $this->actingAs($this->hr, 'api');
        $this->postJson('/api/v1/attendance/locks', ['group' => 'permanent_worker', 'period_start' => '2026-09-26', 'confirm_missing' => true])->assertCreated();

        $this->postJson("/api/v1/attendance/requests/{$id}/approve", ['version' => 1])->assertStatus(423);
        $this->postJson("/api/v1/attendance/requests/{$id}/refuse", ['version' => 1, 'reason' => 'Late'])->assertOk();
        $this->ask(['date' => '2026-10-21'])->assertStatus(423);
    }

    public function test_withdrawing(): void
    {
        $this->actingAs($this->manager, 'api');
        $id = $this->ask()->assertCreated()->json('data.id');
        $this->deleteJson("/api/v1/attendance/late-permissions/{$id}", ['version' => 1])->assertOk();
        $this->assertSoftDeleted('attendance_requests', ['id' => $id]);

        $id = $this->ask()->assertCreated()->json('data.id');
        $this->actingAs($this->hr, 'api');
        $this->postJson("/api/v1/attendance/requests/{$id}/approve", ['version' => 1])->assertOk();
        $this->actingAs($this->manager, 'api');
        $this->deleteJson("/api/v1/attendance/late-permissions/{$id}", ['version' => 2])->assertNotFound();
        $this->actingAs($this->hr, 'api');
        $this->deleteJson("/api/v1/attendance/late-permissions/{$id}", ['version' => 1])->assertConflict();
        $this->deleteJson("/api/v1/attendance/late-permissions/{$id}", ['version' => 2])->assertOk();
        $this->assertSoftDeleted('attendance_requests', ['id' => $id]);
    }

    /** @param array<string, mixed> $override */
    private function ask(array $override = []): TestResponse
    {
        return $this->postJson('/api/v1/attendance/late-permissions', [
            'employee_id' => $this->worker, 'date' => self::DATE, 'from' => '09:00', 'to' => '10:30', 'reason' => 'Traffic', 'site_id' => $this->site,
            ...$override,
        ]);
    }

    private function lateness(): string
    {
        $out = app(PayrollSheet::class)->compute(Period::containing(EmployeeType::PermanentWorker, self::DATE));
        foreach ($out['lines'] as $line) {
            if ($line['employee']['id'] === $this->worker) {
                return $line['components']['lateness']['final'] ?? $line['components']['lateness'];
            }
        }
        $this->fail('no line');
    }
}
