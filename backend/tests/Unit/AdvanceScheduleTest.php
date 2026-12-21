<?php

namespace Tests\Unit;

use App\Modules\Payroll\Domain\AdvanceSchedule;
use PHPUnit\Framework\TestCase;

class AdvanceScheduleTest extends TestCase
{
    public function test_100_over_3_is_33_333333_33_333333_33_333334(): void
    {
        $balance = '100';
        $paid = [];
        foreach ([3, 2, 1] as $remaining) {
            $paid[] = $due = AdvanceSchedule::installment($balance, $remaining);
            $balance = bcsub($balance, $due, 6);
        }

        $this->assertSame(['33.333333', '33.333333', '33.333334'], $paid);
        $this->assertSame('100.000000', bcadd(bcadd($paid[0], $paid[1], 6), $paid[2], 6));
        $this->assertSame('0.000000', $balance);
    }

    public function test_n_one_is_the_whole_amount(): void
    {
        $this->assertSame('250.500000', AdvanceSchedule::installment('250.5', 1));
    }

    public function test_even_division(): void
    {
        $this->assertSame('25.000000', AdvanceSchedule::installment('100', 4));
    }

    public function test_never_negative(): void
    {
        $this->assertSame('0.000000', AdvanceSchedule::installment('-5', 1));
        $this->assertSame('0.000000', AdvanceSchedule::installment('-5', 3));
    }

    public function test_allocate_lower_override_takes_oldest_first(): void
    {
        $this->assertSame(['a' => '100.000000', 'b' => '20.000000'], AdvanceSchedule::allocate('120', [
            ['id' => 'a', 'scheduled' => '100', 'balance' => '300'],
            ['id' => 'b', 'scheduled' => '50', 'balance' => '200'],
        ]));
    }

    public function test_allocate_excess_goes_to_oldest_balances(): void
    {
        $this->assertSame(['a' => '150.000000', 'b' => '50.000000'], AdvanceSchedule::allocate('200', [
            ['id' => 'a', 'scheduled' => '100', 'balance' => '300'],
            ['id' => 'b', 'scheduled' => '50', 'balance' => '200'],
        ]));
    }

    public function test_allocate_excess_capped_by_balance(): void
    {
        $this->assertSame(['a' => '120.000000', 'b' => '200.000000'], AdvanceSchedule::allocate('900', [
            ['id' => 'a', 'scheduled' => '100', 'balance' => '120'],
            ['id' => 'b', 'scheduled' => '50', 'balance' => '200'],
        ]));
    }

    public function test_allocate_zero_override(): void
    {
        $this->assertSame(['a' => '0.000000', 'b' => '0.000000'], AdvanceSchedule::allocate('0', [
            ['id' => 'a', 'scheduled' => '100', 'balance' => '300'],
            ['id' => 'b', 'scheduled' => '50', 'balance' => '200'],
        ]));
    }
}
