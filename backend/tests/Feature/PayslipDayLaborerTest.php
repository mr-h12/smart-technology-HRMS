<?php

namespace Tests\Feature;

use App\Modules\Attendance\Application\AttendanceLocks;
use App\Modules\Attendance\Domain\Period;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Identity\Infrastructure\Eloquent\User;
use App\Modules\Payroll\Application\PayrollClose;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollPeriod;
use App\Modules\Pdf\Application\PayslipBundle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/**
 * A day laborer's half-month payslip with its days, and the HR and CEO stamps on every payslip (owner, 2026-12-18): the HR who closed
 * the period and the CEO who approved it, each with their current signature image.
 */
final class PayslipDayLaborerTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    private User $hr;

    private User $ceo;

    private string $site;

    private string $laborer;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Queue::fake();
        $this->cairo('2026-11-20 10:00');
        $this->leaveTypes();
        $this->ceo = $this->makeUser('ceo');
        $this->hr = $this->signIn('hr');
        $this->site = $this->workSite('Site-A');
        $this->laborer = $this->employee('day_laborer', '2026-01-01', ['daily_wage' => '360']);
        foreach (['2026-11-02', '2026-11-03'] as $date) {
            $this->putDay($this->laborer, $date, ['site_id' => $this->site, 'in_time' => '09:00', 'out_time' => '16:00'])->assertOk();
        }
    }

    /** Locks, closes as HR and approves as the CEO the first half of November. */
    private function approve(): Period
    {
        $p = Period::startingAt(EmployeeType::DayLaborer, '2026-11-01');
        app(AttendanceLocks::class)->lock($p->group, $p->start, true);
        app(PayrollClose::class)->close($p, null);
        $this->actingAs($this->ceo, 'api');
        app(PayrollClose::class)->approve($p, $this->version($p));
        $this->actingAs($this->hr, 'api');

        return $p;
    }

    private function version(Period $p): int
    {
        return PayrollPeriod::where(['employee_type' => $p->group->value, 'period_start' => $p->start])->value('version');
    }

    /** @return array<string, mixed> the one payslip's snapshot */
    private function issue(Period $p): array
    {
        $this->postJson("/api/v1/payroll/day_laborer/{$p->start}/payslips", ['version' => $this->version($p), 'idempotency_key' => (string) Str::uuid()])
            ->assertStatus(202)->assertJsonCount(1, 'data.rows');

        return json_decode((string) DB::table('hr_form_exports')->where('form_type', 'payslip')->value('snapshot'), true);
    }

    private function signature(string $owner): string
    {
        $id = (string) Str::uuid7();
        Storage::disk('local')->put("hr-signatures/{$id}.png", 'synthetic stamp bytes');
        DB::table('hr_signature_images')->insert([
            'id' => $id, 'owner_id' => $owner, 'version' => 1, 'storage_path' => "hr-signatures/{$id}.png", 'mime_type' => 'image/png',
            'checksum' => hash('sha256', 'synthetic stamp bytes'), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    public function test_a_day_laborer_gets_a_half_month_payslip_with_its_days_and_both_stamps(): void
    {
        [$hrImage, $ceoImage] = [$this->signature((string) $this->hr->id), $this->signature((string) $this->ceo->id)];
        $snapshot = $this->issue($this->approve());

        $this->assertSame(['wages', 'allowance', 'transport', 'overtime', 'lateness', 'advances'], array_column($snapshot['rows'], 'key'));
        $this->assertSame('720.000000', $snapshot['rows'][0]['amount']);   // two days × 360
        $this->assertSame($snapshot['net'], bcsub($snapshot['additions'], $snapshot['deductions'], 6));
        $this->assertCount(15, $snapshot['days']);
        $byDate = array_column($snapshot['days'], null, 'date');
        $this->assertSame(['Site-A', '360.000000'], [$byDate['2026-11-02']['place'], $byDate['2026-11-02']['wages']]);
        $this->assertSame('0.000000', $byDate['2026-11-04']['wages']);
        $this->assertSame(
            ['hr' => [(string) $this->hr->id, $hrImage], 'ceo' => [(string) $this->ceo->id, $ceoImage]],
            array_map(fn (array $s) => [$s['signer_id'], $s['signature_image_id']], $snapshot['stamps']),
        );

        $html = app(PayslipBundle::class)->html(DB::table('hr_form_exports')->where('form_type', 'payslip')->get()->all());
        $this->assertStringContainsString('يوميات شهر', $html);
        $this->assertStringContainsString('Site-A', $html);
        $this->assertSame(2, substr_count($html, 'src="data:image/png;base64,'));
    }

    public function test_a_signer_with_no_image_leaves_that_line_blank(): void
    {
        $this->signature((string) $this->ceo->id);
        $snapshot = $this->issue($this->approve());

        $this->assertSame(['ceo'], array_keys($snapshot['stamps']));
        $html = app(PayslipBundle::class)->html(DB::table('hr_form_exports')->where('form_type', 'payslip')->get()->all());
        $this->assertSame(1, substr_count($html, 'src="data:image/png;base64,'));
        $this->assertStringContainsString('توقيع الموارد البشرية', $html);
    }
}
