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
        $this->assertSame(['2026-02-01', '2026-02-28'], [Period::containing(EmployeeType::Office, '2026-02-14')->start, Period::containing(EmployeeType::Office, '2026-02-14')->end]);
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

    public function test_office_moves_from_calendar_months_to_the_26th_after_a_bridge(): void
    {
        $o = EmployeeType::Office;
        $nov = Period::startingAt($o, '2026-11-01');
        $this->assertSame('2026-11-30', $nov->end);
        $bridge = Period::containing($o, '2026-12-10');
        $this->assertSame(['2026-12-01', '2026-12-25'], [$bridge->start, $bridge->end]);
        $this->assertCount(25, $bridge->days());
        $this->assertSame('2026-12-01', $nov->next()->start);
        $this->assertSame('2026-12-25', $nov->next()->end);
        $this->assertSame('2026-11-01', $bridge->previous()->start);
        $jan = $bridge->next();
        $this->assertSame(['2026-12-26', '2027-01-25'], [$jan->start, $jan->end]);
        $this->assertSame('2026-12-01', $jan->previous()->start);
        $this->assertSame('2027-01-26', $jan->next()->start);
        $this->assertSame($jan->start, Period::containing($o, '2026-12-26')->start);
        foreach (['2026-11-01', '2026-12-01', '2026-12-26'] as $start) {
            $this->assertSame($start, Period::startingAt($o, $start)->start);
        }
        $this->assertSame('2026-10-31', Period::containing($o, '2026-10-31')->end);
    }

    public function test_an_office_period_cannot_start_mid_way(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Period::startingAt(EmployeeType::Office, '2026-12-02');
    }
}
