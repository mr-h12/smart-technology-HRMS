<?php

namespace Tests\Feature;

use App\Modules\Identity\Infrastructure\Eloquent\Role;
use App\Modules\Pdf\Application\RenderPdf;
use App\Modules\Pdf\Domain\Contracts\PdfRendererInterface;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\AttendanceFixtures;
use Tests\TestCase;

final class HrOvertimeRequestFormTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    private string $employeeId;

    private string $site;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Storage::fake('local');
        $this->signIn('hr');
        $this->site = $this->workSite();
        $this->employeeId = $this->employee('permanent_worker', '2026-01-01', [
            'name_ar' => 'سارة مثال للاختبار', 'name_en' => 'Synthetic Worker', 'department' => 'Synthetic QA',
        ]);
        $this->homeSite($this->employeeId, $this->site, '2026-01-01');
    }

    public static function requests(): array
    {
        return [
            ['pending', 60, 'ساعة واحدة'],
            ['approved', 30, '30 دقيقة'],
            ['refused', 95, 'ساعة واحدة و35 دقيقة'],
        ];
    }

    #[DataProvider('requests')]
    public function test_snapshot_and_render_across_request_statuses(string $status, int $minutes, string $duration): void
    {
        $id = $this->attendanceRequest($status, $minutes);
        $source = (array) DB::table('attendance_requests')->where('id', $id)->first();
        $export = $this->generate($id)->assertAccepted()->assertJsonPath('data.type', 'overtime_request')->json('data.id');
        $snapshot = json_decode(DB::table('hr_form_exports')->where('id', $export)->value('snapshot'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertEquals([
            'name_ar' => 'سارة مثال للاختبار', 'name_en' => 'Synthetic Worker', 'department' => 'Synthetic QA', 'code' => 1, 'gender' => 'male',
            'job_title' => 'Synthetic technician', 'reason' => 'Synthetic overtime reason',
            'overtime_request_id' => $id, 'request_date' => '2026-10-22', 'checkout_time' => '17:35:00', 'minutes' => $minutes,
        ], $snapshot);
        $this->assertSame($source, (array) DB::table('attendance_requests')->where('id', $id)->first());
        $this->assertDatabaseCount('attendance_days', 0);
        DB::table('attendance_requests')->where('id', $id)->update(['minutes' => 120, 'out_time' => '18:00:00']);
        $this->render($export, $duration);
    }

    public function test_a_female_employees_copy_is_worded_for_her(): void
    {
        $this->employeeId = $this->employee('permanent_worker', '2026-01-01', [
            'name_ar' => 'سارة مثال للاختبار', 'department' => 'Synthetic QA', 'gender' => 'female',
        ]);
        $this->render($this->generate($this->attendanceRequest())->assertAccepted()->json('data.id'), gender: 'female');
    }

    public function test_permissions_wrong_request_type_and_refused_approval(): void
    {
        $id = $this->attendanceRequest();
        $export = $this->generate($id)->assertAccepted()->json('data.id');
        $this->render($export);
        $this->generate($this->attendanceRequest(type: 'advance'))->assertNotFound();

        $this->signIn('developer');
        $this->generate($id)->assertAccepted();
        $this->assertReadable($id, $export);
        $this->signIn('ceo');
        $this->generate($id)->assertForbidden();
        $this->assertReadable($id, $export);
        $this->postJson("/api/v1/hr-form-exports/{$export}/sign", ['line' => 'hr'])->assertForbidden();
        // the developer's copy superseded this one: only the newest copy is signed
        $this->postJson("/api/v1/hr-form-exports/{$export}/sign", ['line' => 'ceo'])->assertConflict();
        $this->assertDatabaseMissing('hr_form_exports', ['form_type' => 'overtime_request', 'stage' => 'signed']);

        $this->actingAs($this->managerOf($this->site), 'api');
        $this->generate($id)->assertForbidden()->assertJsonPath('error.code', 'permission_denied');
        $this->getJson("/api/v1/hr-form-exports?type=overtime_request&subject_id={$id}")->assertUnprocessable();
        $this->getJson("/api/v1/hr-form-exports/{$export}")->assertNotFound();
        $this->get("/api/v1/hr-form-exports/{$export}/download")->assertNotFound();

        $role = Role::create(['slug' => 'employee', 'name' => 'Employee', 'name_ar' => 'موظف']);
        $this->actingAs($this->makeUser('hr', ['role_id' => $role->id]), 'api');
        $this->generate($id)->assertForbidden();
        $this->getJson("/api/v1/hr-form-exports?type=overtime_request&subject_id={$id}")->assertForbidden();
        $this->getJson("/api/v1/hr-form-exports/{$export}")->assertForbidden();
        $this->get("/api/v1/hr-form-exports/{$export}/download")->assertForbidden();
    }

    public function test_database_requires_positive_overtime_and_a_checkout(): void
    {
        $id = $this->attendanceRequest();
        foreach ([['minutes' => 0], ['minutes' => null], ['out_time' => null]] as $invalid) {
            try {
                DB::transaction(fn () => DB::table('attendance_requests')->where('id', $id)->update($invalid));
                $this->fail('The attendance request check accepted invalid overtime.');
            } catch (QueryException $exception) {
                $this->assertSame('23514', $exception->getCode());
            }
        }
    }

    public function test_validation_idempotency_and_unsigned_retry(): void
    {
        $id = $this->attendanceRequest();
        foreach (['job_title' => 160, 'reason' => 300] as $field => $limit) {
            foreach ([null, '   ', str_repeat('x', $limit + 1)] as $invalid) {
                $this->generate($id, [$field => $invalid])->assertUnprocessable()->assertJsonPath('error.details.0.field', "fields.{$field}");
            }
        }
        $key = (string) Str::uuid7();
        $export = $this->generate($id, key: $key)->assertAccepted()->assertJsonPath('data.serial_number', 1)->json('data.id');
        $this->generate($id, key: $key)->assertAccepted()->assertJsonPath('data.id', $export);
        $this->generate($id, ['reason' => 'A different reason'], $key)->assertConflict();
        (new RenderPdf($export))->failed(null);
        $path = "/api/v1/hr-form-exports/{$export}/retry";
        $this->postJson($path)->assertAccepted()->assertJsonPath('data.id', $export);
        $this->postJson($path)->assertConflict();
        $this->render($export);
        $this->assertDatabaseCount('hr_form_exports', 1);
        $this->generate($id)->assertAccepted()->assertJsonPath('data.serial_number', 2);
    }

    /** The measured printable limits: the `long` case at these, with the name and department at 255, fits one page. */
    public function test_the_form_fields_have_printable_limits(): void
    {
        $id = $this->attendanceRequest();
        foreach (['job_title' => 160, 'reason' => 300] as $field => $limit) {
            $this->generate($id, [$field => str_repeat('ب', $limit + 1)])->assertUnprocessable()->assertJsonPath('error.details.0.field', "fields.{$field}");
            $this->generate($id, [$field => str_repeat('ب', $limit)])->assertAccepted();
        }
    }

    private function attendanceRequest(string $status = 'pending', int $minutes = 60, string $type = 'overtime'): string
    {
        $id = (string) Str::uuid7();
        DB::table('attendance_requests')->insert([
            'id' => $id, 'employee_id' => $this->employeeId, 'site_id' => $this->site, 'type' => $type,
            'date' => '2026-10-22', 'requested_by' => auth()->id(), 'status' => $status, 'reason' => 'Decision reason must stay private to this form',
            ...($type === 'overtime' ? ['minutes' => $minutes, 'in_time' => '09:00', 'out_time' => '17:35'] : ['amount' => '250']),
        ]);

        return $id;
    }

    private function generate(string $id, array $fields = [], ?string $key = null): TestResponse
    {
        return $this->postJson('/api/v1/hr-form-exports', [
            'type' => 'overtime_request', 'subject_id' => $id, 'idempotency_key' => $key ?? (string) Str::uuid7(),
            'fields' => ['job_title' => '  Synthetic technician  ', 'reason' => '  Synthetic overtime reason  ', ...$fields],
        ]);
    }

    private function assertReadable(string $id, string $export): void
    {
        $this->getJson("/api/v1/hr-form-exports?type=overtime_request&subject_id={$id}")->assertOk();
        $this->getJson("/api/v1/hr-form-exports/{$export}")->assertOk();
        $this->get("/api/v1/hr-form-exports/{$export}/download")->assertOk();
    }

    /** Renders the copy and checks the HTML of the one render. */
    private function render(string $export, string $duration = 'ساعة واحدة', string $gender = 'male'): void
    {
        $html = '';
        $renderer = $this->createMock(PdfRendererInterface::class);
        $renderer->expects($this->once())->method('pdf')->willReturnCallback(function (string $page) use (&$html): string {
            $html = $page;

            return '%PDF-1.7 overtime';
        });
        (new RenderPdf($export))->handle($renderer);

        // The gendered labels end in «/»: «الموظف/» is not inside «الموظفة/», and «الموظفة» is absent whole from a male copy.
        $employee = $gender === 'female' ? 'الموظفة' : 'الموظف';
        foreach (['طلب عمل إضافي', 'الاسم/', "رقم {$employee}/", 'القسم/', 'الوظيفة/', 'تاريخ العمل/', 'وقت الانصراف/', 'مدة العمل الإضافي/',
            'سبب العمل الإضافي', "توقيع {$employee}/", 'التوقيعات', 'المدير المسئول/', 'الموارد البشرية/', 'مدير الشركة/'] as $phrase) {
            $this->assertStringContainsString($phrase, $html);
        }
        $this->assertStringNotContainsString($gender === 'female' ? 'الموظف/' : 'الموظفة', $html);
        $code = DB::table('hr_form_exports')->where('id', $export)->value('snapshot->code');
        foreach (['سارة مثال للاختبار', $code, 'Synthetic QA', 'Synthetic technician', 'يوم الخميس الموافق 22 / 10 / 2026م', '17:35', $duration,
            'Synthetic overtime reason'] as $value) {
            $this->assertStringContainsString("<bdi>{$value}</bdi>", $html);
        }
        $this->assertSame(1, substr_count($html, '<img'), 'the logo only');
        $this->assertStringNotContainsString('Decision reason', $html);
        // The font and logo data URLs are base64, so the English labels are looked for in the page without them.
        $text = (string) preg_replace('/data:[^\'")]+/', '', $html);
        foreach (['Overtime', 'Employee', 'Department', 'Job Title', 'Work Date', 'Checkout', 'Reason', 'Signatures', 'Manager', 'Synthetic Worker'] as $english) {
            $this->assertStringNotContainsString($english, $text);
        }
    }
}
