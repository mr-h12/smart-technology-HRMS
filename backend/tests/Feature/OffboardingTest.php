<?php

namespace Tests\Feature;

use App\Modules\Pdf\Application\RenderPdf;
use App\Modules\Pdf\Domain\Contracts\PdfRendererInterface;
use App\Modules\Pdf\Domain\PdfType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/** Offboarding (إنهاء الخدمة, Release 3 item 4): the case, the clearance gate, the bonus and the three forms. */
final class OffboardingTest extends TestCase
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
        $this->emp = $this->employee('engineer', '2025-05-01', ['name_ar' => 'هدى مثال للاختبار', 'gender' => 'female', 'department' => 'مكتب فني',
            'national_id' => '29001010101010', 'salary' => '11000']);
    }

    public function test_hr_opens_one_case_and_the_summary_suggests_half_a_month_per_full_year_only(): void
    {
        $case = $this->open('resignation', '2026-10-01', '2026-10-13');
        $this->postJson($this->path(), ['kind' => 'termination', 'submitted_on' => '2026-10-01', 'last_day' => '2026-10-13'])->assertStatus(409);
        $this->postJson($this->path(), ['kind' => 'retired', 'submitted_on' => '2026-10-01', 'last_day' => '2026-10-13'])->assertStatus(422);

        $data = $this->getJson($this->path())->assertOk()->json('data');
        $this->assertSame(['years' => 1, 'months' => 5, 'days' => 13], $data['summary']['service']);
        $this->assertSame('5500.00', $data['summary']['eos_suggested']);   // 1 full year × 11000 ÷ 2; the 5 months and 13 days earn nothing (2026-05-01 → 2026-10-13)
        $this->assertSame([], $data['summary']['custody_held']);

        $this->putJson($this->path($case['id']), ['last_day' => '2026-09-01', 'version' => 1])->assertStatus(422);
        $this->putJson($this->path($case['id']), ['eos_amount' => '5500', 'eos_note' => 'سنة كاملة', 'version' => 1])->assertOk()
            ->assertJsonPath('data.version', 2);
        $this->deleteJson($this->path($case['id']), ['version' => 1])->assertStatus(409);
        $this->deleteJson($this->path($case['id']), ['version' => 2])->assertNoContent();
        $this->getJson($this->path())->assertOk()->assertJsonPath('data.case', null);
        $this->open('termination', '2026-10-01', '2026-10-13');   // a removed case frees the employee for a new one
    }

    public function test_the_clearance_waits_for_every_custody_item(): void
    {
        $case = $this->open('resignation', '2026-10-01', '2026-10-13');
        $item = $this->postJson("/api/v1/employees/{$this->emp}/custody", ['kind' => 'laptop', 'description' => 'لابتوب ديل', 'handed_on' => '2026-01-10'])
            ->assertCreated()->json('data');
        $this->postJson($this->path($case['id']).'/clearance', ['cleared_on' => '2026-10-13', 'version' => 1])->assertStatus(422)
            ->assertJsonPath('error.details.0.field', 'cleared_on');
        $this->getJson($this->path())->assertJsonCount(1, 'data.summary.custody_held')->assertJsonCount(0, 'data.summary.open_items');   // listed once, on its own line

        $this->postJson("/api/v1/employees/{$this->emp}/custody/{$item['id']}/return", ['returned_on' => '2026-10-12', 'version' => 1])->assertOk();
        $this->postJson($this->path($case['id']).'/clearance', ['cleared_on' => '2026-09-01', 'version' => 1])->assertStatus(422);
        $this->postJson($this->path($case['id']).'/clearance', ['cleared_on' => '2026-10-13', 'version' => 1])->assertOk()
            ->assertJsonPath('data.cleared_on', '2026-10-13');
        $this->deleteJson($this->path($case['id']).'/clearance', ['version' => 2])->assertOk()->assertJsonPath('data.cleared_on', null);
    }

    public function test_a_return_undone_after_the_clearance_holds_back_the_certificate(): void
    {
        $case = $this->open('resignation', '2026-10-01', '2026-10-13');
        $item = $this->postJson("/api/v1/employees/{$this->emp}/custody", ['kind' => 'laptop', 'description' => 'لابتوب', 'handed_on' => '2026-01-10'])->json('data');
        $this->postJson("/api/v1/employees/{$this->emp}/custody/{$item['id']}/return", ['returned_on' => '2026-10-12', 'version' => 1])->assertOk();
        $this->postJson($this->path($case['id']).'/clearance', ['cleared_on' => '2026-10-13', 'version' => 1])->assertOk();
        $this->deleteJson("/api/v1/employees/{$this->emp}/custody/{$item['id']}/return", ['version' => 2])->assertOk();

        $this->issue('clearance', $case['id'], ['job_title' => 'مهندسة'])->assertStatus(422);
        $this->assertSame(0, DB::table('hr_form_exports')->where('form_type', 'clearance')->count());
    }

    public function test_closing_saves_the_last_day_as_the_termination_date(): void
    {
        $case = $this->open('resignation', '2026-10-01', '2026-10-13', 'ظروف عائلية');
        $this->postJson($this->path($case['id']).'/terminate', ['version' => 1])->assertOk();
        $row = DB::table('employees')->where('id', $this->emp)->first(['termination_date', 'termination_reason']);
        $this->assertSame('2026-10-13', substr((string) $row->termination_date, 0, 10));
        $this->assertSame('استقالة — ظروف عائلية', $row->termination_reason);
        // the case is still worked on after the employee left
        $this->putJson($this->path($case['id']), ['eos_amount' => '5000', 'version' => 1])->assertStatus(422)->assertJsonPath('error.details.0.field', 'eos_note');
        $this->putJson($this->path($case['id']), ['eos_amount' => '5000', 'eos_note' => 'اتفاق مع الإدارة', 'version' => 1])->assertOk();
    }

    public function test_a_day_laborer_gets_no_suggested_bonus(): void
    {
        $this->emp = $this->employee('day_laborer', '2020-05-01', ['daily_wage' => '400']);
        DB::table('employee_pay_changes')->where('employee_id', $this->emp)->update(['salary' => '11000']);   // a stray imported salary
        $this->open('resignation', '2026-10-01', '2026-10-13');
        $this->getJson($this->path())->assertOk()->assertJsonPath('data.summary.last_wage', null)->assertJsonPath('data.summary.eos_suggested', null);
    }

    public function test_the_ceo_reads_and_a_site_manager_does_not(): void
    {
        $this->open('resignation', '2026-10-01', '2026-10-13');
        $this->signIn('ceo');
        $this->getJson($this->path())->assertOk();
        $this->postJson($this->path(), ['kind' => 'termination', 'submitted_on' => '2026-10-01', 'last_day' => '2026-10-13'])->assertForbidden();
        $this->actingAs($this->managerOf($this->workSite()), 'api')->getJson($this->path())->assertForbidden();
    }

    public function test_the_three_forms_print_from_the_case(): void
    {
        $case = $this->open('resignation', '2026-10-01', '2026-10-13');
        $html = $this->render($this->export('resignation_letter', $case['id'], []));
        foreach (['إستقالة', 'السيد/ المدير العام لشركة سمارت تكنولوجي للأنظمة المتكاملة', 'مقدمة لسيادتكم/', 'اسم الموظفة/'] as $phrase) {
            $this->assertStringContainsString($phrase, $html);
        }
        $this->assertStringContainsString('<bdi>29001010101010</bdi>', $html);

        $this->issue('clearance', $case['id'], ['job_title' => 'مهندسة'])->assertNotFound();   // not cleared yet
        $this->issue('end_of_service_bonus', $case['id'], ['job_title' => 'مهندسة'])->assertNotFound();   // no figure yet
        $this->postJson($this->path($case['id']).'/clearance', ['cleared_on' => '2026-10-13', 'version' => 1])->assertOk();
        $this->putJson($this->path($case['id']), ['eos_amount' => '5500', 'version' => 2])->assertOk();

        $html = $this->render($this->export('clearance', $case['id'], ['job_title' => 'مهندسة']));
        foreach (['شهادة إخلاء طرف', 'قد أنهت فترة عملها لدينا', 'قسم المشتريات', 'مدير الشركة', '<bdi>13 / 10 / 2026</bdi>', '<bdi>13/10/2026</bdi>م'] as $phrase) {
            $this->assertStringContainsString($phrase, $html);
        }

        $html = $this->render($this->export('end_of_service_bonus', $case['id'], ['job_title' => 'مهندسة']));
        foreach (['مكافأة نهاية الخدمة', 'عملت في الشركة مدة سنة و5 شهور و13 يوم', '<bdi>01/05/2025</bdi>م', '<bdi>11000.00</bdi> ج',
            '<bdi>1 × 5500.00 = 5500.00</bdi>', 'للموظفة المذكورة هي <bdi>5500.00</bdi>'] as $phrase) {
            $this->assertStringContainsString($phrase, $html);
        }

        // an edited figure prints alone, without the working
        $this->putJson($this->path($case['id']), ['eos_amount' => '6000', 'eos_note' => 'تقدير الإدارة', 'version' => 3])->assertOk();
        $html = $this->render($this->export('end_of_service_bonus', $case['id'], ['job_title' => 'مهندسة']));
        $this->assertStringNotContainsString('× نصف شهر', $html);
        $this->assertStringContainsString('<bdi>6000.00</bdi>', $html);
    }

    public function test_only_a_resignation_case_prints_the_resignation(): void
    {
        $case = $this->open('termination', '2026-10-01', '2026-10-13');
        $this->issue('resignation_letter', $case['id'], [])->assertNotFound();
    }

    public function test_the_november_forms_values_stay_unserved(): void
    {
        // The forms deleted on 2026-11-13 keep their rows in hr_form_exports, unserved; a new type never takes one of their values.
        foreach (['resignation', 'end_of_service', 'job_offer', 'early_leave_request', 'late_permit', 'warning_notice', 'sim_receipt', 'mission_permit', 'leave_permit'] as $old) {
            $this->assertNull(PdfType::tryFrom($old), $old);
        }
    }

    /** @return array<string, mixed> */
    private function open(string $kind, string $submitted, string $lastDay, ?string $reason = null): array
    {
        return $this->postJson($this->path(), ['kind' => $kind, 'submitted_on' => $submitted, 'last_day' => $lastDay, 'reason' => $reason])
            ->assertCreated()->json('data');
    }

    private function path(?string $id = null): string
    {
        return "/api/v1/employees/{$this->emp}/offboarding".($id === null ? '' : "/{$id}");
    }

    /** @param  array<string, string>  $fields */
    private function issue(string $type, string $subject, array $fields): TestResponse
    {
        return $this->postJson('/api/v1/hr-form-exports', ['type' => $type, 'subject_id' => $subject, 'idempotency_key' => (string) Str::uuid7(), 'fields' => (object) $fields]);
    }

    /** @param  array<string, string>  $fields */
    private function export(string $type, string $subject, array $fields): string
    {
        return $this->issue($type, $subject, $fields)->assertAccepted()->json('data.id');
    }

    private function render(string $export): string
    {
        $html = '';
        $renderer = $this->createMock(PdfRendererInterface::class);
        $renderer->expects($this->once())->method('pdf')->willReturnCallback(function (string $page) use (&$html): string {
            $html = $page;

            return '%PDF-1.7 o';
        });
        (new RenderPdf($export))->handle($renderer);

        return $html;
    }
}
