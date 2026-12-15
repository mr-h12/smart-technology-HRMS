<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/** Training (lite) «التدريب» (design 2026-12-15-training): courses, HR's enrolments, results and certificates. */
final class TrainingTest extends TestCase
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
        $this->cairo('2026-12-15 10:00');
        $this->signIn('hr');
    }

    /** A real file on disk, so its type is detected from the bytes. */
    private function file(string $name, string $bytes): UploadedFile
    {
        $path = $this->tmp[] = (string) tempnam(sys_get_temp_dir(), 'cert');
        file_put_contents($path, $bytes);

        return new UploadedFile($path, $name, null, null, true);
    }

    private function course(array $extra = []): array
    {
        return $this->postJson('/api/v1/training/courses', ['title' => ' السلامة في المواقع ', 'provider' => ' ', 'start_date' => '2026-12-10', 'end_date' => '2026-12-12', ...$extra])
            ->assertCreated()->json('data');
    }

    public function test_hr_keeps_courses_and_a_completed_one_stays(): void
    {
        $c = $this->course();
        $this->assertSame(['السلامة في المواقع', null], [$c['title'], $c['provider']]);
        $this->postJson('/api/v1/training/courses', ['title' => 'x', 'start_date' => '2026-12-10', 'end_date' => '2026-12-09'])->assertStatus(422);
        $this->patchJson("/api/v1/training/courses/{$c['id']}", ['end_date' => '2026-12-01', 'version' => 1])->assertStatus(422)->assertJsonPath('error.details.0.field', 'end_date');
        $c = $this->patchJson("/api/v1/training/courses/{$c['id']}", ['location' => 'موقع برج العرب', 'version' => 1])->assertOk()->json('data');

        $e = $this->employee('day_laborer');   // day laborers are enrolled too
        $rows = $this->postJson("/api/v1/training/courses/{$c['id']}/enrolments", ['employee_ids' => [$e]])->assertCreated()->json('data.items');
        $this->postJson("/api/v1/training/courses/{$c['id']}/enrolments", ['employee_ids' => [$e]])->assertStatus(422);
        $this->patchJson("/api/v1/training/enrolments/{$rows[0]['id']}", ['status' => 'completed', 'version' => 1])->assertOk();
        $this->assertSame([1, 1], [$this->getJson('/api/v1/training/courses')->json('data.items.0.enrolled'), $this->getJson('/api/v1/training/courses')->json('data.items.0.completed')]);
        $this->deleteJson("/api/v1/training/courses/{$c['id']}", ['version' => $c['version']])->assertStatus(422);
        $this->deleteJson("/api/v1/training/enrolments/{$rows[0]['id']}", ['version' => 2])->assertStatus(422);

        $other = $this->course(['title' => 'Excel']);
        $this->postJson("/api/v1/training/courses/{$other['id']}/enrolments", ['employee_ids' => [$e]])->assertCreated();
        $this->deleteJson("/api/v1/training/courses/{$other['id']}", ['version' => 1])->assertNoContent();
        $this->assertSame(1, DB::table('training_enrolments')->whereNull('deleted_at')->count());
        $this->assertGreaterThan(0, DB::table('audit_log')->where(['entity_id' => $other['id'], 'event' => 'DELETED'])->count());
    }

    public function test_results_wait_for_the_start_and_archived_employees_are_not_enrolled(): void
    {
        $c = $this->course(['start_date' => '2026-12-20', 'end_date' => '2026-12-21']);
        $archived = $this->employee('office', '2026-01-01', ['termination_date' => '2026-11-30']);
        $this->postJson("/api/v1/training/courses/{$c['id']}/enrolments", ['employee_ids' => [$archived]])->assertStatus(422)->assertJsonPath('error.details.0.field', 'employee_ids');
        $row = $this->postJson("/api/v1/training/courses/{$c['id']}/enrolments", ['employee_ids' => [$this->employee('engineer')]])->assertCreated()->json('data.items.0');
        $this->patchJson("/api/v1/training/enrolments/{$row['id']}", ['status' => 'absent', 'version' => 1])->assertStatus(422)->assertJsonPath('error.details.0.field', 'status');
        $this->patchJson("/api/v1/training/enrolments/{$row['id']}", ['note' => ' هيحضر ', 'version' => 1])->assertOk()->assertJsonPath('data.note', 'هيحضر');
        $this->deleteJson("/api/v1/training/enrolments/{$row['id']}", ['version' => 2])->assertNoContent();
    }

    public function test_a_course_with_results_does_not_move_its_start_past_today(): void
    {
        $c = $this->course();
        $row = $this->postJson("/api/v1/training/courses/{$c['id']}/enrolments", ['employee_ids' => [$this->employee('engineer')]])->assertCreated()->json('data.items.0');
        $this->patchJson("/api/v1/training/enrolments/{$row['id']}", ['status' => 'absent', 'version' => 1])->assertOk();
        $this->patchJson("/api/v1/training/courses/{$c['id']}", ['start_date' => '2026-12-20', 'end_date' => '2026-12-21', 'version' => 1])
            ->assertStatus(422)->assertJsonPath('error.details.0.field', 'start_date');
        $this->patchJson("/api/v1/training/courses/{$c['id']}", ['start_date' => '2026-12-11', 'version' => 1])->assertOk();
    }

    public function test_a_completed_enrolment_takes_a_certificate_and_shows_on_the_employee(): void
    {
        $c = $this->course();
        $e = $this->employee('engineer');
        $row = $this->postJson("/api/v1/training/courses/{$c['id']}/enrolments", ['employee_ids' => [$e]])->assertCreated()->json('data.items.0');
        $pdf = fn () => $this->file('شهادة.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
        $url = "/api/v1/training/enrolments/{$row['id']}/certificate";
        $this->post($url, ['file' => $pdf(), 'version' => 1], ['Accept' => 'application/json'])->assertStatus(422);   // not completed yet
        $row = $this->patchJson("/api/v1/training/enrolments/{$row['id']}", ['status' => 'completed', 'version' => 1])->assertOk()->json('data');
        $this->post($url, ['file' => $this->file('x.pdf', 'MZ not a pdf'), 'version' => 2], ['Accept' => 'application/json'])->assertStatus(422);
        $row = $this->post($url, ['file' => $pdf(), 'version' => 2], ['Accept' => 'application/json'])->assertOk()->json('data');
        $this->assertSame(['شهادة.pdf', 'application/pdf'], [$row['certificate']['name'], $row['certificate']['mime']]);
        $this->get($url)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Content-Type', 'application/pdf');

        $mine = $this->getJson("/api/v1/employees/{$e}/training")->assertOk()->json('data.items');
        $this->assertSame([['السلامة في المواقع', 'completed']], array_map(fn ($r) => [$r['course']['title'], $r['status']], $mine));

        $this->patchJson("/api/v1/training/enrolments/{$row['id']}", ['status' => 'absent', 'version' => 3])->assertOk()->assertJsonPath('data.certificate', null);
        $this->get($url)->assertNotFound();

        $this->signIn('ceo');
        $this->getJson("/api/v1/employees/{$e}/training")->assertOk();
        $this->postJson('/api/v1/training/courses', ['title' => 'x', 'start_date' => '2026-12-10', 'end_date' => '2026-12-10'])->assertForbidden();
        $this->signIn('manager');
        $this->getJson('/api/v1/training/courses')->assertForbidden();
    }
}
