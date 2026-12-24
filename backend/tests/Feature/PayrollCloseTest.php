<?php

namespace Tests\Feature;

use App\Modules\Attendance\Application\AttendanceLocks;
use App\Modules\Attendance\Domain\AttendanceRefused;
use App\Modules\Attendance\Domain\Period;
use App\Modules\Attendance\Infrastructure\Eloquent\AttendanceDay;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Payroll\Application\PayrollClose;
use App\Modules\Payroll\Application\PayrollSheet;
use App\Modules\Payroll\Domain\PayrollRefused;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollPeriod;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollSnapshot;
use App\Support\Database\ConcurrencyConflict;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/** PayrollClose::close (design 2026-11-28, "Snapshot", "Audit"). Field shift 08:00–17:00, S = 9000. */
class PayrollCloseTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    private string $site;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cairo('2026-11-05 10:00');
        $this->signIn('hr');
        $this->leaveTypes();
        $this->site = $this->workSite();
    }

    private function p(): Period
    {
        return Period::startingAt(EmployeeType::Engineer, '2026-09-26');
    }

    private function lock(?Period $p = null): void
    {
        $p ??= $this->p();
        $this->lockRecorded($p->group, $p->start);
    }

    private function close(?int $version = null, ?Period $p = null): void
    {
        app(PayrollClose::class)->close($p ?? $this->p(), $version);
    }

    public function test_close_without_attendance_lock_is_422_period_not_locked_and_writes_nothing(): void
    {
        $this->employee('engineer');

        try {
            $this->close();
            $this->fail('expected a refusal');
        } catch (AttendanceRefused $e) {
            $this->assertSame('period_not_locked', $e->reason->value);
        }
        $this->assertSame(0, PayrollPeriod::count() + PayrollSnapshot::count());
        $this->assertSame(0, DB::table('audit_log')->where('event', 'PAYROLL_PERIOD_CLOSED')->count());
    }

    public function test_close_stores_snapshot_with_the_spec_keys_and_state_closed(): void
    {
        $id = $this->employee('engineer');
        AttendanceDay::create(['employee_id' => $id, 'date' => '2026-10-01', 'site_id' => $this->site, 'in_time' => '08:00', 'out_time' => '17:00', 'source' => 'entered', 'version' => 1, 'ot_minutes' => 60]);
        $this->lock();
        $live = app(PayrollSheet::class)->compute($this->p());

        $this->close();

        $period = PayrollPeriod::sole();
        $this->assertSame(['closed', 1], [$period->state, $period->version]);
        $this->assertSame('2026-10-25', substr((string) $period->period_end, 0, 10));
        $s = PayrollSnapshot::sole();
        $this->assertSame([$period->getKey(), 1, 'pending', null], [$s->payroll_period_id, $s->number, $s->outcome, $s->stale_at]);
        $this->assertSame($this->actorId(), $s->closed_by);
        $this->assertNotNull($s->closed_at);
        $this->assertEqualsCanonicalizing(['lines', 'component_order', 'totals', 'settings', 'rates', 'line_count'], array_keys($s->data));
        $this->assertSame(1, $s->data['line_count']);
        $this->assertEquals($live['totals'], $s->data['totals']);
        // jsonb keeps no key order: totals compare as sets; the order itself is the stored component_order.
        $this->assertSame($live['component_order'], $s->data['component_order']);
        $this->assertEquals($live['settings'], $s->data['settings']);
        $this->assertArrayHasKey('days', $s->data['lines'][0]);
        $this->assertSame('9056.250000', $s->data['totals']['net']);
    }

    public function test_close_audits_old_and_new_values_with_net_and_line_count_as_strings(): void
    {
        $this->employee('engineer');
        $this->lock();

        $this->close();

        $row = DB::table('audit_log')->where('event', 'PAYROLL_PERIOD_CLOSED')->sole();
        $this->assertSame('payroll_periods', $row->entity_type);
        $this->assertSame((string) PayrollPeriod::sole()->getKey(), $row->entity_id);
        $this->assertSame(['state' => 'open', 'version' => 0], json_decode((string) $row->old_values, true));
        $this->assertEquals(['state' => 'closed', 'version' => 1, 'number' => 1, 'net' => '9000.000000', 'line_count' => '1'], json_decode((string) $row->new_values, true));
    }

    public function test_stale_version_is_conflict(): void
    {
        $this->lock();
        $this->close();
        PayrollPeriod::sole()->update(['state' => 'open']);   // a withdrawn period, version 1

        foreach ([null, 0, 2] as $stale) {
            try {
                $this->close($stale);
                $this->fail('expected a conflict');
            } catch (ConcurrencyConflict) {
                $this->assertSame(1, PayrollSnapshot::count());
            }
        }
        $this->close(1);
        $this->assertSame([2, 2], [PayrollSnapshot::count(), PayrollPeriod::sole()->version]);
    }

    public function test_close_of_a_closed_period_is_wrong_state(): void
    {
        $this->lock();
        $this->close();

        try {
            $this->close(1);
            $this->fail('expected a refusal');
        } catch (PayrollRefused $e) {
            $this->assertSame('payroll_wrong_state', $e->reason->value);
        }
        $this->assertSame(1, PayrollSnapshot::count());
    }

    private function assertRefused(string $code, ?Period $p = null): void
    {
        try {
            $this->close(null, $p);
            $this->fail('expected a refusal');
        } catch (PayrollRefused $e) {
            $this->assertSame($code, $e->reason->value);
        }
        $this->assertSame(0, PayrollPeriod::count() + PayrollSnapshot::count());
    }

    public function test_a_negative_net_is_refused_whatever_made_it(): void
    {
        $id = $this->employee('engineer');
        $this->lock();
        $sheet = app(PayrollSheet::class);
        $sheet->addOverride($this->p(), $id, 'net', '-50.5', 'x');
        $this->assertRefused('payroll_negative_net');   // a typed net below 0

        $sheet->revertOverride($this->p(), $id, (string) DB::table('payroll_overrides')->where('component', 'net')->value('id'), 'x');
        $sheet->addOverride($this->p(), $id, 'deduction', '9500', 'x');
        $this->assertRefused('payroll_negative_net');   // 9,000 − 9,500, no advance

        $sheet->addOverride($this->p(), $id, 'net', '100', 'x');
        $this->assertRefused('payroll_negative_net');   // a typed net hides it
    }

    public function test_a_net_of_exactly_zero_closes(): void
    {
        $id = $this->employee('engineer');
        $this->lock();
        app(PayrollSheet::class)->addOverride($this->p(), $id, 'deduction', '9000', 'x');

        $this->close();

        $this->assertSame('0.000000', PayrollSnapshot::sole()->data['totals']['net']);
    }

    public function test_a_monthly_employee_with_an_unrecorded_day_is_refused_until_it_is_recorded(): void
    {
        foreach (['engineer', 'permanent_worker', 'office'] as $type) {
            $this->employee($type);
            $p = Period::startingAt(EmployeeType::from($type), '2026-09-26');
            app(AttendanceLocks::class)->lock($p->group, $p->start, true);
            $this->assertRefused('payroll_days_missing', $p);
        }
        app(AttendanceLocks::class)->reopen(EmployeeType::Engineer, '2026-09-26', 'x');
        $this->lock();

        $this->close();

        $this->assertSame(1, PayrollSnapshot::count());
    }

    public function test_a_period_closes_on_its_last_day_at_the_earliest(): void
    {
        $this->employee('engineer');
        $this->lock();
        $this->cairo('2026-10-24 23:59');
        $this->assertRefused('payroll_period_not_ended');

        $this->cairo('2026-10-25 00:01');   // still the 24th in UTC
        $this->close();

        $this->assertSame(1, PayrollSnapshot::count());
    }

    public function test_a_day_laborer_with_unrecorded_days_closes(): void
    {
        $this->employee('day_laborer');
        $p = Period::startingAt(EmployeeType::DayLaborer, '2026-10-01');
        app(AttendanceLocks::class)->lock($p->group, $p->start, true);

        $this->close(null, $p);

        $this->assertContains('missing', PayrollSnapshot::sole()->data['lines'][0]['flags']);
    }

    public function test_close_of_an_empty_group_stores_zero_lines(): void
    {
        $this->lock();

        $this->close();

        $s = PayrollSnapshot::sole();
        $this->assertSame([], $s->data['lines']);
        $this->assertSame([], $s->data['component_order']);
        $this->assertSame(0, $s->data['line_count']);
        $new = json_decode((string) DB::table('audit_log')->where('event', 'PAYROLL_PERIOD_CLOSED')->sole()->new_values, true);
        $this->assertSame(['0.000000', '0'], [$new['net'], $new['line_count']]);
    }

    public function test_racing_first_close_loses_with_conflict(): void
    {
        $this->employee('engineer');
        $this->lock();
        // The race, deterministically: just before this close inserts the period row, another connection inserts and commits it.
        config(['database.connections.racer' => config('database.connections.'.config('database.default'))]);
        $racerId = (string) Str::uuid7();
        PayrollPeriod::creating(function () use ($racerId): void {
            DB::connection('racer')->table('payroll_periods')->insert([
                'id' => $racerId, 'employee_type' => 'engineer', 'period_start' => '2026-09-26', 'period_end' => '2026-10-25',
                'state' => 'open', 'version' => 0, 'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        try {
            $this->close();
            $this->fail('expected a conflict');
        } catch (ConcurrencyConflict) {
            $this->assertSame(0, PayrollSnapshot::count());
        } finally {
            PayrollPeriod::flushEventListeners();
            DB::connection('racer')->table('payroll_periods')->where('id', $racerId)->delete();
            DB::purge('racer');
        }
    }

    private function actorId(): string
    {
        return (string) auth()->id();
    }
}
