<?php

namespace Tests\Feature;

use App\Modules\Attendance\Domain\Period;
use App\Modules\Attendance\Infrastructure\Eloquent\AttendanceDay;
use App\Modules\Employees\Application\EmployeeRoster;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Payroll\Application\AdvanceLedger;
use App\Modules\Payroll\Infrastructure\Eloquent\EmployeeAdvance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/**
 * Why October cannot move (spec 2026-11-28, "Engines"): October has no plans and no manual advances, so for every person of the
 * three workbooks the reader's due is the sum of the days' advances the engines summed before, and an office person's typed total,
 * now a manual advance dated at the period's start (the migration's move), is due in the same month.
 */
class AdvanceOctoberTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    private const FIXTURES = __DIR__.'/../Fixtures/payroll/2026-10/';

    protected function setUp(): void
    {
        parent::setUp();
        $this->cairo('2026-11-12 10:00');
        $this->signIn('hr');
        $this->leaveTypes();
    }

    public function test_due_for_period_equals_the_days_advance_sum_for_every_october_person(): void
    {
        $site = $this->workSite();
        $checked = 0;
        foreach (['field' => ['2026-09-26'], 'day-laborers' => ['2026-10-01', '2026-10-16']] as $name => $starts) {
            $people = [];
            foreach (self::fixture($name)['people'] as $p) {
                $id = $this->employee($p['type']);
                $people[$id] = [];
                foreach ($p['days'] as $d) {
                    if ($d['site'] !== null && $d['advance'] !== null && bccomp($d['advance'], '0', 6) > 0) {
                        AttendanceDay::create(['employee_id' => $id, 'date' => $d['date'], 'site_id' => $site, 'in_time' => '08:00', 'out_time' => '16:00', 'source' => 'imported', 'version' => 1, 'advance_amount' => $d['advance']]);
                        $people[$id][$d['date']] = $d['advance'];
                    }
                }
            }
            foreach ($starts as $start) {
                foreach ($this->typesOf($name) as $group) {
                    $p = Period::startingAt($group, $start);
                    $rows = array_values(array_filter(array_map(fn (string $id) => app(EmployeeRoster::class)->find($id), array_keys($people)), fn (array $r) => $r['types'][0]['type'] === $group->value));
                    $due = app(AdvanceLedger::class)->dueForPeriod($p, $rows);
                    foreach ($rows as $r) {
                        $expected = array_reduce(array_keys($people[$r['id']]), fn (string $sum, string $date) => $p->contains($date) ? bcadd($sum, $people[$r['id']][$date], 6) : $sum, '0');
                        $this->assertSame(0, bccomp($expected, $due[$r['id']], 6), "{$name} {$r['name_ar']} {$start}");
                        $checked++;
                    }
                }
            }
        }
        $this->assertGreaterThan(40, $checked);
    }

    public function test_an_office_persons_typed_advances_are_due_in_the_same_month(): void
    {
        $checked = 0;
        foreach (self::fixture('office')['people'] as $p) {
            $advances = $p['entry']['advances'] ?? null;
            $id = $this->employee('office');
            if ($advances !== null && bccomp($advances, '0', 6) > 0) {
                EmployeeAdvance::create(['employee_id' => $id, 'source' => 'manual', 'date' => '2026-10-01', 'amount' => $advances, 'installments' => 1, 'version' => 1]);
            }
            $due = app(AdvanceLedger::class)->dueForPeriod(Period::startingAt(EmployeeType::Office, '2026-10-01'), [app(EmployeeRoster::class)->find($id)]);
            $this->assertSame(0, bccomp($advances ?? '0', $due[$id], 6), $p['label']);
            $checked++;
        }
        $this->assertGreaterThan(10, $checked);
    }

    /** @return list<EmployeeType> */
    private function typesOf(string $name): array
    {
        return $name === 'field' ? [EmployeeType::Engineer, EmployeeType::PermanentWorker] : [EmployeeType::DayLaborer];
    }

    /** @return array<mixed> */
    private static function fixture(string $name): array
    {
        return json_decode((string) file_get_contents(self::FIXTURES."{$name}.json"), true, flags: JSON_THROW_ON_ERROR);
    }
}
