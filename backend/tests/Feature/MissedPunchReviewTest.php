<?php

namespace Tests\Feature;

use App\Modules\Attendance\Application\AttendanceDays;
use App\Modules\Attendance\Application\AttendanceLocks;
use App\Modules\Attendance\Domain\Period;
use App\Modules\Employees\Application\EmployeeRoster;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Payroll\Application\PayrollSheet;
use App\Modules\Settings\Application\BusinessRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/** The daily «لم يبصم» list (F5, owner 2026-12-13). 2026-10-04 is a Sunday, an office working day; names are fixture labels. */
class MissedPunchReviewTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    private const DATE = '2026-10-04';

    private const URL = '/api/v1/attendance/missed-punches';

    /** @var array<string, string> */
    private array $leave;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cairo('2026-10-05 12:00');
        $this->leave = $this->leaveTypes();
    }

    public function test_the_list_holds_no_punch_and_half_punch_and_skips_everyone_else(): void
    {
        $none = $this->employee('office');
        $half = $this->employee('office');
        $outOnly = $this->employee('office');
        $both = $this->employee('office');
        $typed = $this->employee('office');
        $onLeave = $this->employee('office');
        $this->employee('engineer');
        $this->employee('office', '2026-10-10');                                   // hired after the date
        $this->employee('office', '2026-01-01', ['termination_date' => '2026-10-01']);   // left before it
        $this->punch($half, '10:05', null);
        $this->punch($outOnly, null, '17:10');
        $this->punch($both, '08:58', '17:02');
        $this->signIn('hr');
        $this->putDay($typed, self::DATE, ['version' => null, 'site_id' => null, 'in_time' => '09:00', 'out_time' => '17:00'])->assertOk();
        app(AttendanceDays::class)->writeLeaveDay($onLeave, self::DATE, $this->leave['annual']);

        $data = $this->list()->assertOk()->json('data');

        $this->assertSame([false, false], [$data['is_off_day'], $data['period']['is_locked']]);
        $this->assertSame('0', $data['deduction_days']);   // one setting for everyone, 0 until HR sets it
        $this->assertSame([[$none, 'none', null, null, null], [$half, 'half', '10:05', null, 1], [$outOnly, 'half', null, '17:10', 1]],
            array_map(fn (array $r) => [$r['employee']['id'], $r['kind'], $r['in_time'], $r['out_time'], $r['day_version']], $data['rows']));
        $this->assertSame(['start' => '09:00', 'end' => '17:00'], $data['rows'][0]['shift']);
        $this->assertNull($data['rows'][0]['decision']);
    }

    public function test_weekly_off_holidays_and_future_dates_list_nobody(): void
    {
        $this->employee('office');
        $this->signIn('hr');

        $this->list('2026-10-02')->assertOk()->assertJsonPath('data.is_off_day', true)->assertJsonPath('data.rows', []);   // Friday
        $this->holiday('2026-10-06');
        $this->cairo('2026-10-07 12:00');
        $this->list('2026-10-06')->assertOk()->assertJsonPath('data.is_off_day', true)->assertJsonPath('data.rows', []);
        $this->list('2026-10-08')->assertStatus(422)->assertJsonPath('error.code', 'future_date');
    }

    public function test_absent_writes_the_absent_day_type_and_is_audited(): void
    {
        $id = $this->employee('office');
        $this->signIn('hr');

        $this->decide([['employee_id' => $id, 'choice' => 'absent', 'version' => null]])->assertOk()
            ->assertJsonPath('data.rows.0.decision.choice', 'absent')->assertJsonPath('data.rows.0.decision.deduction_days', '0.000000');

        $day = $this->day($id);
        $this->assertSame([$this->leave['absent'], 'entered', null, null], [$day->site_id, $day->source, $day->in_time, $day->out_time]);
        $this->assertSame(1, DB::table('audit_log')->where(['entity_type' => 'missed_punch_decisions', 'event' => 'CREATED'])->count());
        $this->assertSame(1, DB::table('audit_log')->where(['entity_type' => 'attendance_days', 'event' => 'CREATED'])->count());
    }

    public function test_mission_is_a_day_at_the_shift_times_with_no_lateness_and_an_optional_note(): void
    {
        $id = $this->employee('office', '2026-01-01', ['shift_start' => '08:30', 'shift_end' => '16:30']);
        $this->punch($id, '11:00', null);
        $this->signIn('hr');

        $this->decide([['employee_id' => $id, 'choice' => 'mission', 'note' => 'Client visit', 'version' => 1]])->assertOk()
            ->assertJsonPath('data.rows.0.decision.note', 'Client visit')->assertJsonPath('data.rows.0.in_time', '11:00');

        $day = $this->day($id);
        $this->assertSame([null, 'entered', '08:30:00', '16:30:00'], [$day->site_id, $day->source, $day->in_time, $day->out_time]);
        $line = $this->officeLine($id);
        $this->assertSame(['0.000000', '0.000000'], [$line['lateness'], $line['absence']]);
    }

    public function test_forgot_keeps_the_punch_fills_the_shift_and_a_changed_choice_goes_back_to_the_punch(): void
    {
        $id = $this->employee('office');
        $this->punch($id, '10:00', null);
        $this->signIn('hr');
        app(BusinessRules::class)->update(['missed_punch_deduction_days' => '0.5']);

        $this->decide([['employee_id' => $id, 'choice' => 'forgot', 'version' => 1]])->assertOk()->assertJsonPath('data.rows.0.decision.deduction_days', '0.500000');
        $this->assertSame(['10:00:00', '17:00:00'], [$this->day($id)->in_time, $this->day($id)->out_time]);

        $this->decide([['employee_id' => $id, 'choice' => 'mission', 'version' => 2]])->assertOk()->assertJsonPath('data.rows.0.decision.deduction_days', '0.000000');
        $this->assertSame(['09:00:00', '17:00:00'], [$this->day($id)->in_time, $this->day($id)->out_time]);

        $this->decide([['employee_id' => $id, 'choice' => 'forgot', 'version' => 3]])->assertOk();
        $this->assertSame(['10:00:00', '17:00:00'], [$this->day($id)->in_time, $this->day($id)->out_time]);
        $this->assertSame(3, DB::table('missed_punch_decisions')->value('version'));
        $this->assertSame(2, DB::table('audit_log')->where(['entity_type' => 'missed_punch_decisions', 'event' => 'UPDATED'])->count());
    }

    public function test_choices_in_bulk_are_all_or_nothing_and_a_stale_row_is_a_conflict(): void
    {
        [$a, $b] = [$this->employee('office'), $this->employee('office')];
        $this->punch($b, '09:00', null);
        $this->signIn('hr');

        $this->decide([['employee_id' => $a, 'choice' => 'absent', 'version' => null], ['employee_id' => $b, 'choice' => 'forgot', 'version' => 7]])
            ->assertStatus(409)->assertJsonPath('error.code', 'concurrency_conflict');
        $this->assertSame(0, DB::table('missed_punch_decisions')->count());
        $this->assertNull($this->day($a));

        $this->decide([['employee_id' => $a, 'choice' => 'absent', 'version' => null], ['employee_id' => $b, 'choice' => 'forgot', 'version' => 1]])->assertOk();
        $this->assertSame(2, DB::table('missed_punch_decisions')->count());
    }

    public function test_a_day_entered_by_hand_is_never_overwritten(): void
    {
        $id = $this->employee('office');
        $this->signIn('hr');
        $this->putDay($id, self::DATE, ['version' => null, 'site_id' => null, 'in_time' => '09:00', 'out_time' => '17:00'])->assertOk();

        $this->decide([['employee_id' => $id, 'choice' => 'absent', 'version' => 1]])->assertStatus(409);
        $this->assertSame(['entered', null], [$this->day($id)->source, $this->day($id)->site_id]);
    }

    public function test_forgot_deducts_its_fraction_of_the_day_rate_in_the_office_payroll_and_a_hand_edit_voids_it(): void
    {
        [$none, $half, $absent] = [$this->employee('office'), $this->employee('office'), $this->employee('office')];
        $this->punch($half, '09:00', null);
        $this->signIn('hr');
        app(BusinessRules::class)->update(['missed_punch_deduction_days' => '0.5']);
        $this->decide([
            ['employee_id' => $none, 'choice' => 'forgot', 'version' => null],
            ['employee_id' => $half, 'choice' => 'forgot', 'version' => 1],
            ['employee_id' => $absent, 'choice' => 'absent', 'version' => null],
        ])->assertOk();

        // salary 9,000: day rate 300; one fraction for everyone (owner, 2026-12-14): no punch and half punch 0.5 × 300 = 150, absent 1 × 300
        $this->assertSame('150.000000', $this->officeLine($none)['absence']);
        $this->assertSame('150.000000', $this->officeLine($half)['absence']);
        $this->assertSame('300.000000', $this->officeLine($absent)['absence']);
        $this->assertContains('missed_punch', $this->sheetLine($none)['flags']);

        // a setting changed later leaves a decided day at its own fraction
        app(BusinessRules::class)->update(['missed_punch_deduction_days' => '1']);
        $this->assertSame('150.000000', $this->officeLine($none)['absence']);

        // HR's own edit of the day wins: the choice no longer holds, deducts nothing and leaves the list
        $this->putDay($none, self::DATE, ['version' => 1, 'site_id' => null, 'in_time' => '09:00', 'out_time' => '17:30'])->assertOk();
        $this->assertSame('0.000000', $this->officeLine($none)['absence']);
        $this->assertNotContains($none, array_column(array_column($this->list()->json('data.rows'), 'employee'), 'id'));
    }

    public function test_a_locked_period_lists_nobody_and_refuses_a_choice(): void
    {
        $id = $this->employee('office');
        $this->signIn('hr');
        $this->decide([['employee_id' => $id, 'choice' => 'forgot', 'version' => null]])->assertOk();
        // the rest of the month must hold a day before it locks
        $p = Period::containing(EmployeeType::Office, self::DATE);
        $this->cairo('2026-11-02 12:00');
        app(AttendanceLocks::class)->lock($p->group, $p->start, true);

        $this->list()->assertOk()->assertJsonPath('data.period.is_locked', true)->assertJsonPath('data.rows', []);
        $this->decide([['employee_id' => $id, 'choice' => 'absent', 'version' => 1]])->assertStatus(423)->assertJsonPath('error.code', 'period_locked');
        $this->assertSame('forgot', DB::table('missed_punch_decisions')->value('choice'));
    }

    public function test_only_all_scope_attendance_reaches_it_and_a_site_manager_never_does(): void
    {
        $id = $this->employee('office');
        $body = ['date' => self::DATE, 'rows' => [['employee_id' => $id, 'choice' => 'absent', 'version' => null]]];

        $this->actingAs($this->managerOf($this->workSite()), 'api');
        $this->list()->assertForbidden();
        $this->postJson(self::URL, $body)->assertForbidden();

        $this->actingAs($this->userWith('own', 'own'), 'api');
        $this->list()->assertForbidden();
        $this->postJson(self::URL, $body)->assertForbidden();

        $this->actingAs($this->userWith('all', 'own'), 'api');
        $this->list()->assertOk();
        $this->postJson(self::URL, $body)->assertForbidden();

        $this->signIn('ceo');   // view only
        $this->list()->assertOk();
        $this->postJson(self::URL, $body)->assertForbidden();

        $this->assertSame(0, DB::table('missed_punch_decisions')->count());
        $this->signIn('hr');
        $this->postJson(self::URL, $body)->assertOk();
    }

    public function test_a_choice_outside_the_three_is_refused(): void
    {
        $id = $this->employee('office');
        $this->signIn('hr');

        $this->decide([['employee_id' => $id, 'choice' => 'holiday', 'version' => null]])->assertUnprocessable();
        $this->decide([['employee_id' => $id, 'choice' => 'absent']])->assertUnprocessable();   // the version HR saw is required, null included
    }

    public function test_one_deduction_setting_seeded_zero_that_hr_edits_from_zero_to_one(): void
    {
        $rules = app(BusinessRules::class)->all();
        $this->assertSame('0', $rules['missed_punch_deduction_days']);
        $this->assertArrayNotHasKey('half_punch_deduction_days', $rules);
        $this->signIn('hr');

        $this->putJson('/api/v1/settings', ['missed_punch_deduction_days' => '0.75'])->assertOk()->assertJsonPath('data.missed_punch_deduction_days', '0.75');
        foreach (['1.5', '-0.5', 'abc', '', '0.1234567'] as $bad) {
            $this->putJson('/api/v1/settings', ['missed_punch_deduction_days' => $bad])->assertUnprocessable();
        }
        $this->putJson('/api/v1/settings', ['half_punch_deduction_days' => '0.5'])->assertOk();   // no such setting any more: ignored, as any unknown key
        $this->assertFalse(DB::table('settings')->where('key', 'half_punch_deduction_days')->exists());
        $this->signIn('manager');
        $this->putJson('/api/v1/settings', ['missed_punch_deduction_days' => '0.5'])->assertForbidden();
    }

    public function test_until_hr_sets_the_fraction_forgot_deducts_nothing(): void
    {
        $id = $this->employee('office');
        $this->signIn('hr');
        $this->decide([['employee_id' => $id, 'choice' => 'forgot', 'version' => null]])->assertOk()->assertJsonPath('data.rows.0.decision.deduction_days', '0.000000');
        $this->assertSame('0.000000', $this->officeLine($id)['absence']);
    }

    /** A day the fingerprint wrote (the device pull and the file both write through here). */
    private function punch(string $id, ?string $in, ?string $out): void
    {
        $row = app(EmployeeRoster::class)->find($id);
        $this->assertNotNull($row);
        app(AttendanceDays::class)->writeCell($row, self::DATE, ['version' => null, 'site_id' => null, 'in_time' => $in, 'out_time' => $out], null, 'fingerprint');
    }

    private function list(string $date = self::DATE): TestResponse
    {
        return $this->getJson(self::URL.'?date='.$date);
    }

    /** @param  list<array<string, mixed>>  $rows */
    private function decide(array $rows): TestResponse
    {
        return $this->postJson(self::URL, ['date' => self::DATE, 'rows' => $rows]);
    }

    private function day(string $id): ?object
    {
        return DB::table('attendance_days')->where(['employee_id' => $id, 'date' => self::DATE])->whereNull('deleted_at')->first();
    }

    /** @return array<string, mixed> */
    private function sheetLine(string $id): array
    {
        $lines = app(PayrollSheet::class)->sheet(Period::containing(EmployeeType::Office, self::DATE))['lines'];
        $line = array_values(array_filter($lines, fn (array $l) => $l['employee']['id'] === $id))[0];

        return $line;
    }

    /** @return array<string, string> the computed components */
    private function officeLine(string $id): array
    {
        return array_map(fn (mixed $c) => is_array($c) ? (string) $c['computed'] : (string) $c, $this->sheetLine($id)['components']);
    }
}
