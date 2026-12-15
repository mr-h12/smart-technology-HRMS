<?php

namespace Tests\Feature;

use App\Modules\Identity\Infrastructure\Eloquent\Permission;
use App\Modules\Identity\Infrastructure\Eloquent\Role;
use App\Modules\Pdf\Domain\PdfType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\AttendanceFixtures;
use Tests\RendersHrForms;
use Tests\TestCase;

/** E1 (#170): one employee's attendance in one payroll period, any group and any period state, with no money and no signature. */
final class AttendanceSheetPdfTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;
    use RendersHrForms;

    private const ENGINEER_PERIOD = '2026-10-26';

    private string $site;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cairo('2026-11-10 12:00');
        Queue::fake();
        Storage::fake('local');
        $this->signIn('hr');   // the days are entered as HR
        $this->site = $this->workSite('Site-Alpha');
        $this->leaveTypes();
    }

    private function print(string $group, string $start, string $employee, ?string $key = null): TestResponse
    {
        return $this->postJson("/api/v1/payroll/{$group}/{$start}/employees/{$employee}/attendance-pdf", ['idempotency_key' => $key ?? (string) Str::uuid()]);
    }

    /** An engineer with a work day with lateness and overtime, a Friday and an absence, in the period of 26 Oct. */
    private function engineerWithDays(): string
    {
        $id = $this->employee('engineer', '2026-01-01', ['salary' => '9876.54']);
        $this->putDay($id, '2026-10-28', ['site_id' => $this->site, 'in_time' => '08:20', 'out_time' => '18:00', 'late_minutes' => 20, 'ot_minutes' => 90])->assertOk();
        $this->putDay($id, '2026-10-29', ['site_id' => $this->leaveTypes()['absent']])->assertOk();

        return $id;
    }

    private function snapshotOf(string $exportId): array
    {
        return json_decode((string) DB::table('hr_form_exports')->where('id', $exportId)->value('snapshot'), true);
    }

    public function test_hr_prints_an_open_engineer_period_with_no_pay_in_the_snapshot_or_the_page(): void
    {
        $id = $this->engineerWithDays();
        $this->signIn('hr');

        $response = $this->print('engineer', self::ENGINEER_PERIOD, $id)->assertStatus(202)
            ->assertJsonPath('data.type', 'attendance_sheet')->assertJsonPath('data.stage', 'unsigned')->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.file_name', 'attendance-sheet-1-unsigned.pdf')->assertJsonPath('data.shows_pay', null);
        $this->assertStringNotContainsString('9876', $response->getContent());
        $export = (string) $response->json('data.id');
        $snapshot = $this->snapshotOf($export);
        $days = array_column($snapshot['days'], null, 'date');

        $this->assertCount(31, $snapshot['days']);
        $this->assertEqualsCanonicalizing(['kind' => 'work', 'value' => 'Site-Alpha', 'in' => '08:20', 'out' => '18:00', 'late' => 20, 'ot' => 90], array_intersect_key($days['2026-10-28'], array_flip(['kind', 'value', 'in', 'out', 'late', 'ot'])));
        $this->assertSame(['leave', 'absent'], [$days['2026-10-29']['kind'], $days['2026-10-29']['value']]);
        $this->assertSame(['leave', 'friday', 'الجمعة'], [$days['2026-10-30']['kind'], $days['2026-10-30']['value'], $days['2026-10-30']['weekday']]);
        $this->assertSame(['state', 'missing'], [$days['2026-11-02']['kind'], $days['2026-11-02']['value']]);
        $this->assertSame(['state', 'future'], [$days['2026-11-19']['kind'], $days['2026-11-19']['value']]);
        $this->assertEquals(['worked' => 1, 'absent' => 1, 'late' => 20, 'ot' => 90], $snapshot['totals']);
        $this->assertStringNotContainsString('9876', json_encode($snapshot));
        foreach (['salary', 'wage', 'cost', 'fare', 'allowance', 'amount'] as $money) {
            $this->assertStringNotContainsString($money, json_encode(array_keys($snapshot['days'][0])));
        }

        $html = $this->html($export);
        foreach (['Site-Alpha', 'إجازة الجمعة', 'غياب', 'غير مسجل', 'لم يأتِ بعد', 'الجمعة', 'إجمالي التأخير', 'تاريخ الطباعة', '08:20'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringNotContainsString('9876', $html);
        $this->assertStringNotContainsString('توقيع', $html);
        $audit = (string) DB::table('audit_log')->where(['event' => 'CREATED', 'entity_type' => 'hr_form_exports', 'entity_id' => $export])->sole()->new_values;
        $this->assertStringNotContainsString('9876', $audit);
        $this->assertStringContainsString('attendance_sheet', $audit);
    }

    public function test_a_day_laborer_period_works_and_the_period_need_not_be_approved(): void
    {
        $id = $this->employee('day_laborer', '2026-01-01');
        $this->putDay($id, '2026-11-02', ['site_id' => $this->site, 'in_time' => '08:00', 'out_time' => '16:00'])->assertOk();
        $this->signIn('developer');

        $export = (string) $this->print('day_laborer', '2026-11-01', $id)->assertStatus(202)->json('data.id');

        $snapshot = $this->snapshotOf($export);
        $this->assertSame(['day_laborer', '2026-11-01', '2026-11-15'], [$snapshot['group'], $snapshot['period_start'], $snapshot['period_end']]);
        $this->assertCount(15, $snapshot['days']);
        $this->assertSame(1, $snapshot['totals']['worked']);
        $this->assertNull(DB::table('hr_form_exports')->where('id', $export)->value('payroll_period_id'));
    }

    public function test_the_summary_counts_late_days_leave_by_kind_days_per_site_and_the_remaining_balance(): void
    {
        $id = $this->engineerWithDays();   // Alpha with 20 late minutes on 10-28, absent on 10-29
        $beta = $this->workSite('Site-Beta');
        $leave = $this->leaveTypes();
        $this->putDay($id, '2026-11-01', ['site_id' => $leave['annual']])->assertOk();
        $this->putDay($id, '2026-11-02', ['site_id' => $leave['sick']])->assertOk();
        $this->putDay($id, '2026-11-03', ['site_id' => $beta, 'in_time' => '08:00', 'out_time' => '16:00', 'late_minutes' => 0])->assertOk();
        $this->putDay($id, '2026-11-04', ['site_id' => $this->site, 'in_time' => '08:10', 'out_time' => '16:00', 'late_minutes' => 10])->assertOk();
        $this->putDay($id, '2026-11-05', ['site_id' => $this->site, 'in_time' => '08:00', 'out_time' => '16:00', 'late_minutes' => 0])->assertOk();
        $this->signIn('hr');

        $export = (string) $this->print('engineer', self::ENGINEER_PERIOD, $id)->assertStatus(202)->json('data.id');

        $summary = $this->snapshotOf($export)['summary'];
        // assertEquals on the arrays: jsonb keeps each row's keys in its own order; the lists' order still counts
        $this->assertSame(2, $summary['late_days']);
        $this->assertEquals([['code' => 'annual', 'days' => 1], ['code' => 'sick', 'days' => 1]], $summary['leave']);   // the Fridays and the absence are not leave kinds
        $this->assertEquals([['name' => 'Site-Alpha', 'days' => 3], ['name' => 'Site-Beta', 'days' => 1]], $summary['sites']);
        // hired 2026-01-01: under a year on Jan 1, so 10 days, 6 of them casual; the annual day is used, the sick day is not (as the leave page)
        $this->assertEquals(['year' => 2026, 'remaining' => 9, 'casual_remaining' => 6], $summary['balance']);
        $html = $this->html($export);
        foreach (['أيام التأخير', 'إجازة اعتيادية', 'إجازة مرضية', 'أيام كل موقع', 'Site-Beta', 'رصيد الإجازات المتبقي لسنة'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
    }

    public function test_a_day_laborer_has_no_balance_line(): void
    {
        $id = $this->employee('day_laborer', '2026-01-01');
        $this->signIn('hr');

        $export = (string) $this->print('day_laborer', '2026-11-01', $id)->assertStatus(202)->json('data.id');

        $this->assertNull($this->snapshotOf($export)['summary']['balance']);
        $this->assertStringNotContainsString('رصيد الإجازات', $this->html($export));
    }

    public function test_office_and_permanent_worker_groups_work_too(): void
    {
        $this->signIn('hr');
        foreach (['office' => '2026-11-01', 'permanent_worker' => self::ENGINEER_PERIOD] as $group => $start) {
            $this->print($group, $start, $this->employee($group))->assertStatus(202);
        }
    }

    public function test_a_closed_period_prints_too(): void
    {
        $id = $this->engineerWithDays();
        DB::table('payroll_periods')->insert([
            'id' => (string) Str::uuid7(), 'employee_type' => 'engineer', 'period_start' => self::ENGINEER_PERIOD, 'period_end' => '2026-11-25',
            'state' => 'approved', 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->signIn('hr');

        $this->print('engineer', self::ENGINEER_PERIOD, $id)->assertStatus(202);
    }

    public function test_the_same_key_returns_the_same_export_and_a_new_key_takes_the_attendance_of_that_moment(): void
    {
        $id = $this->engineerWithDays();
        $this->signIn('hr');
        $key = (string) Str::uuid();
        $first = (string) $this->print('engineer', self::ENGINEER_PERIOD, $id, $key)->assertStatus(202)->json('data.id');
        $this->putDay($id, '2026-11-03', ['site_id' => $this->site, 'in_time' => '08:00', 'out_time' => '16:00'])->assertOk();

        $this->assertSame($first, $this->print('engineer', self::ENGINEER_PERIOD, $id, $key)->assertStatus(202)->json('data.id'));
        $this->assertSame(1, $this->snapshotOf($first)['totals']['worked']);

        $second = (string) $this->print('engineer', self::ENGINEER_PERIOD, $id)->assertStatus(202)->json('data.id');
        $this->assertNotSame($first, $second);
        $this->assertSame(2, $this->snapshotOf($second)['totals']['worked']);
        $this->assertSame(2, DB::table('hr_form_serial_counters')->where('form_type', 'attendance_sheet')->value('last_serial'));
        // the same key for another period is a conflict, as on the other generate routes
        $this->print('engineer', '2026-09-26', $id, $key)->assertStatus(409);
    }

    public function test_each_print_stands_alone_whatever_the_period(): void
    {
        $id = $this->engineerWithDays();
        $this->signIn('hr');
        $october = (string) $this->print('engineer', self::ENGINEER_PERIOD, $id)->assertStatus(202)->json('data.id');
        $september = (string) $this->print('engineer', '2026-09-26', $id)->assertStatus(202)->json('data.id');
        $octoberAgain = (string) $this->print('engineer', self::ENGINEER_PERIOD, $id)->assertStatus(202)->json('data.id');

        foreach ([$october, $september, $octoberAgain] as $export) {
            $this->assertNull(DB::table('hr_form_exports')->where('id', $export)->value('regenerated_from_id'));
        }
    }

    public function test_the_employee_must_belong_to_the_group_and_period(): void
    {
        $engineer = $this->engineerWithDays();
        $office = $this->employee('office');
        $late = $this->employee('engineer', '2026-12-01');   // hired after the period
        $this->signIn('hr');

        $this->print('office', '2026-11-01', $engineer)->assertNotFound();
        $this->print('engineer', self::ENGINEER_PERIOD, $office)->assertNotFound();
        $this->print('engineer', self::ENGINEER_PERIOD, $late)->assertNotFound();
        $this->print('engineer', self::ENGINEER_PERIOD, (string) Str::uuid())->assertNotFound();
        $this->print('engineer', '2026-10-27', $engineer)->assertStatus(422);   // not the start of a period
        $this->print('nobody', self::ENGINEER_PERIOD, $engineer)->assertStatus(422);
        $this->assertSame(0, DB::table('hr_form_exports')->count());
    }

    public function test_a_site_manager_and_a_caller_missing_either_permission_are_refused(): void
    {
        $id = $this->engineerWithDays();
        $this->actingAs($this->managerOf($this->site), 'api');
        $this->print('engineer', self::ENGINEER_PERIOD, $id)->assertForbidden();

        foreach (['hr_forms.generate', 'payroll.view'] as $held) {
            [$resource, $action] = explode('.', $held);
            $role = Role::create(['slug' => "only-{$resource}", 'name' => $held, 'name_ar' => $held]);
            $role->permissions()->attach(Permission::firstOrCreate(['resource' => $resource, 'action' => $action, 'scope' => 'all'])->getKey());
            $this->actingAs($this->makeUser("only-{$resource}"), 'api');
            $this->print('engineer', self::ENGINEER_PERIOD, $id)->assertForbidden();
        }
        $this->signIn('ceo');   // payroll.view without hr_forms.generate
        $this->print('engineer', self::ENGINEER_PERIOD, $id)->assertForbidden();
        $this->assertSame(0, DB::table('hr_form_exports')->count());
    }

    public function test_the_generic_hr_form_route_does_not_make_one_and_the_type_is_never_signed_or_own_scope(): void
    {
        $id = $this->engineerWithDays();
        $this->signIn('hr');
        $this->postJson('/api/v1/hr-form-exports', ['type' => 'attendance_sheet', 'subject_id' => $id, 'idempotency_key' => (string) Str::uuid(), 'fields' => []])->assertStatus(422);
        $export = (string) $this->print('engineer', self::ENGINEER_PERIOD, $id)->json('data.id');

        $this->assertSame([], PdfType::AttendanceSheet->signLines());
        $this->assertFalse(PdfType::AttendanceSheet->ownScope());
        $this->postJson("/api/v1/hr-form-exports/{$export}/sign", ['line' => 'hr'])->assertStatus(422)->assertJsonPath('error.details.0.field', 'line');
        $this->getJson('/api/v1/hr-form-exports?type=attendance_sheet')->assertOk()->assertJsonPath('data.0.id', $export);
    }
}
