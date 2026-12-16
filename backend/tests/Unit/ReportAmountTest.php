<?php

namespace Tests\Unit;

use App\Modules\Reports\Domain\ReportAmount;
use PHPUnit\Framework\TestCase;

final class ReportAmountTest extends TestCase
{
    public function test_display_groups_thousands_from_the_string(): void
    {
        $this->assertSame('1,234,567.80', (new ReportAmount('1234567.80'))->display());
        $this->assertSame('-9,000.00', (new ReportAmount('-9000.00'))->display());
        $this->assertSame('315,451.00', (new ReportAmount('315451'))->display());
        $this->assertSame('0.05', (new ReportAmount('0.05'))->display());
        $this->assertSame('999,999,999,999,999.99', (new ReportAmount('999999999999999.99'))->display());   // past a double's exact range
    }
}
