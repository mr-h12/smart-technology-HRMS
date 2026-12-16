<?php

namespace Tests\Feature;

use App\Modules\Identity\Infrastructure\Eloquent\User;
use App\Modules\Settings\Application\BusinessRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/** The company's leave decision of 2026-12-09, from the 2027 leave year (docs/superpowers/specs/2026-12-16-leave-decision-2027-design.md). */
class LeaveDecision2027Test extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    private User $hr;

    /** @var array<string, string> */
    private array $leave;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->cairo('2027-01-10 12:00');   // a Sunday
        $this->hr = $this->signIn('hr');
        $this->leave = $this->leaveTypes();
    }

    private function preview(string $employeeId, string $from, string $to, string $kind = 'annual'): TestResponse
    {
        return $this->getJson("/api/v1/leave/requests/preview?employee_id={$employeeId}&kind={$kind}&from_date={$from}&to_date={$to}");
    }

    private function submit(string $employeeId, string $from, string $to, string $kind = 'annual'): TestResponse
    {
        return $this->postJson('/api/v1/leave/requests', ['employee_id' => $employeeId, 'kind' => $kind, 'from_date' => $from, 'to_date' => $to]);
    }

    private function version(string $id): int
    {
        return (int) DB::table('leave_requests')->where('id', $id)->value('version');
    }

    private function upload(string $id, ?UploadedFile $file = null): TestResponse
    {
        return $this->post("/api/v1/leave/requests/{$id}/document", ['file' => $file ?? self::pdf(), 'version' => $this->version($id)], ['Accept' => 'application/json']);
    }

    private function approve(string $id): TestResponse
    {
        return $this->postJson("/api/v1/leave/requests/{$id}/approve", ['version' => $this->version($id)]);
    }

    private static function pdf(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('Medical-1.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
    }

    public function test_2027_entitlement_is_15_or_21_with_7_casual_and_2026_is_unchanged(): void
    {
        $new = $this->employee('office', '2026-06-01');    // under 1 year of service on 2027-01-01
        $old = $this->employee('engineer', '2020-01-01');
        $mid = $this->employee('office', '2025-06-01');    // under 1 year of service on 2026-01-01
        $balance = fn (string $e, int $y) => $this->getJson("/api/v1/employees/{$e}/leave?year={$y}")->assertOk()->json('data.balance');

        $this->assertSame([15, 7], [$balance($new, 2027)['entitlement'], $balance($new, 2027)['casual_remaining']]);
        $this->assertSame([21, 7], [$balance($old, 2027)['entitlement'], $balance($old, 2027)['casual_remaining']]);
        $this->assertSame([10, 6], [$balance($mid, 2026)['entitlement'], $balance($mid, 2026)['casual_remaining']]);
        $this->assertSame([21, 6], [$balance($old, 2026)['entitlement'], $balance($old, 2026)['casual_remaining']]);

        // the 2027 numbers are settings HR may change; the old ones keep 2026
        app(BusinessRules::class)->update(['leave_days_under_one_year_2027' => '14', 'leave_days_casual_2027' => '5']);
        $this->assertSame([14, 5], [$balance($new, 2027)['entitlement'], $balance($new, 2027)['casual_remaining']]);
        $this->assertSame([10, 6], [$balance($mid, 2026)['entitlement'], $balance($mid, 2026)['casual_remaining']]);
    }

    public function test_an_annual_request_under_3_days_ahead_files_as_casual(): void
    {
        $e = $this->employee('engineer', '2020-01-01');

        // today is Jan 10: Jan 12 is 2 days ahead
        $this->preview($e, '2027-01-12', '2027-01-13')->assertOk()->assertJsonPath('data.kind', 'casual')->assertJsonPath('data.converted', true)
            ->assertJsonPath('data.remaining_after', 19);
        $id = $this->submit($e, '2027-01-12', '2027-01-13')->assertCreated()
            ->assertJsonPath('data.kind', 'casual')->assertJsonPath('data.requested_kind', 'annual')->json('data.id');
        $this->approve($id)->assertOk();
        $this->assertSame(2, DB::table('attendance_days')->where(['employee_id' => $e, 'site_id' => $this->leave['casual']])->count());

        // Jan 13 is 3 days ahead: annual as asked
        $this->preview($e, '2027-01-17', '2027-01-17')->assertJsonPath('data.converted', false);
        $this->cairo('2027-01-14 12:00');
        $this->submit($e, '2027-01-17', '2027-01-17')->assertCreated()->assertJsonPath('data.kind', 'annual')->assertJsonPath('data.requested_kind', null);
        // a past start is short notice too (owner, 2026-12-16)
        $this->submit($e, '2027-01-03', '2027-01-03')->assertCreated()->assertJsonPath('data.kind', 'casual');
    }

    public function test_short_notice_is_refused_when_the_casual_balance_does_not_cover_every_day(): void
    {
        $e = $this->employee('engineer', '2020-01-01');
        // 7 casual days: 8 days on short notice cannot file as casual
        $this->preview($e, '2027-01-11', '2027-01-19')->assertStatus(422)->assertJsonPath('error.code', 'leave_annual_short_notice');
        $this->submit($e, '2027-01-11', '2027-01-19')->assertStatus(422)->assertJsonPath('error.code', 'leave_annual_short_notice');
        $this->assertSame(0, DB::table('leave_requests')->count());

        // the notice days are a setting
        app(BusinessRules::class)->update(['leave_annual_notice_days' => '1']);
        $this->submit($e, '2027-01-11', '2027-01-19')->assertCreated()->assertJsonPath('data.kind', 'annual');
    }

    /** Owner 2026-12-16: the notice and document rules bind leave from the day they go live, whatever the leave year. */
    public function test_the_notice_and_document_rules_bind_leave_from_the_day_they_go_live(): void
    {
        DB::table('settings')->where('key', 'leave_rules_from')->update(['value' => '2026-12-19T22:00:00+00:00']);   // 2026-12-20 in Cairo
        BusinessRules::forgetCache();
        $this->cairo('2026-12-20 12:00');
        $e = $this->employee('engineer', '2020-01-01');

        // leave before the go-live day, recorded late, keeps the old rules
        $this->submit($e, '2026-12-17', '2026-12-17')->assertCreated()->assertJsonPath('data.kind', 'annual');
        $old = $this->submit($e, '2026-12-16', '2026-12-16', 'sick')->assertCreated()->json('data.id');
        $this->approve($old)->assertOk();
        $this->putDay($e, '2026-12-19', ['site_id' => $this->leave['sick']])->assertOk();

        // from that day, in 2026 too: short notice files as casual, sick needs its document and goes through a request
        $this->submit($e, '2026-12-21', '2026-12-21')->assertCreated()->assertJsonPath('data.kind', 'casual')->assertJsonPath('data.requested_kind', 'annual');
        $new = $this->submit($e, '2026-12-22', '2026-12-22', 'sick')->assertCreated()->json('data.id');
        $this->approve($new)->assertStatus(422)->assertJsonPath('error.code', 'leave_sick_needs_document');
        $this->putDay($e, '2026-12-20', ['site_id' => $this->leave['sick']])->assertStatus(422)->assertJsonPath('error.code', 'sick_needs_request');
    }

    public function test_a_sick_request_is_approved_only_with_its_medical_document(): void
    {
        $e = $this->employee('engineer', '2020-01-01');
        $id = $this->submit($e, '2027-01-11', '2027-01-12', 'sick')->assertCreated()->assertJsonPath('data.document', null)->json('data.id');
        $this->getJson("/api/v1/leave/requests/{$id}")->assertJsonPath('data.needs_document', true);
        $this->approve($id)->assertStatus(422)->assertJsonPath('error.code', 'leave_sick_needs_document');

        $this->upload($id, UploadedFile::fake()->createWithContent('Notes-1.txt', 'text'))->assertStatus(422);
        $this->upload($id)->assertOk()->assertJsonPath('data.document.name', 'Medical-1.pdf')->assertJsonPath('data.document.mime', 'application/pdf')
            ->assertJsonPath('data.document.uploaded_by', $this->hr->id)->assertJsonPath('data.needs_document', false);
        $this->get("/api/v1/leave/requests/{$id}/document")->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $this->approve($id)->assertOk()->assertJsonPath('data.status', 'approved');
        $this->assertSame(2, DB::table('attendance_days')->where(['employee_id' => $e, 'site_id' => $this->leave['sick']])->count());
        // decided: the document stays readable, no longer replaceable
        $this->upload($id)->assertStatus(409);
        $this->get("/api/v1/leave/requests/{$id}/document")->assertOk();
    }

    public function test_a_document_goes_on_a_sick_request_only(): void
    {
        $e = $this->employee('engineer', '2020-01-01');
        $id = $this->submit($e, '2027-01-20', '2027-01-20')->assertCreated()->json('data.id');
        $this->upload($id)->assertStatus(422)->assertJsonPath('error.code', 'leave_document_not_sick');
        $this->get("/api/v1/leave/requests/{$id}/document")->assertNotFound();
        $this->assertSame([], Storage::disk('local')->allFiles());   // the refused upload left no file
    }

    public function test_a_site_manager_uploads_on_their_own_request_and_reads_only_their_own_upload(): void
    {
        $site = $this->workSite();
        $w = $this->employee('permanent_worker', '2020-01-01');
        $this->homeSite($w, $site, '2026-01-01');
        $manager = $this->managerOf($site);

        $this->actingAs($manager, 'api');
        $mine = $this->submit($w, '2027-01-11', '2027-01-11', 'sick')->assertCreated()->json('data.id');
        $this->upload($mine)->assertOk()->assertJsonPath('data.document.name', 'Medical-1.pdf');
        $this->get("/api/v1/leave/requests/{$mine}/document")->assertOk();

        // HR's request: the manager uploads nothing on it and sees no document HR uploaded
        $this->actingAs($this->hr, 'api');
        $hrs = $this->submit($w, '2027-01-13', '2027-01-13', 'sick')->assertCreated()->json('data.id');
        $this->upload($hrs)->assertOk();
        $this->actingAs($manager, 'api');
        $this->upload($hrs)->assertNotFound();
        $this->getJson("/api/v1/leave/requests/{$hrs}")->assertOk()->assertJsonPath('data.document', null)->assertJsonPath('data.needs_document', false);
        $this->get("/api/v1/leave/requests/{$hrs}/document")->assertNotFound();
        $rows = collect($this->getJson('/api/v1/leave/requests')->assertOk()->json('data'))->keyBy('id');
        $this->assertNotNull($rows[$mine]['document']);
        $this->assertNull($rows[$hrs]['document']);

        // HR reads both
        $this->actingAs($this->hr, 'api');
        $this->get("/api/v1/leave/requests/{$mine}/document")->assertOk();
    }

    public function test_a_sick_day_is_refused_on_the_attendance_screen_from_2027(): void
    {
        $e = $this->employee('engineer', '2020-01-01');
        $this->putDay($e, '2027-01-05', ['site_id' => $this->leave['sick']])->assertStatus(422)->assertJsonPath('error.code', 'sick_needs_request');
        $this->assertSame(0, DB::table('attendance_days')->where('employee_id', $e)->count());

        // the bulk grid names the row
        $this->postJson('/api/v1/attendance/days/bulk', ['date' => '2027-01-05', 'rows' => [['employee_id' => $e, 'site_id' => $this->leave['sick'], 'version' => null]]])
            ->assertStatus(422)->assertJsonPath('error.code', 'sick_needs_request')->assertJsonPath('error.details.0.field', 'rows.0');
    }
}
