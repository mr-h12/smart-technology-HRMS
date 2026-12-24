<?php

namespace Tests\Feature;

use App\Modules\Attendance\Application\AttendanceLocks;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Payroll\Application\AdvanceWrites;
use App\Modules\Payroll\Infrastructure\Eloquent\EmployeeAdvance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/**
 * A day advance with stored installments keeps its day amount (#187, owner 2026-12-16): a day write that would leave the rows summing to
 * another amount is refused, and HR changes both at once through the schedule editor's day_amount.
 */
class AdvanceDayScheduleTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    private const DATE = '2026-10-18';

    private string $site;

    private string $e;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cairo('2026-10-27 12:00');
        $this->signIn('hr');
        $this->leaveTypes();
        $this->site = $this->workSite();
        $this->e = $this->employee('engineer');
    }

    private function save(?string $amount, ?int $version, ?string $note = null): TestResponse
    {
        return $this->putDay($this->e, self::DATE, ['version' => $version, 'site_id' => $this->site, 'in_time' => '08:00', 'out_time' => '17:00', 'advance_amount' => $amount, 'note' => $note]);
    }

    /** A day advance of 300 in 3 stored cash installments of 100 from 2026-11-01 (the issue's steps 1-2); returns the plan row. */
    private function scheduled(): EmployeeAdvance
    {
        $this->save('300', null)->assertOk();
        app(AdvanceWrites::class)->setPlan($this->e, null, self::DATE, 3, null, '2026-11-01', false);

        return EmployeeAdvance::where(['employee_id' => $this->e, 'source' => 'day'])->firstOrFail();
    }

    private function dayAmount(): string
    {
        return (string) DB::table('attendance_days')->where(['employee_id' => $this->e, 'date' => self::DATE])->whereNull('deleted_at')->value('advance_amount');
    }

    /** @return list<string> */
    private function rows(EmployeeAdvance $a): array
    {
        return DB::table('advance_installments')->where('advance_id', $a->id)->whereNull('deleted_at')->orderBy('due_date')->pluck('amount')->all();
    }

    /** @param  list<array{string, string}>  $rows */
    private function edit(EmployeeAdvance $a, array $rows, ?string $dayAmount, ?int $version = null): TestResponse
    {
        $body = ['version' => $version ?? $a->fresh()?->version, 'installments' => array_map(fn (array $r) => ['due_date' => $r[0], 'amount' => $r[1], 'deduct_from_salary' => false], $rows)];

        return $this->putJson("/api/v1/advances/employees/{$this->e}/advances/{$a->id}/installments", $dayAmount === null ? $body : [...$body, 'day_amount' => $dayAmount]);
    }

    public function test_raising_the_day_amount_is_422_and_changes_nothing(): void
    {
        $a = $this->scheduled();

        $this->withHeader('Accept-Language', 'ar')->save('600', 1)->assertStatus(422)->assertJsonPath('error.code', 'advance_schedule_mismatch')
            ->assertJsonPath('error.message', 'لهذه السلفة جدول أقساط محفوظ؛ عدّل جدول السلفة أولاً بالمبلغ الجديد.');

        $this->assertSame('300.000000', $this->dayAmount());
        $this->assertSame(['100.000000', '100.000000', '100.000000'], $this->rows($a));
    }

    public function test_lowering_the_day_amount_is_422(): void
    {
        $this->scheduled();

        $this->save('200', 1)->assertStatus(422)->assertJsonPath('error.code', 'advance_schedule_mismatch');
        $this->assertSame('300.000000', $this->dayAmount());
    }

    public function test_the_bulk_write_is_refused_the_same_way(): void
    {
        $this->scheduled();

        $this->postJson('/api/v1/attendance/days/bulk', ['date' => self::DATE, 'rows' => [['employee_id' => $this->e, 'version' => 1, 'site_id' => $this->site, 'advance_amount' => '600']]])
            ->assertStatus(422)->assertJsonPath('error.code', 'advance_schedule_mismatch');
        $this->assertSame('300.000000', $this->dayAmount());
    }

    public function test_the_same_amount_saves(): void
    {
        $this->scheduled();

        $this->save('300', 1, 'تم')->assertOk();
        $this->save('300.00', 2, 'تم مرة أخرى')->assertOk();
    }

    public function test_emptying_the_advance_still_drops_the_plan(): void
    {
        $this->scheduled();

        $this->save(null, 1)->assertOk();

        $this->assertSame(0, EmployeeAdvance::where(['employee_id' => $this->e, 'source' => 'day'])->count());
    }

    public function test_the_day_and_the_schedule_lock_in_the_order_a_day_edit_does(): void
    {
        $this->save('300', null)->assertOk();
        $order = function (callable $write): array {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $write();
            $locks = [];
            foreach (DB::getQueryLog() as $q) {
                $locks[] = match (true) {
                    str_contains($q['query'], 'pg_advisory_xact_lock') && str_starts_with((string) $q['bindings'][0], 'advances:') => 'advances',
                    str_contains($q['query'], '"attendance_days"') && str_contains($q['query'], 'for update') => 'day',
                    default => null,
                };
            }
            DB::disableQueryLog();

            return array_values(array_unique(array_filter($locks)));
        };
        $day = $order(fn () => $this->save('200', 1)->assertOk());
        $this->assertSame(['day', 'advances'], $day);
        app(AdvanceWrites::class)->setPlan($this->e, null, self::DATE, 3, null, '2026-11-01', false);
        $a = EmployeeAdvance::where(['employee_id' => $this->e, 'source' => 'day'])->firstOrFail();
        $this->assertSame($day, $order(fn () => $this->edit($a, [['2026-11-01', '450']], '450')->assertOk()));
    }

    public function test_hr_changes_the_day_amount_and_the_schedule_together(): void
    {
        $a = $this->scheduled();

        $r = $this->edit($a, [['2026-11-01', '200'], ['2026-11-26', '200'], ['2026-12-26', '200']], '600')->assertOk();

        $this->assertSame('600.000000', $this->dayAmount());
        $this->assertSame(['200.000000', '200.000000', '200.000000'], $this->rows($a));
        $this->assertSame('600.000000', $r->json('data.advances.0.amount'));
        $this->assertSame(2, DB::table('attendance_days')->where('employee_id', $this->e)->value('version'));
        $this->assertTrue(DB::table('audit_log')->where(['entity_type' => 'attendance_days', 'event' => 'UPDATED'])->exists());
    }

    /** The issue's scenario: after HR's change and a cash repayment of 300, the rest is still scheduled and reminded. */
    public function test_after_the_change_the_rest_stays_scheduled(): void
    {
        $a = $this->scheduled();
        $this->edit($a, [['2026-11-01', '300'], ['2026-11-26', '300']], '600')->assertOk();

        $r = $this->postJson("/api/v1/advances/employees/{$this->e}/repayments", ['idempotency_key' => fake()->uuid(), 'advance_id' => $a->id, 'date' => '2026-10-27', 'amount' => '300'])->assertCreated();

        $this->assertSame('300.000000', $r->json('data.advances.0.balance'));
        $this->assertSame('2026-11-26', $r->json('data.advances.0.next_due'));
    }

    public function test_rows_that_do_not_add_up_to_the_new_day_amount_are_422(): void
    {
        $a = $this->scheduled();

        $this->edit($a, [['2026-11-01', '300'], ['2026-11-26', '200']], '600')->assertStatus(422)->assertJsonPath('error.details.0.field', 'installments');
        $this->assertSame('300.000000', $this->dayAmount());
    }

    public function test_the_day_amount_cannot_go_below_what_was_repaid(): void
    {
        $a = $this->scheduled();
        app(AdvanceWrites::class)->addRepayment($this->e, $a->id, null, '2026-10-20', '250', null);

        $this->edit($a, [['2026-11-01', '200']], '200')->assertStatus(409)->assertJsonPath('error.code', 'advance_has_repayments');
        $this->assertSame('300.000000', $this->dayAmount());
        $this->assertSame(['100.000000', '100.000000', '100.000000'], $this->rows($a));
    }

    public function test_a_locked_day_is_423_and_changes_nothing(): void
    {
        $a = $this->scheduled();
        app(AttendanceLocks::class)->lock(EmployeeType::Engineer, '2026-09-26', true);

        $this->edit($a, [['2026-11-01', '300'], ['2026-11-26', '300']], '600')->assertStatus(423)->assertJsonPath('error.code', 'period_locked');
        $this->assertSame('300.000000', $this->dayAmount());
        $this->assertSame(['100.000000', '100.000000', '100.000000'], $this->rows($a));
    }

    public function test_a_manual_advance_takes_no_day_amount(): void
    {
        $this->postJson("/api/v1/advances/employees/{$this->e}/advances", ['idempotency_key' => fake()->uuid(), 'date' => '2026-10-20', 'amount' => '300', 'installments' => 3, 'due_date' => '2026-11-01'])->assertCreated();
        $a = EmployeeAdvance::where(['employee_id' => $this->e, 'source' => 'manual'])->firstOrFail();

        $this->edit($a, [['2026-11-01', '300'], ['2026-11-26', '300']], '600')->assertStatus(422)->assertJsonPath('error.details.0.field', 'day_amount');
    }
}
