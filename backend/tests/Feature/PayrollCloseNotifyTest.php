<?php

namespace Tests\Feature;

use App\Modules\Attendance\Application\AttendanceLocks;
use App\Modules\Attendance\Domain\Period;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Identity\Infrastructure\Eloquent\User;
use App\Modules\Notifications\Infrastructure\Eloquent\Notification;
use App\Modules\Payroll\Application\PayrollClose;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/** In-app notifications of close, approve and refuse (design 2026-11-28, "Audit and notifications"). */
class PayrollCloseNotifyTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    private User $hr;

    private User $ceo;

    private User $dev;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cairo('2026-11-05 10:00');
        $this->hr = $this->makeUser('hr');
        $this->ceo = $this->makeUser('ceo');
        $this->dev = $this->makeUser('developer');
        $this->actingAs($this->hr, 'api');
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

    private function as(User $u): void
    {
        $this->actingAs($u, 'api');
    }

    /** @return list<string> the recipients of `$type`, sorted */
    private function to(string $type): array
    {
        return Notification::where('type', $type)->pluck('user_id')->sort()->values()->all();
    }

    /** @return list<string> */
    private function ids(User ...$users): array
    {
        return collect($users)->map(fn (User $u) => (string) $u->id)->sort()->values()->all();
    }

    public function test_close_notifies_ceo_holders_and_not_the_closer(): void
    {
        $this->svc()->close($this->p(), null);

        $this->assertSame($this->ids($this->ceo, $this->dev), $this->to('payroll_closed'));
        $n = Notification::where('type', 'payroll_closed')->firstOrFail();
        $this->assertEquals(['group' => 'engineer', 'period_start' => '2026-09-26', 'number' => 1], $n->data);   // jsonb keeps no key order
        $this->assertSame((string) PayrollSnapshot::sole()->getKey(), $n->ref);
        $this->assertSame('2026-11-05', substr((string) $n->date, 0, 10));
    }

    public function test_developer_closing_notifies_the_ceo_not_themselves(): void
    {
        $this->as($this->dev);

        $this->svc()->close($this->p(), null);

        $this->assertSame($this->ids($this->ceo), $this->to('payroll_closed'));
    }

    public function test_approve_notifies_hr_holders_not_the_ceo(): void
    {
        $this->svc()->close($this->p(), null);
        $this->as($this->ceo);

        $this->svc()->approve($this->p(), 1);

        $this->assertSame($this->ids($this->hr, $this->dev), $this->to('payroll_approved'));
        $this->assertSame(['group', 'number', 'period_start'], collect(array_keys(Notification::where('type', 'payroll_approved')->firstOrFail()->data))->sort()->values()->all());
    }

    public function test_refuse_notifies_hr_with_the_reason_and_no_amount_keys(): void
    {
        $this->svc()->close($this->p(), null);
        $this->as($this->ceo);
        $reason = str_repeat('س', 600);

        $this->svc()->refuse($this->p(), 1, $reason);

        $this->assertSame($this->ids($this->hr, $this->dev), $this->to('payroll_refused'));
        $data = Notification::where('type', 'payroll_refused')->firstOrFail()->data;
        $this->assertSame(['group', 'number', 'period_start', 'reason'], collect(array_keys($data))->sort()->values()->all());
        $this->assertSame(str_repeat('س', 500), $data['reason']);
        $this->assertSame($reason, PayrollSnapshot::sole()->decision_reason);   // only the notice is cut
    }

    public function test_withdraw_and_reopen_notify_nobody(): void
    {
        $this->svc()->close($this->p(), null);
        Notification::query()->forceDelete();
        $this->svc()->withdraw($this->p(), 1, 'Wrong site');
        $this->svc()->close($this->p(), 2);
        $this->as($this->ceo);
        $this->svc()->approve($this->p(), 3);
        Notification::query()->forceDelete();
        $this->as($this->hr);

        $this->svc()->reopen($this->p(), 4, 'Late correction');

        $this->assertSame(0, Notification::count());
    }

    public function test_a_second_cycle_notifies_again(): void
    {
        $this->svc()->close($this->p(), null);
        $this->svc()->withdraw($this->p(), 1, null);

        $this->svc()->close($this->p(), 2);

        $refs = Notification::where(['type' => 'payroll_closed', 'user_id' => $this->ceo->id])->pluck('ref')->sort()->values()->all();
        $this->assertSame(PayrollSnapshot::pluck('id')->map(fn ($i) => (string) $i)->sort()->values()->all(), $refs);
        $this->assertCount(2, $refs);
    }
}
