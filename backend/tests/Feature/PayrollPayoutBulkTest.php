<?php

namespace Tests\Feature;

use App\Modules\Attendance\Domain\Period;
use App\Modules\Payroll\Application\PayrollClose;
use App\Modules\Payroll\Application\PayrollPayouts;
use App\Modules\Payroll\Domain\PayrollRefused;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollPayment;
use App\Support\Database\ConcurrencyConflict;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\PayoutFixtures;
use Tests\TestCase;

/** Payout bulk: pay every listed line's remaining in one transaction (design 2026-11-28-payout, "Bulk"). */
class PayrollPayoutBulkTest extends TestCase
{
    use PayoutFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->payoutSetUp();
    }

    /** @param  list<string>  $ids
     * @return list<array{employee_id: string, reason: 'nothing_remaining'}> */
    private function bulk(Period $p, array $ids, ?int $version = null, string $paidOn = '2026-11-05', string $method = 'bank_transfer', ?string $note = null): array
    {
        return app(PayrollPayouts::class)->recordBulk($p, $version ?? $this->periodVersion($p), $ids, $paidOn, $method, $note);
    }

    private function pay(Period $p, string $id, string $amount): void
    {
        app(PayrollPayouts::class)->record($p, $this->periodVersion($p), $id, $amount, '2026-11-05', 'cash', null);
    }

    public function test_bulk_pays_each_remaining_and_skips_paid_overpaid_and_zero_due_lines(): void
    {
        [$p, , [$partial, $paid, $over, $zero, $fresh]] = $this->payoutPeriod('1000.000000', 5);
        $this->pay($p, $partial, '400');
        $this->pay($p, $paid, '1000');
        $this->pay($p, $over, '1000');
        $this->reapprove($p, $over, '500');
        $this->reapprove($p, $zero, '0');

        $skipped = $this->bulk($p, [$partial, $paid, $over, $zero, $fresh], null, '2026-11-04', 'bank_transfer', 'batch');

        $this->assertSame([
            ['employee_id' => $paid, 'reason' => 'nothing_remaining'],
            ['employee_id' => $over, 'reason' => 'nothing_remaining'],
            ['employee_id' => $zero, 'reason' => 'nothing_remaining'],
        ], $skipped);
        $new = PayrollPayment::where('method', 'bank_transfer')->get()->pluck('amount', 'employee_id')->all();
        $this->assertSame([$partial => '600.000000', $fresh => '1000.000000'], $new);
        $this->assertSame(2, PayrollPayment::where(['paid_on' => '2026-11-04', 'note' => 'batch'])->count());
        $this->assertSame(2, DB::table('audit_log')->where('event', 'PAYROLL_PAYMENT_RECORDED')->where('new_values', 'like', '%batch%')->count());
    }

    public function test_bulk_with_an_unknown_employee_is_not_found_and_writes_nothing(): void
    {
        [$p, $id] = $this->payoutPeriod();

        try {
            $this->bulk($p, [$id, (string) Str::uuid()]);
            $this->fail('expected ModelNotFoundException');
        } catch (ModelNotFoundException) {
        }
        $this->assertSame(0, PayrollPayment::count());
        $this->assertSame(0, DB::table('audit_log')->where('event', 'PAYROLL_PAYMENT_RECORDED')->count());
    }

    public function test_bulk_refused_wrong_state_stale_version_or_bad_date_writes_nothing(): void
    {
        [$p, $id] = $this->payoutPeriod();
        $version = $this->periodVersion($p);
        $refused = function (callable $f): string {
            try {
                $f();
            } catch (PayrollRefused $e) {
                return $e->reason->value;
            } catch (ConcurrencyConflict) {
                return 'conflict';
            } catch (ValidationException) {
                return 'validation';
            }

            return 'none';
        };

        $this->assertSame('conflict', $refused(fn () => $this->bulk($p, [$id], $version + 1)));
        $this->assertSame('validation', $refused(fn () => $this->bulk($p, [$id], null, '2026-11-06')));
        $this->assertSame('validation', $refused(fn () => $this->bulk($p, [$id], null, '2026-09-25')));
        $this->assertSame('validation', $refused(fn () => $this->bulk($p, [$id], null, '2026-11-05', 'card')));
        $this->assertSame('validation', $refused(fn () => $this->bulk($p, [$id], null, '2026-11-05', 'cash', str_repeat('x', 501))));
        app(PayrollClose::class)->reopen($p, $version, 'fixture');
        $this->assertSame('payroll_wrong_state', $refused(fn () => $this->bulk($p, [$id])));
        $this->assertSame(0, PayrollPayment::count());
        $this->assertSame(0, DB::table('audit_log')->where('event', 'PAYROLL_PAYMENT_RECORDED')->count());
    }

    public function test_bulk_of_40_employees_writes_40_audit_rows(): void
    {
        [$p, , $ids] = $this->payoutPeriod('1000.000000', 40);

        $this->assertSame([], $this->bulk($p, $ids));
        $this->assertSame(40, PayrollPayment::count());
        $this->assertSame(40, DB::table('audit_log')->where('event', 'PAYROLL_PAYMENT_RECORDED')->count());
    }

    public function test_a_second_identical_bulk_skips_every_line(): void
    {
        [$p, , $ids] = $this->payoutPeriod('1000.000000', 3);
        $this->bulk($p, $ids);

        $this->assertSame(array_map(fn (string $id) => ['employee_id' => $id, 'reason' => 'nothing_remaining'], $ids), $this->bulk($p, $ids));
        $this->assertSame(3, PayrollPayment::count());
    }

    public function test_duplicate_ids_are_paid_once(): void
    {
        [$p, $id] = $this->payoutPeriod();

        $this->assertSame([], $this->bulk($p, [$id, $id]));
        $this->assertSame(['1000.000000'], PayrollPayment::pluck('amount')->all());
    }
}
