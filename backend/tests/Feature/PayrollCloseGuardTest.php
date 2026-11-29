<?php

namespace Tests\Feature;

use App\Modules\Attendance\Domain\AttendanceRefusal;
use App\Modules\Attendance\Domain\AttendanceRefused;
use App\Modules\Attendance\Domain\Period;
use App\Modules\Attendance\Infrastructure\Eloquent\AttendanceLock;
use App\Modules\Attendance\Infrastructure\PeriodGuard;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Payroll\Domain\PayrollRefusal;
use App\Modules\Payroll\Domain\PayrollRefused;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollPeriod;
use App\Modules\Payroll\Infrastructure\PayrollGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class PayrollCloseGuardTest extends TestCase
{
    use RefreshDatabase;

    private function period(): Period
    {
        return new Period(EmployeeType::Engineer, '2026-09-26', '2026-10-25');
    }

    private function row(string $state): void
    {
        PayrollPeriod::create(['employee_type' => 'engineer', 'period_start' => '2026-09-26', 'period_end' => '2026-10-25', 'state' => $state]);
    }

    public function test_assert_open_passes_with_no_row_and_with_state_open(): void
    {
        PayrollGuard::assertOpen($this->period());
        $this->row('open');
        PayrollGuard::assertOpen($this->period());

        $this->assertFalse(PayrollGuard::isFrozen($this->period()));
    }

    public function test_assert_open_refuses_closed_and_approved_with_423_and_period_details(): void
    {
        foreach (['closed', 'approved'] as $state) {
            PayrollPeriod::query()->forceDelete();
            $this->row($state);
            try {
                PayrollGuard::assertOpen($this->period());
                $this->fail('expected a refusal');
            } catch (PayrollRefused $e) {
                $this->assertSame(423, $e->reason->status());
                $this->assertSame('payroll_period_closed', $e->reason->value);
                $this->assertSame('engineer 2026-09-26', $e->details[0]['message']);
                $this->assertSame('period', $e->details[0]['field']);
            }
        }
    }

    public function test_assert_locked_refuses_an_unlocked_period_with_422_period_not_locked(): void
    {
        try {
            PeriodGuard::assertLocked($this->period());
            $this->fail('expected a refusal');
        } catch (AttendanceRefused $e) {
            $this->assertSame(AttendanceRefusal::PeriodNotLocked, $e->reason);
            $this->assertSame(422, $e->reason->status());
        }
    }

    public function test_assert_locked_passes_when_locked(): void
    {
        AttendanceLock::create(['employee_type' => 'engineer', 'period_start' => '2026-09-26', 'period_end' => '2026-10-25', 'locked_at' => now()]);

        PeriodGuard::assertLocked($this->period());
        $this->assertTrue(PeriodGuard::isLocked($this->period()));
    }

    public function test_refusals_render_as_the_envelope_in_both_languages(): void
    {
        Route::get('/api/v1/_t', fn () => throw PayrollRefused::because(PayrollRefusal::PeriodClosed, [], [['field' => 'period', 'code' => 'payroll_period_closed', 'message' => 'engineer 2026-09-26']]));
        Route::get('/api/v1/_w', fn () => throw PayrollRefused::because(PayrollRefusal::WrongState));

        foreach (['ar', 'en'] as $lang) {
            $r = $this->getJson('/api/v1/_t', ['Accept-Language' => $lang])->assertStatus(423)->assertJsonPath('error.code', 'payroll_period_closed')
                ->assertJsonPath('error.details.0.message', 'engineer 2026-09-26');
            $this->assertNotSame('errors.payroll_period_closed', $r->json('error.message'));
            $r = $this->getJson('/api/v1/_w', ['Accept-Language' => $lang])->assertStatus(409)->assertJsonPath('error.code', 'payroll_wrong_state');
            $this->assertNotSame('errors.payroll_wrong_state', $r->json('error.message'));
        }
    }
}
