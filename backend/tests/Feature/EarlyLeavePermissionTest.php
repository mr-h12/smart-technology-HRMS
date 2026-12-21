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

/** The early-leave permission (إذن انصراف; owner 2026-12-05): the permitted early-departure minutes are not deducted. */
class EarlyLeavePermissionTest extends TestCase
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
        $this->cairo(self::DATE.' 18:00');
        $this->hr = $this->signIn('hr');
        $this->leaveTypes();
        $this->site = $this->workSite('Site-1');
        $this->manager = $this->managerOf($this->site);
        $this->homeSite($this->worker = $this->employee('permanent_worker', '2026-01-01', ['salary' => '9000']), $this->site, '2026-01-01');
        DB::table('settings')->where('key', 'worker_shift_start')->update(['value' => '09:00']);
        DB::table('settings')->where('key', 'worker_shift_end')->update(['value' => '16:00']);
        BusinessRules::forgetCache();
    }

    public function test_the_site_manager_asks_hr_approves_and_the_permitted_minutes_leave_the_early_flag(): void
    {
        $this->actingAs($this->manager, 'api');
        $this->postJson('/api/v1/attendance/site-day', ['site_id' => $this->site, 'date' => self::DATE, 'rows' => [
            ['employee_id' => $this->worker, 'site_id' => $this->site, 'in_time' => '09:00', 'out_time' => '14:30'],
        ]])->assertOk();
        $id = $this->ask()->assertCreated()
            ->assertJsonPath('data.type', 'early')->assertJsonPath('data.status', 'pending')->assertJsonPath('data.minutes', 60)
            ->json('data.id');
        $this->getJson('/api/v1/attendance/site-day?site_id='.$this->site.'&date='.self::DATE)->assertOk()
            ->assertJsonPath('data.rows.0.requests.early.status', 'pending')->assertJsonPath('data.rows.0.requests.late', null);
        $this->assertDatabaseHas('notifications', ['user_id' => $this->hr->id, 'type' => 'attendance_request_created']);

        // Pending: left at 14:30, 90 minutes before 16:00, all shown to HR.
        $this->assertSame(['early_departure:90'], $this->dayFlags());

        $this->actingAs($this->hr, 'api');
        $this->getJson('/api/v1/attendance/requests?type=early')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.in_time', '15:00:00');
        $this->getJson('/api/v1/attendance/requests?type=late')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson("/api/v1/attendance/requests/{$id}/approve", ['version' => 1])->assertOk()->assertJsonPath('data.status', 'approved');

        // Approved from 15:00: the 60 permitted minutes are not deducted, the 30 before it still show.
        $this->assertSame(['early_departure:30'], $this->dayFlags());
        $this->assertDatabaseHas('notifications', ['user_id' => $this->manager->id, 'type' => 'attendance_request_decided']);
        $this->assertDatabaseHas('audit_log', ['entity_id' => $id]);
    }

    public function test_hr_records_an_office_permission_approved_at_once_and_a_late_one_the_same_day(): void
    {
        $office = $this->employee('office');
        $body = ['employee_id' => $office, 'date' => self::DATE, 'from' => '15:00', 'to' => '17:00', 'reason' => 'Doctor'];
        $this->postJson('/api/v1/attendance/early-leave-permissions', $body)
            ->assertCreated()->assertJsonPath('data.status', 'approved')->assertJsonPath('data.site_id', null);
        $this->postJson('/api/v1/attendance/early-leave-permissions', $body)->assertStatus(409)->assertJsonPath('error.code', 'early_leave_permission_exists');
        // the two kinds are separate: a late permission on the same day is allowed
        $this->postJson('/api/v1/attendance/late-permissions', [...$body, 'from' => '09:00', 'to' => '10:00'])->assertCreated();
        $this->assertDatabaseMissing('notifications', ['type' => 'attendance_request_created']);
    }

    public function test_the_site_manager_reaches_only_their_own_field_people(): void
    {
        $office = $this->employee('office');
        $this->actingAs($this->manager, 'api');

        $this->ask(['employee_id' => $office])->assertStatus(422)->assertJsonPath('error.code', 'site_not_in_reach');
        $this->ask(['to' => '14:00'])->assertStatus(422);   // the end must follow the start
    }

    public function test_its_own_limits_are_settings_and_blank_means_none(): void
    {
        $this->putJson('/api/v1/settings', ['early_leave_permission_max_minutes' => '30', 'early_leave_permission_max_per_month' => '1', 'late_permission_max_minutes' => ''])
            ->assertOk()->assertJsonPath('data.early_leave_permission_max_minutes', '30');
        $this->actingAs($this->manager, 'api');
        $this->ask()->assertStatus(422)->assertJsonPath('error.code', 'early_leave_permission_too_long');
        $this->ask(['from' => '15:30'])->assertCreated();
        $this->ask(['date' => '2026-11-09', 'from' => '15:30'])->assertStatus(422)->assertJsonPath('error.code', 'early_leave_permission_month_limit');
        // the late permission keeps its own (blank) limits
        $this->postJson('/api/v1/attendance/late-permissions', ['employee_id' => $this->worker, 'date' => self::DATE, 'from' => '09:00', 'to' => '11:00', 'site_id' => $this->site])
            ->assertCreated();

        $this->actingAs($this->hr, 'api');
        $this->putJson('/api/v1/settings', ['early_leave_permission_max_minutes' => '', 'early_leave_permission_max_per_month' => null])->assertOk()
            ->assertJsonPath('data.early_leave_permission_max_per_month', '');
        $this->actingAs($this->manager, 'api');
        $this->ask(['date' => '2026-11-09'])->assertCreated();
    }

    public function test_withdrawing_and_no_permission_in_a_locked_period(): void
    {
        $this->actingAs($this->manager, 'api');
        $id = $this->ask()->assertCreated()->json('data.id');
        $this->deleteJson("/api/v1/attendance/late-permissions/{$id}", ['version' => 1])->assertNotFound();   // not a late one
        $this->deleteJson("/api/v1/attendance/early-leave-permissions/{$id}", ['version' => 1])->assertOk();
        $this->assertSoftDeleted('attendance_requests', ['id' => $id]);

        $this->actingAs($this->hr, 'api');
        $this->postJson('/api/v1/attendance/locks', ['group' => 'permanent_worker', 'period_start' => '2026-09-26', 'confirm_missing' => true])->assertCreated();
        $this->actingAs($this->manager, 'api');
        $this->ask(['date' => '2026-10-21'])->assertStatus(423);
    }

    /** @param array<string, mixed> $override */
    private function ask(array $override = []): TestResponse
    {
        return $this->postJson('/api/v1/attendance/early-leave-permissions', [
            'employee_id' => $this->worker, 'date' => self::DATE, 'from' => '15:00', 'to' => '16:00', 'reason' => 'Family', 'site_id' => $this->site,
            ...$override,
        ]);
    }

    /** @return list<string> */
    private function dayFlags(): array
    {
        $out = app(PayrollSheet::class)->compute(Period::containing(EmployeeType::PermanentWorker, self::DATE));
        foreach ($out['lines'] as $line) {
            if ($line['employee']['id'] === $this->worker) {
                foreach ($line['days'] as $day) {
                    if ($day['date'] === self::DATE) {
                        return $day['flags'];
                    }
                }
            }
        }
        $this->fail('no day');
    }
}
