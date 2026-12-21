<?php

namespace Tests\Feature;

use App\Modules\Pdf\Application\RenderPdf;
use App\Modules\Pdf\Domain\Contracts\PdfRendererInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/** Onboarding (التعيين, Release 3 item 6): candidates, the «خطاب قبول توظيف» printed from one, and the probation review. */
final class OnboardingTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    private string $emp;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Storage::fake('local');
        $this->cairo('2026-12-07 12:00');
        $this->signIn('hr');
        $this->emp = $this->employee('office', '2026-09-01', ['name_ar' => 'سارة مثال للاختبار', 'gender' => 'female', 'address' => 'سموحة، الإسكندرية', 'salary' => '8000', 'raise' => '500']);
    }

    public function test_the_probation_ends_after_the_setting_and_hr_records_one_decision(): void
    {
        $this->getJson($this->path())->assertOk()->assertJsonPath('data.ends_on', '2026-11-30')->assertJsonPath('data.review', null);
        $this->postJson($this->path(), ['outcome' => 'extended', 'decided_on' => '2026-11-30'])->assertStatus(422);   // no end for the extension
        $this->postJson($this->path(), ['outcome' => 'confirmed', 'decided_on' => '2026-08-01'])->assertStatus(422);   // before the hire date
        $this->postJson($this->path(), ['outcome' => 'confirmed', 'decided_on' => '2026-12-08'])->assertStatus(422);   // the future
        $r = $this->postJson($this->path(), ['outcome' => 'extended', 'decided_on' => '2026-11-30', 'extended_to' => '2026-12-30', 'note' => 'يحتاج متابعة'])
            ->assertCreated()->json('data');
        $this->postJson($this->path(), ['outcome' => 'confirmed', 'decided_on' => '2026-11-30'])->assertStatus(409);

        $this->putJson($this->path($r['id']), ['outcome' => 'confirmed', 'version' => 1])->assertOk()
            ->assertJsonPath('data.extended_to', null)->assertJsonPath('data.outcome', 'confirmed');
        $this->putJson($this->path($r['id']), ['outcome' => 'ended', 'version' => 1])->assertStatus(409);
        $this->deleteJson($this->path($r['id']), ['version' => 2])->assertNoContent();
        $this->assertSame(3, DB::table('audit_log')->where('entity_id', $r['id'])->count());
    }

    public function test_the_ceo_reads_and_a_site_manager_does_not(): void
    {
        $this->signIn('ceo');
        $this->getJson($this->path())->assertOk();
        $this->postJson($this->path(), ['outcome' => 'confirmed', 'decided_on' => '2026-11-30'])->assertForbidden();
        $this->actingAs($this->managerOf($this->workSite()), 'api')->getJson($this->path())->assertForbidden();
    }

    public function test_an_ended_probation_opens_a_termination_case_once(): void
    {
        $r = $this->postJson($this->path(), ['outcome' => 'ended', 'decided_on' => '2026-11-20'])->assertCreated()
            ->assertJsonPath('data.offboarding_opened', true)->json('data');
        $this->getJson("/api/v1/employees/{$this->emp}/offboarding")->assertOk()->assertJsonPath('data.case.kind', 'termination')
            ->assertJsonPath('data.case.submitted_on', '2026-11-20')->assertJsonPath('data.case.last_day', '2026-11-20')
            ->assertJsonPath('data.case.reason', 'إنهاء التعيين في فترة التجربة');
        // a correction never opens a second case, and changing the decision leaves the case to HR
        $this->putJson($this->path($r['id']), ['decided_on' => '2026-11-21', 'version' => 1])->assertOk()->assertJsonPath('data.offboarding_opened', false);
        $this->putJson($this->path($r['id']), ['outcome' => 'confirmed', 'version' => 2])->assertOk()->assertJsonPath('data.offboarding_opened', false);
        $this->getJson("/api/v1/employees/{$this->emp}/offboarding")->assertJsonPath('data.case.last_day', '2026-11-20');
        $this->assertSame(1, DB::table('employee_offboardings')->where('employee_id', $this->emp)->whereNull('deleted_at')->count());
    }

    public function test_hr_offers_a_candidate_and_hires_them(): void
    {
        $job = $this->job();
        $this->postJson('/api/v1/candidates', $this->candidate())->assertStatus(422)->assertJsonPath('error.details.0.field', 'job_id');   // a job is required
        $c = $this->postJson('/api/v1/candidates', [...$this->candidate(), 'job_id' => $job])->assertCreated()
            ->assertJsonPath('data.status', 'applied')->assertJsonPath('data.job_title', 'محاسبة')->assertJsonPath('data.salary', null)->assertJsonPath('data.phone', null)->json('data');
        $this->postJson("/api/v1/candidates/{$c['id']}/stage", ['status' => 'offered', ...self::OFFER, 'reply_by' => '2027-01-05', 'version' => 1])->assertStatus(422)->assertJsonPath('error.details.0.field', 'reply_by');
        $this->postJson("/api/v1/candidates/{$c['id']}/stage", ['status' => 'offered', ...self::OFFER, 'salary' => '0', 'version' => 1])->assertStatus(422);
        $this->postJson("/api/v1/candidates/{$c['id']}/stage", ['status' => 'offered', 'version' => 1])->assertStatus(422)->assertJsonPath('error.details.0.field', 'salary');
        $this->postJson("/api/v1/candidates/{$c['id']}/stage", ['status' => 'offered', ...self::OFFER, 'version' => 1])->assertOk()
            ->assertJsonPath('data.status', 'offered')->assertJsonPath('data.salary', '9250.500000');
        $this->postJson("/api/v1/candidates/{$c['id']}/hired", ['employee_id' => $this->emp, 'version' => 2])->assertStatus(422)
            ->assertJsonPath('error.details.0.field', 'employee_id');   // «تعيين» from accepted only
        $this->postJson("/api/v1/candidates/{$c['id']}/stage", ['status' => 'hired', 'version' => 2])->assertStatus(422);   // only through «تعيين»
        $this->postJson("/api/v1/candidates/{$c['id']}/stage", ['status' => 'accepted', 'version' => 2])->assertOk()->assertJsonPath('data.version', 3);
        $this->getJson('/api/v1/candidates?status=accepted')->assertOk()->assertJsonCount(1, 'data.items');

        $this->postJson("/api/v1/candidates/{$c['id']}/hired", ['employee_id' => $this->emp, 'version' => 3])->assertOk()
            ->assertJsonPath('data.status', 'hired')->assertJsonPath('data.employee_id', $this->emp);
        $this->patchJson("/api/v1/candidates/{$c['id']}", ['salary' => '1', 'version' => 4])->assertStatus(422);   // kept as offered
        $this->deleteJson("/api/v1/candidates/{$c['id']}", ['version' => 4])->assertStatus(422);
        $other = $this->offered($job);
        $this->postJson("/api/v1/candidates/{$other['id']}/stage", ['status' => 'accepted', 'version' => $other['version']])->assertOk();
        $this->postJson("/api/v1/candidates/{$other['id']}/hired", ['employee_id' => $this->emp, 'version' => $other['version'] + 1])->assertStatus(422);   // one candidate per employee
        $this->deleteJson("/api/v1/candidates/{$other['id']}", ['version' => $other['version'] + 1])->assertNoContent();
    }

    public function test_the_job_offer_prints_from_the_candidate(): void
    {
        $applied = $this->postJson('/api/v1/candidates', [...$this->candidate(), 'job_id' => $this->job()])->assertCreated()->json('data');
        $this->offer($applied['id'], [])->assertStatus(422);   // no offer yet: nothing to print
        $c = $this->offered($this->job());
        $export = $this->offer($c['id'], [])->assertAccepted()->json('data.id');
        $html = $this->render($export);
        foreach (['خطاب قبول توظيف', 'الأستاذة/', 'إقرار قبول العرض الوظيفي', 'قسم الموارد البشرية', 'فترة التجربة والتقييم 90 يوماً'] as $phrase) {
            $this->assertStringContainsString($phrase, $html);
        }
        foreach (['منى مرشحة للاختبار', 'سموحة، الإسكندرية', 'محاسبة', '9250.50', '15 / 12 / 2026', '01 / 01 / 2027', '07 / 12 / 2026'] as $value) {
            $this->assertStringContainsString("<bdi>{$value}</bdi>", $html);
        }
        $this->getJson("/api/v1/hr-form-exports?type=job_offer_letter&subject_id={$c['id']}")->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_the_ceo_reads_candidates_and_a_site_manager_does_not(): void
    {
        $job = $this->job();
        $this->postJson('/api/v1/candidates', [...$this->candidate(), 'job_id' => $job])->assertCreated();
        $this->signIn('ceo');
        $this->getJson('/api/v1/candidates')->assertOk()->assertJsonCount(1, 'data.items');
        $this->postJson('/api/v1/candidates', [...$this->candidate(), 'job_id' => $job])->assertForbidden();
        $this->actingAs($this->managerOf($this->workSite()), 'api')->getJson('/api/v1/candidates')->assertForbidden();
    }

    private const OFFER = ['salary' => '9250.50', 'start_date' => '2027-01-01', 'reply_by' => '2026-12-15'];

    /** @return array<string, string> */
    private function candidate(): array
    {
        return ['name_ar' => ' منى مرشحة للاختبار ', 'gender' => 'female', 'phone' => ' ', 'address' => 'سموحة، الإسكندرية'];
    }

    private function job(): string
    {
        return $this->postJson('/api/v1/jobs', ['title' => 'محاسبة', 'employee_type' => 'office', 'openings' => 1])->assertCreated()->json('data.id');
    }

    /** A candidate on $job moved to «عرض» with the offer. @return array<string, mixed> */
    private function offered(string $job): array
    {
        $c = $this->postJson('/api/v1/candidates', [...$this->candidate(), 'job_id' => $job])->assertCreated()->json('data');

        return $this->postJson("/api/v1/candidates/{$c['id']}/stage", ['status' => 'offered', ...self::OFFER, 'version' => 1])->assertOk()->json('data');
    }

    private function path(?string $id = null): string
    {
        return "/api/v1/employees/{$this->emp}/probation".($id === null ? '' : "/{$id}");
    }

    /** @param  array<string, string>  $fields */
    private function offer(string $candidate, array $fields): TestResponse
    {
        return $this->postJson('/api/v1/hr-form-exports', ['type' => 'job_offer_letter', 'subject_id' => $candidate, 'idempotency_key' => (string) Str::uuid7(), 'fields' => $fields]);
    }

    private function render(string $export): string
    {
        $html = '';
        $renderer = $this->createMock(PdfRendererInterface::class);
        $renderer->expects($this->once())->method('pdf')->willReturnCallback(function (string $page) use (&$html): string {
            $html = $page;

            return '%PDF-1.7 j';
        });
        (new RenderPdf($export))->handle($renderer);

        return $html;
    }
}
