<?php

namespace Tests\Feature;

use App\Modules\Pdf\Application\RenderPdf;
use App\Modules\Pdf\Domain\Contracts\PdfRendererInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/** Warnings (إنذار, Release 3 item 2) and the company's «نموذج انذار». */
final class EmployeeWarningsTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    private const BODY = 'لقد تم انتهاء الإجازة المرضية ولم تحضر في اليوم التالي دون إبلاغ، لذلك وجب التنبيه والإنذار بعدم التكرار.';

    private string $emp;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Storage::fake('local');
        $this->cairo('2026-12-07 12:00');
        $this->signIn('hr');
        $this->emp = $this->employee('office', '2026-01-01', ['name_ar' => 'منى مثال للاختبار', 'gender' => 'female', 'department' => 'الحسابات']);
    }

    public function test_hr_gives_corrects_and_removes_a_warning(): void
    {
        $w = $this->postJson($this->path(), ['issued_on' => '2026-09-23', 'body' => self::BODY])->assertCreated()->json('data');
        $this->postJson($this->path(), ['issued_on' => '2026-12-08', 'body' => self::BODY])->assertStatus(422);   // the future
        $this->postJson($this->path(), ['issued_on' => '2026-12-01', 'body' => 'قصير'])->assertStatus(422);
        $this->putJson($this->path($w['id']), ['issued_on' => '2026-09-24', 'version' => 1])->assertOk()->assertJsonPath('data.issued_on', '2026-09-24');
        $this->putJson($this->path($w['id']), ['issued_on' => '2026-09-25', 'version' => 1])->assertStatus(409);
        $this->getJson($this->path())->assertOk()->assertJsonCount(1, 'data.items');
        $this->deleteJson($this->path($w['id']), ['version' => 2])->assertNoContent();
        $this->getJson($this->path())->assertOk()->assertJsonCount(0, 'data.items');
        $this->assertSame(3, DB::table('audit_log')->where('entity_id', $w['id'])->count());
    }

    public function test_the_ceo_reads_a_site_manager_does_not_and_a_left_employee_gets_none(): void
    {
        $this->signIn('ceo');
        $this->getJson($this->path())->assertOk();
        $this->postJson($this->path(), ['issued_on' => '2026-12-01', 'body' => self::BODY])->assertForbidden();
        $this->actingAs($this->managerOf($this->workSite()), 'api')->getJson($this->path())->assertForbidden();

        $this->signIn('hr');
        DB::table('employees')->where('id', $this->emp)->update(['termination_date' => '2026-11-30']);
        $this->postJson($this->path(), ['issued_on' => '2026-12-01', 'body' => self::BODY])->assertStatus(409);
    }

    public function test_the_form_prints_the_day_the_employee_and_hrs_text(): void
    {
        $w = $this->postJson($this->path(), ['issued_on' => '2026-09-23', 'body' => self::BODY])->json('data');
        $export = $this->postJson('/api/v1/hr-form-exports', ['type' => 'warning', 'subject_id' => $w['id'], 'idempotency_key' => (string) Str::uuid7(),
            'fields' => ['job_title' => 'محاسبة']])->assertAccepted()->json('data.id');
        $html = $this->render($export);
        foreach (['نموذج انذار', 'من إدارة شركة/ سمارت تكنولوجي للأنظمة المتكاملة إلى السيدة الموظفة', 'توقيع مدير القسم/', 'الموارد البشرية/', 'مدير الشركة/'] as $phrase) {
            $this->assertStringContainsString($phrase, $html);
        }
        foreach (['يوم الأربعاء الموافق 23 / 09 / 2026م', 'منى مثال للاختبار', 'محاسبة', 'الحسابات', self::BODY] as $value) {
            $this->assertStringContainsString("<bdi>{$value}</bdi>", $html);
        }
    }

    public function test_hr_keeps_ready_made_texts_and_a_warning_keeps_its_own_copy(): void
    {
        $text = 'تأخر عن مواعيد العمل الرسمية أكثر من ثلاث مرات في الشهر دون إذن.';
        $tpl = $this->postJson('/api/v1/warning-templates', ['title' => ' تأخير متكرر ', 'body' => $text])->assertCreated()
            ->assertJsonPath('data.title', 'تأخير متكرر')->assertJsonPath('data.active', true)->json('data');
        $this->postJson('/api/v1/warning-templates', ['title' => 'تأخير متكرر', 'body' => $text])->assertStatus(422)->assertJsonPath('error.details.0.field', 'title');
        $this->postJson('/api/v1/warning-templates', ['title' => 'قصير', 'body' => 'قصير'])->assertStatus(422)->assertJsonPath('error.details.0.field', 'body');

        $warning = $this->postJson($this->path(), ['issued_on' => '2026-12-07', 'body' => $text])->assertCreated()->json('data');
        $this->patchJson("/api/v1/warning-templates/{$tpl['id']}", ['body' => 'نص جديد للمخالفة نفسها بعد التعديل.', 'active' => false, 'version' => 1])->assertOk()
            ->assertJsonPath('data.active', false)->assertJsonPath('data.version', 2);
        $this->patchJson("/api/v1/warning-templates/{$tpl['id']}", ['active' => true, 'version' => 1])->assertStatus(409);
        $this->getJson($this->path())->assertJsonPath('data.items.0.id', $warning['id'])->assertJsonPath('data.items.0.body', $text);

        $this->signIn('ceo');
        $this->getJson('/api/v1/warning-templates')->assertOk()->assertJsonCount(1, 'data.items');
        $this->postJson('/api/v1/warning-templates', ['title' => 'غياب', 'body' => 'غياب بدون إذن مسبق من المدير.'])->assertForbidden();
        $this->actingAs($this->managerOf($this->workSite()), 'api')->getJson('/api/v1/warning-templates')->assertForbidden();
    }

    private function path(?string $id = null): string
    {
        return "/api/v1/employees/{$this->emp}/warnings".($id === null ? '' : "/{$id}");
    }

    private function render(string $export): string
    {
        $html = '';
        $renderer = $this->createMock(PdfRendererInterface::class);
        $renderer->expects($this->once())->method('pdf')->willReturnCallback(function (string $page) use (&$html): string {
            $html = $page;

            return '%PDF-1.7 w';
        });
        (new RenderPdf($export))->handle($renderer);

        return $html;
    }
}
