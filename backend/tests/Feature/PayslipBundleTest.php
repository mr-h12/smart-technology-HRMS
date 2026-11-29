<?php

namespace Tests\Feature;

use App\Modules\Attendance\Application\AttendanceLocks;
use App\Modules\Attendance\Domain\Period;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Identity\Infrastructure\Eloquent\Permission;
use App\Modules\Identity\Infrastructure\Eloquent\Role;
use App\Modules\Payroll\Application\PayrollClose;
use App\Modules\Payroll\Application\PayrollSheet;
use App\Modules\Pdf\Application\PayslipBundle;
use App\Modules\Pdf\Application\RenderPayslipBundle;
use App\Modules\Pdf\Application\RenderPdf;
use App\Modules\Pdf\Domain\Contracts\PdfRendererInterface;
use Exception;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\PayoutFixtures;
use Tests\TestCase;

/** The combined payslip PDF of a period: the key of the current set, the cache, the queued render and the two routes. */
final class PayslipBundleTest extends TestCase
{
    use PayoutFixtures;
    use RefreshDatabase;

    private const START = '2026-09-26';

    protected function setUp(): void
    {
        parent::setUp();
        $this->payoutSetUp();
        Queue::fake();
        Storage::fake('local');
    }

    private function url(string $suffix = ''): string
    {
        return '/api/v1/payroll/engineer/'.self::START.'/payslips'.$suffix;
    }

    /**
     * An approved engineer period of $count employees, every payslip issued (and, by default, rendered: status ready).
     *
     * @return array{0: Period, 1: list<string>}
     */
    private function issued(int $count = 3, bool $ready = true): array
    {
        $ids = array_map(fn () => $this->employee('engineer'), range(1, $count));
        $p = Period::startingAt(EmployeeType::Engineer, self::START);
        app(AttendanceLocks::class)->lock($p->group, $p->start, true);
        app(PayrollClose::class)->close($p, null);
        app(PayrollClose::class)->approve($p, $this->periodVersion($p));
        $this->issue($p);
        $ready && $this->markReady();

        return [$p, $ids];
    }

    private function issue(Period $p, ?string $employee = null): void
    {
        $this->postJson($this->url(), ['version' => $this->periodVersion($p), 'idempotency_key' => (string) Str::uuid(), ...($employee ? ['employee_id' => $employee] : [])])->assertAccepted();
    }

    private function markReady(): void
    {
        DB::table('hr_form_exports')->where('form_type', 'payslip')->where('status', 'pending')->update(['status' => 'ready', 'sha256' => str_repeat('a', 64), 'size_bytes' => 18]);
    }

    private function periodId(Period $p): string
    {
        return (string) DB::table('payroll_periods')->where(['employee_type' => $p->group->value, 'period_start' => $p->start])->value('id');
    }

    /** @return list<object> */
    private function current(Period $p): array
    {
        return app(PayslipBundle::class)->current($p)['rows'];
    }

    private function key(Period $p): string
    {
        return app(PayslipBundle::class)->key($this->current($p));
    }

    private function path(Period $p, ?string $key = null): string
    {
        return "hr-forms/payslip-bundles/{$this->periodId($p)}/".($key ?? $this->key($p)).'.pdf';
    }

    /** Runs the job for the period's current set with a renderer that returns a PDF and records its HTML and timeout. */
    private function render(Period $p, ?string $key = null, string &$html = '', ?int &$timeout = null): void
    {
        $renderer = $this->createStub(PdfRendererInterface::class);
        $renderer->method('pdf')->willReturnCallback(function (string $page, int $seconds = 45) use (&$html, &$timeout): string {
            [$html, $timeout] = [$page, $seconds];

            return '%PDF-1.7 bundle';
        });
        (new RenderPayslipBundle($this->periodId($p), $key ?? $this->key($p)))->handle($renderer, app(PayslipBundle::class));
    }

    public function test_bundle_holds_one_page_per_current_row_in_serial_order_each_with_its_own_serial(): void
    {
        [$p] = $this->issued(3);
        $html = '';
        $this->render($p, html: $html);

        $this->assertSame(3, substr_count($html, 'class="sheet'));
        preg_match_all('/الرقم المسلسل <bdi>(\d+)<\/bdi>/u', $html, $m);
        $this->assertSame(['1', '2', '3'], $m[1]);
        $this->assertStringContainsString('@page', $html);
        $this->assertStringNotContainsString('class="serial">الرقم المسلسل', explode('</main>', $html)[1], 'no fixed serial after the sheets');
    }

    public function test_bundle_uses_the_stored_snapshots_not_live_data(): void
    {
        [$p, $ids] = $this->issued(2);
        DB::table('employees')->where('id', $ids[0])->update(['name_ar' => 'اسم جديد بعد الاصدار']);
        $html = '';
        $this->render($p, html: $html);

        $this->assertStringContainsString('Engineer-1', $html);
        $this->assertStringNotContainsString('اسم جديد بعد الاصدار', $html);
    }

    public function test_bundle_excludes_superseded_rows_and_rows_of_an_older_snapshot_number(): void
    {
        [$p, $ids] = $this->issued(3);
        $first = array_map(fn ($r) => $r->id, $this->current($p));
        $this->issue($p, $ids[1]);
        $this->markReady();
        $rows = $this->current($p);

        $this->assertCount(3, $rows);
        $this->assertNotContains($first[1], array_map(fn ($r) => $r->id, $rows));
        $this->assertSame([1, 3, 4], array_map(fn ($r) => (int) $r->serial_number, $rows));
        $this->assertSame(4, DB::table('hr_form_exports')->count(), 'the superseded row stays stored');

        // A reopen and a second close: the snapshot number moves on, the old rows hold no place in the combined PDF.
        $close = app(PayrollClose::class);
        $close->reopen($p, $this->periodVersion($p), 'fixture');
        $close->close($p, $this->periodVersion($p));
        $close->approve($p, $this->periodVersion($p));
        $this->assertSame([], $this->current($p));
        $this->postJson($this->url('/bundle'))->assertConflict()->assertJsonPath('error.code', 'payslips_not_ready');
    }

    public function test_request_is_409_not_ready_when_a_line_has_no_row_or_a_pending_or_failed_row(): void
    {
        [$p, $ids] = $this->issued(3, ready: false);
        $this->postJson($this->url('/bundle'))->assertConflict()->assertJsonPath('error.code', 'payslips_not_ready');

        $this->markReady();
        DB::table('hr_form_exports')->where('employee_id', $ids[2])->update(['status' => 'failed', 'failure_code' => 'render_failed', 'sha256' => null, 'size_bytes' => null]);
        $this->postJson($this->url('/bundle'))->assertConflict()->assertJsonPath('error.code', 'payslips_not_ready');

        DB::table('hr_form_exports')->where('employee_id', $ids[2])->delete();
        $this->postJson($this->url('/bundle'))->assertConflict()->assertJsonPath('error.code', 'payslips_not_ready');
        Queue::assertNotPushed(RenderPayslipBundle::class);
        $this->assertSame('none', app(PayslipBundle::class)->state($p)['status']);
    }

    public function test_a_net_overridden_line_does_not_block_the_bundle_and_is_left_out(): void
    {
        // Owner, 2026-11-29: the combined PDF holds every ready payslip and leaves out the lines the bulk skips for an overridden net.
        $ids = array_map(fn () => $this->employee('engineer'), range(1, 3));
        $p = Period::startingAt(EmployeeType::Engineer, self::START);
        app(AttendanceLocks::class)->lock($p->group, $p->start, true);
        app(PayrollSheet::class)->addOverride($p, $ids[0], 'net', '1234.500000', 'fixture');
        app(PayrollClose::class)->close($p, null);
        app(PayrollClose::class)->approve($p, $this->periodVersion($p));
        $this->postJson($this->url(), ['version' => $this->periodVersion($p), 'idempotency_key' => (string) Str::uuid()])
            ->assertAccepted()->assertJsonPath('data.skipped.0.code', 'net_overridden');
        $this->markReady();

        $this->postJson($this->url('/bundle'))->assertStatus(202);
        $html = '';
        $this->render($p, html: $html);
        $this->assertSame(2, substr_count($html, 'class="sheet'));
        $this->assertStringNotContainsString('Engineer-1', $html);
    }

    public function test_a_net_overridden_line_plus_another_line_without_a_row_is_still_not_ready(): void
    {
        $ids = array_map(fn () => $this->employee('engineer'), range(1, 3));
        $p = Period::startingAt(EmployeeType::Engineer, self::START);
        app(AttendanceLocks::class)->lock($p->group, $p->start, true);
        app(PayrollSheet::class)->addOverride($p, $ids[0], 'net', '1234.500000', 'fixture');
        app(PayrollClose::class)->close($p, null);
        app(PayrollClose::class)->approve($p, $this->periodVersion($p));
        $this->postJson($this->url(), ['version' => $this->periodVersion($p), 'idempotency_key' => (string) Str::uuid()])->assertAccepted();
        $this->markReady();
        DB::table('hr_form_exports')->where('employee_id', $ids[2])->delete();

        $this->postJson($this->url('/bundle'))->assertConflict()->assertJsonPath('error.code', 'payslips_not_ready');
    }

    public function test_request_is_wrong_state_when_not_approved(): void
    {
        $this->employee('engineer');
        $this->postJson($this->url('/bundle'))->assertConflict()->assertJsonPath('error.code', 'payroll_wrong_state');

        [$p] = $this->issued(1);
        $close = app(PayrollClose::class);
        $close->reopen($p, $this->periodVersion($p), 'fixture');
        $this->postJson($this->url('/bundle'))->assertConflict()->assertJsonPath('error.code', 'payroll_wrong_state');
    }

    public function test_same_set_is_a_cache_hit_returns_ready_and_queues_nothing(): void
    {
        [$p] = $this->issued(2);
        $this->postJson($this->url('/bundle'))->assertStatus(202)->assertJsonPath('data.status', 'pending');
        Queue::assertPushed(RenderPayslipBundle::class, 1);
        $this->render($p);

        $this->postJson($this->url('/bundle'))->assertOk()->assertJsonPath('data.status', 'ready');
        Queue::assertPushed(RenderPayslipBundle::class, 1);
    }

    public function test_a_second_request_while_pending_queues_no_second_job(): void
    {
        $this->issued(2);
        $this->postJson($this->url('/bundle'))->assertStatus(202);
        $this->postJson($this->url('/bundle'))->assertStatus(202)->assertJsonPath('data.status', 'pending');

        Queue::assertPushed(RenderPayslipBundle::class, 1);
    }

    public function test_a_new_issue_changes_the_key_and_replaces_the_stored_file(): void
    {
        [$p, $ids] = $this->issued(3);
        $old = $this->key($p);
        $this->render($p);
        Storage::disk('local')->assertExists($this->path($p, $old));

        $this->issue($p, $ids[0]);
        $this->markReady();
        $new = $this->key($p);
        $this->assertNotSame($old, $new);
        $this->assertSame('none', app(PayslipBundle::class)->state($p)['status'], 'the old file is not the new set');
        $this->render($p);

        Storage::disk('local')->assertMissing($this->path($p, $old));
        Storage::disk('local')->assertExists($this->path($p, $new));
        $this->assertSame([$this->path($p, $new)], Storage::disk('local')->files('hr-forms/payslip-bundles/'.$this->periodId($p)));
    }

    public function test_a_slow_job_of_an_old_set_never_deletes_the_newer_sets_file(): void
    {
        [$p, $ids] = $this->issued(2);
        $old = $this->key($p);
        $renderer = $this->createStub(PdfRendererInterface::class);
        $renderer->method('pdf')->willReturnCallback(function () use ($p, $ids): string {
            // While the old set renders, a reissue lands and its own job finishes first.
            $this->issue($p, $ids[0]);
            $this->markReady();
            Storage::disk('local')->put($this->path($p), '%PDF-1.7 newer');

            return '%PDF-1.7 older';
        });

        (new RenderPayslipBundle($this->periodId($p), $old))->handle($renderer, app(PayslipBundle::class));

        Storage::disk('local')->assertExists($this->path($p));
        Storage::disk('local')->assertMissing($this->path($p, $old));
    }

    public function test_an_unauthenticated_caller_gets_401_on_the_bundle_routes(): void
    {
        $this->issued(1);
        $this->app['auth']->forgetGuards();
        $this->postJson($this->url('/bundle'))->assertUnauthorized();
        $this->getJson($this->url('/bundle/download'))->assertUnauthorized();
        $this->getJson($this->url())->assertUnauthorized();
    }

    public function test_a_stale_job_renders_nothing_and_clears_its_pending_key(): void
    {
        [$p, $ids] = $this->issued(2);
        $old = $this->key($p);
        $this->postJson($this->url('/bundle'))->assertStatus(202);
        $this->issue($p, $ids[0]);
        $this->markReady();
        $renderer = $this->createMock(PdfRendererInterface::class);
        $renderer->expects($this->never())->method('pdf');

        (new RenderPayslipBundle($this->periodId($p), $old))->handle($renderer, app(PayslipBundle::class));

        $this->assertFalse(Cache::has("payslip-bundle:pending:{$old}"));
        $this->assertSame([], Storage::disk('local')->files('hr-forms/payslip-bundles/'.$this->periodId($p)));
    }

    public function test_state_reports_none_pending_ready_failed(): void
    {
        [$p, $ids] = $this->issued(2);
        $status = fn (): array => $this->getJson($this->url())->assertOk()->json('data.bundle');

        $this->assertSame(['status' => 'none', 'rows' => 2], $status());
        $this->postJson($this->url('/bundle'))->assertStatus(202);
        $this->assertSame(['status' => 'pending', 'rows' => 2], $status());
        $this->render($p);
        $this->assertSame(['status' => 'ready', 'rows' => 2], $status());

        $this->issue($p, $ids[0]);
        $this->markReady();
        $this->postJson($this->url('/bundle'))->assertStatus(202);
        (new RenderPayslipBundle($this->periodId($p), $this->key($p)))->failed(new Exception('boom'));
        $this->assertSame(['status' => 'failed', 'rows' => 2], $status());
        $this->assertFalse(Cache::has('payslip-bundle:pending:'.$this->key($p)));

        // HR asks again after a failure: it is queued again.
        $this->postJson($this->url('/bundle'))->assertStatus(202)->assertJsonPath('data.status', 'pending');
        Queue::assertPushed(RenderPayslipBundle::class, 3);
    }

    public function test_a_failed_render_leaves_no_file_and_sets_failed_through_the_hook(): void
    {
        [$p] = $this->issued(2);
        $renderer = $this->createStub(PdfRendererInterface::class);
        $renderer->method('pdf')->willThrowException(new Exception('chromium crashed with <secret html>'));
        $job = new RenderPayslipBundle($this->periodId($p), $this->key($p));

        try {
            $job->handle($renderer, app(PayslipBundle::class));
            $this->fail('a failed render must throw');
        } catch (RuntimeException $e) {
            $this->assertSame('payslip_bundle_render_failed', $e->getMessage());
            $job->failed($e);
        }

        $this->assertSame([], Storage::disk('local')->files('hr-forms/payslip-bundles/'.$this->periodId($p)));
        $this->assertSame('failed', app(PayslipBundle::class)->state($p)['status']);
    }

    public function test_download_streams_the_pdf_with_private_headers_and_404_without_a_file(): void
    {
        [$p] = $this->issued(2);
        $this->get($this->url('/bundle/download'))->assertNotFound();

        $this->render($p);
        $response = $this->get($this->url('/bundle/download'))->assertOk();
        $response->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('payslips-engineer-'.self::START.'.pdf', (string) $response->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('%PDF-', $response->streamedContent());
    }

    public function test_download_never_serves_a_file_of_an_old_key(): void
    {
        [$p, $ids] = $this->issued(2);
        $this->render($p);
        $this->get($this->url('/bundle/download'))->assertOk();

        $this->issue($p, $ids[0]);
        $this->markReady();

        $this->get($this->url('/bundle/download'))->assertNotFound();
        $this->getJson($this->url())->assertJsonPath('data.bundle.status', 'none');
    }

    public function test_ceo_may_request_and_download(): void
    {
        [$p] = $this->issued(2);
        $this->signIn('ceo');

        $this->postJson($this->url('/bundle'))->assertStatus(202);
        $this->render($p);
        $this->get($this->url('/bundle/download'))->assertOk();
        $this->getJson($this->url())->assertOk()->assertJsonPath('data.bundle.status', 'ready');
    }

    public function test_manager_and_a_caller_without_employee_view_all_get_403_or_404(): void
    {
        [$p] = $this->issued(2);
        $this->render($p);

        $this->actingAs($this->managerOf($this->workSite()), 'api');
        $this->postJson($this->url('/bundle'))->assertForbidden();
        $this->get($this->url('/bundle/download'))->assertForbidden();

        $role = Role::create(['slug' => 'forms-pay', 'name' => 'forms-pay', 'name_ar' => 'forms-pay']);
        $role->permissions()->attach([
            Permission::firstOrCreate(['resource' => 'hr_forms', 'action' => 'view', 'scope' => 'all'])->getKey(),
            Permission::firstOrCreate(['resource' => 'payroll', 'action' => 'view', 'scope' => 'all'])->getKey(),
        ]);
        $this->actingAs($this->makeUser('forms-pay'), 'api');
        $this->postJson($this->url('/bundle'))->assertForbidden();
        $this->get($this->url('/bundle/download'))->assertForbidden();
        $this->getJson($this->url())->assertForbidden();
    }

    public function test_renderer_receives_the_long_timeout_and_render_pdf_keeps_its_default(): void
    {
        [$p] = $this->issued(1);
        $timeout = null;
        $this->render($p, timeout: $timeout);
        $this->assertSame(240, $timeout);
        $this->assertSame(300, (new RenderPayslipBundle('x', 'y'))->timeout);
        $this->assertSame(1, (new RenderPayslipBundle('x', 'y'))->tries);
        $this->assertGreaterThan(300, config('queue.connections.redis.retry_after'), 'a queue that re-releases at 90 s would run the 300 s render twice');
        $this->assertSame('pdf', (new RenderPayslipBundle('x', 'y'))->queue);

        $id = (string) DB::table('hr_form_exports')->where('form_type', 'payslip')->value('id');
        DB::table('hr_form_exports')->where('id', $id)->update(['status' => 'pending', 'sha256' => null, 'size_bytes' => null]);
        $renderer = $this->createMock(PdfRendererInterface::class);
        $renderer->expects($this->once())->method('pdf')->willReturnCallback(function (string $page) use (&$args): string {
            $args = func_get_args();

            return '%PDF-1.7 synthetic';
        });
        (new RenderPdf($id))->handle($renderer);

        $this->assertSame(45, $args[1] ?? null, 'RenderPdf leaves the renderer default of 45 s');
        $this->assertSame(45, (new \ReflectionMethod(PdfRendererInterface::class, 'pdf'))->getParameters()[1]->getDefaultValue());
    }
}
