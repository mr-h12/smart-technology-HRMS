<?php

namespace Tests\Feature;

use App\Modules\Attendance\Application\AttendanceLocks;
use App\Modules\Attendance\Domain\Period;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Payroll\Application\PayrollClose;
use App\Modules\Payroll\Domain\PayrollRefused;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollPeriod;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollSnapshot;
use App\Support\Database\ConcurrencyConflict;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/** PayrollClose transitions after close (design 2026-11-28, "Unit and states"). */
class PayrollTransitionsTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cairo('2026-11-05 10:00');
        $this->signIn('hr');
        $this->leaveTypes();
        $this->employee('engineer');
        app(AttendanceLocks::class)->lock($this->p()->group, $this->p()->start, true);
    }

    private function p(): Period
    {
        return Period::startingAt(EmployeeType::Engineer, '2026-09-26');
    }

    private function svc(): PayrollClose
    {
        return app(PayrollClose::class);
    }

    /** Drives a period to `$state` (open after one full cycle is `withdrawn`). */
    private function reach(string $state): void
    {
        match ($state) {
            'open' => null,
            'closed' => $this->svc()->close($this->p(), null),
            'approved' => [$this->svc()->close($this->p(), null), $this->svc()->approve($this->p(), 1)],
        };
    }

    private function act(string $transition, int $version): void
    {
        match ($transition) {
            'withdraw' => $this->svc()->withdraw($this->p(), $version, null),
            'approve' => $this->svc()->approve($this->p(), $version),
            'refuse' => $this->svc()->refuse($this->p(), $version, 'Fix the advances'),
            'reopen' => $this->svc()->reopen($this->p(), $version, 'Late correction'),
        };
    }

    /** @return array<string, array{string, string, string, string}> */
    public static function legal(): array
    {
        return [
            'withdraw' => ['withdraw', 'closed', 'open', 'withdrawn'],
            'approve' => ['approve', 'closed', 'approved', 'approved'],
            'refuse' => ['refuse', 'closed', 'open', 'refused'],
            'reopen' => ['reopen', 'approved', 'open', 'reopened'],
        ];
    }

    #[DataProvider('legal')]
    public function test_each_legal_transition_moves_state_bumps_version_and_audits(string $t, string $from, string $to, string $outcome): void
    {
        $this->reach($from);
        $version = PayrollPeriod::sole()->version;

        $this->act($t, $version);

        $period = PayrollPeriod::sole();
        $this->assertSame([$to, $version + 1], [$period->state, $period->version]);
        $this->assertSame($outcome, PayrollSnapshot::sole()->outcome);
        $row = DB::table('audit_log')->where('event', 'PAYROLL_PERIOD_'.strtoupper($outcome))->sole();
        $this->assertSame(['state' => $from, 'version' => $version], json_decode((string) $row->old_values, true));
        $new = json_decode((string) $row->new_values, true);
        $this->assertSame([$to, $version + 1, 1], [$new['state'], $new['version'], $new['number']]);
    }

    /** @return array<string, array{string, string}> every (state, transition) pair outside the table */
    public static function illegal(): array
    {
        $legal = ['closed' => ['withdraw', 'approve', 'refuse'], 'approved' => ['reopen']];
        $cases = [];
        foreach (['open', 'closed', 'approved'] as $state) {
            foreach (['withdraw', 'approve', 'refuse', 'reopen'] as $t) {
                if (! in_array($t, $legal[$state] ?? [], true)) {
                    $cases["$t from $state"] = [$state, $t];
                }
            }
        }

        return $cases;
    }

    #[DataProvider('illegal')]
    public function test_every_illegal_transition_is_wrong_state(string $state, string $t): void
    {
        $this->reach($state);
        $version = PayrollPeriod::first()?->version ?? 0;
        $before = [PayrollPeriod::count(), PayrollSnapshot::count(), DB::table('audit_log')->count()];

        try {
            $this->act($t, $version);
            $this->fail('expected a refusal');
        } catch (PayrollRefused $e) {
            $this->assertSame('payroll_wrong_state', $e->reason->value);
        }
        // Nothing written, and no period row is created by a transition other than close.
        $this->assertSame($before, [PayrollPeriod::count(), PayrollSnapshot::count(), DB::table('audit_log')->count()]);
    }

    public function test_withdraw_refuse_reopen_mark_the_snapshot_stale_and_keep_it(): void
    {
        $v = null;
        foreach (['withdraw', 'refuse', 'reopen'] as $i => $t) {
            $this->svc()->close($this->p(), $v);
            if ($t === 'reopen') {
                $this->svc()->approve($this->p(), PayrollPeriod::sole()->version);
            }
            $this->act($t, PayrollPeriod::sole()->version);
            $s = PayrollSnapshot::where('number', $i + 1)->sole();
            $this->assertNotNull($s->stale_at, $t);
            $this->assertSame((string) auth()->id(), $s->decided_by, $t);
            $this->assertNotNull($s->decided_at, $t);
            $v = PayrollPeriod::sole()->version;
        }
        $this->assertSame(3, PayrollSnapshot::count());
    }

    public function test_approve_keeps_the_snapshot_current_and_records_the_decider(): void
    {
        $this->reach('approved');

        $s = PayrollSnapshot::sole();
        $this->assertNull($s->stale_at);
        $this->assertSame([(string) auth()->id(), 'approved'], [$s->decided_by, $s->outcome]);
        $this->assertNotNull($s->decided_at);
    }

    public function test_second_close_after_reopen_writes_number_two_and_keeps_number_one(): void
    {
        $this->reach('approved');
        $this->svc()->reopen($this->p(), 2, 'Late correction');

        $this->svc()->close($this->p(), 3);

        $this->assertSame([1, 2], PayrollSnapshot::orderBy('number')->pluck('number')->all());
        $this->assertNotNull(PayrollSnapshot::where('number', 1)->sole()->stale_at);
        $this->assertNull(PayrollSnapshot::where('number', 2)->sole()->stale_at);
    }

    public function test_stale_version_on_each_transition_is_conflict(): void
    {
        $this->reach('closed');
        foreach (['withdraw', 'approve', 'refuse'] as $t) {
            try {
                $this->act($t, 0);
                $this->fail('expected a conflict');
            } catch (ConcurrencyConflict) {
                $this->assertSame('closed', PayrollPeriod::sole()->state);
            }
        }
        $this->svc()->approve($this->p(), 1);
        $this->expectException(ConcurrencyConflict::class);
        $this->act('reopen', 1);
    }

    public function test_reopen_from_approved_is_allowed(): void
    {
        $this->reach('approved');

        $this->svc()->reopen($this->p(), 2, 'Late correction');

        $this->assertSame('open', PayrollPeriod::sole()->state);
        $this->assertSame('Late correction', PayrollSnapshot::sole()->decision_reason);
    }

    public function test_audit_records_the_reason_for_refuse_and_reopen(): void
    {
        $this->reach('closed');
        $this->svc()->refuse($this->p(), 1, 'سلف غير مكتملة');
        $this->svc()->close($this->p(), 2);
        $this->svc()->approve($this->p(), 3);
        $this->svc()->reopen($this->p(), 4, 'Late correction');

        $new = fn (string $e): array => json_decode((string) DB::table('audit_log')->where('event', $e)->sole()->new_values, true);
        $this->assertSame('سلف غير مكتملة', $new('PAYROLL_PERIOD_REFUSED')['reason']);
        $this->assertSame('Late correction', $new('PAYROLL_PERIOD_REOPENED')['reason']);
        $this->assertSame(['net', 'line_count'], array_keys(array_intersect_key($new('PAYROLL_PERIOD_APPROVED'), ['net' => 1, 'line_count' => 1])));
    }

    public function test_withdraw_stores_an_optional_reason(): void
    {
        $this->reach('closed');
        $this->svc()->withdraw($this->p(), 1, 'Wrong site');

        $this->assertSame('Wrong site', PayrollSnapshot::sole()->decision_reason);
        $this->assertSame('Wrong site', json_decode((string) DB::table('audit_log')->where('event', 'PAYROLL_PERIOD_WITHDRAWN')->sole()->new_values, true)['reason']);
    }

    public function test_refuse_and_reopen_reject_a_blank_reason_in_the_service(): void
    {
        $this->reach('closed');
        foreach (['', '   '] as $blank) {
            try {
                $this->svc()->refuse($this->p(), 1, $blank);
                $this->fail('expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
            }
        }
        $this->svc()->approve($this->p(), 1);
        $this->expectException(InvalidArgumentException::class);
        $this->svc()->reopen($this->p(), 2, ' ');
    }
}
