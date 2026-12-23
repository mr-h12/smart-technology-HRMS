<?php

namespace Tests\Feature;

use App\Modules\Employees\Application\EmployeeService;
use App\Modules\Identity\Infrastructure\Eloquent\User;
use App\Modules\Pdf\Application\RenderPdf;
use App\Modules\Pdf\Application\Types\LatePermissionPdf;
use App\Modules\Pdf\Domain\Contracts\PdfRendererInterface;
use App\Modules\Settings\Application\BusinessRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/** The company's «إذن تأخير» letter as a PDF (owner, 2026-12-04: the draft's layout approved; answers 1أ–5أ). */
final class HrLatePermissionFormTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    private const DATE = '2026-11-11';

    private string $site;

    private string $worker;

    private User $manager;

    private User $hr;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Storage::fake('local');
        $this->cairo('2026-11-10 12:00');
        $this->hr = $this->signIn('hr');
        $this->leaveTypes();
        $this->site = $this->workSite();
        $this->manager = $this->managerOf($this->site);
        $this->manager->update(['name' => 'مدير موقع للاختبار']);
        $this->worker = $this->employee('permanent_worker', '2026-01-01', ['name_ar' => 'سارة مثال للاختبار', 'name_en' => 'Synthetic Worker']);
        $this->homeSite($this->worker, $this->site, '2026-01-01');
        DB::table('settings')->where('key', 'worker_shift_start')->update(['value' => '09:00']);
        BusinessRules::forgetCache();
    }

    public function test_the_site_managers_permission_fills_the_letter_from_the_permission(): void
    {
        $id = $this->actingAs($this->manager, 'api')->postJson('/api/v1/attendance/late-permissions', [
            'employee_id' => $this->worker, 'date' => self::DATE, 'from' => '09:00', 'to' => '10:30', 'reason' => 'موعد في المستشفى', 'site_id' => $this->site,
        ])->assertCreated()->json('data.id');

        // the site manager prints their own copy (own scope, answer 3أ)
        $export = $this->generate($id)->assertAccepted()->assertJsonPath('data.type', 'late_permission')->json('data.id');
        $snapshot = json_decode(DB::table('hr_form_exports')->where('id', $export)->value('snapshot'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertEquals([
            'name_ar' => 'سارة مثال للاختبار', 'name_en' => 'Synthetic Worker', 'code' => 1, 'gender' => 'male', 'job_title' => 'فني تركيبات',
            'manager' => 'مدير موقع للاختبار', 'from_time' => '09:00', 'to_time' => '10:30', 'minutes' => 90, 'reason' => 'موعد في المستشفى',
            'written_on' => '2026-11-10', 'late_permission_id' => $id, 'request_date' => self::DATE,
        ], $snapshot);

        $html = $this->render($export);
        foreach (['إذن تأخير', 'مقدم لسيادتكم / ', 'أرجو من سيادتكم التكرم والموافقة على منحي إذن تأخير عن العمل', 'وتفضلوا سيادتكم بقبول فائق الاحترام والتقدير',
            'الاسم/', 'التوقيع/', 'الوظيفة/', 'المدير المسئول/', 'تحريراً في', 'الموارد البشرية/', 'مدير الشركة/'] as $phrase) {
            $this->assertStringContainsString($phrase, $html);
        }
        foreach (['السيد/ مدير الموارد البشرية', 'ساعة ونصف', 'يوم الأربعاء الموافق 11 / 11 / 2026م', '9:00 صباحاً', '10:30 صباحاً', 'موعد في المستشفى',
            'سارة مثال للاختبار', 'فني تركيبات', 'مدير موقع للاختبار', 'يوم الثلاثاء الموافق 10 / 11 / 2026م'] as $value) {
            $this->assertStringContainsString("<bdi>{$value}</bdi>", $html);
        }
    }

    public function test_only_the_manager_named_on_the_letter_signs_its_manager_line(): void
    {
        $id = $this->actingAs($this->manager, 'api')->postJson('/api/v1/attendance/late-permissions', [
            'employee_id' => $this->worker, 'date' => self::DATE, 'from' => '09:00', 'to' => '10:30', 'site_id' => $this->site,
        ])->assertCreated()->json('data.id');
        $export = $this->generate($id)->assertAccepted()->json('data.id');
        $this->render($export);
        $sign = fn () => $this->postJson("/api/v1/hr-form-exports/{$export}/sign", ['line' => 'manager']);
        $upload = fn () => $this->postJson('/api/v1/me/hr-signature', ['file' => UploadedFile::fake()->image('signature.png', 300, 100)])->assertCreated();

        // another manager of the same site reaches the paper, but it does not name them
        $this->actingAs($this->managerOf($this->site), 'api');
        $upload();
        $this->getJson("/api/v1/hr-form-exports/{$export}")->assertOk()->assertJsonPath('data.actions', ['download']);
        $sign()->assertConflict();

        $this->actingAs($this->manager, 'api');
        $upload();
        $signed = $sign()->assertAccepted()->assertJsonPath('data.signed_lines', ['manager'])->json('data.id');
        $this->assertMatchesRegularExpression('#المدير المسئول/ <bdi>مدير موقع للاختبار</bdi></span><img class="stamp"#u', $this->render($signed));
    }

    public function test_hrs_own_office_permission_names_the_department_manager_and_a_blank_reason_stays_dotted(): void
    {
        $boss = $this->makeUser('hr', ['name' => 'مدير القسم للاختبار']);
        $office = $this->employee('office', '2026-01-01', ['gender' => 'female']);
        app(EmployeeService::class)->assignManager($office, ['manager_id' => $boss->id, 'effective_from' => '2026-01-01']);
        $id = $this->actingAs($this->hr, 'api')->postJson('/api/v1/attendance/late-permissions', [
            'employee_id' => $office, 'date' => self::DATE, 'from' => '09:00', 'to' => '11:00',
        ])->assertCreated()->assertJsonPath('data.status', 'approved')->json('data.id');

        $export = $this->generate($id)->assertAccepted()->json('data.id');
        $this->assertSame('مدير القسم للاختبار', DB::table('hr_form_exports')->where('id', $export)->value('snapshot->manager'));
        $html = $this->render($export);
        $this->assertStringContainsString('<bdi>ساعتين</bdi>', $html);
        $this->assertStringContainsString('مقدمة لسيادتكم', $html);   // worded for her
        $this->assertStringContainsString('وذلك للأسباب التالية: <span', $html);   // the dots of a blank reason
    }

    public function test_access_and_limits(): void
    {
        $id = $this->actingAs($this->hr, 'api')->postJson('/api/v1/attendance/late-permissions', [
            'employee_id' => $this->worker, 'date' => self::DATE, 'from' => '09:00', 'to' => '10:00',
        ])->assertCreated()->json('data.id');

        $this->generate($id, ['job_title' => str_repeat('ب', 121)])->assertUnprocessable()->assertJsonPath('error.details.0.field', 'fields.job_title');
        $this->generate($id, ['job_title' => str_repeat('ب', 120)])->assertAccepted();
        $this->generate($id, ['job_title' => '  '])->assertUnprocessable();

        // a site manager of another site never reaches it; nor does the CEO generate one
        $other = $this->managerOf($this->workSite('Site-2'));
        $this->actingAs($other, 'api');
        $this->generate($id)->assertNotFound();
        $this->signIn('ceo');
        $this->generate($id)->assertForbidden();
        // an overtime request is not a late permission
        $overtime = (string) Str::uuid7();
        DB::table('attendance_requests')->insert(['id' => $overtime, 'employee_id' => $this->worker, 'site_id' => $this->site, 'type' => 'overtime',
            'date' => self::DATE, 'requested_by' => $this->hr->id, 'status' => 'pending', 'minutes' => 30, 'in_time' => '09:00', 'out_time' => '16:30']);
        $this->signIn('hr');
        $this->generate($overtime)->assertNotFound();
    }

    public function test_the_duration_is_worded_as_the_paper(): void
    {
        $cases = [90 => 'ساعة ونصف', 120 => 'ساعتين', 135 => 'ساعتين وربع', 45 => '45 دقيقة', 5 => '5 دقائق', 60 => 'ساعة', 239 => '3 ساعات و59 دقيقة', 61 => 'ساعة ودقيقة واحدة'];
        foreach ($cases as $minutes => $words) {
            $this->assertSame($words, LatePermissionPdf::duration($minutes), (string) $minutes);
        }
        // the times on the 12-hour clock, as the papers write them (owner, 2026-12-05)
        foreach (['15:00' => '3:00 مساءً', '09:05' => '9:05 صباحاً', '12:00' => '12:00 مساءً', '00:30' => '12:30 صباحاً', '23:59' => '11:59 مساءً'] as $time => $words) {
            $this->assertSame($words, LatePermissionPdf::clock($time), $time);
        }
    }

    private function generate(string $id, array $fields = []): TestResponse
    {
        return $this->postJson('/api/v1/hr-form-exports', [
            'type' => 'late_permission', 'subject_id' => $id, 'idempotency_key' => (string) Str::uuid7(),
            'fields' => ['job_title' => '  فني تركيبات  ', ...$fields],
        ]);
    }

    private function render(string $export): string
    {
        $html = '';
        $renderer = $this->createMock(PdfRendererInterface::class);
        $renderer->expects($this->once())->method('pdf')->willReturnCallback(function (string $page) use (&$html): string {
            $html = $page;

            return '%PDF-1.7 late';
        });
        (new RenderPdf($export))->handle($renderer);

        return $html;
    }
}
