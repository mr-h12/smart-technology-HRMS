<?php

namespace Tests\Feature;

use App\Modules\Leave\Application\LeaveBalances;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\AttendanceFixtures;
use Tests\TestCase;
use Tests\XlsxFiles;

/** FP-4: the fingerprint import's preview and confirm (fingerprint design spec, "API"). Names are fake placeholders. */
class FingerprintImportTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;
    use XlsxFiles;

    private string $sara;

    private string $hadi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cairo('2026-10-05 12:00');
        $this->signIn('hr');
        $this->leaveTypes();
        $this->sara = $this->employee('office', '2026-01-01', ['fingerprint_name' => 'Sara Nabil']);
        $this->hadi = $this->employee('office', '2026-01-01', ['fingerprint_name' => 'hadisalem']);
    }

    public function test_the_preview_reduces_each_person_day_and_saves_nothing(): void
    {
        $data = $this->preview()->assertOk()->json('data');

        $this->assertSame(['2026-09-27', '2026-09-30'], [$data['from'], $data['to']]);
        $this->assertSame(['punches' => 13, 'days' => 5, 'unmatched' => 1, 'errors' => 0, 'new' => 5, 'refresh' => 0, 'unchanged' => 0, 'conflict' => 0, 'leave' => 0, 'locked' => 0, 'not_office' => 0], $data['summary']);
        $this->assertSame([['device_name' => 'MonaAdel', 'device_user_ids' => [12], 'days' => 1]], $data['unmatched']);
        $this->assertSame([
            [$this->sara, '2026-09-27', '08:55', '17:02', 2, 0, []],
            [$this->sara, '2026-09-28', null, '16:45', 1, null, ['missing_punch', 'early_leave']],   // one punch, nearer the shift end
            [$this->sara, '2026-09-29', '09:20', '17:10', 2, 5, []],                                // both sheets merged; 20 minutes less the grace
            [$this->hadi, '2026-09-27', '08:59', '17:30', 3, 0, []],                                // a double tap is one arrival
            [$this->hadi, '2026-09-29', '08:50', '17:05', 3, 0, []],                                // each sheet held a punch the other lacked
        ], $this->rows($data['days']));
        $this->assertSame(['new'], array_values(array_unique(array_column($data['days'], 'status'))));
        $this->assertSame(0, DB::table('attendance_days')->count());
    }

    public function test_confirm_writes_office_present_days_and_a_repeat_changes_nothing(): void
    {
        $this->assertSame(['written' => 5, 'refreshed' => 0, 'replaced' => 0, 'unchanged' => 0, 'skipped' => 0, 'errors' => []], $this->confirm()->assertOk()->json('data'));

        $day = DB::table('attendance_days')->where(['employee_id' => $this->sara, 'date' => '2026-09-28'])->first();
        $this->assertSame(['fingerprint', null, null, '16:45:00', 1], [$day->source, $day->site_id, $day->in_time, $day->out_time, $day->version]);
        $this->assertSame(5, DB::table('audit_log')->where(['entity_type' => 'attendance_days', 'event' => 'CREATED'])->count());

        $this->assertSame(['written' => 0, 'refreshed' => 0, 'replaced' => 0, 'unchanged' => 5, 'skipped' => 0, 'errors' => []], $this->confirm()->assertOk()->json('data'));
        $this->assertSame(['unchanged'], array_values(array_unique(array_column($this->preview()->json('data.days'), 'status'))));
    }

    public function test_a_refresh_keeps_a_stored_time_the_new_file_lacks(): void
    {
        $this->confirm()->assertOk();
        $later = $this->fingerprintFile(['Sheet1' => [['2026-09-27', 7, 'SaraNabil', ['17:05:00'], true]]]);

        $day = $this->preview($later)->json('data.days.0');
        $this->assertSame(['refresh', '08:55', '17:05', []], [$day['status'], $day['in_time'], $day['out_time'], $day['flags']]);
        $this->assertSame(['in_time' => '08:55', 'out_time' => '17:02', 'source' => 'fingerprint', 'leave_code' => null, 'version' => 1], $day['existing']);

        $this->assertSame(1, $this->confirm($later)->json('data.refreshed'));
        $this->assertSame(['08:55:00', '17:05:00'], $this->stored($this->sara, '2026-09-27'));
    }

    public function test_a_day_hr_typed_is_a_conflict_replaced_only_when_ticked_at_its_version(): void
    {
        $this->putDay($this->sara, '2026-09-29', ['version' => null, 'site_id' => null, 'in_time' => '09:00', 'out_time' => '17:00'])->assertOk();
        $this->putDay($this->sara, '2026-09-27', ['version' => null, 'site_id' => null, 'in_time' => '08:55', 'out_time' => '17:02'])->assertOk();

        $days = $this->byKey($this->preview()->json('data.days'));
        $this->assertSame('conflict', $days[$this->sara.'|2026-09-29']['status']);
        $this->assertSame(['in_time' => '09:00', 'out_time' => '17:00', 'source' => 'entered', 'leave_code' => null, 'version' => 1], $days[$this->sara.'|2026-09-29']['existing']);
        $this->assertSame('unchanged', $days[$this->sara.'|2026-09-27']['status'], 'HR typed the same times');

        $kept = $this->confirm()->json('data');
        $this->assertSame([3, 1, 1, 0], [$kept['written'], $kept['unchanged'], $kept['skipped'], $kept['replaced']]);
        $this->assertSame(['09:00:00', '17:00:00'], $this->stored($this->sara, '2026-09-29'));

        $stale = $this->confirm(null, [['employee_id' => $this->sara, 'date' => '2026-09-29', 'version' => 7]])->json('data');
        $this->assertSame([['employee_id' => $this->sara, 'date' => '2026-09-29', 'code' => 'concurrency_conflict', 'message' => self::CONFLICT_MESSAGE['ar']]], $stale['errors']);
        $this->assertSame(['09:00:00', '17:00:00'], $this->stored($this->sara, '2026-09-29'));

        $this->assertSame(1, $this->confirm(null, [['employee_id' => $this->sara, 'date' => '2026-09-29', 'version' => 1]])->json('data.replaced'));
        $this->assertSame(['09:20:00', '17:10:00'], $this->stored($this->sara, '2026-09-29'));
        $this->assertSame('fingerprint', DB::table('attendance_days')->where(['employee_id' => $this->sara, 'date' => '2026-09-29'])->value('source'));
    }

    public function test_a_ticked_leave_day_is_replaced_its_balance_follows_and_its_request_stays(): void
    {
        $id = $this->postJson('/api/v1/leave/requests', ['employee_id' => $this->hadi, 'kind' => 'annual', 'from_date' => '2026-09-28', 'to_date' => '2026-09-30'])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/leave/requests/{$id}/approve", ['version' => DB::table('leave_requests')->where('id', $id)->value('version')])->assertOk();
        $before = app(LeaveBalances::class)->forEmployee($this->hadi, 2026)['balance']['remaining'];
        $requestDays = DB::table('leave_requests')->where('id', $id)->value('days');

        $leave = $this->byKey($this->preview()->json('data.days'))[$this->hadi.'|2026-09-29'];
        $this->assertSame('leave', $leave['status']);
        $this->assertSame(['leave', 'annual'], [$leave['existing']['source'], $leave['existing']['leave_code']]);

        $this->confirm()->assertOk();   // unticked: kept
        $this->assertSame($before, app(LeaveBalances::class)->forEmployee($this->hadi, 2026)['balance']['remaining']);

        $this->confirm(null, [['employee_id' => $this->hadi, 'date' => '2026-09-29', 'version' => $leave['existing']['version']]])->assertOk()->assertJsonPath('data.replaced', 1);
        $this->assertSame(['08:50:00', '17:05:00'], $this->stored($this->hadi, '2026-09-29'));
        $this->assertSame($before + 1, app(LeaveBalances::class)->forEmployee($this->hadi, 2026)['balance']['remaining']);
        $this->assertSame([$requestDays, 'approved'], [DB::table('leave_requests')->where('id', $id)->value('days'), DB::table('leave_requests')->where('id', $id)->value('status')]);
    }

    public function test_a_locked_period_and_a_non_office_employee_are_listed_and_skipped(): void
    {
        $this->employee('engineer', '2026-01-01', ['fingerprint_name' => 'MonaAdel']);
        $this->postJson('/api/v1/attendance/locks', ['group' => 'office', 'period_start' => '2026-09-01', 'confirm_missing' => true])->assertCreated();

        $data = $this->preview()->json('data');
        $this->assertSame([5, 1, 0], [$data['summary']['locked'], $data['summary']['not_office'], $data['summary']['unmatched']]);
        $mona = $data['days'][5];
        $this->assertSame(['not_office', null, [], null], [$mona['status'], $mona['late_minutes'], $mona['flags'], $mona['existing']]);

        $this->assertSame(['written' => 0, 'refreshed' => 0, 'replaced' => 0, 'unchanged' => 0, 'skipped' => 6, 'errors' => []], $this->confirm()->json('data'));
        $this->assertSame(0, DB::table('attendance_days')->where('source', 'fingerprint')->count());
    }

    public function test_a_file_row_error_is_listed_with_its_sheet_and_row(): void
    {
        $sheets = self::FINGERPRINT_SHEETS;
        $sheets['Sheet1'][] = ['2026-10-09', 7, 'SaraNabil', ['09:00:00'], true];   // after today in Cairo
        $data = $this->preview($this->fingerprintFile($sheets))->json('data');

        $this->assertSame([['sheet' => 'Sheet1', 'row' => 7, 'code' => 'future_date', 'message' => 'تاريخ هذا الصف لم يأتِ بعد.']], $data['errors']);
        $this->assertSame(1, $data['summary']['errors']);
    }

    public function test_only_hr_scope_may_import_and_the_file_is_checked(): void
    {
        $this->actingAs($this->userWith('own', 'own'), 'api');
        $this->preview()->assertForbidden();
        $this->actingAs($this->userWith('all', 'own'), 'api');
        $this->confirm()->assertForbidden();

        $this->signIn('hr');
        $this->post('/api/v1/attendance/fingerprint-import/preview', ['file' => UploadedFile::fake()->createWithContent('a.csv', "a,b\n")], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
        $this->preview($this->fingerprintFile(null, ['Sheet1' => ['Day', 'Who'], 'Page 2' => ['Day', 'Who']]))->assertStatus(422)->assertJsonPath('error.code', 'not_fingerprint_file');
        $this->confirm(null, [['employee_id' => 'x', 'date' => '2026-09-29', 'version' => 1]])->assertStatus(422);
        $this->assertSame(0, DB::table('attendance_days')->count());
    }

    private function preview(?string $path = null): TestResponse
    {
        return $this->post('/api/v1/attendance/fingerprint-import/preview', ['file' => $this->upload($path)], ['Accept' => 'application/json', 'Accept-Language' => 'ar']);
    }

    /** @param  list<array{employee_id: string, date: string, version: int}>  $replace */
    private function confirm(?string $path = null, array $replace = []): TestResponse
    {
        return $this->post('/api/v1/attendance/fingerprint-import/confirm', ['file' => $this->upload($path), 'replace' => $replace], ['Accept' => 'application/json', 'Accept-Language' => 'ar']);
    }

    private function upload(?string $path): UploadedFile
    {
        return new UploadedFile($path ?? $this->fingerprintFile(), 'fingerprint.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    /**
     * @param  list<array<string, mixed>>  $days
     * @return list<list<mixed>>
     */
    private function rows(array $days): array
    {
        return array_map(fn (array $d) => [$d['employee']['id'], $d['date'], $d['in_time'], $d['out_time'], $d['punch_count'], $d['late_minutes'], $d['flags']], $days);
    }

    /**
     * @param  list<array<string, mixed>>  $days
     * @return array<string, array<string, mixed>>
     */
    private function byKey(array $days): array
    {
        $out = [];
        foreach ($days as $d) {
            $out[$d['employee']['id'].'|'.$d['date']] = $d;
        }

        return $out;
    }

    /** @return array{?string, ?string} */
    private function stored(string $employeeId, string $date): array
    {
        $d = DB::table('attendance_days')->where(['employee_id' => $employeeId, 'date' => $date])->whereNull('deleted_at')->first();

        return [$d?->in_time, $d?->out_time];
    }
}
