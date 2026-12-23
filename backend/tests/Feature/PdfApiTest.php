<?php

namespace Tests\Feature;

use App\Modules\Identity\Infrastructure\Eloquent\Permission;
use App\Modules\Identity\Infrastructure\Eloquent\Role;
use App\Modules\Identity\Infrastructure\Eloquent\User;
use App\Modules\Pdf\Application\RenderPdf;
use App\Modules\Pdf\Domain\Contracts\PdfRendererInterface;
use App\Modules\Pdf\Domain\PdfType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\AttendanceFixtures;
use Tests\RendersHrForms;
use Tests\TestCase;

/** The one HR-form API (`hr-form-exports`), every type through the same six routes. */
final class PdfApiTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;
    use RendersHrForms;

    private const SALARY = '8765.432100';

    private const API = '/api/v1/hr-form-exports';

    private ?string $site = null;

    private int $nationalIds = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cairo('2026-10-20 12:00');
        Queue::fake();
        Storage::fake('local');
    }

    public function test_the_api_is_six_routes_and_the_signature_routes_are_unchanged(): void
    {
        $routes = fn (string $path): array => collect(Route::getRoutes()->getRoutes())
            ->filter(fn (RouteDefinition $route) => str_contains($route->uri(), $path))
            ->map(fn (RouteDefinition $route) => implode(' ', [$route->methods()[0], $route->uri(),
                ...array_filter($route->middleware(), fn (string $m) => str_starts_with($m, 'permission:'))]))
            ->values()->all();

        $this->assertEqualsCanonicalizing([
            'GET api/v1/hr-form-exports permission:hr_forms.view',
            'POST api/v1/hr-form-exports permission:hr_forms.generate',
            'GET api/v1/hr-form-exports/{export} permission:hr_forms.view',
            'GET api/v1/hr-form-exports/{export}/download permission:hr_forms.view',
            'POST api/v1/hr-form-exports/{export}/sign permission:hr_forms.sign_hr,hr_forms.sign_ceo,hr_forms.sign_manager',
            'POST api/v1/hr-form-exports/{export}/retry permission:hr_forms.generate,hr_forms.sign_hr,hr_forms.sign_ceo,hr_forms.sign_manager',
        ], $routes('hr-form'));
        $this->assertEqualsCanonicalizing([
            'GET api/v1/me/hr-signature permission:hr_signatures.manage',
            'GET api/v1/me/hr-signature/file permission:hr_signatures.manage',
            'POST api/v1/me/hr-signature permission:hr_signatures.manage',
        ], $routes('hr-signature'));
        $this->signIn('hr');
        $this->getJson(self::API.'/not-a-uuid')->assertNotFound();
    }

    public function test_every_route_refuses_a_caller_without_its_permission(): void
    {
        $this->signIn('hr');
        [$employee, $fields] = $this->subject('experience_certificate');
        $id = $this->create('experience_certificate', $employee, $fields)->json('data.id');
        $routes = [['GET', self::API], ['POST', self::API], ['GET', self::API."/{$id}"], ['GET', self::API."/{$id}/download"],
            ['POST', self::API."/{$id}/sign"], ['POST', self::API."/{$id}/retry"]];

        $this->actingAs($this->holder('site.view.all'), 'api');
        foreach ($routes as [$method, $uri]) {
            $this->json($method, $uri)->assertForbidden()->assertJsonPath('error.code', 'permission_denied');
        }
        app('auth')->forgetGuards();
        foreach ($routes as [$method, $uri]) {
            $this->json($method, $uri)->assertUnauthorized();
        }
    }

    public static function types(): array
    {
        return array_combine($types = ['experience_certificate', 'leave_request', 'advance_request', 'overtime_request'], array_map(fn ($t) => [$t], $types));
    }

    #[DataProvider('types')]
    public function test_create_replays_supersedes_and_audits_the_fields_not_the_snapshot(string $type): void
    {
        $this->signIn('hr');
        [$subject, $fields] = $this->subject($type);
        $key = (string) Str::uuid7();
        $first = $this->create($type, $subject, $fields, $key)->assertAccepted()
            ->assertJsonPath('data.type', $type)->assertJsonPath('data.serial_number', 1)->assertJsonPath('data.stage', 'unsigned')
            ->assertJsonPath('data.status', 'pending')->assertJsonPath('data.regenerated_from_id', null)->assertJsonPath('data.actions', [])
            ->assertJsonPath('data.file_name', str_replace('_', '-', $type).'-1-unsigned.pdf')
            ->assertJsonMissingPath('data.snapshot')->assertJsonMissingPath('data.form_type')->json('data.id');
        $this->create($type, $subject, $fields, $key)->assertAccepted()->assertJsonPath('data.id', $first)->assertJsonPath('data.status', 'pending');
        $this->assertCount(1, Queue::pushed(RenderPdf::class, fn (RenderPdf $job) => $job->exportId === $first), 'a replay is not queued again');
        $this->create($type, $subject, [...$fields, 'job_title' => 'Another title'], $key)
            ->assertConflict()->assertJsonPath('error.code', 'concurrency_conflict');
        $second = $this->create($type, $subject, $fields)->assertAccepted()
            ->assertJsonPath('data.serial_number', 2)->assertJsonPath('data.regenerated_from_id', $first)->json('data.id');

        Queue::assertPushedOn('pdf', RenderPdf::class, fn (RenderPdf $job) => $job->exportId === $second);
        $audit = fn (string $id): string => (string) DB::table('audit_log')->where(['event' => 'CREATED', 'entity_type' => 'hr_form_exports', 'entity_id' => $id])->sole()->new_values;
        $normalised = [...$fields, ...match ($type) {
            'leave_request' => ['manager_opinion' => '', 'substitute' => ''],
            'advance_request' => ['finance_remarks' => ''],
            default => [],
        }];
        $this->assertEquals(['form_type' => $type, 'serial_number' => 1, 'stage' => 'unsigned', 'regenerated_from_id' => null, 'fields' => $normalised],
            json_decode($audit($first), true));
        $this->assertEquals(['form_type' => $type, 'serial_number' => 2, 'stage' => 'unsigned', 'regenerated_from_id' => $first, 'fields' => $normalised],
            json_decode($audit($second), true));
        $this->assertStringNotContainsString('salary', $audit($second));
        $this->assertStringNotContainsString('8765', $audit($second));
    }

    /** The PDF viewer's toolbar shows the document title: the form's name and serial, not the renderer's temp file name. */
    #[DataProvider('types')]
    public function test_the_rendered_html_is_titled_with_the_form_name_and_serial(string $type): void
    {
        $this->signIn('hr');
        [$subject, $fields] = $this->subject($type);
        $this->create($type, $subject, $fields)->assertAccepted();
        $id = $this->create($type, $subject, $fields)->assertAccepted()->assertJsonPath('data.serial_number', 2)->json('data.id');
        $html = $this->html($id);

        $name = ['experience_certificate' => 'شهادة خبرة', 'leave_request' => 'نموذج طلب إجازة', 'advance_request' => 'طلب سلفة', 'overtime_request' => 'طلب عمل إضافي'][$type];
        $this->assertStringContainsString("<title>{$name} - الرقم المسلسل 2</title>", $html);
    }

    public function test_new_rows_store_their_types_layout_version(): void
    {
        $this->signIn('hr');
        // Spec section 3, "Layout version".
        foreach (['experience_certificate' => 2, 'leave_request' => 2, 'advance_request' => 2, 'overtime_request' => 2] as $type => $version) {
            [$subject, $fields] = $this->subject($type);
            $id = $this->create($type, $subject, $fields)->assertAccepted()->json('data.id');
            $this->assertSame($version, $this->layout($id), $type);
        }
    }

    public function test_a_signed_row_copies_its_unsigned_rows_layout_version(): void
    {
        $hr = $this->signIn('hr');
        $this->signature($hr->id);
        $unsigned = $this->approvedLeavePdf();
        $signed = $this->sign($unsigned, 'hr')->assertAccepted()->json('data.id');

        $this->assertSame([PdfType::LeaveRequest->templateVersion(), $this->layout($unsigned)], [$this->layout($unsigned), $this->layout($signed)]);
    }

    public function test_the_worker_refuses_a_row_outside_its_types_layout_version(): void
    {
        $this->signIn('hr');
        [$request, $fields] = $this->subject('leave_request');
        $id = $this->create('leave_request', $request, $fields)->assertAccepted()->json('data.id');
        $this->oldLayout($id);
        $renderer = $this->createMock(PdfRendererInterface::class);
        $renderer->expects($this->never())->method('pdf');

        try {
            (new RenderPdf($id))->handle($renderer);
            $this->fail('the worker rendered a row outside its layout version');
        } catch (RuntimeException $e) {
            $this->assertSame('hr_form_render_failed', $e->getMessage());
        }
        Storage::disk('local')->assertMissing("hr-forms/{$id}.pdf");
        $this->assertDatabaseHas('hr_form_exports', ['id' => $id, 'status' => 'pending']);
    }

    public function test_sign_on_an_old_layout_row_answers_422_404_and_403_before_409(): void
    {
        $hr = $this->signIn('hr');
        $this->signature($hr->id);
        $old = $this->approvedLeavePdf();
        $this->oldLayout($old);
        [$request, $advanceFields] = $this->subject('advance_request');
        $advance = $this->create('advance_request', $request, $advanceFields)->json('data.id');
        $this->settle($advance);
        $this->oldLayout($advance);

        $this->sign($old, 'finance')->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');
        $this->actingAs($this->holder('hr_forms.sign_hr.all'), 'api');
        $this->sign($advance, 'hr')->assertNotFound();
        $this->actingAs($this->holder('hr_forms.sign_ceo.all'), 'api');
        $this->sign($old, 'hr')->assertForbidden()->assertJsonPath('error.code', 'permission_denied');
        $this->actingAs($hr, 'api');
        $this->sign($old, 'hr')->assertConflict()->assertJsonPath('error.code', 'concurrency_conflict');
        $this->assertDatabaseMissing('hr_form_exports', ['stage' => 'signed']);
    }

    public function test_retry_on_an_old_layout_row_answers_409_and_lists_no_action(): void
    {
        $hr = $this->signIn('hr');
        [$employee, $fields] = $this->subject('experience_certificate');
        $old = $this->create('experience_certificate', $employee, $fields)->json('data.id');
        $this->settle($old, 'failed');
        $this->oldLayout($old);

        $this->actingAs($this->holder('hr_forms.generate.own'), 'api');
        $this->postJson(self::API."/{$old}/retry")->assertNotFound();
        $this->actingAs($hr, 'api');
        $this->getJson(self::API."/{$old}")->assertOk()->assertJsonPath('data.actions', []);
        $this->postJson(self::API."/{$old}/retry")->assertConflict()->assertJsonPath('error.code', 'concurrency_conflict');
        $this->assertDatabaseHas('hr_form_exports', ['id' => $old, 'status' => 'failed']);
    }

    public function test_the_awaiting_approval_filter_skips_an_old_layout_row(): void
    {
        $this->signIn('hr');
        $old = $this->approvedLeavePdf();
        $this->oldLayout($old);
        $current = $this->approvedLeavePdf();

        $this->assertSame([$current], $this->awaitingMatchesActions());
    }

    public function test_an_old_layout_ready_row_still_downloads(): void
    {
        $this->signIn('hr');
        $old = $this->approvedLeavePdf();
        $this->oldLayout($old);

        $this->getJson(self::API."/{$old}")->assertOk()->assertJsonPath('data.actions', ['download']);
        $this->get(self::API."/{$old}/download")->assertOk();
    }

    public function test_a_version_1_leave_row_is_view_only(): void
    {
        $hr = $this->signIn('hr');
        $this->signature($hr->id);
        $old = $this->approvedLeavePdf();
        DB::table('hr_form_exports')->where('id', $old)->update(['template_version' => 1]);

        $this->assertSame(2, PdfType::LeaveRequest->templateVersion());
        $this->getJson(self::API."/{$old}")->assertOk()->assertJsonPath('data.actions', ['download']);
        $this->get(self::API."/{$old}/download")->assertOk();
        $this->sign($old, 'hr')->assertConflict()->assertJsonPath('error.code', 'concurrency_conflict');
        $this->settle($old, 'failed');
        $this->getJson(self::API."/{$old}")->assertOk()->assertJsonPath('data.actions', []);
        $this->postJson(self::API."/{$old}/retry")->assertConflict()->assertJsonPath('error.code', 'concurrency_conflict');
        $this->assertDatabaseMissing('hr_form_exports', ['stage' => 'signed']);
    }

    public function test_a_version_1_certificate_row_is_view_only(): void
    {
        $this->signIn('hr');
        [$employee, $fields] = $this->subject('experience_certificate');
        $old = $this->create('experience_certificate', $employee, $fields)->assertAccepted()->json('data.id');
        $this->settle($old);
        DB::table('hr_form_exports')->where('id', $old)->update(['template_version' => 1]);

        $this->assertSame(2, PdfType::ExperienceCertificate->templateVersion());
        $ceo = $this->signIn('ceo');
        $this->signature($ceo->id);
        $this->getJson(self::API."/{$old}")->assertOk()->assertJsonPath('data.actions', ['download']);
        $this->get(self::API."/{$old}/download")->assertOk();
        $this->sign($old, 'ceo')->assertConflict()->assertJsonPath('error.code', 'concurrency_conflict');
        $this->signIn('hr');
        $this->settle($old, 'failed');
        $this->getJson(self::API."/{$old}")->assertOk()->assertJsonPath('data.actions', []);
        $this->postJson(self::API."/{$old}/retry")->assertConflict()->assertJsonPath('error.code', 'concurrency_conflict');
        $this->assertDatabaseMissing('hr_form_exports', ['stage' => 'signed']);
    }

    public function test_a_version_1_advance_row_is_view_only_and_its_hr_copy_stays_hidden(): void
    {
        $hr = $this->signIn('hr');
        $this->site = $this->workSite();
        $manager = $this->managerOf($this->site);
        $employee = $this->employee('permanent_worker', '2026-01-01', ['salary' => self::SALARY]);
        $this->homeSite($employee, $this->site, '2026-01-01');
        [, $fields] = $this->subject('advance_request');
        $request = $this->attendanceRequest('advance', $employee);
        $hrCopy = $this->create('advance_request', $request, $fields)->assertAccepted()->json('data.id');
        $this->actingAs($manager, 'api');
        $managerCopy = $this->create('advance_request', $request, $fields)->assertAccepted()->assertJsonPath('data.shows_pay', false)->json('data.id');
        foreach ([$hrCopy, $managerCopy] as $id) {
            $this->settle($id);
        }
        DB::table('hr_form_exports')->whereIn('id', [$hrCopy, $managerCopy])->update(['template_version' => 1]);

        $this->assertSame(2, PdfType::AdvanceRequest->templateVersion());
        $this->actingAs($hr, 'api');
        $this->getJson(self::API."/{$hrCopy}")->assertOk()->assertJsonPath('data.actions', ['download']);
        $this->get(self::API."/{$hrCopy}/download")->assertOk();
        $this->actingAs($manager, 'api');
        $this->getJson(self::API."/{$managerCopy}")->assertOk()->assertJsonPath('data.actions', ['download']);
        $this->get(self::API."/{$managerCopy}/download")->assertOk();
        $this->settle($managerCopy, 'failed');
        $this->getJson(self::API."/{$managerCopy}")->assertOk()->assertJsonPath('data.actions', []);
        $this->postJson(self::API."/{$managerCopy}/retry")->assertConflict()->assertJsonPath('error.code', 'concurrency_conflict');
        $this->getJson(self::API."/{$hrCopy}")->assertNotFound();
        $this->get(self::API."/{$hrCopy}/download")->assertNotFound();
        $this->settle($hrCopy, 'failed');
        $this->postJson(self::API."/{$hrCopy}/retry")->assertNotFound();
        $this->assertDatabaseHas('hr_form_exports', ['id' => $hrCopy, 'status' => 'failed', 'template_version' => 1]);
    }

    public function test_a_version_1_overtime_row_is_view_only(): void
    {
        $this->signIn('hr');
        [$request, $fields] = $this->subject('overtime_request');
        $old = $this->create('overtime_request', $request, $fields)->assertAccepted()->json('data.id');
        $this->settle($old);
        DB::table('hr_form_exports')->where('id', $old)->update(['template_version' => 1]);

        $this->assertSame(2, PdfType::OvertimeRequest->templateVersion());
        $this->getJson(self::API."/{$old}")->assertOk()->assertJsonPath('data.actions', ['download']);
        $this->get(self::API."/{$old}/download")->assertOk();
        $this->settle($old, 'failed');
        $this->getJson(self::API."/{$old}")->assertOk()->assertJsonPath('data.actions', []);
        $this->postJson(self::API."/{$old}/retry")->assertConflict()->assertJsonPath('error.code', 'concurrency_conflict');
        $this->assertDatabaseHas('hr_form_exports', ['id' => $old, 'status' => 'failed', 'template_version' => 1]);
    }

    public function test_a_replay_answers_before_the_subject_is_read_again(): void
    {
        $this->signIn('hr');
        [$employee, $fields] = $this->subject('experience_certificate');
        $key = (string) Str::uuid7();
        $id = $this->create('experience_certificate', $employee, $fields, $key)->assertAccepted()->json('data.id');
        DB::table('employees')->where('id', $employee)->update(['national_id' => null]);

        $this->create('experience_certificate', $employee, $fields, $key)->assertAccepted()->assertJsonPath('data.id', $id);
        $this->create('experience_certificate', $employee, $fields)->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');
        $this->create('advance_request', $employee, [...$fields, 'reason' => 'Synthetic reason', 'repayment_method' => 'cash', 'previous_advance' => false], $key)
            ->assertConflict();
    }

    public function test_a_replay_compares_the_normalised_fields_strictly(): void
    {
        $this->signIn('hr');
        [$leave, $leaveFields] = $this->subject('leave_request');
        [$advance, $advanceFields] = $this->subject('advance_request');
        [$employee] = $this->subject('experience_certificate');
        [$leaveKey, $advanceKey, $certificateKey] = [(string) Str::uuid7(), (string) Str::uuid7(), (string) Str::uuid7()];

        $id = $this->create('leave_request', $leave, [...$leaveFields, 'substitute' => 'Synthetic substitute'], $leaveKey)->assertAccepted()->json('data.id');
        $this->create('leave_request', $leave, [...$leaveFields, 'substitute' => 'Synthetic substitute'], $leaveKey)->assertAccepted()->assertJsonPath('data.id', $id);
        $this->create('leave_request', $leave, $leaveFields, $leaveKey)->assertConflict()->assertJsonPath('error.code', 'concurrency_conflict');
        $this->create('advance_request', $advance, [...$advanceFields, 'finance_remarks' => 'Synthetic remarks'], $advanceKey)->assertAccepted();
        $this->create('advance_request', $advance, $advanceFields, $advanceKey)->assertConflict();
        $this->create('experience_certificate', $employee, ['job_title' => '100'], $certificateKey)->assertAccepted();
        $this->create('experience_certificate', $employee, ['job_title' => '1e2'], $certificateKey)->assertConflict();
    }

    public function test_a_replay_rechecks_the_read_gates_and_refuses_a_deleted_row(): void
    {
        $this->signIn('hr');
        [$request, $fields] = $this->subject('advance_request');
        [$employee, $certificateFields] = $this->subject('experience_certificate');
        $clerk = $this->holder('hr_forms.generate.all', 'hr_forms.view.all', 'employee.view.all');
        $withoutPay = $this->holder('hr_forms.generate.all', 'hr_forms.view.all');
        [$advanceKey, $certificateKey] = [(string) Str::uuid7(), (string) Str::uuid7()];
        $this->actingAs($clerk, 'api');
        $this->create('advance_request', $request, $fields, $advanceKey)->assertAccepted();
        $deleted = $this->create('experience_certificate', $employee, $certificateFields, $certificateKey)->assertAccepted()->json('data.id');
        DB::table('hr_form_exports')->where('id', $deleted)->update(['deleted_at' => now()]);

        $clerk->forceFill(['role_id' => $withoutPay->role_id])->save();
        $this->create('advance_request', $request, $fields, $advanceKey)->assertNotFound()->assertJsonPath('error.code', 'not_found');
        $this->create('experience_certificate', $employee, $certificateFields, $certificateKey)->assertConflict()->assertJsonPath('error.code', 'concurrency_conflict');
    }

    public function test_a_certificate_is_issued_for_an_archived_employee(): void
    {
        $this->signIn('hr');
        $employee = $this->employee('office', '2022-01-01', ['national_id' => '12345678901234', 'department' => 'QA', 'termination_date' => '2026-09-30']);

        $this->create('experience_certificate', $employee, ['job_title' => 'Synthetic QA'])->assertAccepted()->assertJsonPath('data.employee_id', $employee);
    }

    public function test_create_validates_the_type_subject_and_fields(): void
    {
        $this->signIn('hr');
        [$request, $fields] = $this->subject('advance_request');

        $this->create('end_of_service', $request, $fields)->assertUnprocessable()->assertJsonPath('error.details.0.field', 'type');
        $this->create('advance_request', $request, [...$fields, 'paper_decision_date' => '2026-10-20'], headers: ['Accept-Language' => 'en'])
            ->assertUnprocessable()->assertJsonPath('error.details.0.field', 'fields.paper_decision_date')
            ->assertJsonPath('error.details.0.message', __('errors.advance_paper_date_pending', [], 'en'));
        $this->create('advance_request', $request, [...$fields, 'job_title' => null])->assertUnprocessable()->assertJsonPath('error.details.0.field', 'fields.job_title');
        $this->create('overtime_request', $request, $fields)->assertNotFound();
        $this->create('leave_request', (string) Str::uuid7(), $fields)->assertNotFound();
        $id = $this->create('advance_request', $request, [...$fields, 'finance_remarks' => null, 'extra' => 'dropped'])->assertAccepted()->json('data.id');
        $snapshot = json_decode((string) DB::table('hr_form_exports')->where('id', $id)->value('snapshot'), true);
        $this->assertSame(['', false, true], [$snapshot['finance_remarks'], $snapshot['previous_advance'], $snapshot['shows_pay']]);
        $this->assertArrayNotHasKey('extra', $snapshot);
    }

    public function test_an_unknown_type_is_reported_as_the_type_field(): void
    {
        $this->signIn('hr');
        [$request, $fields] = $this->subject('advance_request');
        $message = __('validation.enum', ['attribute' => __('validation.attributes.kind', [], 'ar')], 'ar');

        $this->create('end_of_service', $request, $fields, headers: ['Accept-Language' => 'ar'])->assertUnprocessable()
            ->assertJsonPath('error.details.0.field', 'type')->assertJsonPath('error.details.0.message', $message);
        $this->getJson(self::API.'?type=end_of_service', ['Accept-Language' => 'ar'])->assertUnprocessable()
            ->assertJsonPath('error.details.0.field', 'type')->assertJsonPath('error.details.0.message', $message);
    }

    public function test_advance_rows_are_hidden_from_a_caller_without_pay(): void
    {
        $this->signIn('hr');
        [$request, $fields] = $this->subject('advance_request');
        $advance = $this->create('advance_request', $request, $fields)->json('data.id');
        $this->settle($advance);
        [$employee, $certificateFields] = $this->subject('experience_certificate');
        $certificate = $this->create('experience_certificate', $employee, $certificateFields)->json('data.id');
        $this->settle($certificate);

        $this->actingAs($this->holder('hr_forms.view.all', 'hr_forms.generate.all'), 'api');
        $this->getJson(self::API)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $certificate);
        $this->getJson(self::API."?type=advance_request&subject_id={$request}")->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::API."/{$advance}")->assertNotFound()->assertJsonPath('error.code', 'not_found');
        $this->get(self::API."/{$advance}/download")->assertNotFound();
        $this->postJson(self::API."/{$advance}/retry")->assertNotFound();
        $this->create('advance_request', $request, $fields)->assertAccepted()->assertJsonPath('data.shows_pay', false)->assertJsonPath('data.regenerated_from_id', null);
        $this->get(self::API."/{$certificate}/download")->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertDownload('experience-certificate-1-unsigned.pdf');
    }

    public function test_own_scope_reaches_only_the_advance_of_employees_in_reach(): void
    {
        $this->signIn('hr');
        $this->site = $this->workSite();
        $inReach = $this->employee('permanent_worker', '2026-01-01', ['salary' => self::SALARY]);
        $this->homeSite($inReach, $this->site, '2026-01-01');
        $outOfReach = $this->employee('permanent_worker', '2026-01-01', ['salary' => self::SALARY]);
        [, $fields] = $this->subject('advance_request');
        [, $overtimeFields] = $this->subject('overtime_request');
        $mine = $this->attendanceRequest('advance', $inReach);
        $theirs = $this->attendanceRequest('advance', $outOfReach);
        $overtimeRequest = $this->attendanceRequest('overtime', $inReach);
        $hidden = $this->create('advance_request', $theirs, $fields)->json('data.id');
        $overtime = $this->create('overtime_request', $overtimeRequest, $overtimeFields)->json('data.id');
        [$employee, $certificateFields] = $this->subject('experience_certificate');
        $certificate = $this->create('experience_certificate', $employee, $certificateFields)->json('data.id');

        $manager = $this->holder('hr_forms.generate.own', 'hr_forms.view.own', 'employee.view.all');
        DB::table('manager_sites')->insert(['manager_id' => $manager->id, 'site_id' => $this->site]);
        $this->actingAs($manager, 'api');
        $this->create('experience_certificate', $employee, $certificateFields)->assertForbidden()->assertJsonPath('error.code', 'permission_denied');
        $this->create('overtime_request', $overtimeRequest, $overtimeFields)->assertForbidden();
        $this->create('advance_request', $theirs, $fields)->assertNotFound();
        $key = (string) Str::uuid7();
        $own = $this->create('advance_request', $mine, $fields, $key)->assertAccepted()->json('data.id');

        $this->getJson(self::API."?type=advance_request&subject_id={$mine}")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $own);
        $this->getJson(self::API."?type=advance_request&subject_id={$theirs}")->assertOk()->assertJsonCount(0, 'data');
        foreach ([$hidden, $overtime, $certificate] as $id) {
            $this->getJson(self::API."/{$id}")->assertNotFound();
        }
        $this->getJson(self::API."/{$own}")->assertOk();
        DB::table('manager_sites')->where('manager_id', $manager->id)->delete();
        $this->create('advance_request', $mine, $fields, $key)->assertNotFound();
    }

    public function test_sign_follows_the_lines_permission_and_the_papers_rule(): void
    {
        $hr = $this->signIn('hr');
        [$employee, $fields] = $this->subject('experience_certificate');
        $certificate = $this->create('experience_certificate', $employee, $fields)->json('data.id');
        $this->settle($certificate);
        $leave = $this->approvedLeavePdf();
        $pending = $this->leavePdf($this->leave());

        // the certificate has the CEO's line only; HR holds the HR line only
        $this->sign($certificate, 'hr')->assertUnprocessable()->assertJsonPath('error.details.0.field', 'line');
        $this->sign($certificate, 'ceo')->assertForbidden()->assertJsonPath('error.code', 'permission_denied');
        $this->sign($leave, 'hr')->assertUnprocessable()->assertJsonPath('error.details.0.field', 'signature');
        $this->signature($hr->id);
        // a leave is signed only once it is approved
        $this->sign($pending, 'hr')->assertConflict();
        $signed = $this->sign($leave, 'hr')->assertAccepted()->assertJsonPath('data.stage', 'signed')
            ->assertJsonPath('data.unsigned_export_id', $leave)->assertJsonPath('data.signed_lines', ['hr'])->json('data.id');
        $this->sign($leave, 'hr')->assertAccepted()->assertJsonPath('data.id', $signed);
        $this->sign($signed, 'hr')->assertAccepted()->assertJsonPath('data.id', $signed);
        $this->actingAs($this->makeUser('hr'), 'api');
        $this->sign($leave, 'hr')->assertConflict();

        $ceo = $this->signIn('ceo');
        $this->signature($ceo->id);
        $this->sign($leave, 'hr')->assertForbidden();
        $this->settle($signed);
        $first = DB::table('hr_form_exports')->where('id', $signed)->value('storage_path');
        // the second signature redraws the same signed copy and keeps the first file
        $this->sign($leave, 'ceo')->assertAccepted()->assertJsonPath('data.id', $signed)->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.signed_lines', ['hr', 'ceo']);
        $this->assertNotSame($first, DB::table('hr_form_exports')->where('id', $signed)->value('storage_path'));
        Storage::disk('local')->assertExists($first);
        $this->assertSame(1, DB::table('hr_form_exports')->where('unsigned_export_id', $leave)->count());
        $stamps = json_decode((string) DB::table('hr_form_exports')->where('id', $signed)->value('snapshot'), true)['stamps'];
        $this->assertSame([$hr->id, $ceo->id], [$stamps['hr']['signer_id'], $stamps['ceo']['signer_id']]);

        $certified = $this->sign($certificate, 'ceo')->assertAccepted()->assertJsonPath('data.serial_number', 1)
            ->assertJsonPath('data.approved_by', $ceo->id)->assertJsonPath('data.file_name', 'experience-certificate-1-signed.pdf')->json('data.id');
        $this->assertSame([1, 2], [DB::table('audit_log')->where(['event' => 'SIGNED', 'entity_id' => $certified])->count(),
            DB::table('audit_log')->where(['event' => 'SIGNED', 'entity_id' => $signed])->count()]);
        Queue::assertPushedOn('pdf', RenderPdf::class, fn (RenderPdf $job) => $job->exportId === $certified);
    }

    public function test_a_row_signed_by_the_old_approval_keeps_its_line(): void
    {
        $hr = $this->signIn('hr');
        $this->signature($hr->id);
        $leave = $this->approvedLeavePdf();
        $signed = $this->sign($leave, 'hr')->assertAccepted()->json('data.id');
        $this->settle($signed);
        // what the old «اعتماد» left: one image and the stamp line, no stamps
        $snapshot = json_decode((string) DB::table('hr_form_exports')->where('id', $signed)->value('snapshot'), true);
        unset($snapshot['stamps']);
        DB::table('hr_form_exports')->where('id', $signed)->update(['snapshot' => json_encode([...$snapshot, 'stamp_line' => 'hr'])]);

        $this->getJson(self::API."/{$signed}")->assertOk()->assertJsonPath('data.signed_lines', ['hr']);
        $ceo = $this->signIn('ceo');
        $this->signature($ceo->id);
        $this->assertSame([$signed], $this->awaitingMatchesActions());
        $this->sign($signed, 'ceo')->assertAccepted()->assertJsonPath('data.signed_lines', ['hr', 'ceo']);
    }

    public function test_view_as_cannot_sign(): void
    {
        $this->signIn('hr');
        [$employee, $fields] = $this->subject('experience_certificate');
        $certificate = $this->create('experience_certificate', $employee, $fields)->json('data.id');
        $this->settle($certificate);
        $ceo = $this->makeUser('ceo');
        $this->signature($ceo->id);
        $developer = $this->makeUser('developer');
        app('auth')->forgetGuards();
        $token = $this->postJson('/api/v1/auth/login', ['email' => $developer->email, 'password' => 'secret123'])->assertCreated()->json('data.token');
        $view = $this->withToken($token)->postJson('/api/v1/auth/view-as', ['user_id' => $ceo->id, 'reason' => 'Synthetic QA'])->assertCreated()->json('data.token');
        app('auth')->forgetGuards();
        $this->withToken($view)->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.id', $ceo->id)->assertJsonPath('data.view_as.by.id', $developer->id);
        app('auth')->forgetGuards();

        $this->withToken($view)->postJson(self::API."/{$certificate}/sign", ['line' => 'ceo'])->assertForbidden()->assertJsonPath('error.code', 'permission_denied');
        $this->assertDatabaseMissing('hr_form_exports', ['stage' => 'signed']);
    }

    public function test_retry_takes_failed_rows_only_and_a_signed_row_from_any_signer_of_its_lines(): void
    {
        $hr = $this->signIn('hr');
        [$employee, $fields] = $this->subject('experience_certificate');
        $certificate = $this->create('experience_certificate', $employee, $fields)->json('data.id');
        $this->settle($certificate, 'failed');
        $this->postJson(self::API."/{$certificate}/retry")->assertAccepted()->assertJsonPath('data.id', $certificate)
            ->assertJsonPath('data.status', 'pending')->assertJsonPath('data.failure_code', null);
        Queue::assertPushedOn('pdf', RenderPdf::class, fn (RenderPdf $job) => $job->exportId === $certificate);
        $this->postJson(self::API."/{$certificate}/retry")->assertConflict();
        $this->settle($certificate);
        $this->postJson(self::API."/{$certificate}/retry")->assertConflict();

        $leave = $this->approvedLeavePdf();
        $this->signature($hr->id);
        $signed = $this->sign($leave, 'hr')->assertAccepted()->json('data.id');
        $this->settle($signed, 'failed');
        $this->settle($leave, 'failed');
        $this->actingAs($this->holder('hr_forms.view.all', 'hr_forms.generate.all'), 'api');
        $this->postJson(self::API."/{$signed}/retry")->assertForbidden()->assertJsonPath('error.code', 'permission_denied');
        $ceo = $this->signIn('ceo');
        $this->postJson(self::API."/{$leave}/retry")->assertForbidden()->assertJsonPath('error.code', 'permission_denied');
        $this->postJson(self::API."/{$signed}/retry")->assertAccepted()->assertJsonPath('data.status', 'pending');
        $this->assertEquals([[$hr->id, ['status' => 'failed'], ['status' => 'pending']]], $this->retried($certificate));
        $this->assertEquals([[$ceo->id, ['status' => 'failed'], ['status' => 'pending']]], $this->retried($signed));
    }

    public function test_a_create_whose_dispatch_fails_leaves_a_failed_row_with_retry(): void
    {
        $this->signIn('hr');
        Exceptions::fake();
        Bus::shouldReceive('dispatch')->once()->with(Mockery::type(RenderPdf::class))->andThrow(new RuntimeException('Connection refused'));
        [$employee, $fields] = $this->subject('experience_certificate');
        $key = (string) Str::uuid7();

        $id = $this->create('experience_certificate', $employee, $fields, $key)->assertAccepted()->assertJsonPath('data.status', 'failed')->json('data.id');
        $this->getJson(self::API."/{$id}")->assertOk()->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.failure_code', 'render_failed')->assertJsonPath('data.actions', ['retry']);
        // A replay (the browser resends its key after an unanswered request) answers the failed row with Retry, unqueued.
        $this->create('experience_certificate', $employee, $fields, $key)->assertAccepted()->assertJsonPath('data.id', $id)
            ->assertJsonPath('data.status', 'failed')->assertJsonPath('data.actions', ['retry']);
        $this->assertSame(0, DB::table('hr_form_exports')->where('status', 'pending')->count());
        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'Connection refused');
    }

    public function test_a_retry_while_viewing_as_records_the_developer(): void
    {
        $hr = $this->signIn('hr');
        [$employee, $fields] = $this->subject('experience_certificate');
        $certificate = $this->create('experience_certificate', $employee, $fields)->json('data.id');
        $this->settle($certificate, 'failed');
        $developer = $this->makeUser('developer');
        app('auth')->forgetGuards();
        $token = $this->postJson('/api/v1/auth/login', ['email' => $developer->email, 'password' => 'secret123'])->assertCreated()->json('data.token');
        $view = $this->withToken($token)->postJson('/api/v1/auth/view-as', ['user_id' => $hr->id, 'reason' => 'Synthetic QA'])->assertCreated()->json('data.token');
        app('auth')->forgetGuards();

        $this->withToken($view)->postJson(self::API."/{$certificate}/retry")->assertAccepted()->assertJsonPath('data.status', 'pending');
        $this->assertSame($developer->id, DB::table('hr_form_exports')->where('id', $certificate)->value('updated_by'));
        $this->assertEquals([[$developer->id, ['status' => 'failed'], ['status' => 'pending']]], $this->retried($certificate));
        $this->assertSame($hr->id, DB::table('audit_log')->where(['event' => 'RETRIED', 'entity_id' => $certificate])->value('on_behalf_of'));
    }

    public function test_reading_rows_takes_no_row_lock(): void
    {
        $this->signIn('hr');
        $leave = $this->approvedLeavePdf();
        DB::enableQueryLog();

        $this->getJson(self::API)->assertOk()->assertJsonPath('data.0.actions', ['download', 'sign_hr']);
        $this->getJson(self::API."/{$leave}")->assertOk()->assertJsonPath('data.actions', ['download', 'sign_hr']);
        $this->assertSame([], array_values(array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql) => str_contains($sql, 'for update'))));
    }

    public function test_actions_are_computed_for_the_caller(): void
    {
        $hr = $this->signIn('hr');
        [$employee, $fields] = $this->subject('experience_certificate');
        $ready = $this->create('experience_certificate', $employee, $fields)->json('data.id');
        $this->settle($ready);
        [$other, $fields] = $this->subject('experience_certificate');
        $failed = $this->create('experience_certificate', $other, $fields)->json('data.id');
        $this->settle($failed, 'failed');
        $leave = $this->approvedLeavePdf();
        $actions = fn (): array => collect($this->getJson(self::API)->assertOk()->json('data'))->pluck('actions', 'id')->all();

        $this->assertEquals([$ready => ['download'], $failed => ['retry'], $leave => ['download', 'sign_hr']], $actions());
        $this->getJson(self::API."/{$leave}")->assertOk()->assertJsonPath('data.actions', ['download', 'sign_hr']);
        $this->signIn('ceo');
        $this->assertEquals([$ready => ['download', 'sign_ceo'], $failed => [], $leave => ['download', 'sign_ceo']], $actions());
        $this->actingAs($this->holder('hr_forms.view.all', 'employee.view.all'), 'api');
        $this->assertEquals([$ready => ['download'], $failed => [], $leave => ['download']], $actions());
        $this->actingAs($hr, 'api');
        $this->signature($hr->id);
        $signed = $this->sign($leave, 'hr')->assertAccepted()->json('data.id');
        $this->getJson(self::API."/{$leave}")->assertOk()->assertJsonPath('data.actions', ['download']);
        $this->getJson(self::API."/{$signed}")->assertOk()->assertJsonPath('data.actions', []);
        $this->signIn('ceo');
        $this->getJson(self::API."/{$signed}")->assertOk()->assertJsonPath('data.actions', ['sign_ceo']);
    }

    public function test_list_filters_order_and_pages(): void
    {
        $this->signIn('hr');
        [$employee, $fields] = $this->subject('experience_certificate');
        $older = $this->create('experience_certificate', $employee, $fields)->json('data.id');
        $newer = $this->create('experience_certificate', $employee, $fields)->json('data.id');
        $searched = $this->employee('office', '2022-01-01', ['name_en' => 'Searchable Synthetic', 'national_id' => '12345678901235', 'department' => 'QA']);
        $found = $this->create('experience_certificate', $searched, $fields)->json('data.id');
        $leave = $this->approvedLeavePdf();
        $this->settle($older);
        $this->settle($newer);
        $this->settle($found);
        $ids = fn (string $query): array => array_column($this->getJson(self::API.$query)->assertOk()->json('data'), 'id');

        $this->assertSame([$newer, $older], $ids("?type=experience_certificate&subject_id={$employee}"));
        $this->assertSame([$newer, $older], $ids("?employee_id={$employee}"));
        $this->assertSame([$found], $ids('?q=searchable'));
        $this->assertContains($newer, $ids('?q=2'));
        $this->assertSame([$leave], $ids('?awaiting_approval=1'));
        $this->assertSame([$found, $newer, $older], $ids('?type=experience_certificate&stage=unsigned&status=ready'));
        $this->assertSame([], $ids('?stage=signed'));
        $this->getJson(self::API.'?per_page=1&page=2')->assertOk()->assertJsonPath('data.0.id', $newer)
            ->assertJsonPath('meta.pagination', ['page' => 2, 'per_page' => 1, 'total' => 4, 'total_pages' => 4, 'has_next_page' => true, 'has_previous_page' => true]);
        foreach (["?subject_id={$employee}", '?type=end_of_service', '?per_page=101', '?page=0', '?stage=draft', '?employee_id=1', '?q='.str_repeat('x', 101)] as $query) {
            $this->getJson(self::API.$query)->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');
        }
        $this->signIn('ceo');
        $this->assertSame([$found, $newer, $leave], $ids('?awaiting_approval=1'));
    }

    public function test_each_row_names_its_employee_with_one_query_for_the_page(): void
    {
        $this->signIn('hr');
        $made = [];
        for ($i = 0; $i < 3; $i++) {
            [$employee, $fields] = $this->subject('experience_certificate');
            $made[$employee] = $this->create('experience_certificate', $employee, $fields)->assertAccepted()
                ->assertJsonPath('data.employee.id', $employee)->json('data.id');
        }
        $named = DB::table('employees')->whereIn('id', array_keys($made))->get(['id', 'code', 'name_ar', 'name_en'])
            ->map(fn (object $e) => ['id' => $e->id, 'code' => (int) $e->code, 'name_ar' => $e->name_ar, 'name_en' => $e->name_en])->keyBy('id')->all();
        DB::enableQueryLog();

        $rows = $this->getJson(self::API.'?type=experience_certificate')->assertOk()->assertJsonCount(3, 'data')->json('data');
        $this->assertSame(1, count(array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql) => str_contains($sql, 'from "employees"'))));
        foreach ($rows as $row) {
            $this->assertSame($named[$row['employee_id']], $row['employee']);
        }
        $this->getJson(self::API.'/'.reset($made))->assertOk()->assertJsonPath('data.employee', $named[array_key_first($made)]);
    }

    public function test_awaiting_approval_lists_exactly_the_rows_whose_actions_include_a_sign_action(): void
    {
        $hr = $this->signIn('hr');
        [$employee, $fields] = $this->subject('experience_certificate');
        $certificate = $this->create('experience_certificate', $employee, $fields)->json('data.id');
        $this->settle($certificate);
        [$other, $fields] = $this->subject('experience_certificate');
        $this->settle($this->create('experience_certificate', $other, $fields)->json('data.id'), 'failed');
        [$request, $advanceFields] = $this->subject('advance_request');
        $advance = $this->create('advance_request', $request, $advanceFields)->json('data.id');
        $this->settle($advance);
        $decidedByHr = $this->approvedLeavePdf();
        $this->leavePdf($this->leave());
        $cancelled = $this->leave();
        $this->decide($cancelled, 'cancel');
        $this->leavePdf($cancelled);
        $escalated = $this->leave();
        $this->decide($escalated, 'escalate');
        $ceo = $this->signIn('ceo');
        $this->decide($escalated, 'approve');
        $this->actingAs($hr, 'api');
        $decidedByCeo = $this->leavePdf($escalated);

        // whoever holds a line signs it, whoever decided the leave (owner 2026-12-14); a pending or cancelled leave waits
        $this->assertEqualsCanonicalizing([$advance, $decidedByHr, $decidedByCeo], $this->awaitingMatchesActions());
        $this->actingAs($ceo, 'api');
        $this->assertEqualsCanonicalizing([$certificate, $advance, $decidedByHr, $decidedByCeo], $this->awaitingMatchesActions());
        $this->signature($ceo->id);
        $signed = $this->sign($decidedByHr, 'ceo')->assertAccepted()->json('data.id');
        $this->assertEqualsCanonicalizing([$certificate, $advance, $decidedByCeo], $this->awaitingMatchesActions());
        $this->actingAs($hr, 'api');
        $this->assertEqualsCanonicalizing([$advance, $signed, $decidedByCeo], $this->awaitingMatchesActions());
    }

    public function test_the_list_is_newest_first_across_types(): void
    {
        $this->signIn('hr');
        [$employee, $fields] = $this->subject('experience_certificate');
        $first = $this->create('experience_certificate', $employee, $fields)->json('data.id');
        $second = $this->create('experience_certificate', $employee, $fields)->json('data.id');
        $this->cairo('2026-10-20 13:00');
        [$request, $fields] = $this->subject('leave_request');
        $leave = $this->create('leave_request', $request, $fields)->json('data.id');

        $this->assertSame([$leave, $second, $first], array_column($this->getJson(self::API)->assertOk()->json('data'), 'id'));
    }

    public function test_a_signed_row_lists_before_its_unsigned_twin(): void
    {
        $this->signIn('hr');
        [$employee, $fields] = $this->subject('experience_certificate');
        $certificate = $this->create('experience_certificate', $employee, $fields)->json('data.id');
        $this->settle($certificate);
        $ceo = $this->signIn('ceo');
        $this->signature($ceo->id);
        $this->sign($certificate, 'ceo')->assertAccepted();

        $rows = $this->getJson(self::API."?type=experience_certificate&subject_id={$employee}")->assertOk()->json('data');
        $this->assertSame(['signed', 'unsigned'], array_column($rows, 'stage'));
    }

    public function test_rows_of_deleted_types_are_absent_and_not_found(): void
    {
        $hr = $this->signIn('hr');
        $employee = $this->employee('office', '2022-01-01');
        $id = (string) Str::uuid7();
        DB::table('hr_form_exports')->insert([
            'id' => $id, 'form_type' => 'end_of_service', 'serial_number' => 1, 'stage' => 'unsigned', 'status' => 'failed',
            'employee_id' => $employee, 'requested_by' => $hr->id, 'idempotency_key' => (string) Str::uuid7(),
            'template_version' => 1, 'snapshot' => json_encode(['final_amount' => '6172.835000']), 'failure_code' => 'render_failed',
            'storage_path' => "hr-forms/{$id}.pdf", 'created_by' => $hr->id, 'updated_by' => $hr->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->getJson(self::API)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::API."?employee_id={$employee}")->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::API."/{$id}")->assertNotFound();
        $this->get(self::API."/{$id}/download")->assertNotFound();
        $this->postJson(self::API."/{$id}/retry")->assertNotFound();
        $this->signIn('ceo');
        $this->sign($id, 'ceo')->assertNotFound();
    }

    /** @return array{0: string, 1: array<string, mixed>} [subject_id, fields], made by the signed-in HR user */
    private function subject(string $type): array
    {
        return match ($type) {
            'experience_certificate' => [$this->employee('office', '2022-01-01', ['national_id' => sprintf('2990101%07d', ++$this->nationalIds), 'department' => 'QA']), ['job_title' => 'Synthetic QA']],
            'leave_request' => [$this->leave(), ['job_title' => 'Synthetic QA', 'notification_method' => 'Phone']],
            'advance_request' => [$this->attendanceRequest('advance'), ['job_title' => 'Synthetic QA', 'reason' => 'Synthetic reason', 'repayment_method' => 'cash', 'previous_advance' => false]],
            'overtime_request' => [$this->attendanceRequest('overtime'), ['job_title' => 'Synthetic QA', 'reason' => 'Synthetic reason']],
        };
    }

    private function create(string $type, string $subject, array $fields, ?string $key = null, array $headers = []): TestResponse
    {
        return $this->postJson(self::API, ['type' => $type, 'subject_id' => $subject, 'idempotency_key' => $key ?? (string) Str::uuid7(), 'fields' => $fields], $headers);
    }

    private function attendanceRequest(string $kind, ?string $employee = null): string
    {
        $id = (string) Str::uuid7();
        DB::table('attendance_requests')->insert([
            'id' => $id, 'employee_id' => $employee ?? $this->employee('permanent_worker', '2026-01-01', ['salary' => self::SALARY]),
            'site_id' => $this->site ??= $this->workSite(), 'type' => $kind, 'date' => '2026-10-20', 'requested_by' => auth()->id(),
            ...($kind === 'overtime' ? ['minutes' => 60, 'in_time' => '09:00', 'out_time' => '17:35'] : ['amount' => '250']),
        ]);

        return $id;
    }

    private function leave(): string
    {
        return $this->postJson('/api/v1/leave/requests', ['employee_id' => $this->employee('office', '2020-01-01'), 'kind' => 'annual',
            'from_date' => '2026-11-05', 'to_date' => '2026-11-05', 'note' => 'Synthetic reason'])->assertCreated()->json('data.id');
    }

    /** A ready unsigned leave PDF of a request the signed-in user approved. */
    private function approvedLeavePdf(): string
    {
        $request = $this->leave();
        $this->decide($request, 'approve');

        return $this->leavePdf($request);
    }

    /** A ready unsigned leave PDF of the request, whatever its status. */
    private function leavePdf(string $request): string
    {
        $id = $this->create('leave_request', $request, ['job_title' => 'Synthetic QA'])->assertAccepted()->json('data.id');
        $this->settle($id);

        return $id;
    }

    private function decide(string $request, string $action): void
    {
        $this->postJson("/api/v1/leave/requests/{$request}/{$action}", ['version' => (int) DB::table('leave_requests')->where('id', $request)->value('version')])->assertOk();
    }

    /**
     * The caller's «awaiting approval» ids, after asserting that every listed row has a sign action and no other row the caller sees has one.
     *
     * @return list<string>
     */
    private function awaitingMatchesActions(): array
    {
        $awaiting = collect($this->getJson(self::API.'?awaiting_approval=1&per_page=100')->assertOk()->json('data'))->pluck('actions', 'id');
        $approvable = collect($this->getJson(self::API.'?per_page=100')->assertOk()->json('data'))->pluck('actions', 'id')
            ->filter(fn (array $actions) => self::signs($actions));
        $awaiting->each(fn (array $actions) => $this->assertTrue(self::signs($actions)));
        $this->assertEqualsCanonicalizing($approvable->keys()->all(), $awaiting->keys()->all());

        return $awaiting->keys()->all();
    }

    /** @param  list<string>  $actions */
    private static function signs(array $actions): bool
    {
        return array_intersect(['sign_hr', 'sign_ceo'], $actions) !== [];
    }

    private function sign(string $id, string $line): TestResponse
    {
        return $this->postJson(self::API."/{$id}/sign", ['line' => $line]);
    }

    /** What the render job leaves: a stored file and the status. */
    private function settle(string $id, string $status = 'ready'): void
    {
        $ready = $status === 'ready';
        DB::table('hr_form_exports')->where('id', $id)->update([
            'status' => $status, 'sha256' => $ready ? str_repeat('a', 64) : null, 'size_bytes' => $ready ? 8 : null, 'failure_code' => $ready ? null : 'render_failed',
        ]);
        Storage::disk('local')->put("hr-forms/{$id}.pdf", '%PDF-1.7');
    }

    private function signature(string $owner): void
    {
        $id = (string) Str::uuid7();
        DB::table('hr_signature_images')->insert([
            'id' => $id, 'owner_id' => $owner, 'version' => 1, 'storage_path' => "hr-signatures/{$id}.png",
            'mime_type' => 'image/png', 'checksum' => str_repeat('b', 64), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function layout(string $id): int
    {
        return (int) DB::table('hr_form_exports')->where('id', $id)->value('template_version');
    }

    private function oldLayout(string $id): void
    {
        $type = PdfType::from((string) DB::table('hr_form_exports')->where('id', $id)->value('form_type'));
        DB::table('hr_form_exports')->where('id', $id)->update(['template_version' => $type->templateVersion() - 1]);
    }

    /** @return list<array{0: string, 1: mixed, 2: mixed}> [user_id, old_values, new_values] of the row's RETRIED audit entries */
    private function retried(string $id): array
    {
        return DB::table('audit_log')->where(['event' => 'RETRIED', 'entity_type' => 'hr_form_exports', 'entity_id' => $id])->get()
            ->map(fn (object $row) => [$row->user_id, json_decode((string) $row->old_values, true), json_decode((string) $row->new_values, true)])->all();
    }

    /** A user whose role holds exactly these `resource.action.scope` grants. */
    private function holder(string ...$triples): User
    {
        $slug = 'synthetic-'.Str::lower(Str::random(6));
        $role = Role::create(['slug' => $slug, 'name' => $slug, 'name_ar' => "اختبار {$slug}"]);
        foreach ($triples as $triple) {
            [$resource, $action, $scope] = explode('.', $triple);
            $role->permissions()->attach(Permission::firstOrCreate(compact('resource', 'action', 'scope'))->getKey());
        }

        return $this->makeUser($role->slug);
    }
}
