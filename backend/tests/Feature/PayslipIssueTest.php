<?php

namespace Tests\Feature;

use App\Modules\Pdf\Application\PdfExports;
use App\Modules\Pdf\Domain\PdfType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

final class PayslipIssueTest extends TestCase
{
    use RefreshDatabase;

    public function test_reserve_serials_returns_the_first_of_a_consecutive_block_and_advances_the_counter(): void
    {
        DB::table('hr_form_serial_counters')->insert(['form_type' => 'payslip', 'last_serial' => 5]);
        $exports = app(PdfExports::class);

        $this->assertSame(6, DB::transaction(fn () => $exports->reserveSerials(PdfType::Payslip, 3)));
        $this->assertSame(8, (int) DB::table('hr_form_serial_counters')->where('form_type', 'payslip')->value('last_serial'));
        $this->assertSame(9, DB::transaction(fn () => $exports->reserveSerials(PdfType::Payslip, 1)));
    }

    public function test_reserve_serials_starts_a_new_type_at_one(): void
    {
        $this->assertSame(1, DB::transaction(fn () => app(PdfExports::class)->reserveSerials(PdfType::Payslip, 2)));
        $this->assertSame(3, DB::transaction(fn () => app(PdfExports::class)->reserveSerials(PdfType::Payslip, 1)));
    }

    public function test_reserve_serials_rolls_back_with_the_transaction(): void
    {
        DB::table('hr_form_serial_counters')->insert(['form_type' => 'payslip', 'last_serial' => 5]);
        try {
            DB::transaction(function (): void {
                app(PdfExports::class)->reserveSerials(PdfType::Payslip, 4);
                throw new RuntimeException('boom');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame(5, (int) DB::table('hr_form_serial_counters')->where('form_type', 'payslip')->value('last_serial'));
    }
}
