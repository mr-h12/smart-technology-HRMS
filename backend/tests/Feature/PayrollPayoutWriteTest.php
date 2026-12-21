<?php

namespace Tests\Feature;

use App\Modules\Attendance\Domain\Period;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Payroll\Application\PayrollClose;
use App\Modules\Payroll\Application\PayrollPayouts;
use App\Modules\Payroll\Application\PayrollSheet;
use App\Modules\Payroll\Domain\PayrollRefused;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollPayment;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollPeriod;
use App\Support\Database\ConcurrencyConflict;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\PayoutFixtures;
use Tests\TestCase;

/** Payout write side: record and cancel one payment (design 2026-11-28-payout). */
class PayrollPayoutWriteTest extends TestCase
{
    use PayoutFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->payoutSetUp();
    }

    private function payouts(): PayrollPayouts
    {
        return app(PayrollPayouts::class);
    }

    private function record(Period $p, string $id, string $amount, ?int $version = null, string $paidOn = '2026-11-05', string $method = 'cash', ?string $note = null): void
    {
        $this->payouts()->record($p, $version ?? $this->periodVersion($p), $id, $amount, $paidOn, $method, $note);
    }

    /** @return array<string, mixed> */
    private function block(Period $p, string $id): array
    {
        return collect(app(PayrollSheet::class)->sheet($p)['lines'])->first(fn (array $l) => $l['employee']['id'] === $id)['payout'];
    }

    private function refusal(callable $f): string
    {
        try {
            $f();
        } catch (PayrollRefused $e) {
            return $e->reason->value;
        }

        return 'none';
    }

    private function audit(string $event): object
    {
        return DB::table('audit_log')->where('event', $event)->sole();
    }

    public function test_record_on_an_approved_period_stores_the_payment_under_the_current_snapshot_and_audits(): void
    {
        [$p, $id] = $this->payoutPeriod();
        $this->record($p, $id, '400.5', note: 'first');

        $pay = PayrollPayment::sole();
        $this->assertSame([$id, '400.500000', '2026-11-05', 'cash', 'first', (string) auth()->id(), null], [$pay->employee_id, $pay->amount, $pay->paid_on->toDateString(), $pay->method, $pay->note, $pay->created_by, $pay->cancelled_at]);
        $this->assertSame(1, (int) DB::table('payroll_snapshots')->where('id', $pay->payroll_snapshot_id)->whereNull('stale_at')->value('number'));
        $row = $this->audit('PAYROLL_PAYMENT_RECORDED');
        $this->assertSame(['payroll_payments', $pay->id, null], [$row->entity_type, $row->entity_id, $row->old_values]);
        $expected = [
            'employee_id' => $id, 'payroll_period_id' => PayrollPeriod::sole()->id, 'snapshot_number' => '1',
            'amount' => '400.500000', 'paid_on' => '2026-11-05', 'method' => 'cash', 'note' => 'first',
        ];
        $actual = json_decode((string) $row->new_values, true);
        ksort($expected);
        ksort($actual);
        $this->assertSame($expected, $actual);
        $this->assertSame(2, PayrollPeriod::sole()->version);
    }

    public function test_record_refused_payroll_wrong_state_on_open_closed_and_no_row(): void
    {
        $p = Period::startingAt(EmployeeType::Engineer, '2026-09-26');
        $e = $this->employee('engineer');
        $this->assertSame('payroll_wrong_state', $this->refusal(fn () => $this->payouts()->record($p, null, $e, '1', '2026-11-05', 'cash', null)));

        [$p, $id] = $this->payoutPeriod();
        foreach (['open', 'closed'] as $state) {
            PayrollPeriod::query()->update(['state' => $state]);
            $this->assertSame('payroll_wrong_state', $this->refusal(fn () => $this->record($p, $id, '1')), $state);
        }
        $this->assertSame(0, PayrollPayment::count());
    }

    public function test_exact_full_payment_reads_paid_and_partial_reads_partial(): void
    {
        [$p, $id] = $this->payoutPeriod();
        $this->record($p, $id, '400');
        $this->assertSame(['partial', '600.000000'], [$this->block($p, $id)['status'], $this->block($p, $id)['remaining']]);
        $this->record($p, $id, '600');
        $this->assertSame(['paid', '0.000000'], [$this->block($p, $id)['status'], $this->block($p, $id)['remaining']]);
    }

    public function test_more_than_remaining_is_422_and_any_amount_on_a_paid_line_is_422(): void
    {
        [$p, $id] = $this->payoutPeriod();
        $this->assertSame('payment_exceeds_remaining', $this->refusal(fn () => $this->record($p, $id, '1000.01')));
        try {
            $this->record($p, $id, '1000.01');
        } catch (PayrollRefused $e) {
            $this->assertSame('employee_id='.$id.' remaining=1000.00', $e->details[0]['message']);
        }
        $this->record($p, $id, '1000');
        $this->assertSame('payment_exceeds_remaining', $this->refusal(fn () => $this->record($p, $id, '1000')));
        $this->assertSame('payment_exceeds_remaining', $this->refusal(fn () => $this->record($p, $id, '0.01')));
        $this->assertSame(1, PayrollPayment::count());
    }

    public function test_three_decimal_amount_is_refused(): void
    {
        [$p, $id] = $this->payoutPeriod();
        foreach (['1.001', '0', '-5', '0.00', 'abc', ''] as $bad) {
            try {
                $this->record($p, $id, $bad);
                $this->fail("accepted $bad");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('amount', $e->errors(), $bad);
            }
        }
        $this->assertSame(0, PayrollPayment::count());
    }

    public function test_amount_with_a_trailing_newline_is_refused(): void
    {
        [$p, $id] = $this->payoutPeriod();
        try {
            $this->record($p, $id, "10\n");
            $this->fail('accepted a trailing newline');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('amount', $e->errors());
        }
    }

    public function test_paid_on_edges(): void
    {
        [$p, $id] = $this->payoutPeriod('1000');
        $this->record($p, $id, '1', paidOn: '2026-11-05');
        $this->record($p, $id, '1', paidOn: '2026-09-26');
        foreach (['2026-11-06', '2026-09-25', '2026-13-01', 'soon'] as $bad) {
            try {
                $this->record($p, $id, '1', paidOn: $bad);
                $this->fail("accepted $bad");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('paid_on', $e->errors(), $bad);
            }
        }
        $this->assertSame(2, PayrollPayment::count());
    }

    public function test_method_outside_cash_and_bank_transfer_refused_and_note_optional(): void
    {
        [$p, $id] = $this->payoutPeriod();
        $this->record($p, $id, '1', method: 'bank_transfer');
        foreach ([['cheque', null, 'method'], ['cash', str_repeat('x', 501), 'note']] as [$method, $note, $field]) {
            try {
                $this->record($p, $id, '1', method: $method, note: $note);
                $this->fail($field);
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($field, $e->errors());
            }
        }
        $this->record($p, $id, '1', note: str_repeat('x', 500));
        $this->assertSame(2, PayrollPayment::count());
    }

    public function test_stale_version_on_record_is_conflict_and_a_page_from_before_a_reopen_is_stale(): void
    {
        [$p, $id] = $this->payoutPeriod();
        try {
            $this->payouts()->record($p, 1, $id, '1', '2026-11-05', 'cash', null);
            $this->fail('stale accepted');
        } catch (ConcurrencyConflict) {
            $this->assertSame(0, PayrollPayment::count());
        }
        $old = $this->periodVersion($p);
        app(PayrollClose::class)->reopen($p, $old, 'fixture');
        $this->expectException(ConcurrencyConflict::class);   // the state is now open, yet the stale page gets 409 conflict, not wrong_state
        $this->payouts()->record($p, $old, $id, '1', '2026-11-05', 'cash', null);
    }

    public function test_payment_made_after_reapproval_belongs_to_the_new_snapshot(): void
    {
        [$p, $id] = $this->payoutPeriod();
        $this->record($p, $id, '100');
        $this->reapprove($p, $id, '900');
        $this->record($p, $id, '200');

        $numbers = PayrollPayment::get()->map(fn ($r) => (int) DB::table('payroll_snapshots')->where('id', $r->payroll_snapshot_id)->value('number'))->sort()->values()->all();
        $this->assertSame([1, 2], $numbers);
        $audited = DB::table('audit_log')->where('event', 'PAYROLL_PAYMENT_RECORDED')->get()->map(fn ($r) => json_decode((string) $r->new_values, true)['snapshot_number'])->sort()->values()->all();
        $this->assertSame(['1', '2'], $audited);
    }

    public function test_record_on_a_synthetic_line_is_not_found(): void
    {
        [$p, $id, $ids] = $this->payoutPeriod('1000', 2);
        $this->record($p, $id, '100');
        $this->dropFromSheet($id);
        $close = app(PayrollClose::class);
        $close->reopen($p, $this->periodVersion($p), 'fixture');
        $close->close($p, $this->periodVersion($p));
        $close->approve($p, $this->periodVersion($p));

        $this->expectException(ModelNotFoundException::class);
        $this->record($p, $id, '1');
    }

    public function test_record_on_an_unknown_employee_is_not_found(): void
    {
        [$p] = $this->payoutPeriod();
        $this->expectException(ModelNotFoundException::class);
        $this->record($p, $this->employee('engineer'), '1');
    }

    private function recorded(Period $p, string $id, string $amount = '400'): PayrollPayment
    {
        $before = PayrollPayment::pluck('id')->all();
        $this->record($p, $id, $amount);

        return PayrollPayment::whereNotIn('id', $before)->sole();
    }

    public function test_cancel_requires_a_reason_keeps_the_row_recomputes_status_and_audits(): void
    {
        [$p, $id] = $this->payoutPeriod();
        $pay = $this->recorded($p, $id);
        foreach (['', '   ', str_repeat('x', 501)] as $bad) {
            try {
                $this->payouts()->cancel($p, $this->periodVersion($p), $pay->id, $bad);
                $this->fail('accepted');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('reason', $e->errors());
            }
        }
        $this->payouts()->cancel($p, $this->periodVersion($p), $pay->id, '  typo  ');

        $pay->refresh();
        $this->assertSame(['typo', (string) auth()->id()], [$pay->cancel_reason, $pay->cancelled_by]);
        $this->assertNotNull($pay->cancelled_at);
        $this->assertSame(['unpaid', '1000.000000'], [$this->block($p, $id)['status'], $this->block($p, $id)['remaining']]);
        $row = $this->audit('PAYROLL_PAYMENT_CANCELLED');
        $this->assertSame(['payroll_payments', $pay->id, ['cancelled_at' => null]], [$row->entity_type, $row->entity_id, json_decode((string) $row->old_values, true)]);
        $new = json_decode((string) $row->new_values, true);
        $this->assertSame(['cancel_reason', 'cancelled_at', 'cancelled_by'], collect($new)->keys()->sort()->values()->all());
        $this->assertSame([(string) auth()->id(), 'typo'], [$new['cancelled_by'], $new['cancel_reason']]);
        $this->assertSame(2, PayrollPeriod::sole()->version);
    }

    public function test_cancel_twice_is_payment_cancelled(): void
    {
        [$p, $id] = $this->payoutPeriod();
        $pay = $this->recorded($p, $id);
        $this->payouts()->cancel($p, $this->periodVersion($p), $pay->id, 'x');
        $this->assertSame('payment_cancelled', $this->refusal(fn () => $this->payouts()->cancel($p, $this->periodVersion($p), $pay->id, 'x')));
        $this->assertSame(1, DB::table('audit_log')->where('event', 'PAYROLL_PAYMENT_CANCELLED')->count());
    }

    public function test_cancel_allowed_on_open_and_closed_periods_and_for_a_synthetic_line_payment(): void
    {
        [$p, $id] = $this->payoutPeriod('1000', 2);
        $a = $this->recorded($p, $id, '100');
        $b = $this->recorded($p, $id, '200');
        PayrollPeriod::query()->update(['state' => 'closed']);
        $this->payouts()->cancel($p, $this->periodVersion($p), $a->id, 'closed ok');
        PayrollPeriod::query()->update(['state' => 'open']);
        $this->payouts()->cancel($p, $this->periodVersion($p), $b->id, 'open ok');

        $c = $this->recorded2($p, $id);
        $this->dropFromSheet($id);
        $close = app(PayrollClose::class);
        $close->reopen($p, $this->periodVersion($p), 'fixture');
        $close->close($p, $this->periodVersion($p));
        $close->approve($p, $this->periodVersion($p));
        $this->payouts()->cancel($p, $this->periodVersion($p), $c->id, 'synthetic ok');
        $this->assertSame(3, PayrollPayment::whereNotNull('cancelled_at')->count());
    }

    private function recorded2(Period $p, string $id): PayrollPayment
    {
        PayrollPeriod::query()->update(['state' => 'approved']);

        return $this->recorded($p, $id, '50');
    }

    public function test_stale_version_on_cancel_is_conflict(): void
    {
        [$p, $id] = $this->payoutPeriod();
        $pay = $this->recorded($p, $id);
        $this->expectException(ConcurrencyConflict::class);
        $this->payouts()->cancel($p, 1, $pay->id, 'x');
    }

    public function test_cancel_of_another_periods_payment_is_not_found(): void
    {
        [$p, $id] = $this->payoutPeriod();
        $pay = $this->recorded($p, $id);
        $other = Period::startingAt(EmployeeType::Engineer, '2026-10-26');
        PayrollPeriod::create(['employee_type' => 'engineer', 'period_start' => '2026-10-26', 'period_end' => '2026-11-25', 'state' => 'approved', 'version' => 2]);

        $this->expectException(ModelNotFoundException::class);
        $this->payouts()->cancel($other, 2, $pay->id, 'x');
    }

    public function test_reopen_withdraw_and_refuse_keep_every_payment(): void
    {
        [$p, $id] = $this->payoutPeriod();
        $this->record($p, $id, '100');
        $close = app(PayrollClose::class);
        $close->reopen($p, $this->periodVersion($p), 'r');
        $close->close($p, $this->periodVersion($p));
        $close->withdraw($p, $this->periodVersion($p), null);
        $close->close($p, $this->periodVersion($p));
        $close->refuse($p, $this->periodVersion($p), 'no');

        $this->assertSame(1, PayrollPayment::whereNull('cancelled_at')->count());
    }
}
