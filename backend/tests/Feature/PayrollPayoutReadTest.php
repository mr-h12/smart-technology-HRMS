<?php

namespace Tests\Feature;

use App\Modules\Attendance\Domain\Period;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Payroll\Application\PayrollSheet;
use App\Modules\Payroll\Domain\Money;
use App\Modules\Payroll\Domain\PayrollAuditEvents;
use App\Modules\Payroll\Domain\PayrollRefusal;
use App\Modules\Payroll\Domain\PayrollRefused;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollPeriod;
use App\Modules\Payroll\Infrastructure\PayrollGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\PayoutFixtures;
use Tests\TestCase;

/** Payout read side and shared pieces (design 2026-11-28-payout). */
class PayrollPayoutReadTest extends TestCase
{
    use PayoutFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->payoutSetUp();
    }

    private function p(): Period
    {
        return Period::startingAt(EmployeeType::Engineer, '2026-09-26');
    }

    public function test_assert_approved_passes_only_when_approved(): void
    {
        $refused = function (): string {
            try {
                PayrollGuard::assertApproved($this->p());
            } catch (PayrollRefused $e) {
                return $e->reason->value;
            }

            return 'passed';
        };
        $this->assertSame('payroll_wrong_state', $refused());   // no row

        [$p] = $this->payoutPeriod();
        PayrollGuard::assertApproved($p);

        foreach (['open', 'closed'] as $state) {
            PayrollPeriod::query()->update(['state' => $state]);
            $this->assertSame('payroll_wrong_state', $refused(), $state);
        }
    }

    public function test_payout_period_fixture_is_approved_at_version_2_with_the_pinned_net(): void
    {
        [$p, $id] = $this->payoutPeriod('1234.500000');

        $this->assertSame(['approved', 2], [PayrollPeriod::sole()->state, PayrollPeriod::sole()->version]);
        $this->assertSame('1234.500000', app(PayrollSheet::class)->employee($p, $id)['components']['net']['final']);
    }

    public function test_reapprove_pins_the_new_net_and_approves_again(): void
    {
        [$p, $id] = $this->payoutPeriod();

        $this->reapprove($p, $id, '750.250000');

        $this->assertSame('approved', PayrollPeriod::sole()->state);
        $this->assertSame('750.250000', app(PayrollSheet::class)->employee($p, $id)['components']['net']['final']);
    }

    public function test_round2_is_half_up(): void
    {
        $this->assertSame('1000.01', Money::round2('1000.005'));
        $this->assertSame('999.99', Money::round2('999.994999'));
        $this->assertSame('0.00', Money::round2('0.004999'));
        $this->assertSame('-1.01', Money::round2('-1.005'));
    }

    public function test_new_refusals_render_422_and_409_in_both_languages(): void
    {
        Route::get('/api/v1/_e', fn () => throw PayrollRefused::because(PayrollRefusal::PaymentExceedsRemaining));
        Route::get('/api/v1/_c', fn () => throw PayrollRefused::because(PayrollRefusal::PaymentCancelled));

        foreach (['ar', 'en'] as $lang) {
            foreach ([['_e', 422, 'payment_exceeds_remaining'], ['_c', 409, 'payment_cancelled']] as [$path, $status, $code]) {
                $r = $this->getJson("/api/v1/$path", ['Accept-Language' => $lang])->assertStatus($status)->assertJsonPath('error.code', $code);
                $this->assertNotSame("errors.$code", $r->json('error.message'));
            }
        }
    }

    public function test_audit_event_names(): void
    {
        $this->assertSame(['PAYROLL_PAYMENT_RECORDED', 'PAYROLL_PAYMENT_CANCELLED'], [PayrollAuditEvents::PAYMENT_RECORDED, PayrollAuditEvents::PAYMENT_CANCELLED]);
    }
}
