<?php

namespace Tests\Unit;

use App\Modules\Attendance\Domain\Period;
use App\Modules\Employees\Domain\EmployeeType;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class PeriodTest extends TestCase
{
    public function test_periods_per_group(): void
    {
        $p = Period::containing(EmployeeType::Engineer, '2026-10-20');
        $this->assertSame(['2026-09-26', '2026-10-25'], [$p->start, $p->end]);
        $this->assertCount(30, $p->days());
        $this->assertSame(['2026-09-26', '2026-10-25'], [$p->days()[0], $p->days()[29]]);
        $this->assertSame(['2026-10-26', '2026-11-25'], [Period::containing(EmployeeType::PermanentWorker, '2026-10-26')->start, Period::containing(EmployeeType::PermanentWorker, '2026-10-26')->end]);
        $this->assertSame('2026-12-26', Period::containing(EmployeeType::Engineer, '2027-01-10')->start);
        $this->assertSame(['2026-01-26', '2026-02-25'], [Period::containing(EmployeeType::Office, '2026-02-14')->start, Period::containing(EmployeeType::Office, '2026-02-14')->end]);
        $this->assertSame('2026-10-15', Period::containing(EmployeeType::DayLaborer, '2026-10-15')->end);
        $this->assertSame(['2026-10-16', '2026-10-31'], [Period::containing(EmployeeType::DayLaborer, '2026-10-16')->start, Period::containing(EmployeeType::DayLaborer, '2026-10-16')->end]);
        $this->assertSame('2028-02-29', Period::containing(EmployeeType::DayLaborer, '2028-02-20')->end);
        $this->assertSame('2026-08-26', $p->previous()->start);
        $this->assertSame('2026-10-26', $p->next()->start);
        $this->assertSame('2026-09-16', Period::containing(EmployeeType::DayLaborer, '2026-10-01')->previous()->start);
        $this->assertTrue($p->contains('2026-10-25'));
        $this->assertFalse($p->contains('2026-10-26'));
    }

    public function test_a_period_must_start_on_its_groups_boundary(): void
    {
        $this->assertSame('2026-10-25', Period::startingAt(EmployeeType::Engineer, '2026-09-26')->end);
        $this->expectException(InvalidArgumentException::class);
        Period::startingAt(EmployeeType::Engineer, '2026-10-01');
    }

    /** Office runs the 26th to the 25th in every month, as the field types (owner, 2026-12-20): no calendar month and no December bridge. */
    public function test_office_runs_the_26th_to_the_25th_in_every_month(): void
    {
        $o = EmployeeType::Office;
        foreach (['2026-10-31' => ['2026-10-26', '2026-11-25'], '2026-11-10' => ['2026-10-26', '2026-11-25'], '2026-12-10' => ['2026-11-26', '2026-12-25'],
            '2026-12-26' => ['2026-12-26', '2027-01-25'], '2026-03-01' => ['2026-02-26', '2026-03-25']] as $date => $expected) {
            $p = Period::containing($o, $date);
            $this->assertSame($expected, [$p->start, $p->end], $date);
            $this->assertSame([$p->start, $p->end], [Period::containing(EmployeeType::Engineer, $date)->start, Period::containing(EmployeeType::Engineer, $date)->end]);
        }
        $dec = Period::startingAt($o, '2026-11-26');
        $this->assertCount(30, $dec->days());
        $this->assertSame(['2026-10-26', '2026-12-26'], [$dec->previous()->start, $dec->next()->start]);
    }

    public function test_an_office_period_cannot_start_mid_way(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Period::startingAt(EmployeeType::Office, '2026-12-01');
    }
}
