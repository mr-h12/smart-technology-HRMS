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

/**
 * The employee's signature on an early-leave permission (owner, 2026-12-06): optional; the site manager signs for a field employee,
 * HR for office staff while `early_leave_hr_signs_office` is on; it may be added later while the permission is not refused.
 */
final class EarlyLeaveSignatureTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    private const DATE = '2026-11-10';

    private string $site;

    private string $worker;

    private User $manager;

    private User $hr;

    private string $png;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Storage::fake('local');
        $this->cairo(self::DATE.' 18:00');
        $this->hr = $this->signIn('hr');
        $this->leaveTypes();
        $this->site = $this->workSite('Site-1');
        $this->manager = $this->managerOf($this->site);
        $this->homeSite($this->worker = $this->employee('permanent_worker', '2026-01-01'), $this->site, '2026-01-01');
        DB::table('settings')->where('key', 'worker_shift_end')->update(['value' => '16:00']);
        BusinessRules::forgetCache();
        $image = imagecreatetruecolor(60, 20);
        ob_start();
        imagepng($image);
        $this->png = 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
    }

    public function test_the_site_manager_signs_on_asking_and_the_letter_prints_it(): void
    {
        $id = $this->actingAs($this->manager, 'api')->ask($this->worker, ['signature' => $this->png, 'site_id' => $this->site])
            ->assertCreated()->assertJsonPath('data.employee_signed', true)->json('data.id');
        $row = DB::table('attendance_requests')->where('id', $id)->first();
        $this->assertSame($this->manager->id, $row->employee_signed_by);
        Storage::disk('local')->assertExists($row->employee_signature_path);
        // the file stays private: the lists say only that it is signed
        $this->getJson('/api/v1/attendance/site-day?site_id='.$this->site.'&date='.self::DATE)->assertOk()
            ->assertJsonPath('data.rows.0.requests.early.employee_signed', true)
            ->assertJsonMissingPath('data.rows.0.requests.early.employee_signature_path');
        $this->actingAs($this->hr, 'api')->getJson('/api/v1/attendance/requests?type=early')->assertOk()
            ->assertJsonPath('data.0.employee_signed', true)->assertJsonMissingPath('data.0.employee_signature_path');

        $html = $this->render($id);
        $this->assertStringContainsString('<span>التوقيع/</span><img src="data:image/png;base64,', $html);
        $this->assertStringNotContainsString('التوقيع/</span><span class="fill">', $html);
    }

    public function test_the_signature_is_optional_and_added_later_once(): void
    {
        $this->actingAs($this->manager, 'api');
        $id = $this->ask($this->worker, ['site_id' => $this->site])->assertCreated()->assertJsonPath('data.employee_signed', false)->json('data.id');
        $this->assertStringContainsString('التوقيع/</span><span class="fill">', $this->render($id));   // blank, for a pen

        $this->sign($id, 1)->assertOk()->assertJsonPath('data.employee_signed', true)->assertJsonPath('data.version', 2);
        $this->sign($id, 1)->assertStatus(409);                                                     // a stale version
        $this->sign($id, 2)->assertStatus(422)->assertJsonPath('error.details.0.field', 'signature');   // signed already
        $this->assertCount(1, Storage::disk('local')->allFiles('permission-signatures'));
    }

    public function test_hr_signs_office_staff_only_while_the_setting_is_on(): void
    {
        $office = $this->employee('office');
        $this->ask($office, ['signature' => $this->png])->assertCreated()->assertJsonPath('data.employee_signed', true);
        // a field employee's signature is the site manager's to draw
        $this->ask($this->worker, ['signature' => $this->png])->assertStatus(422)->assertJsonPath('error.details.0.field', 'signature');

        $this->putJson('/api/v1/settings', ['early_leave_hr_signs_office' => '0'])->assertOk();
        $other = $this->employee('office');
        $this->ask($other, ['signature' => $this->png])->assertStatus(422);
        $id = $this->ask($other)->assertCreated()->json('data.id');
        $this->sign($id, 1)->assertStatus(422);
        $this->assertSame(0, DB::table('attendance_requests')->where('employee_id', $other)->whereNotNull('employee_signature_path')->count());
        $this->assertCount(1, Storage::disk('local')->allFiles('permission-signatures'));   // refused ones left no file
    }

    public function test_only_the_asking_manager_signs_later_and_never_a_refused_one(): void
    {
        $id = $this->actingAs($this->manager, 'api')->ask($this->worker, ['site_id' => $this->site])->assertCreated()->json('data.id');
        $other = $this->managerOf($this->workSite('Site-2'));
        $this->actingAs($other, 'api')->putJson("/api/v1/attendance/early-leave-permissions/{$id}/signature", ['version' => 1, 'signature' => $this->png])
            ->assertStatus(422);

        $this->actingAs($this->hr, 'api')->postJson("/api/v1/attendance/requests/{$id}/refuse", ['version' => 1, 'reason' => 'No'])->assertOk();
        $this->actingAs($this->manager, 'api')->sign($id, 2)->assertNotFound();
    }

    public function test_a_late_permission_takes_no_signature_and_a_bad_image_is_refused(): void
    {
        $this->postJson('/api/v1/attendance/late-permissions', [
            'employee_id' => $this->employee('office'), 'date' => self::DATE, 'from' => '09:00', 'to' => '10:00', 'signature' => $this->png,
        ])->assertStatus(422)->assertJsonPath('error.details.0.field', 'signature');

        $office = $this->employee('office');
        foreach (['data:image/jpeg;base64,'.base64_encode('x'), 'data:image/png;base64,'.base64_encode('<svg/>'), 'data:image/png;base64,***'] as $bad) {
            $this->ask($office, ['signature' => $bad])->assertStatus(422)->assertJsonPath('error.details.0.field', 'signature');
        }
        $this->assertSame([], Storage::disk('local')->allFiles('permission-signatures'));
    }

    /** @param array<string, mixed> $extra */
    private function ask(string $employee, array $extra = []): TestResponse
    {
        return $this->postJson('/api/v1/attendance/early-leave-permissions', [
            'employee_id' => $employee, 'date' => self::DATE, 'from' => '15:00', 'to' => '16:00', ...$extra,
        ]);
    }

    private function sign(string $id, int $version): TestResponse
    {
        return $this->putJson("/api/v1/attendance/early-leave-permissions/{$id}/signature", ['version' => $version, 'signature' => $this->png]);
    }

    private function render(string $id): string
    {
        $export = $this->postJson('/api/v1/hr-form-exports', [
            'type' => 'early_leave_permission', 'subject_id' => $id, 'idempotency_key' => (string) Str::uuid7(), 'fields' => ['job_title' => 'فني'],
        ])->assertAccepted()->json('data.id');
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
