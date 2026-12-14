<?php

namespace Tests\Feature;

use App\Modules\Identity\Infrastructure\Eloquent\User;
use App\Modules\Pdf\Application\RenderPdf;
use App\Modules\Pdf\Domain\Contracts\PdfRendererInterface;
use App\Modules\Settings\Application\BusinessRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/** The company's «إذن انصراف» letter as a PDF (owner, 2026-12-05): the late permission's letter with the paper's own request. */
final class HrEarlyLeavePermissionFormTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    private const DATE = '2026-11-11';

    private string $site;

    private string $worker;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Storage::fake('local');
        $this->cairo('2026-11-10 12:00');
        $this->signIn('hr');
        $this->leaveTypes();
        $this->site = $this->workSite();
        $this->manager = $this->managerOf($this->site);
        $this->manager->update(['name' => 'مدير موقع للاختبار']);
        $this->worker = $this->employee('permanent_worker', '2026-01-01', ['name_ar' => 'سارة مثال للاختبار', 'gender' => 'female']);
        $this->homeSite($this->worker, $this->site, '2026-01-01');
        DB::table('settings')->where('key', 'worker_shift_end')->update(['value' => '16:00']);
        BusinessRules::forgetCache();
    }

    public function test_the_site_managers_permission_fills_the_letter(): void
    {
        $id = $this->actingAs($this->manager, 'api')->postJson('/api/v1/attendance/early-leave-permissions', [
            'employee_id' => $this->worker, 'date' => self::DATE, 'from' => '14:30', 'to' => '16:00', 'reason' => 'ظرف عائلي', 'site_id' => $this->site,
        ])->assertCreated()->json('data.id');

        // the site manager prints their own copy
        $export = $this->generate($id)->assertAccepted()->assertJsonPath('data.type', 'early_leave_permission')->json('data.id');
        $snapshot = json_decode(DB::table('hr_form_exports')->where('id', $export)->value('snapshot'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($id, $snapshot['early_leave_permission_id']);
        $this->assertSame(['14:30', '16:00', 'مدير موقع للاختبار'], [$snapshot['from_time'], $snapshot['to_time'], $snapshot['manager']]);

        $html = $this->render($export);
        foreach (['إذن انصراف', 'أرجو من سيادتكم التكرم والموافقة على منحي إذن بالانصراف مبكراً عن العمل', 'مقدمة لسيادتكم',
            'الاسم/', 'الوظيفة/', 'المدير المسئول/', 'تحريراً في', 'الموارد البشرية/', 'مدير الشركة/'] as $phrase) {
            $this->assertStringContainsString($phrase, $html);
        }
        foreach (['يوم الأربعاء الموافق 11 / 11 / 2026م', '2:30 مساءً', '4:00 مساءً', 'ظرف عائلي', 'سارة مثال للاختبار', 'فني تركيبات'] as $value) {
            $this->assertStringContainsString("<bdi>{$value}</bdi>", $html);
        }
        // a filled line drops its dots; the blank signature line keeps them (owner, 2026-12-05)
        $this->assertStringContainsString('<bdi>سارة مثال للاختبار</bdi></span></p>', $html);
        $this->assertStringContainsString('التوقيع/</span><span class="fill">', $html);
        $this->assertStringNotContainsString('إذن تأخير', $html);
        $this->assertStringNotContainsString('ساعة ونصف', $html);   // the paper names no duration
    }

    public function test_the_same_permission_prints_the_companys_request_paper_too(): void
    {
        DB::table('employees')->where('id', $this->worker)->update(['department' => 'التركيبات']);
        $id = $this->actingAs($this->manager, 'api')->postJson('/api/v1/attendance/early-leave-permissions', [
            'employee_id' => $this->worker, 'date' => self::DATE, 'from' => '14:30', 'to' => '16:00', 'reason' => 'ظرف عائلي', 'site_id' => $this->site,
        ])->assertCreated()->json('data.id');

        // the site manager prints this paper too, and it is a type of its own with its own serial
        $export = $this->generate($id, 'early_leave_letter')->assertAccepted()->assertJsonPath('data.type', 'early_leave_letter')->json('data.id');
        $this->assertSame(1, (int) DB::table('hr_form_exports')->where('id', $export)->value('serial_number'));
        $html = $this->render($export);
        foreach (['طلب انصراف باكراً', 'إلى مدير شركة سمارت تكنولوجي للأنظمة المتكاملة وقسم الموارد البشرية', 'أتقدم إلى سيادتكم بطلب الانصراف باكراً عن مواعيد العمل الرسمية',
            'مقدمة إلى سيادتكم/', 'قسم/', 'توقيع الموارد البشرية/', 'توقيع مدير الشركة'] as $phrase) {
            $this->assertStringContainsString($phrase, $html);
        }
        foreach (['يوم الأربعاء الموافق 11 / 11 / 2026م', '2:30 مساءً', '4:00 مساءً', 'ظرف عائلي', 'سارة مثال للاختبار', 'فني تركيبات', 'التركيبات', 'مدير موقع للاختبار'] as $value) {
            $this->assertStringContainsString("<bdi>{$value}</bdi>", $html);
        }
        $this->assertStringNotContainsString('مواعيدي الرسمية', $html);   // one day, never a standing change of hours
        $this->assertStringNotContainsString('إذن بالانصراف مبكراً', $html);
        $this->getJson("/api/v1/hr-form-exports?type=early_leave_letter&subject_id={$id}")->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/api/v1/hr-form-exports?type=early_leave_permission&subject_id={$id}")->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_the_request_papers_system_filled_lines_carry_no_dots_even_when_blank(): void
    {
        DB::table('employees')->where('id', $this->worker)->update(['department' => null]);
        $id = $this->actingAs($this->manager, 'api')->postJson('/api/v1/attendance/early-leave-permissions', [
            'employee_id' => $this->worker, 'date' => self::DATE, 'from' => '14:30', 'to' => '16:00', 'reason' => 'ظرف عائلي', 'site_id' => $this->site,
        ])->assertCreated()->json('data.id');
        $html = $this->render($this->generate($id, 'early_leave_letter')->assertAccepted()->json('data.id'));

        // owner, 2026-12-14: name, job title, department and manager are the system's, so no dots; a blank department stays blank
        $this->assertStringContainsString('<span>قسم/</span></p>', $html);
        $this->assertStringContainsString('<bdi>سارة مثال للاختبار</bdi></span></p>', $html);
        $this->assertStringContainsString('<bdi>مدير موقع للاختبار</bdi></span></p>', $html);
        // the lines signed by hand keep theirs
        $this->assertStringContainsString('التوقيع/</span><span class="fill">', $html);
        $this->assertStringContainsString('توقيع الموارد البشرية/</span><span class="fill">', $html);
    }

    public function test_a_late_permission_is_not_an_early_leave_one(): void
    {
        $late = $this->postJson('/api/v1/attendance/late-permissions', [
            'employee_id' => $this->worker, 'date' => self::DATE, 'from' => '09:00', 'to' => '10:00',
        ])->assertCreated()->json('data.id');

        $this->generate($late)->assertNotFound();
        $this->generate($late, 'early_leave_letter')->assertNotFound();
    }

    private function generate(string $id, string $type = 'early_leave_permission'): TestResponse
    {
        return $this->postJson('/api/v1/hr-form-exports', [
            'type' => $type, 'subject_id' => $id, 'idempotency_key' => (string) Str::uuid7(),
            'fields' => ['job_title' => 'فني تركيبات'],
        ]);
    }

    private function render(string $export): string
    {
        $html = '';
        $renderer = $this->createMock(PdfRendererInterface::class);
        $renderer->expects($this->once())->method('pdf')->willReturnCallback(function (string $page) use (&$html): string {
            $html = $page;

            return '%PDF-1.7 early';
        });
        (new RenderPdf($export))->handle($renderer);

        return $html;
    }
}
