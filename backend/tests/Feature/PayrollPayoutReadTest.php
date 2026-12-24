<?php

namespace Tests\Feature;

use App\Modules\Attendance\Domain\Period;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Employees\Infrastructure\Eloquent\Employee;
use App\Modules\Payroll\Application\PayrollClose;
use App\Modules\Payroll\Application\PayrollSheet;
use App\Modules\Payroll\Domain\Money;
use App\Modules\Payroll\Domain\PayrollAuditEvents;
use App\Modules\Payroll\Domain\PayrollRefusal;
use App\Modules\Payroll\Domain\PayrollRefused;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollPayment;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollPeriod;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollSnapshot;
use App\Modules\Payroll\Infrastructure\PayrollGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\PayoutFixtures;
use Tests\ReopenedPayroll;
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

    /** A payment row made under the given snapshot number (default: the current one). */
    private function pay(Period $p, string $employeeId, string $amount, ?int $snapshot = null, bool $cancelled = false, string $method = 'cash'): PayrollPayment
    {
        $period = PayrollPeriod::where(['employee_type' => $p->group->value, 'period_start' => $p->start])->firstOrFail();
        $snap = PayrollSnapshot::where('payroll_period_id', $period->getKey())
            ->when($snapshot === null, fn ($q) => $q->whereNull('stale_at'), fn ($q) => $q->where('number', $snapshot))->firstOrFail();

        return PayrollPayment::create([
            'payroll_period_id' => $period->getKey(), 'employee_id' => $employeeId, 'payroll_snapshot_id' => $snap->getKey(),
            'amount' => $amount, 'paid_on' => '2026-11-05', 'method' => $method,
            ...($cancelled ? ['cancelled_at' => now(), 'cancelled_by' => auth()->id(), 'cancel_reason' => 'wrong'] : []),
        ]);
    }

    /** @return array<string, mixed> the employee's payout block on the sheet */
    private function payout(Period $p, string $employeeId): array
    {
        foreach (app(PayrollSheet::class)->sheet($p)['lines'] as $line) {
            if ($line['employee']['id'] === $employeeId) {
                return $line['payout'];
            }
        }
        $this->fail('line not on the sheet');
    }

    /** @return array<string, mixed> */
    private function block(Period $p): array
    {
        return app(PayrollSheet::class)->sheet($p)['payout'];
    }

    public function test_status_unpaid_partial_paid_overpaid(): void
    {
        [$p, $id] = $this->payoutPeriod();

        $o = $this->payout($p, $id);
        $this->assertSame(['1000.000000', '0.000000', '1000.000000', '0.000000', 'unpaid', false], [$o['due'], $o['paid'], $o['remaining'], $o['overpaid'], $o['status'], $o['has_difference']]);

        $a = $this->pay($p, $id, '400');
        $o = $this->payout($p, $id);
        $this->assertSame(['partial', '400.000000', '600.000000', '0.000000'], [$o['status'], $o['paid'], $o['remaining'], $o['overpaid']]);

        $this->pay($p, $id, '600');
        $o = $this->payout($p, $id);
        $this->assertSame(['paid', '1000.000000', '0.000000', '0.000000'], [$o['status'], $o['paid'], $o['remaining'], $o['overpaid']]);

        $this->pay($p, $id, '200');
        $o = $this->payout($p, $id);
        $this->assertSame(['overpaid', '1200.000000', '0.000000', '200.000000'], [$o['status'], $o['paid'], $o['remaining'], $o['overpaid']]);
        $this->assertCount(3, $o['payments']);
        $this->assertNotNull($a);
    }

    public function test_due_rounds_half_up_and_paying_it_reads_paid(): void
    {
        [$p, $id] = $this->payoutPeriod('1000.005000');

        $this->assertSame('1000.010000', $this->payout($p, $id)['due']);
        $this->pay($p, $id, '1000.01');
        $o = $this->payout($p, $id);
        $this->assertSame(['paid', '0.000000'], [$o['status'], $o['remaining']]);
    }

    public function test_999_994999_owes_999_99(): void
    {
        [$p, $id] = $this->payoutPeriod('999.994999');

        $this->assertSame('999.990000', $this->payout($p, $id)['due']);
        $this->pay($p, $id, '999.99');
        $this->assertSame('paid', $this->payout($p, $id)['status']);
    }

    public function test_negative_net_owes_nothing_and_reads_paid(): void
    {
        // A close refuses a negative net since 2026-12-24; a period closed before that can still hold one.
        [$p, $id] = $this->payoutPeriod();
        $snapshot = PayrollSnapshot::sole();
        $data = $snapshot->data;
        $data['lines'][0]['components']['net']['final'] = '-250.000000';
        $snapshot->update(['data' => $data]);

        $o = $this->payout($p, $id);
        $this->assertSame(['0.000000', '0.000000', 'paid'], [$o['due'], $o['remaining'], $o['status']]);
    }

    public function test_cancelled_payments_are_listed_and_never_counted(): void
    {
        [$p, $id] = $this->payoutPeriod();
        $this->pay($p, $id, '300');
        $this->pay($p, $id, '500', cancelled: true);

        $o = $this->payout($p, $id);
        $this->assertSame(['300.000000', '700.000000', 'partial'], [$o['paid'], $o['remaining'], $o['status']]);
        $this->assertCount(2, $o['payments']);
        $cancelled = collect($o['payments'])->firstWhere('amount', '500.000000');
        $this->assertNotNull($cancelled['cancelled_at']);
        $this->assertSame('wrong', $cancelled['cancel_reason']);
        $this->assertSame(['id' => auth()->id(), 'name' => auth()->user()->name], $cancelled['cancelled_by']);
        $this->assertSame($cancelled['cancelled_by'], $cancelled['created_by']);
        $this->assertSame(['2026-11-05', 'cash', null, 1], [$cancelled['paid_on'], $cancelled['method'], $cancelled['note'], $cancelled['snapshot_number']]);
        $this->assertNull(collect($o['payments'])->firstWhere('amount', '300.000000')['cancelled_by']);
    }

    public function test_open_and_closed_periods_show_paid_and_list_only(): void
    {
        [$p, $id] = $this->payoutPeriod();
        $this->pay($p, $id, '400');

        foreach (['closed', 'open'] as $state) {
            PayrollPeriod::query()->update(['state' => $state]);
            $o = $this->payout($p, $id);
            $this->assertSame(['400.000000', null, null, null, null, false], [$o['paid'], $o['due'], $o['remaining'], $o['overpaid'], $o['status'], $o['has_difference']], $state);
            $this->assertCount(1, $o['payments']);

            $b = $this->block($p);
            $this->assertSame(['400.000000', null, null, null, null, null, null], [$b['paid'], $b['due'], $b['remaining'], $b['overpaid'], $b['lines_unpaid'], $b['lines_partial'], $b['lines_difference']], $state);
            $this->assertSame(['cash' => '400.000000', 'bank_transfer' => '0.000000'], $b['by_method']);
        }
    }

    public function test_has_difference_only_when_a_snapshot_earlier_than_the_payment_had_another_due(): void
    {
        [$p, $id] = $this->payoutPeriod('100.000000');
        $this->pay($p, $id, '100', snapshot: 1);
        $this->reapprove($p, $id, '120.000000');
        $o = $this->payout($p, $id);
        $this->assertSame(['partial', '20.000000', true], [$o['status'], $o['remaining'], $o['has_difference']]);

        // Paying the difference under the new snapshot settles it: paid, no marker.
        $this->pay($p, $id, '20');
        $o = $this->payout($p, $id);
        $this->assertSame(['paid', false], [$o['status'], $o['has_difference']]);
    }

    public function test_a_partial_under_an_unchanged_net_is_not_a_difference(): void
    {
        [$p, $id] = $this->payoutPeriod('100.000000');
        $this->pay($p, $id, '40', snapshot: 1);
        $this->reapprove($p, $id, '100.000000');

        $o = $this->payout($p, $id);
        $this->assertSame(['partial', '60.000000', false], [$o['status'], $o['remaining'], $o['has_difference']]);
    }

    public function test_a_lower_net_after_payment_reads_overpaid_with_difference(): void
    {
        [$p, $id] = $this->payoutPeriod('100.000000');
        $this->pay($p, $id, '100', snapshot: 1);
        $this->reapprove($p, $id, '80.000000');

        $o = $this->payout($p, $id);
        $this->assertSame(['overpaid', '20.000000', true], [$o['status'], $o['overpaid'], $o['has_difference']]);
    }

    public function test_a_payment_made_under_the_current_snapshot_after_the_change_is_not_a_difference(): void
    {
        [$p, $id] = $this->payoutPeriod('100.000000');
        $this->reapprove($p, $id, '120.000000');
        $this->pay($p, $id, '120');

        $o = $this->payout($p, $id);
        $this->assertSame(['paid', false], [$o['status'], $o['has_difference']]);
    }

    public function test_employee_dropped_from_the_new_snapshot_is_a_synthetic_overpaid_line(): void
    {
        [$p, $kept, [, $dropped]] = $this->payoutPeriod('100.000000', 2);
        $this->pay($p, $dropped, '60', snapshot: 1);
        $this->pay($p, $dropped, '10', snapshot: 1, cancelled: true);
        $close = app(PayrollClose::class);
        ReopenedPayroll::of($p);
        $this->dropFromSheet($dropped);
        $close->close($p, $this->periodVersion($p));
        $close->approve($p, $this->periodVersion($p));

        $sheet = app(PayrollSheet::class)->sheet($p);
        $this->assertCount(2, $sheet['lines']);
        $this->assertSame($kept, $sheet['lines'][0]['employee']['id']);
        $this->assertArrayNotHasKey('not_in_sheet', $sheet['lines'][0]);
        $line = $sheet['lines'][1];
        $this->assertSame($dropped, $line['employee']['id']);
        $this->assertTrue($line['not_in_sheet']);
        $this->assertArrayNotHasKey('components', $line);
        $this->assertSame(['code', 'id', 'name_ar', 'name_en'], collect($line['employee'])->keys()->sort()->values()->all());
        $o = $line['payout'];
        $this->assertSame(['0.000000', '60.000000', '0.000000', '60.000000', 'overpaid', true], [$o['due'], $o['paid'], $o['remaining'], $o['overpaid'], $o['status'], $o['has_difference']]);
        $this->assertCount(2, $o['payments']);

        $b = $sheet['payout'];
        $this->assertSame(['100.000000', '60.000000', '100.000000', '60.000000'], [$b['due'], $b['paid'], $b['remaining'], $b['overpaid']]);
        $this->assertSame(1, $b['lines_unpaid']);
        $this->assertSame(1, $b['lines_difference']);
        $this->assertSame(1, PayrollSnapshot::whereNull('stale_at')->firstOrFail()->data['line_count']);
    }

    public function test_synthetic_line_of_a_deleted_employee_keeps_the_real_code_and_name(): void
    {
        [$p, , [, $dropped]] = $this->payoutPeriod('100.000000', 2);
        $this->pay($p, $dropped, '60', snapshot: 1);
        $close = app(PayrollClose::class);
        ReopenedPayroll::of($p);
        $this->dropFromSheet($dropped);
        $close->close($p, $this->periodVersion($p));
        $close->approve($p, $this->periodVersion($p));
        $e = Employee::findOrFail($dropped);
        $e->delete();

        $line = app(PayrollSheet::class)->sheet($p)['lines'][1];
        $this->assertTrue($line['not_in_sheet']);
        $this->assertSame([$e->code, $e->name_ar], [$line['employee']['code'], $line['employee']['name_ar']]);
        $this->assertNotSame('', $line['employee']['name_ar']);
    }

    public function test_synthetic_line_is_listed_outside_approved_with_null_payout_fields(): void
    {
        [$p, , [, $dropped]] = $this->payoutPeriod('100.000000', 2);
        $this->pay($p, $dropped, '60', snapshot: 1);
        ReopenedPayroll::of($p);
        $this->dropFromSheet($dropped);

        $line = app(PayrollSheet::class)->sheet($p)['lines'];
        $synthetic = collect($line)->firstWhere('not_in_sheet', true);
        $this->assertSame($dropped, $synthetic['employee']['id']);
        $this->assertSame(['60.000000', null, null, null, false], [$synthetic['payout']['paid'], $synthetic['payout']['due'], $synthetic['payout']['overpaid'], $synthetic['payout']['status'], $synthetic['payout']['has_difference']]);
    }

    public function test_sheet_block_totals_by_method_and_line_counts(): void
    {
        [$p, , [$a, $b, $c]] = $this->payoutPeriod('100.000000', 3);
        $this->pay($p, $a, '100');                          // paid
        $this->pay($p, $b, '30', method: 'bank_transfer');  // partial
        $this->pay($p, $b, '5');                            // partial, cash
        $this->pay($p, $c, '9', cancelled: true);           // unpaid, cancelled payment ignored

        $block = $this->block($p);
        $this->assertSame([
            'due' => '300.000000', 'paid' => '135.000000', 'remaining' => '165.000000', 'overpaid' => '0.000000',
            'by_method' => ['cash' => '105.000000', 'bank_transfer' => '30.000000'],
            'lines_unpaid' => 1, 'lines_partial' => 1, 'lines_difference' => 0,
        ], $block);
    }

    public function test_employee_endpoint_carries_payout(): void
    {
        [$p, $id] = $this->payoutPeriod();
        $this->pay($p, $id, '250');

        $o = app(PayrollSheet::class)->employee($p, $id)['payout'];
        $this->assertSame(['partial', '750.000000', '250.000000'], [$o['status'], $o['remaining'], $o['paid']]);

        $r = $this->getJson("/api/v1/payroll/engineer/{$p->start}/employees/{$id}")->assertOk();
        $this->assertSame('partial', $r->json('data.payout.status'));
        $this->assertSame('1000.000000', $r->json('data.payout.due'));
    }

    public function test_no_n_plus_one(): void
    {
        [$p, , $ids] = $this->payoutPeriod('100.000000', 3);
        foreach ($ids as $id) {
            $this->pay($p, $id, '10');
        }

        $queries = [];
        DB::listen(function ($q) use (&$queries): void {
            $queries[] = $q->sql;
        });
        app(PayrollSheet::class)->sheet($p);

        $this->assertCount(1, array_filter($queries, fn (string $sql) => str_contains($sql, 'payroll_payments')));
    }

    /** The payout block adds keys only: the lines' components and the column totals are what PayrollOctoberTest (unedited, run apart) pins. */
    public function test_october_totals_unchanged(): void
    {
        [$p, $id] = $this->payoutPeriod('315451.000000');

        $sheet = app(PayrollSheet::class)->sheet($p);
        $this->assertSame('315451.000000', $sheet['totals']['net']);
        $this->assertArrayHasKey('payout', $sheet);
        $this->assertSame('315451.000000', $this->payout($p, $id)['due']);
    }
}
