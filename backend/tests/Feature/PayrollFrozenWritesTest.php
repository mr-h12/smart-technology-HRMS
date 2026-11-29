<?php

namespace Tests\Feature;

use App\Modules\Attendance\Application\AttendanceLocks;
use App\Modules\Attendance\Domain\Period;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Payroll\Application\PayrollClose;
use App\Modules\Payroll\Infrastructure\Eloquent\EmployeeAdvance;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollOverride;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollPeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/** Entry and override writes are refused while the period is closed or approved (design 2026-11-28, "Write guards"). */
class PayrollFrozenWritesTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    private const OCTOBER = '/api/v1/payroll/office/2026-10-01/employees/';

    protected function setUp(): void
    {
        parent::setUp();
        $this->cairo('2026-12-05 10:00');
        $this->signIn('hr');
        $this->leaveTypes();
    }

    private function period(string $start = '2026-10-01', EmployeeType $type = EmployeeType::Office): Period
    {
        return Period::startingAt($type, $start);
    }

    /** Locks the attendance period and closes (and approves) its payroll. */
    private function freeze(Period $p, bool $approve = false): void
    {
        app(AttendanceLocks::class)->lock($p->group, $p->start, true);
        app(PayrollClose::class)->close($p, null);
        $approve && app(PayrollClose::class)->approve($p, PayrollPeriod::sole()->version);
    }

    private function refusedClosed(TestResponse $r, string $period = 'office 2026-10-01'): void
    {
        $r->assertStatus(423)->assertJsonPath('error.code', 'payroll_period_closed')->assertJsonPath('error.details.0.message', $period);
    }

    /** @return array<string, array{bool}> */
    public static function frozen(): array
    {
        return ['closed' => [false], 'approved' => [true]];
    }

    #[DataProvider('frozen')]
    public function test_entry_put_is_423_payroll_period_closed_while_closed_and_while_approved(bool $approve): void
    {
        $e = $this->employee('office');
        $this->freeze($this->period(), $approve);

        $this->refusedClosed($this->putJson(self::OCTOBER."{$e}/entry", ['version' => null, 'bonus' => '10']));
    }

    #[DataProvider('frozen')]
    public function test_override_add_and_revert_refused_while_frozen(bool $approve): void
    {
        $e = $this->employee('office');
        $id = $this->postJson(self::OCTOBER."{$e}/overrides", ['component' => 'net', 'amount' => '5', 'reason' => 'x'])->assertCreated()->json('data.components.net.override.id');
        $this->freeze($this->period(), $approve);

        $this->refusedClosed($this->postJson(self::OCTOBER."{$e}/overrides", ['component' => 'overtime', 'amount' => '5', 'reason' => 'x']));
        $this->refusedClosed($this->deleteJson(self::OCTOBER."{$e}/overrides/{$id}", ['reason' => 'y']));
        $this->assertSame(1, PayrollOverride::count());
    }

    /** @return array<string, array{string}> */
    public static function unfreezes(): array
    {
        return ['withdraw' => ['withdraw'], 'refuse' => ['refuse'], 'reopen' => ['reopen']];
    }

    #[DataProvider('unfreezes')]
    public function test_writes_allowed_again_after_withdraw_after_refuse_after_reopen(string $how): void
    {
        $e = $this->employee('office');
        $p = $this->period();
        $this->freeze($p, $how === 'reopen');
        $svc = app(PayrollClose::class);
        $v = PayrollPeriod::sole()->version;
        match ($how) {
            'withdraw' => $svc->withdraw($p, $v, null),
            'refuse' => $svc->refuse($p, $v, 'Fix it'),
            'reopen' => $svc->reopen($p, $v, 'Late'),
        };

        $this->putJson(self::OCTOBER."{$e}/entry", ['version' => null, 'bonus' => '10'])->assertOk();
        $this->postJson(self::OCTOBER."{$e}/overrides", ['component' => 'overtime', 'amount' => '5', 'reason' => 'x'])->assertCreated();
    }

    public function test_another_group_or_another_period_frozen_does_not_block(): void
    {
        $e = $this->employee('office');
        $this->employee('engineer');
        $this->freeze($this->period('2026-09-01'));
        $this->freeze($this->period('2026-09-26', EmployeeType::Engineer));

        $this->putJson(self::OCTOBER."{$e}/entry", ['version' => null, 'bonus' => '10'])->assertOk();
    }

    public function test_advances_override_that_changes_a_later_frozen_period_is_refused_naming_it_and_rolls_back(): void
    {
        $e = $this->owing('100', 3);
        $this->freeze($this->period('2026-11-01'));

        $this->refusedClosed($this->postJson(self::OCTOBER."{$e}/overrides", ['component' => 'advances', 'amount' => '10', 'reason' => 'Tight']), 'office 2026-11-01');
        $this->assertSame(0, PayrollOverride::count());
    }

    public function test_advances_override_that_changes_a_later_frozen_period_cannot_be_reverted_either(): void
    {
        $e = $this->owing('100', 3);
        $id = $this->postJson(self::OCTOBER."{$e}/overrides", ['component' => 'advances', 'amount' => '10', 'reason' => 'Tight'])->assertCreated()->json('data.components.advances.override.id');
        $this->freeze($this->period('2026-11-01'));

        $this->refusedClosed($this->deleteJson(self::OCTOBER."{$e}/overrides/{$id}", ['reason' => 'Undo']), 'office 2026-11-01');
        $this->assertSame(1, PayrollOverride::count());
    }

    public function test_advances_override_that_changes_no_other_period_is_allowed_while_a_later_period_is_frozen(): void
    {
        $e = $this->owing('100', 1);
        $this->freeze($this->period('2026-11-01'));

        $this->postJson(self::OCTOBER."{$e}/overrides", ['component' => 'advances', 'amount' => '100', 'reason' => 'Settle'])->assertCreated();
    }

    private function owing(string $amount, int $installments): string
    {
        $e = $this->employee('office');
        EmployeeAdvance::create(['employee_id' => $e, 'source' => 'manual', 'date' => '2026-10-10', 'amount' => $amount, 'installments' => $installments, 'version' => 1]);

        return $e;
    }
}
