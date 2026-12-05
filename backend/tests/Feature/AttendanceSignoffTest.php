<?php

namespace Tests\Feature;

use App\Modules\Employees\Application\EmployeeService;
use App\Modules\Identity\Infrastructure\Eloquent\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/**
 * The site manager's «تم التوقيع» (owner, 2026-11-29 and 2026-12-02): signed per person per period by the site manager who reaches them on
 * the period's last day, from that day on, only with complete days; after it only HR edits; HR is told at once; payroll close warns.
 * Names are fake placeholders.
 */
class AttendanceSignoffTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    private const START = '2026-10-16';   // the day laborers' second half of October; its last day is Saturday 2026-10-31

    private string $s1;

    private string $s2;

    private User $m1;

    private User $m2;

    private User $hr;

    private string $l1;

    private string $l2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cairo('2026-10-31 10:00');
        $this->hr = $this->signIn('hr');
        [$this->s1, $this->s2] = [$this->workSite('Site-1'), $this->workSite('Site-2')];
        $this->m1 = $this->managerOf($this->s1);
        $this->m2 = $this->managerOf($this->s2);
        $this->homeSite($this->l1 = $this->employee('day_laborer'), $this->s1, '2026-10-01');   // Laborer-1
        $this->homeSite($this->l2 = $this->employee('day_laborer'), $this->s1, '2026-10-01');   // Laborer-2
    }

    public function test_the_manager_signs_complete_people_from_the_last_day_and_hr_is_told_once(): void
    {
        $this->fill($this->l1, '2026-10-30');
        $this->fill($this->l2, '2026-10-30');
        $this->actingAs($this->m1, 'api');
        $this->siteDay([['employee_id' => $this->l1, 'site_id' => $this->s1, 'in_time' => '09:00', 'out_time' => '16:00'], ['employee_id' => $this->l2, 'site_id' => $this->s1, 'in_time' => '09:00', 'out_time' => '16:00']])->assertOk();

        $period = $this->getJson('/api/v1/attendance/sign-off?group=day_laborer')->assertOk()
            ->assertJsonPath('data.start', self::START)->assertJsonPath('data.end', '2026-10-31')->assertJsonPath('data.can_sign', true);
        $this->assertSame([[0, 0, null], [0, 0, null]], array_map(fn (array $r) => [$r['missing'], $r['open'], $r['signoff']], $period->json('data.rows')));

        $this->sign([$this->l1, $this->l2])->assertOk()->assertJsonPath('data.signed', 2)
            ->assertJsonPath('data.rows.0.signoff.by.id', (string) $this->m1->id);
        $this->sign([$this->l1])->assertOk()->assertJsonPath('data.signed', 0);   // already signed: skipped, nothing new

        $notices = DB::table('notifications')->where('type', 'attendance_signed')->get();
        $this->assertCount(1, $notices, 'one notice per signing, to HR only');
        $this->assertSame((string) $this->hr->id, (string) $notices[0]->user_id);
        $this->assertEquals(['group' => 'day_laborer', 'period_start' => self::START, 'count' => 2, 'manager_name' => 'manager'], json_decode((string) $notices[0]->data, true));
        $this->assertSame(2, DB::table('audit_log')->where('event', 'ATTENDANCE_SIGNED')->count());
    }

    public function test_signing_waits_for_the_last_day_and_for_complete_days(): void
    {
        $this->cairo('2026-10-30 10:00');
        $this->fill($this->l1, '2026-10-30');
        $this->actingAs($this->m1, 'api');
        $this->getJson('/api/v1/attendance/sign-off?group=day_laborer')->assertOk()->assertJsonPath('data.can_sign', false);
        $this->sign([$this->l1])->assertStatus(422)->assertJsonPath('error.code', 'signoff_too_early');

        $this->cairo('2026-10-31 10:00');
        $this->actingAs($this->hr, 'api');
        $this->putDay($this->l1, '2026-10-31', ['version' => null, 'site_id' => $this->s1, 'in_time' => '09:00', 'out_time' => null])->assertOk();   // an open day
        $this->actingAs($this->m1, 'api');
        $rows = $this->getJson('/api/v1/attendance/sign-off?group=day_laborer')->json('data.rows');
        $this->assertSame([[$this->l1, 0, 1], [$this->l2, 13, 0]], array_map(fn (array $r) => [$r['employee']['id'], $r['missing'], $r['open']], $rows));
        $this->sign([$this->l1])->assertStatus(422)->assertJsonPath('error.code', 'signoff_incomplete');
        $this->sign([$this->l2])->assertStatus(422)->assertJsonPath('error.code', 'signoff_incomplete');
        $this->assertSame(0, DB::table('attendance_signoffs')->count());
    }

    public function test_sign_all_skips_someone_already_signed_who_is_incomplete_again(): void
    {
        foreach ([$this->l1, $this->l2] as $id) {
            $this->fill($id, '2026-10-30');
        }
        $this->actingAs($this->m1, 'api');
        $this->siteDay([['employee_id' => $this->l1, 'site_id' => $this->s1, 'in_time' => '09:00', 'out_time' => '16:00']])->assertOk();
        $this->sign([$this->l1])->assertOk()->assertJsonPath('data.signed', 1);

        $this->actingAs($this->hr, 'api');   // HR reopens the signed person's last day
        $v = (int) DB::table('attendance_days')->where(['employee_id' => $this->l1, 'date' => '2026-10-31'])->value('version');
        $this->putDay($this->l1, '2026-10-31', ['version' => $v, 'site_id' => $this->s1, 'in_time' => '09:00', 'out_time' => null])->assertOk();
        $this->actingAs($this->m1, 'api');
        $this->siteDay([['employee_id' => $this->l2, 'site_id' => $this->s1, 'in_time' => '09:00', 'out_time' => '16:00']])->assertOk();

        $this->sign([$this->l1, $this->l2])->assertOk()->assertJsonPath('data.signed', 1);
    }

    public function test_after_signing_only_hr_edits_the_period(): void
    {
        $this->fill($this->l1, '2026-10-30');
        $this->actingAs($this->m1, 'api');
        $this->siteDay([['employee_id' => $this->l1, 'site_id' => $this->s1, 'in_time' => '09:00', 'out_time' => '16:00']])->assertOk();
        $this->sign([$this->l1])->assertOk();

        $row = collect($this->getJson("/api/v1/attendance/site-day?site_id={$this->s1}&date=2026-10-31")->json('data.rows'))->firstWhere('employee.id', $this->l1);
        $this->assertSame([false, 'signed'], [$row['can_edit'], $row['why_not']]);
        $this->siteDay([['employee_id' => $this->l1, 'site_id' => $this->s1, 'in_time' => '09:30', 'out_time' => '16:00']])
            ->assertStatus(422)->assertJsonPath('error.details.0.code', 'signed_period');

        $this->actingAs($this->hr, 'api');
        $v = (int) DB::table('attendance_days')->where(['employee_id' => $this->l1, 'date' => '2026-10-31'])->value('version');
        $this->putDay($this->l1, '2026-10-31', ['version' => $v, 'site_id' => $this->s1, 'in_time' => '09:30', 'out_time' => '16:00'])->assertOk();
    }

    public function test_the_manager_on_the_last_day_signs_the_whole_period(): void
    {
        $this->fill($this->l1, '2026-10-31');
        $this->homeSite($this->l1, $this->s2, '2026-10-25');   // moved to the other manager's site mid-period (1أ)

        $this->actingAs($this->m1, 'api');
        $this->assertSame([$this->l2], array_column(array_column($this->getJson('/api/v1/attendance/sign-off?group=day_laborer')->json('data.rows'), 'employee'), 'id'));
        $this->sign([$this->l1])->assertNotFound();

        $this->actingAs($this->m2, 'api');
        $this->sign([$this->l1])->assertOk()->assertJsonPath('data.signed', 1);
    }

    public function test_reach_groups_and_permissions(): void
    {
        $own = $this->employee('engineer');
        app(EmployeeService::class)->assignManager($own, ['manager_id' => $this->m1->id, 'effective_from' => '2026-10-01']);
        DB::table('employees')->where('id', $own)->update(['user_id' => $this->m1->id]);   // the site manager's own record: HR records their days

        $this->actingAs($this->m1, 'api');
        $this->assertSame([], $this->getJson('/api/v1/attendance/sign-off?group=engineer')->assertOk()->json('data.rows'));
        $this->getJson('/api/v1/attendance/sign-off?group=office')->assertStatus(422);
        $this->postJson('/api/v1/attendance/sign-off', ['group' => 'day_laborer', 'period_start' => '2026-10-17', 'employee_ids' => [$this->l1]])->assertStatus(422);   // not a period start

        $this->actingAs($this->userWith('all', 'all'), 'api');
        $this->getJson('/api/v1/attendance/sign-off?group=day_laborer')->assertForbidden();
    }

    public function test_hr_sees_who_signed_on_the_grid_and_payroll_warns_of_the_rest(): void
    {
        $this->fill($this->l1, '2026-10-31');
        $this->fill($this->l2, '2026-10-31');
        $this->homeSite($nobodys = $this->employee('day_laborer'), $this->workSite('Site-3'), '2026-10-01');   // Laborer-3, on a site with no manager
        $this->actingAs($this->m1, 'api');
        $this->sign([$this->l1])->assertOk();

        $this->actingAs($this->hr, 'api');
        $grid = collect($this->getJson('/api/v1/attendance/grid?group=day_laborer&period_start='.self::START)->assertOk()->json('data'))->keyBy('employee.id');
        $this->assertSame('manager', $grid[$this->l1]['signoff']['by']['name']);
        $this->assertNull($grid[$this->l2]['signoff']);

        $unsigned = $this->getJson('/api/v1/payroll/day_laborer/'.self::START)->assertOk()->json('data.unsigned');
        $this->assertSame([[$this->l2, (string) $this->m1->id], [$nobodys, null]], array_map(fn (array $u) => [$u['employee']['id'], $u['manager']['id'] ?? null], $unsigned));
        $this->assertSame([], $this->getJson('/api/v1/payroll/office/2026-10-01')->assertOk()->json('data.unsigned'));
    }

    /** HR records every non-Friday day of the period from its start to $to at Site-1, with both times. */
    private function fill(string $employeeId, string $to): void
    {
        $this->actingAs($this->hr, 'api');
        for ($d = self::START; $d <= $to; $d = date('Y-m-d', strtotime($d.' +1 day'))) {
            if (date('N', strtotime($d)) !== '5') {
                $this->putDay($employeeId, $d, ['version' => null, 'site_id' => $this->s1, 'in_time' => '09:00', 'out_time' => '16:00'])->assertOk();
            }
        }
    }

    /** @param  list<string>  $ids */
    private function sign(array $ids): TestResponse
    {
        return $this->postJson('/api/v1/attendance/sign-off', ['group' => 'day_laborer', 'period_start' => self::START, 'employee_ids' => $ids]);
    }

    /** @param  list<array<string, mixed>>  $rows */
    private function siteDay(array $rows): TestResponse
    {
        return $this->postJson('/api/v1/attendance/site-day', ['site_id' => $this->s1, 'date' => '2026-10-31', 'rows' => $rows]);
    }
}
