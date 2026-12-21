<?php

namespace Tests\Feature;

use App\Modules\Attendance\Application\AttendanceLocks;
use App\Modules\Attendance\Domain\Period;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Messages\Application\SendPayslipEmail;
use App\Modules\Messages\Domain\Contracts\PayslipMailer;
use App\Modules\Messages\Infrastructure\Mail\PayslipMail;
use App\Modules\Payroll\Application\PayrollClose;
use App\Modules\Payroll\Application\PayrollSheet;
use App\Modules\Pdf\Application\RenderPdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\PayoutFixtures;
use Tests\TestCase;

/** The payslip «مفردات المرتب» sent on WhatsApp from the group messages page (owner, 2026-12-16): approved periods, HR only. */
final class PayslipMessagesTest extends TestCase
{
    use PayoutFixtures;
    use RefreshDatabase;

    private const START = '2026-09-26';

    protected function setUp(): void
    {
        parent::setUp();
        $this->payoutSetUp();
    }

    private function approve(): Period
    {
        $p = Period::startingAt(EmployeeType::Engineer, self::START);
        app(AttendanceLocks::class)->lock($p->group, $p->start, true);
        app(PayrollClose::class)->close($p, null);
        app(PayrollClose::class)->approve($p, $this->periodVersion($p));

        return $p;
    }

    public function test_each_employee_of_an_approved_period_gets_their_payslip_as_a_logged_whatsapp_message(): void
    {
        $sami = $this->employee('engineer', '2026-01-01', ['phone' => '01001234567']);
        $this->employee('engineer', '2026-01-01');   // no mobile
        $p = Period::startingAt(EmployeeType::Engineer, self::START);
        $this->postJson('/api/v1/messages/payslips', ['group' => 'engineer', 'period_start' => self::START, 'idempotency_key' => (string) Str::uuid()])->assertStatus(422)
            ->assertJsonPath('error.details.0.field', 'period_start');   // not approved yet
        $this->approve();
        $net = app(PayrollSheet::class)->employee($p, $sami)['components']['net']['final'];

        $this->getJson('/api/v1/messages/payslips/periods')->assertOk()
            ->assertJsonPath('data.items', [['group' => 'engineer', 'start' => self::START, 'end' => '2026-10-25', 'emailed' => 0]]);
        $res = $this->postJson('/api/v1/messages/payslips', ['group' => 'engineer', 'period_start' => self::START, 'idempotency_key' => (string) Str::uuid()])->assertCreated()
            ->assertJsonCount(1, 'data.sent')->assertJsonPath('data.skipped.0.reason', 'no_phone')->assertJsonPath('data.sent.0.kind', 'payslip');
        $body = (string) $res->json('data.sent.0.body');
        foreach (['مفردات مرتب Engineer-1', 'راتب شهر 10/2026، من 2026/09/26 إلى 2026/10/25', 'الإضافات:', '• حوافز: ', 'الصافي: '.number_format((float) $net, 2, '.', '')] as $part) {
            $this->assertStringContainsString($part, $body);
        }
        $this->assertStringStartsWith('https://wa.me/201001234567?text=', (string) $res->json('data.sent.0.wa_url'));
        $this->assertSame(1, DB::table('employee_messages')->where(['employee_id' => $sami, 'kind' => 'payslip'])->count());
        $this->getJson("/api/v1/employees/{$sami}/messages")->assertJsonPath('data.items.0.kind', 'payslip');
    }

    public function test_an_overridden_net_is_skipped_as_the_pdf_refuses_it(): void
    {
        [, $id] = $this->payoutPeriod();
        DB::table('employees')->where('id', $id)->update(['phone' => '01001234567']);

        $this->postJson('/api/v1/messages/payslips', ['group' => 'engineer', 'period_start' => self::START, 'idempotency_key' => (string) Str::uuid()])->assertCreated()
            ->assertJsonCount(0, 'data.sent')->assertJsonPath('data.skipped.0.reason', 'net_overridden');
    }

    public function test_only_hr_sends_payslips_and_a_payslip_is_never_a_hand_written_kind(): void
    {
        $id = $this->employee('engineer', '2026-01-01', ['phone' => '01001234567']);
        $this->postJson("/api/v1/employees/{$id}/messages", ['kind' => 'payslip', 'body' => 'نص'])->assertStatus(422);
        $this->postJson('/api/v1/messages/payslips', ['group' => 'engineer', 'period_start' => '2026-09-27', 'idempotency_key' => (string) Str::uuid()])->assertStatus(422);   // not a period start

        $this->signIn('ceo');
        $this->getJson('/api/v1/messages/payslips/periods')->assertForbidden();
        $this->postJson('/api/v1/messages/payslips', ['group' => 'engineer', 'period_start' => self::START, 'idempotency_key' => (string) Str::uuid()])->assertForbidden();
        $this->actingAs($this->managerOf($this->workSite()), 'api');
        $this->postJson('/api/v1/messages/payslips', ['group' => 'engineer', 'period_start' => self::START, 'idempotency_key' => (string) Str::uuid()])->assertForbidden();
    }

    private const EMAIL = '/api/v1/messages/payslips/email';

    /** Renders the export as the pdf worker would: a file on the local disk and status ready. */
    private function rendered(string $exportId): void
    {
        $path = (string) DB::table('hr_form_exports')->where('id', $exportId)->value('storage_path');
        Storage::disk('local')->put($path, '%PDF-1.7 payslip');
        DB::table('hr_form_exports')->where('id', $exportId)->update(['status' => 'ready', 'sha256' => hash('sha256', '%PDF-1.7 payslip'), 'size_bytes' => 16]);
    }

    public function test_hr_emails_each_payslip_with_its_pdf_issuing_the_missing_ones(): void
    {
        Queue::fake();
        Mail::fake();
        Storage::fake('local');
        $mona = $this->employee('engineer', '2026-01-01', ['email' => 'mona@example.test', 'gender' => 'female']);
        $this->employee('engineer');   // no email
        $this->approve();

        $res = $this->postJson(self::EMAIL, ['group' => 'engineer', 'period_start' => self::START, 'idempotency_key' => (string) Str::uuid()])->assertCreated()
            ->assertJsonCount(1, 'data.sent')->assertJsonPath('data.sent.0.channel', 'email')->assertJsonPath('data.sent.0.status', 'queued')
            ->assertJsonPath('data.sent.0.email', 'mona@example.test')->assertJsonPath('data.skipped.0.reason', 'no_email');
        $this->assertStringContainsString('الأستاذة Engineer-1', (string) $res->json('data.sent.0.body'));
        $message = (string) $res->json('data.sent.0.id');
        $export = (string) DB::table('employee_messages')->where('id', $message)->value('export_id');
        $this->assertSame($mona, DB::table('hr_form_exports')->where('id', $export)->value('employee_id'));
        Queue::assertPushed(RenderPdf::class, fn (RenderPdf $job) => $job->exportId === $export);
        Queue::assertPushed(SendPayslipEmail::class, fn (SendPayslipEmail $job) => $job->messageId === $message);

        (new SendPayslipEmail($message))->handle(app(PayslipMailer::class));   // still rendering: it waits
        $this->assertSame('queued', DB::table('employee_messages')->where('id', $message)->value('status'));
        Mail::assertNothingSent();

        $this->rendered($export);
        (new SendPayslipEmail($message))->handle(app(PayslipMailer::class));
        (new SendPayslipEmail($message))->handle(app(PayslipMailer::class));   // a replay sends nothing more
        Mail::assertSent(PayslipMail::class, 1);
        Mail::assertSent(PayslipMail::class, fn (PayslipMail $m) => $m->hasTo('mona@example.test') && $m->subjectLine === 'مفردات مرتب شهر 10/2026'
            && $m->filename === 'payslip-2026-10.pdf' && $m->pdf === '%PDF-1.7 payslip');
        $this->assertSame('sent', DB::table('employee_messages')->where('id', $message)->value('status'));
        $this->getJson("/api/v1/employees/{$mona}/messages")->assertJsonPath('data.items.0.status', 'sent');

        // The page warns before a second send (owner, 2026-12-18): how many of the period's employees an email already went to.
        $this->getJson('/api/v1/messages/payslips/periods')->assertJsonPath('data.items.0.emailed', 1);
        // A second send reuses the issued payslip: no new serial, no new render.
        $serials = DB::table('hr_form_exports')->count();
        $this->postJson(self::EMAIL, ['group' => 'engineer', 'period_start' => self::START, 'idempotency_key' => (string) Str::uuid()])->assertCreated();
        $this->assertSame($serials, DB::table('hr_form_exports')->count());
        Queue::assertPushed(RenderPdf::class, 1);
        $this->getJson('/api/v1/messages/payslips/periods')->assertJsonPath('data.items.0.emailed', 1);   // employees, not emails
    }

    public function test_a_failed_pdf_or_send_marks_the_email_failed(): void
    {
        Queue::fake();
        Mail::fake();
        $this->employee('engineer', '2026-01-01', ['email' => 'a@example.test']);
        $this->approve();
        $message = (string) $this->postJson(self::EMAIL, ['group' => 'engineer', 'period_start' => self::START, 'idempotency_key' => (string) Str::uuid()])->json('data.sent.0.id');
        DB::table('hr_form_exports')->update(['status' => 'failed', 'failure_code' => 'render_failed']);

        (new SendPayslipEmail($message))->handle(app(PayslipMailer::class));
        $this->assertSame(['failed', 'pdf_failed'], array_values((array) DB::table('employee_messages')->where('id', $message)->first(['status', 'failure'])));
        Mail::assertNothingSent();

        DB::table('employee_messages')->where('id', $message)->update(['status' => 'queued', 'failure' => null]);
        (new SendPayslipEmail($message))->failed(null);
        $this->assertSame('send_failed', DB::table('employee_messages')->where('id', $message)->value('failure'));
        $this->getJson('/api/v1/messages/payslips/periods')->assertJsonPath('data.items.0.emailed', 0);   // a failed email does not count

        // The next send issues the failed payslip again instead of reusing it.
        $failed = (string) DB::table('employee_messages')->where('id', $message)->value('export_id');
        $next = (string) $this->postJson(self::EMAIL, ['group' => 'engineer', 'period_start' => self::START, 'idempotency_key' => (string) Str::uuid()])->json('data.sent.0.id');
        $export = DB::table('hr_form_exports')->where('id', DB::table('employee_messages')->where('id', $next)->value('export_id'))->first();
        $this->assertSame(['pending', $failed], [$export->status, $export->regenerated_from_id]);
    }

    public function test_only_hr_emails_payslips_and_the_email_field_is_checked(): void
    {
        $id = $this->employee('engineer');
        $this->patchJson("/api/v1/employees/{$id}", ['email' => 'not an email'])->assertStatus(422);
        $this->patchJson("/api/v1/employees/{$id}", ['email' => 'ok@example.test'])->assertOk()->assertJsonPath('data.email', 'ok@example.test');
        $this->postJson(self::EMAIL, ['group' => 'engineer', 'period_start' => self::START, 'idempotency_key' => (string) Str::uuid()])->assertStatus(422);   // not approved

        $this->signIn('ceo');
        $this->postJson(self::EMAIL, ['group' => 'engineer', 'period_start' => self::START, 'idempotency_key' => (string) Str::uuid()])->assertForbidden();
        $this->actingAs($this->managerOf($this->workSite()), 'api');
        $this->postJson(self::EMAIL, ['group' => 'engineer', 'period_start' => self::START, 'idempotency_key' => (string) Str::uuid()])->assertForbidden();
        $this->getJson("/api/v1/employees/{$id}")->assertJsonMissingPath('data.email');
    }

    public function test_every_permission_of_a_payslip_send_must_be_at_all_scope(): void
    {
        $this->approve();
        $this->actingAs($this->holderOf('message.send.own', 'payroll.view.all', 'hr_forms.generate.all'), 'api');
        $this->postJson('/api/v1/messages/payslips', ['group' => 'engineer', 'period_start' => self::START, 'idempotency_key' => (string) Str::uuid()])->assertForbidden();
        $this->postJson(self::EMAIL, ['group' => 'engineer', 'period_start' => self::START, 'idempotency_key' => (string) Str::uuid()])->assertForbidden();
        $this->actingAs($this->holderOf('message.send.all', 'payroll.view.all', 'hr_forms.generate.own'), 'api');
        $this->postJson(self::EMAIL, ['group' => 'engineer', 'period_start' => self::START, 'idempotency_key' => (string) Str::uuid()])->assertForbidden();
    }

    public function test_a_retried_send_answers_the_first_result_without_logging_or_queueing_again(): void
    {
        Queue::fake();
        $this->employee('engineer', '2026-01-01', ['phone' => '01001234567', 'email' => 'a@example.test']);
        $this->employee('engineer');   // no mobile, no email
        $this->approve();
        $body = ['group' => 'engineer', 'period_start' => self::START, 'idempotency_key' => (string) Str::uuid()];

        $first = $this->postJson('/api/v1/messages/payslips', $body)->assertCreated()->json('data');
        $again = $this->postJson('/api/v1/messages/payslips', $body)->assertCreated()->json('data');
        $this->assertSame($first, $again);
        $this->assertSame(1, DB::table('employee_messages')->count());
        $this->postJson(self::EMAIL, $body)->assertStatus(409);   // the same key for another channel

        $email = [...$body, 'idempotency_key' => (string) Str::uuid()];
        $this->postJson(self::EMAIL, $email)->assertCreated();
        Cache::flush();   // past a day the rows still answer, without the skipped list
        $this->postJson(self::EMAIL, $email)->assertCreated()->assertJsonCount(1, 'data.sent')->assertJsonCount(0, 'data.skipped');
        $this->assertSame(2, DB::table('employee_messages')->count());
        Queue::assertPushed(SendPayslipEmail::class, 1);
    }
}
