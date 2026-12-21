<?php

namespace Tests\Feature;

use App\Modules\Employees\Infrastructure\Eloquent\Employee;
use App\Modules\Pdf\Application\PdfExports;
use App\Modules\Pdf\Application\Types\PayslipPdf;
use App\Modules\Pdf\Domain\PdfType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/** The frozen snapshot of one payslip: employee fields, notes from the active payments, the rows, and the company number. */
final class PayslipDocumentTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    private const PERIOD = ['id' => '01a228d4-0000-7000-8000-000000000001', 'group' => 'office', 'start' => '2026-11-01', 'end' => '2026-11-30', 'number' => 2];

    protected function setUp(): void
    {
        parent::setUp();
        $this->signIn('hr');
    }

    /** @param  array<string, mixed>  $attributes */
    private function snapshot(array $attributes = [], array $payments = [], string $company = '2836522', ?string $id = null): array
    {
        $id ??= $this->employee('office', '2026-01-01', $attributes);
        $c = fn (string $v) => ['computed' => $v, 'override' => null, 'final' => $v];
        $line = ['employee' => ['id' => $id, 'code' => '5'], 'components' => [
            'salary' => $c('9000.000000'), 'insured_basic' => $c('2000.000000'), 'incentives' => $c('7000.000000'), 'travel' => $c('0.000000'),
            'overtime' => $c('0.000000'), 'tower' => $c('0.000000'), 'lateness' => $c('0.000000'), 'advances' => $c('0.000000'),
            'absence' => $c('0.000000'), 'net' => $c('9000.000000'),
        ]];

        [$employeeId, $snapshot] = app(PayslipPdf::class)->snapshot($id, [
            'line' => $line, 'period' => self::PERIOD, 'payments' => $payments ? [$id => $payments] : [], 'company_insurance_number' => $company,
        ], null, true);
        $this->assertSame($id, $employeeId);

        return $snapshot;
    }

    public function test_the_type_is_wired_into_the_store(): void
    {
        $this->assertInstanceOf(PayslipPdf::class, PdfExports::document(PdfType::Payslip));
        $this->assertSame('employee_id', PdfExports::document(PdfType::Payslip)->subjectColumn());
        $this->assertSame([], PdfExports::document(PdfType::Payslip)->rules());
    }

    public function test_snapshot_has_the_contract_keys_and_the_period_and_totals(): void
    {
        $s = $this->snapshot(['national_id' => '29001010101011', 'insurance_no' => '123456']);

        $this->assertEqualsCanonicalizing([
            'name_ar', 'name_en', 'code', 'gender', 'national_id', 'insurance_no', 'company_insurance_number', 'group', 'period_start',
            'period_end', 'snapshot_number', 'rows', 'additions', 'deductions', 'net', 'notes', 'shows_pay', 'payroll_period_id',
        ], array_keys($s));
        $this->assertSame(['office', '2026-11-01', '2026-11-30', 2, self::PERIOD['id'], true], [
            $s['group'], $s['period_start'], $s['period_end'], $s['snapshot_number'], $s['payroll_period_id'], $s['shows_pay'],
        ]);
        $this->assertSame(['9000.000000', '0.000000', '9000.000000'], [$s['additions'], $s['deductions'], $s['net']]);
        $this->assertSame(['29001010101011', '123456'], [$s['national_id'], $s['insurance_no']]);
    }

    public function test_notes_one_line_per_active_payment_by_method_and_date(): void
    {
        $s = $this->snapshot(['pay_method' => 'bank', 'bank_account' => 'ACC-1'], [
            ['method' => 'bank_transfer', 'paid_on' => '2026-12-01'], ['method' => 'cash', 'paid_on' => '2026-12-03'],
        ]);

        $this->assertSame([
            ['kind' => 'bank_transfer', 'date' => '2026-12-01', 'account' => 'ACC-1'],
            ['kind' => 'cash', 'date' => '2026-12-03'],
        ], $s['notes']);
    }

    public function test_bank_transfer_prints_the_employee_record_account_and_omits_it_when_blank(): void
    {
        $s = $this->snapshot(['pay_method' => 'cash'], [['method' => 'bank_transfer', 'paid_on' => '2026-12-01']]);

        $this->assertSame([['kind' => 'bank_transfer', 'date' => '2026-12-01']], $s['notes']);
    }

    public function test_no_payment_and_bank_prints_will_bank_not_a_payment_claim(): void
    {
        $s = $this->snapshot(['pay_method' => 'bank', 'bank_account' => 'ACC-2']);
        $this->assertSame([['kind' => 'will_bank', 'account' => 'ACC-2']], $s['notes']);

        $id = $this->employee('office', '2026-01-01', ['pay_method' => 'bank', 'bank_account' => 'ACC-3']);
        Employee::query()->whereKey($id)->update(['bank_account' => null]);
        $this->assertSame([['kind' => 'will_bank']], $this->snapshot(id: $id)['notes']);
    }

    public function test_no_payment_and_cash_prints_will_cash(): void
    {
        $this->assertSame([['kind' => 'will_cash']], $this->snapshot(['pay_method' => 'cash'])['notes']);
    }

    public function test_the_payment_note_is_never_in_the_snapshot(): void
    {
        $s = $this->snapshot([], [['method' => 'cash', 'paid_on' => '2026-12-01', 'note' => 'secret-note']]);

        $this->assertStringNotContainsString('secret-note', json_encode($s));
    }

    public function test_snapshot_freezes_the_insurance_numbers_and_the_company_number_from_the_setting(): void
    {
        $s = $this->snapshot(['insurance_no' => '777'], [], '1111111');

        $this->assertSame(['1111111', '777'], [$s['company_insurance_number'], $s['insurance_no']]);
    }

    public function test_blank_insurance_and_national_numbers_stay_blank(): void
    {
        $s = $this->snapshot();

        $this->assertSame([null, null], [$s['national_id'], $s['insurance_no']]);
    }

    public function test_an_archived_employee_still_snapshots(): void
    {
        $id = $this->employee('office');
        Employee::query()->whereKey($id)->delete();

        $this->assertSame('Office-1', $this->snapshot(id: $id)['name_ar']);
    }

    public function test_the_view_data_names_the_form_and_the_period(): void
    {
        [$view, $data] = app(PayslipPdf::class)->view(['period_start' => '2026-11-01', 'period_end' => '2026-11-30']);

        $this->assertSame('pdf.payslip', $view);
        $this->assertSame('مفردات مرتب', $data['title']);
    }
}
