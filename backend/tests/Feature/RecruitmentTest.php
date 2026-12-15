<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/** Recruitment (lite) «التوظيف» (design 2026-12-15-recruitment): jobs, stages, interviews, the CV. */
final class RecruitmentTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    /** @var list<string> */
    private array $tmp = [];

    protected function tearDown(): void
    {
        array_map('unlink', array_filter($this->tmp, 'is_file'));
        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->cairo('2026-12-15 12:00');
        $this->signIn('hr');
    }

    /** A real file on disk, so its type is detected from the bytes (a fake one reports the type of its extension). */
    private function file(string $name, string $bytes): UploadedFile
    {
        $path = $this->tmp[] = (string) tempnam(sys_get_temp_dir(), 'cv');
        file_put_contents($path, $bytes);

        return new UploadedFile($path, $name, null, null, true);
    }

    private function job(array $extra = []): array
    {
        return $this->postJson('/api/v1/jobs', ['title' => ' مهندس موقع ', 'employee_type' => 'engineer', 'openings' => 2, ...$extra])->assertCreated()->json('data');
    }

    private function candidate(string $jobId): array
    {
        return $this->postJson('/api/v1/candidates', ['name_ar' => 'كريم مرشح', 'gender' => 'male', 'job_id' => $jobId])->assertCreated()->json('data');
    }

    private function stage(array $c, string $to, array $extra = []): TestResponse
    {
        return $this->postJson("/api/v1/candidates/{$c['id']}/stage", ['status' => $to, 'version' => $c['version'], ...$extra]);
    }

    public function test_hr_opens_a_job_counts_its_hires_and_closes_it_by_hand(): void
    {
        $site = $this->workSite('العامرية');
        $job = $this->job(['site_id' => $site]);
        $this->assertSame(['مهندس موقع', 'engineer', 'العامرية', 2, 'open', 0, 0], [$job['title'], $job['employee_type'], $job['site_name_ar'], $job['openings'], $job['status'], $job['hired'], $job['active']]);
        $this->postJson('/api/v1/jobs', ['title' => 'x', 'employee_type' => 'engineer', 'openings' => 0])->assertStatus(422);
        $this->postJson('/api/v1/jobs', ['title' => 'x', 'employee_type' => 'engineer', 'openings' => 1, 'site_id' => (string) Str::uuid7()])->assertStatus(422);

        $c = $this->candidate($job['id']);
        $offered = $this->stage($c, 'offered', ['salary' => '12000', 'start_date' => '2027-01-01', 'reply_by' => '2026-12-20'])->assertOk()->json('data');
        $accepted = $this->stage($offered, 'accepted')->assertOk()->json('data');
        $emp = $this->employee('engineer', '2027-01-01');
        $this->postJson("/api/v1/candidates/{$accepted['id']}/hired", ['employee_id' => $emp, 'version' => $accepted['version']])->assertOk();
        $this->candidate($job['id']);
        $this->getJson("/api/v1/jobs/{$job['id']}")->assertOk()->assertJsonPath('data.hired', 1)->assertJsonPath('data.active', 1)->assertJsonPath('data.status', 'open');

        $closed = $this->patchJson("/api/v1/jobs/{$job['id']}", ['status' => 'closed', 'version' => 1])->assertOk()->json('data');
        $this->postJson('/api/v1/candidates', ['name_ar' => 'متأخر', 'gender' => 'male', 'job_id' => $job['id']])->assertStatus(422)->assertJsonPath('error.details.0.field', 'job_id');
        $this->deleteJson("/api/v1/jobs/{$job['id']}", ['version' => $closed['version']])->assertStatus(422);   // it has candidates
        $empty = $this->job();
        $this->deleteJson("/api/v1/jobs/{$empty['id']}", ['version' => 1])->assertNoContent();
        $this->assertSame([$job['id']], array_column($this->getJson('/api/v1/jobs')->json('data.items'), 'id'));
    }

    public function test_stages_move_forward_in_order_and_close_with_a_reason(): void
    {
        $c = $this->candidate($this->job()['id']);
        $this->patchJson("/api/v1/candidates/{$c['id']}", ['salary' => '1000', 'version' => 1])->assertStatus(422);   // no offer yet
        $this->stage($c, 'accepted')->assertStatus(422)->assertJsonPath('error.details.0.field', 'status');
        $this->stage($c, 'interview', ['salary' => '1000'])->assertStatus(422);   // the offer fields come with the offer only
        $c = $this->stage($c, 'interview')->assertOk()->json('data');
        $this->stage($c, 'applied')->assertStatus(422);   // never back
        $this->stage($c, 'rejected')->assertStatus(422)->assertJsonPath('error.details.0.field', 'reason');
        $c = $this->stage($c, 'rejected', ['reason' => ' خبرة غير كافية '])->assertOk()->assertJsonPath('data.reason', 'خبرة غير كافية')->json('data');
        $this->stage($c, 'interview')->assertStatus(422);   // a closed candidate reopens at applied
        $c = $this->stage($c, 'applied')->assertOk()->assertJsonPath('data.reason', null)->json('data');
        // applied may skip the interview
        $c = $this->stage($c, 'offered', ['salary' => '9000', 'start_date' => '2027-01-01', 'reply_by' => '2026-12-20'])->assertOk()->json('data');
        $this->patchJson("/api/v1/candidates/{$c['id']}", ['salary' => '9500', 'version' => $c['version']])->assertOk()->assertJsonPath('data.salary', '9500.000000');
        $c = $this->getJson("/api/v1/candidates/{$c['id']}")->json('data');
        $this->stage($c, 'declined', ['reason' => 'قبل عرض تاني'])->assertOk()->assertJsonPath('data.status', 'declined')->assertJsonPath('data.salary', '9500.000000');
        $this->assertSame(6, DB::table('audit_log')->where('entity_id', $c['id'])->where('event', 'UPDATED')->count());
    }

    public function test_a_candidate_recorded_before_jobs_stays_and_may_be_linked(): void
    {
        $id = (string) Str::uuid7();
        DB::table('candidates')->insert(['id' => $id, 'name_ar' => 'مرشح قديم', 'gender' => 'male', 'job_title' => 'محاسب', 'salary' => '8000', 'start_date' => '2027-01-01',
            'reply_by' => '2026-12-20', 'status' => 'offered', 'version' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->getJson("/api/v1/candidates/{$id}")->assertOk()->assertJsonPath('data.job_id', null)->assertJsonPath('data.job_title', 'محاسب');
        $job = $this->job(['title' => 'محاسب أول']);
        $this->patchJson("/api/v1/candidates/{$id}", ['job_id' => $job['id'], 'version' => 1])->assertOk()
            ->assertJsonPath('data.job_id', $job['id'])->assertJsonPath('data.job_title', 'محاسب أول')->assertJsonPath('data.status', 'offered');
    }

    public function test_hr_records_interviews_in_cairo_time(): void
    {
        $c = $this->candidate($this->job()['id']);
        $path = "/api/v1/candidates/{$c['id']}/interviews";
        $i = $this->postJson($path, ['at' => '2026-12-17 10:30', 'interviewer' => ' م. أحمد ', 'note' => ' '])->assertCreated()
            ->assertJsonPath('data.at', '2026-12-17 10:30')->assertJsonPath('data.interviewer', 'م. أحمد')->assertJsonPath('data.result', 'pending')->assertJsonPath('data.note', null)->json('data');
        $this->assertSame('2026-12-17 08:30:00+00', DB::table('candidate_interviews')->where('id', $i['id'])->value('at'));
        $this->postJson($path, ['at' => '2026-12-18 09:00', 'interviewer' => 'المدير العام'])->assertCreated();
        $this->patchJson("{$path}/{$i['id']}", ['result' => 'passed', 'version' => 1])->assertOk()->assertJsonPath('data.result', 'passed');
        $this->patchJson("{$path}/{$i['id']}", ['result' => 'won', 'version' => 2])->assertStatus(422);
        $this->assertSame(['2026-12-18 09:00', '2026-12-17 10:30'], array_column($this->getJson($path)->json('data.items'), 'at'));
        $this->assertSame('applied', $this->getJson("/api/v1/candidates/{$c['id']}")->json('data.status'));   // an interview moves no stage
        $this->deleteJson("{$path}/{$i['id']}", ['version' => 2])->assertNoContent();
        $this->assertCount(1, $this->getJson($path)->json('data.items'));
    }

    public function test_one_cv_per_candidate_read_through_the_permission(): void
    {
        $c = $this->candidate($this->job()['id']);
        $pdf = $this->file("cv \u{202E}x.pdf", "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
        $c = $this->postJson("/api/v1/candidates/{$c['id']}/cv", ['file' => $pdf, 'version' => 1])->assertOk()
            ->assertJsonPath('data.cv.mime', 'application/pdf')->assertJsonPath('data.cv.name', 'cv x.pdf')->json('data');
        $this->postJson("/api/v1/candidates/{$c['id']}/cv", ['file' => $this->file('cv.pdf', '<!DOCTYPE html><html><body>x</body></html>'), 'version' => $c['version']])->assertStatus(422)
            ->assertJsonPath('error.details.0.field', 'file');   // the type is read from the bytes
        $res = $this->get("/api/v1/candidates/{$c['id']}/cv")->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringContainsString('cv x.pdf', (string) $res->headers->get('content-disposition'));

        $this->signIn('ceo');
        $this->get("/api/v1/candidates/{$c['id']}/cv")->assertOk();
        $this->postJson("/api/v1/candidates/{$c['id']}/cv", ['file' => $pdf, 'version' => $c['version']])->assertForbidden();
        $this->actingAs($this->managerOf($this->workSite()), 'api')->get("/api/v1/candidates/{$c['id']}/cv")->assertForbidden();
        $this->getJson('/api/v1/jobs')->assertForbidden();
    }
}
