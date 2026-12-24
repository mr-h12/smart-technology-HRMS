<?php

namespace Tests\Feature;

use App\Modules\Attendance\Domain\Period;
use App\Modules\Payroll\Application\PayrollClose;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\PayoutFixtures;
use Tests\ReopenedPayroll;
use Tests\TestCase;

/** The payout API (design 2026-11-28-payout, "API" and "Permissions"). */
class PayrollPayoutApiTest extends TestCase
{
    use PayoutFixtures;
    use RefreshDatabase;

    private const URL = '/api/v1/payroll/engineer/2026-09-26';

    protected function setUp(): void
    {
        parent::setUp();
        $this->payoutSetUp();
    }

    private function as(string $role): void
    {
        $this->actingAs($this->makeUser($role), 'api');
    }

    /** @return array<string, mixed> */
    private function body(Period $p, string $id, string $amount = '100'): array
    {
        return ['idempotency_key' => fake()->uuid(), 'version' => $this->periodVersion($p), 'employee_id' => $id, 'amount' => $amount, 'paid_on' => '2026-11-05', 'method' => 'cash'];
    }

    /** @return array<string, mixed> */
    private function line(string $id): array
    {
        return collect($this->getJson(self::URL)->json('data.lines'))->first(fn (array $l) => $l['employee']['id'] === $id)['payout'];
    }

    public function test_each_route_403s_without_pay_and_for_a_site_manager(): void
    {
        [$p, $id] = $this->payoutPeriod();
        $pay = $this->postJson(self::URL.'/payments', $this->body($p, $id))->assertOk()->json('data.lines.0.payout.payments.0.id');
        $routes = [
            '/payments' => $this->body($p, $id),
            '/payments/bulk' => ['version' => 2, 'employee_ids' => [$id], 'paid_on' => '2026-11-05', 'method' => 'cash'],
            "/payments/$pay/cancel" => ['version' => 2, 'reason' => 'x'],
        ];
        $this->as('ceo');
        foreach ($routes as $path => $body) {
            $this->postJson(self::URL.$path, $body)->assertForbidden();
        }
        $this->actingAs($this->managerOf($this->workSite()), 'api');
        foreach ($routes as $path => $body) {
            $this->postJson(self::URL.$path, $body)->assertForbidden()->assertJsonPath('error.code', 'permission_denied');
        }
    }

    public function test_a_repeated_key_pays_once(): void
    {
        [$p, $id] = $this->payoutPeriod();
        $body = $this->body($p, $id, '100');
        $this->postJson(self::URL.'/payments', $body)->assertOk();
        $retry = ['version' => $this->periodVersion($p)] + $body;
        $this->postJson(self::URL.'/payments', $retry)->assertOk()->assertJsonCount(1, 'data.lines.0.payout.payments')->assertJsonPath('data.lines.0.payout.paid', '100.000000');
        $this->postJson(self::URL.'/payments', ['amount' => '50'] + $retry)->assertStatus(409)->assertJsonPath('error.code', 'concurrency_conflict');
        $this->postJson(self::URL.'/payments', ['idempotency_key' => 'x'] + $retry)->assertStatus(422);
        $this->postJson(self::URL.'/payments', $this->body($p, $id, '100'))->assertOk()->assertJsonCount(2, 'data.lines.0.payout.payments');
    }

    public function test_ceo_reads_payout_columns_on_get(): void
    {
        [$p, $id] = $this->payoutPeriod();
        $this->as('ceo');
        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.lines.0.payout.status', 'unpaid')->assertJsonPath('data.payout.lines_unpaid', 1);
    }

    public function test_record_returns_the_sheet_with_payout_partial(): void
    {
        [$p, $id] = $this->payoutPeriod();
        $this->postJson(self::URL.'/payments', $this->body($p, $id, '100.5') + ['note' => 'مرتب'])->assertOk()
            ->assertJsonPath('data.lines.0.payout.status', 'partial')
            ->assertJsonPath('data.lines.0.payout.paid', '100.500000')
            ->assertJsonPath('data.lines.0.payout.remaining', '899.500000')
            ->assertJsonPath('data.lines.0.payout.payments.0.note', 'مرتب');
    }

    public function test_bulk_returns_the_sheet_and_meta_skipped(): void
    {
        [$p, $first, $ids] = $this->payoutPeriod('1000', 2);
        $this->postJson(self::URL.'/payments', $this->body($p, $first, '1000'))->assertOk();
        $this->postJson(self::URL.'/payments/bulk', ['version' => $this->periodVersion($p), 'employee_ids' => $ids, 'paid_on' => '2026-11-05', 'method' => 'bank_transfer'])
            ->assertOk()
            ->assertJsonPath('meta.skipped', [['employee_id' => $first, 'reason' => 'nothing_remaining']])
            ->assertJsonPath('data.payout.paid', '2000.000000')->assertJsonPath('data.payout.by_method.bank_transfer', '1000.000000');
        $this->postJson(self::URL.'/payments/bulk', ['version' => $this->periodVersion($p), 'employee_ids' => [], 'paid_on' => '2026-11-05', 'method' => 'cash'])->assertStatus(422);
    }

    public function test_amount_validation(): void
    {
        [$p, $id] = $this->payoutPeriod();
        $this->postJson(self::URL.'/payments', $this->body($p, $id, '100.5'))->assertOk();
        foreach (['100.505', '0', '0.00', '-5', 'abc', '1e2'] as $bad) {
            $this->postJson(self::URL.'/payments', $this->body($p, $id, $bad))->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
        }
        $this->postJson(self::URL.'/payments', ['amount' => null] + $this->body($p, $id))->assertStatus(422);
        $missing = $this->body($p, $id);
        unset($missing['amount']);
        $this->postJson(self::URL.'/payments', $missing)->assertStatus(422);
        // A JSON number is not a string: refused, like every money field in this API.
        $this->postJson(self::URL.'/payments', ['amount' => 100.5] + $this->body($p, $id))->assertStatus(422);
        $this->postJson(self::URL.'/payments', ['method' => 'cheque'] + $this->body($p, $id))->assertStatus(422);
        $this->postJson(self::URL.'/payments', ['employee_id' => 'nope'] + $this->body($p, $id))->assertStatus(422);
    }

    public function test_note_500_ok_501_422(): void
    {
        [$p, $id] = $this->payoutPeriod();
        $this->postJson(self::URL.'/payments', $this->body($p, $id) + ['note' => str_repeat('خ', 501)])->assertStatus(422);
        $this->postJson(self::URL.'/payments', $this->body($p, $id) + ['note' => str_repeat('خ', 500)])->assertOk();
    }

    public function test_cancel_without_reason_422_and_blank_422(): void
    {
        [$p, $id] = $this->payoutPeriod();
        $pay = $this->postJson(self::URL.'/payments', $this->body($p, $id))->json('data.lines.0.payout.payments.0.id');
        $v = $this->periodVersion($p);
        $this->postJson(self::URL."/payments/$pay/cancel", ['version' => $v])->assertStatus(422);
        foreach (['', '   ', str_repeat('خ', 501)] as $bad) {
            $this->postJson(self::URL."/payments/$pay/cancel", ['version' => $v, 'reason' => $bad])->assertStatus(422);
        }
        $this->postJson(self::URL."/payments/$pay/cancel", ['reason' => 'x'])->assertStatus(422);   // `version` must be present
        $this->postJson(self::URL."/payments/$pay/cancel", ['version' => $v, 'reason' => 'خطأ'])->assertOk()
            ->assertJsonPath('data.lines.0.payout.status', 'unpaid');
    }

    public function test_error_codes_over_http(): void
    {
        [$p, $id, $ids] = $this->payoutPeriod('1000', 2);
        $v = $this->periodVersion($p);
        $this->postJson(self::URL.'/payments', ['version' => $v + 5] + $this->body($p, $id))->assertStatus(409)->assertJsonPath('error.code', 'concurrency_conflict');
        $this->postJson(self::URL.'/payments', $this->body($p, $id, '1000.01'))->assertStatus(422)->assertJsonPath('error.code', 'payment_exceeds_remaining');
        $this->postJson(self::URL.'/payments', ['employee_id' => (string) Str::uuid()] + $this->body($p, $id))->assertNotFound();
        $this->postJson(self::URL.'/payments/bulk', ['version' => $v, 'employee_ids' => [$id, (string) Str::uuid()], 'paid_on' => '2026-11-05', 'method' => 'cash'])->assertNotFound();
        $this->postJson(self::URL.'/payments/'.Str::uuid().'/cancel', ['version' => $v, 'reason' => 'x'])->assertNotFound();
        $this->postJson(self::URL.'/payments/not-a-uuid/cancel', ['version' => $v, 'reason' => 'x'])->assertNotFound();

        $pay = $this->postJson(self::URL.'/payments', $this->body($p, $id))->json('data.lines.0.payout.payments.0.id');
        $this->postJson(self::URL."/payments/$pay/cancel", ['version' => $v, 'reason' => 'x'])->assertOk();
        $this->postJson(self::URL."/payments/$pay/cancel", ['version' => $v, 'reason' => 'x'])->assertStatus(409)->assertJsonPath('error.code', 'payment_cancelled');

        // A synthetic line (left the sheet) is 404 to pay.
        $this->dropFromSheet($id);
        $close = app(PayrollClose::class);
        ReopenedPayroll::of($p);
        $close->close($p, $this->periodVersion($p));
        $close->approve($p, $this->periodVersion($p));
        $this->postJson(self::URL.'/payments', $this->body($p, $id))->assertNotFound();
        // Not approved: refused. The period reopened, so wrong state.
        ReopenedPayroll::of($p);
        $this->postJson(self::URL.'/payments', $this->body($p, $ids[1]))->assertStatus(409)->assertJsonPath('error.code', 'payroll_wrong_state');
    }

    public function test_unknown_group_422(): void
    {
        $this->postJson('/api/v1/payroll/nobody/2026-09-26/payments', ['version' => null])->assertStatus(422);
        $this->postJson('/api/v1/payroll/engineer/2026-09-27/payments', ['version' => null])->assertStatus(422);
    }

    public function test_full_cycle_over_http(): void
    {
        [$p, $id] = $this->payoutPeriod('1000');
        $this->postJson(self::URL.'/payments', $this->body($p, $id, '400'))->assertOk();
        $this->reapprove($p, $id, '1200');
        $line = $this->line($id);
        $this->assertSame(['partial', '800.000000', true], [$line['status'], $line['remaining'], $line['has_difference']]);
        $this->postJson(self::URL.'/payments', $this->body($p, $id, '800'))->assertOk();
        $line = $this->line($id);
        $this->assertSame(['paid', false], [$line['status'], $line['has_difference']]);
    }
}
