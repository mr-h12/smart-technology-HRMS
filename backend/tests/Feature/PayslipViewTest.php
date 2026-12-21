<?php

namespace Tests\Feature;

use App\Modules\Pdf\Application\Types\PayslipPdf;
use App\Modules\Pdf\Application\Types\PayslipRows;
use Tests\TestCase;

/** The payslip page as HTML: what it prints and where, on a fixture snapshot (the real render is the smoke's). */
final class PayslipViewTest extends TestCase
{
    /** @return array<string, array{computed: string, override: null, final: string}> */
    private static function components(array $finals): array
    {
        return array_map(fn (string $v) => ['computed' => $v, 'override' => null, 'final' => $v], $finals);
    }

    /**
     * @param  array<string, mixed>  $with  snapshot keys to replace
     * @param  array<string, string>  $components  component finals to replace
     * @return array<string, mixed>
     */
    private static function snapshot(string $group = 'engineer', array $with = [], array $components = []): array
    {
        $office = $group === 'office';
        $finals = [
            'salary' => '9000.000000', 'insured_basic' => '2000.000000', 'incentives' => '7000.000000', 'overtime' => '50.000000',
            'lateness' => '20.000000', 'advances' => '10.000000', 'absence' => '0.000000', 'net' => '9020.000000',
            ...($office ? ['travel' => '0.000000', 'tower' => '0.000000'] : ['transport' => '0.000000', 'outside' => '0.000000']), ...$components,
        ];
        $period = $office ? ['2026-11-01', '2026-11-30'] : ['2026-10-26', '2026-11-25'];

        return [
            'name_ar' => 'عمر على محمد', 'name_en' => 'Omar', 'code' => '12', 'gender' => 'male', 'national_id' => '29512141601032', 'insurance_no' => '77820297',
            'company_insurance_number' => '2836522', 'group' => $group, 'period_start' => $period[0], 'period_end' => $period[1], 'snapshot_number' => 1,
            ...PayslipRows::of($group, self::components($finals)),
            'notes' => [['kind' => 'will_cash']], 'shows_pay' => true, 'payroll_period_id' => '01a228d4-0000-7000-8000-000000000001', ...$with,
        ];
    }

    /** The page's text, one space between words. */
    private function text(array $snapshot, int $serial = 7): string
    {
        $pdf = app(PayslipPdf::class);
        [$view, $data] = $pdf->view($snapshot);
        $html = view($view, [
            'snapshot' => $snapshot, 'serial' => $serial, 'signature' => null, 'feminine' => ($snapshot['gender'] ?? null) === 'female',
            'markaziArabic' => '', 'markaziLatin' => '', 'carlito' => '', ...$data,
        ])->render();

        return preg_replace('/\s+/u', ' ', trim(html_entity_decode(strip_tags(preg_replace('/<(style|title)\b.*?<\/\1>/s', '', $html)))));
    }

    private function html(array $snapshot, int $serial = 7): string
    {
        [$view, $data] = app(PayslipPdf::class)->view($snapshot);

        return view($view, [
            'snapshot' => $snapshot, 'serial' => $serial, 'signature' => null, 'feminine' => false,
            'markaziArabic' => '', 'markaziLatin' => '', 'carlito' => '', ...$data,
        ])->render();
    }

    public function test_title_month_is_the_period_end_month_and_field_types_print_the_dates_line(): void
    {
        $text = $this->text(self::snapshot('engineer'));

        $this->assertStringContainsString('راتب شهر 11/2026', $text);
        $this->assertStringContainsString('من 2026/10/26 إلى 2026/11/25', $text);
    }

    public function test_office_title_is_its_calendar_month_with_the_dates_line(): void
    {
        $text = $this->text(self::snapshot('office'));

        $this->assertStringContainsString('راتب شهر 11/2026', $text);
        $this->assertStringContainsString('من 2026/11/01 إلى 2026/11/30', $text);
    }

    public function test_masculine_and_feminine_wording_changes_only_the_two_labels(): void
    {
        $male = $this->text(self::snapshot('engineer'));
        $female = $this->text(self::snapshot('engineer', ['gender' => 'female']));

        $this->assertStringContainsString('اسم الموظف/', $male);
        $this->assertStringContainsString('توقيع الموظف/', $male);
        $this->assertStringContainsString('اسم الموظفة/', $female);
        $this->assertStringContainsString('توقيع الموظفة/', $female);
        $this->assertSame(substr_count($male, 'الموظف'), 2);
        $this->assertSame(str_replace('الموظفة', 'الموظف', $female), $male);
    }

    public function test_table_rows_in_the_template_order_with_two_decimals_and_the_total_row(): void
    {
        $text = $this->text(self::snapshot('office', [], ['travel' => '100.000000', 'tower' => '30.000000', 'net' => '9150.000000']));

        $positions = array_map(fn (string $label) => mb_strpos($text, $label), [
            'البنود', 'أضافة', 'خصم', 'الصافى', 'ملاحظات', 'الراتب الأساسي', 'حوافز', 'بدل سفر', 'وقت أضافى', 'بدل انتقالات', 'تأخير', 'سلفه', 'غياب', 'اجمالى الراتب',
        ]);
        $this->assertNotContains(false, $positions);
        $this->assertSame($positions, array_values(array_unique($positions)));
        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions, 'the template order');
        foreach (['2000.00', '7000.00', '100.00', '30.00', '20.00', '10.00', '9180.00', '30.00', '9150.00'] as $amount) {
            $this->assertStringContainsString($amount, $text);
        }
        $this->assertStringNotContainsString('000000', $text);
    }

    public function test_the_net_column_signs_each_row_and_adds_up_to_the_total_row(): void
    {
        // A negative deduction (a refund) is a plus in the net column, never a double minus; a deduction smaller than a cent prints 0.00, never -0.00.
        $html = $this->html(self::snapshot('engineer', [], ['deduction' => '-5.000000', 'negligence' => '0.001000', 'net' => '9024.999000']));

        preg_match_all('/<tr[^>]*>(.*?)<\/tr>/s', substr($html, (int) strpos($html, '<tbody>')), $rows);
        $nets = [];
        foreach ($rows[1] as $row) {
            preg_match_all('/<td class="n"><bdi>(.*?)<\/bdi><\/td>/s', $row, $cells);
            $nets[] = $cells[1][2] ?? null;
        }
        $total = array_pop($nets);
        $this->assertSame('9025.00', $total);
        $this->assertNotContains(null, $nets);
        $this->assertStringContainsString('-20.00', implode(' ', $nets), 'a deduction prints negative');
        $this->assertStringNotContainsString('--', implode(' ', $nets));
        $this->assertStringNotContainsString('-0.00', implode(' ', $nets));
        $this->assertEqualsWithDelta((float) $total, array_sum(array_map('floatval', $nets)), 0.011, 'the column adds up to the total row');
    }

    public function test_field_types_print_transport_and_outside_not_travel(): void
    {
        $text = $this->text(self::snapshot('permanent_worker', [], ['transport' => '40.000000', 'outside' => '60.000000', 'net' => '9120.000000']));

        $this->assertStringContainsString('بدل انتقالات', $text);
        $this->assertStringContainsString('خارج الإسكندرية', $text);
        $this->assertStringNotContainsString('بدل سفر', $text);
    }

    public function test_extra_components_print_after_the_template_rows_before_the_total(): void
    {
        $text = $this->text(self::snapshot('engineer', [], ['bonus' => '25.000000', 'income_tax' => '5.000000', 'net' => '9040.000000']));

        $this->assertGreaterThan(mb_strpos($text, 'غياب'), mb_strpos($text, 'مكافأة'));
        $this->assertLessThan(mb_strpos($text, 'اجمالى الراتب'), mb_strpos($text, 'ضريبة'));
        $this->assertLessThan(mb_strpos($text, 'اجمالى الراتب'), mb_strpos($text, 'مكافأة'));
    }

    public function test_amounts_are_two_decimals_without_rounding_the_snapshot(): void
    {
        $text = $this->text(self::snapshot('office', [], [
            'salary' => '1234.505000', 'insured_basic' => '0.000000', 'incentives' => '1234.505000', 'overtime' => '0.000000', 'lateness' => '0.000000',
            'advances' => '0.000000', 'net' => '1234.505000',
        ]));

        $this->assertStringContainsString('1234.51', $text);
        $this->assertStringNotContainsString('1234.505', $text);
        $this->assertStringNotContainsString('1,234', $text);
    }

    public function test_notes_cell_wording_for_each_note_kind(): void
    {
        $note = fn (array $note) => $this->text(self::snapshot('office', ['notes' => [$note]]));

        $this->assertStringContainsString('تم تحويل الراتب على حساب بنكي رقم/ 1234 بتاريخ 2026/12/01', $note(['kind' => 'bank_transfer', 'date' => '2026-12-01', 'account' => '1234']));
        $this->assertStringContainsString('تم تحويل الراتب على حساب بنكي بتاريخ 2026/12/01', $note(['kind' => 'bank_transfer', 'date' => '2026-12-01']));
        $this->assertStringContainsString('استلام نقدي بتاريخ 2026/12/03', $note(['kind' => 'cash', 'date' => '2026-12-03']));
        $this->assertStringContainsString('يُصرف بتحويل على حساب بنكي رقم/ 99', $note(['kind' => 'will_bank', 'account' => '99']));
        $this->assertStringContainsString('يُصرف بتحويل على حساب بنكي', $note(['kind' => 'will_bank']));
        $this->assertStringContainsString('يُصرف نقدًا', $note(['kind' => 'will_cash']));
        $this->assertStringNotContainsString('تم تحويل', $note(['kind' => 'will_bank']));
        $this->assertStringNotContainsString('استلام نقدي', $note(['kind' => 'will_cash']));
    }

    public function test_two_payments_print_one_line_each(): void
    {
        $text = $this->text(self::snapshot('office', ['notes' => [
            ['kind' => 'bank_transfer', 'date' => '2026-12-01', 'account' => '1234'], ['kind' => 'cash', 'date' => '2026-12-03'],
        ]]));

        $this->assertStringContainsString('بتاريخ 2026/12/01', $text);
        $this->assertStringContainsString('استلام نقدي بتاريخ 2026/12/03', $text);
    }

    /** HR and the CEO sign every payslip beside the employee (owner, 2026-12-18); with no stamp each line prints blank. */
    public function test_hr_and_ceo_signature_lines_beside_the_employees(): void
    {
        $text = $this->text(self::snapshot('engineer'));

        $this->assertStringContainsString('توقيع الموظف/', $text);
        $this->assertStringContainsString('توقيع مدير الشركة', $text);
        $this->assertStringContainsString('توقيع الموارد البشرية', $text);
        $this->assertSame(3, substr_count($text, 'توقيع'));
    }

    public function test_company_insurance_number_comes_from_the_snapshot_not_a_literal(): void
    {
        $text = $this->text(self::snapshot('engineer', ['company_insurance_number' => '1111111']));

        $this->assertStringContainsString('1111111', $text);
        $this->assertStringNotContainsString('2836522', $text);
        $this->assertStringContainsString('سمارت تكنولوجى للأنظمة المتكاملة', $text);
        $this->assertStringContainsString('29512141601032', $text);
        $this->assertStringContainsString('77820297', $text);
    }

    public function test_blank_numbers_print_their_labels_with_nothing_after(): void
    {
        $text = $this->text(self::snapshot('engineer', ['national_id' => null, 'insurance_no' => null]));

        $this->assertStringContainsString('الرقم القومى/', $text);
        $this->assertStringNotContainsString('null', $text);
    }

    public function test_serial_is_printed_inside_the_sheet(): void
    {
        $html = $this->html(self::snapshot('engineer'), 42);

        $this->assertMatchesRegularExpression('/<div class="sheet">.*الرقم المسلسل <bdi>42<\/bdi>.*<\/div>\s*<\/main>/su', $html);
    }

    public function test_the_view_has_no_fixed_serial_div_for_paper_bare(): void
    {
        $html = $this->html(self::snapshot('engineer'));

        $this->assertSame(1, substr_count($html, 'class="serial"'), 'one serial: the sheet\'s own');
        $this->assertDoesNotMatchRegularExpression('/<\/main>\s*<div class="serial">/', $html);
        $this->assertDoesNotMatchRegularExpression('/\.sheet \.serial\s*\{[^}]*position:\s*fixed/', $html);
    }

    public function test_the_page_is_one_a4_sheet_that_breaks_before_the_next(): void
    {
        $html = $this->html(self::snapshot('engineer'));

        $this->assertStringContainsString('210mm', $html);
        $this->assertStringContainsString('break-before: page', $html);
    }
}
