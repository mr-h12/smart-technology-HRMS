<?php

namespace Tests\Feature;

use App\Modules\Attendance\Application\AttendanceLocks;
use App\Modules\Attendance\Domain\Period;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Payroll\Application\PayrollClose;
use App\Modules\Payroll\Application\PayrollSheet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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
        $this->postJson('/api/v1/messages/payslips', ['group' => 'engineer', 'period_start' => self::START])->assertStatus(422)
            ->assertJsonPath('error.details.0.field', 'period_start');   // not approved yet
        $this->approve();
        $net = app(PayrollSheet::class)->employee($p, $sami)['components']['net']['final'];

        $this->getJson('/api/v1/messages/payslips/periods')->assertOk()
            ->assertJsonPath('data.items', [['group' => 'engineer', 'start' => self::START, 'end' => '2026-10-25']]);
        $res = $this->postJson('/api/v1/messages/payslips', ['group' => 'engineer', 'period_start' => self::START])->assertCreated()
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

        $this->postJson('/api/v1/messages/payslips', ['group' => 'engineer', 'period_start' => self::START])->assertCreated()
            ->assertJsonCount(0, 'data.sent')->assertJsonPath('data.skipped.0.reason', 'net_overridden');
    }

    public function test_only_hr_sends_payslips_and_a_payslip_is_never_a_hand_written_kind(): void
    {
        $id = $this->employee('engineer', '2026-01-01', ['phone' => '01001234567']);
        $this->postJson("/api/v1/employees/{$id}/messages", ['kind' => 'payslip', 'body' => 'نص'])->assertStatus(422);
        $this->postJson('/api/v1/messages/payslips', ['group' => 'engineer', 'period_start' => '2026-09-27'])->assertStatus(422);   // not a period start

        $this->signIn('ceo');
        $this->getJson('/api/v1/messages/payslips/periods')->assertForbidden();
        $this->postJson('/api/v1/messages/payslips', ['group' => 'engineer', 'period_start' => self::START])->assertForbidden();
        $this->actingAs($this->managerOf($this->workSite()), 'api');
        $this->postJson('/api/v1/messages/payslips', ['group' => 'engineer', 'period_start' => self::START])->assertForbidden();
    }
}
