<?php

namespace Tests\Feature;

use App\Modules\Payroll\Application\PayrollPayouts;
use App\Modules\Payroll\Domain\PayrollRefused;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollPayment;
use App\Modules\Payroll\Infrastructure\PayrollGuard;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\PayoutFixtures;
use Tests\TestCase;

/** Payout writes against transitions and against each other (design 2026-11-28-payout, "Locking"). */
class PayrollPayoutConcurrencyTest extends TestCase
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

    /**
     * Same sequencing approach as PayrollCloseConcurrencyTest: a blocking wait inside one PHP process would hang, so the contention is
     * shown by a second connection that cannot take the key (try-lock) or gives up on it (lock_timeout). Not truly parallel requests.
     */
    public function test_a_transition_waits_for_a_payment_and_a_payment_waits_for_a_transition(): void
    {
        [$p, $id] = $this->payoutPeriod();
        config(['database.connections.racer' => config('database.connections.'.config('database.default'))]);
        $racer = DB::connection('racer');
        $key = 'payroll:engineer:2026-09-26';
        try {
            // (a) a record holds the payroll key shared until its transaction ends: a transition (exclusive) cannot take it.
            $this->payouts()->record($p, $this->periodVersion($p), $id, '100', '2026-11-05', 'cash', null);
            $racer->beginTransaction();
            $this->assertFalse($racer->selectOne('select pg_try_advisory_xact_lock(hashtextextended(?, 0)) as ok', [$key])->ok, 'record, exclusive');
            $racer->rollBack();

            // the same for a cancel.
            $this->payouts()->cancel($p, $this->periodVersion($p), PayrollPayment::query()->value('id'), 'x');
            $racer->beginTransaction();
            $this->assertFalse($racer->selectOne('select pg_try_advisory_xact_lock(hashtextextended(?, 0)) as ok', [$key])->ok, 'cancel, exclusive');
            $racer->rollBack();
        } finally {
            if ($racer->transactionLevel() > 0) {
                $racer->rollBack();
            }
        }

        // (b) a transition holds the key exclusive here: a record and a cancel on the second connection cannot get past the shared lock.
        // The second connection cannot see this test's uncommitted rows, so reaching any later step would be a different error.
        PayrollGuard::exclusive($p);
        $racer->statement("set lock_timeout = '300ms'");
        $paymentId = PayrollPayment::query()->value('id');
        $version = $this->periodVersion($p);
        $main = config('database.default');
        DB::setDefaultConnection('racer');
        try {
            foreach ([
                'record' => fn () => $this->payouts()->record($p, $version, $id, '100', '2026-11-05', 'cash', null),
                'cancel' => fn () => $this->payouts()->cancel($p, $version, (string) $paymentId, 'x'),
            ] as $name => $write) {
                try {
                    $write();
                    $this->fail($name.' should have waited for the transition');
                } catch (QueryException $e) {
                    $this->assertSame('55P03', $e->getCode(), $name);
                }
                $this->assertSame(0, $racer->transactionLevel(), $name);
            }
        } finally {
            DB::setDefaultConnection($main);
            DB::purge('racer');
        }
    }

    /**
     * The row lock is what serialises payers on a real database. Rows of this test are uncommitted, so the second connection cannot see
     * the row to contend for it; instead the statement order of a record is asserted (shared key, row for update, then the insert) and the
     * overshoot refusal is shown on two payments to one line.
     */
    public function test_two_payments_to_one_line_cannot_exceed_the_remaining(): void
    {
        [$p, $id] = $this->payoutPeriod('1000.000000');
        $queries = [];
        DB::listen(function ($q) use (&$queries) {
            $queries[] = $q->sql;
        });
        $this->payouts()->record($p, $this->periodVersion($p), $id, '600', '2026-11-05', 'cash', null);
        $at = fn (string $needle) => collect($queries)->search(fn (string $s) => str_contains($s, $needle));
        $this->assertIsInt($at('pg_advisory_xact_lock_shared'));
        $this->assertIsInt($at('from "payroll_periods"'));
        $this->assertStringContainsString('for update', collect($queries)->first(fn (string $s) => str_contains($s, 'from "payroll_periods"') && str_contains($s, 'for update')) ?? '');
        $this->assertLessThan($at('for update'), $at('pg_advisory_xact_lock_shared'));
        $this->assertLessThan($at('insert into "payroll_payments"'), $at('for update'));

        try {
            $this->payouts()->record($p, $this->periodVersion($p), $id, '600', '2026-11-05', 'bank_transfer', null);
            $this->fail('expected payment_exceeds_remaining');
        } catch (PayrollRefused $e) {
            $this->assertSame('payment_exceeds_remaining', $e->reason->value);
        }
        $this->assertSame(1, PayrollPayment::whereNull('cancelled_at')->count());
        $this->payouts()->record($p, $this->periodVersion($p), $id, '400', '2026-11-05', 'cash', null);
        $this->assertSame(2, PayrollPayment::whereNull('cancelled_at')->count());
    }

    public function test_payments_do_not_bump_the_period_version(): void
    {
        [$p, $id] = $this->payoutPeriod();
        $v = $this->periodVersion($p);
        $this->payouts()->record($p, $v, $id, '100', '2026-11-05', 'cash', null);
        $this->payouts()->cancel($p, $v, PayrollPayment::query()->value('id'), 'x');
        $this->payouts()->recordBulk($p, $v, [$id], '2026-11-05', 'cash', null);
        $this->assertSame($v, $this->periodVersion($p));
    }

    public function test_two_payers_on_one_period_do_not_conflict_with_each_other(): void
    {
        [$p, , $ids] = $this->payoutPeriod('1000.000000', 2);
        $v = $this->periodVersion($p);
        // both payers read the same version before either writes
        $this->payouts()->record($p, $v, $ids[0], '1000', '2026-11-05', 'cash', null);
        $this->payouts()->record($p, $v, $ids[1], '1000', '2026-11-05', 'bank_transfer', null);
        $this->assertSame(2, PayrollPayment::whereNull('cancelled_at')->count());
    }
}
