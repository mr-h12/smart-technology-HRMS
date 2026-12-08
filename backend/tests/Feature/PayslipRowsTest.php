<?php

namespace Tests\Feature;

use App\Modules\Attendance\Domain\Period;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Payroll\Application\PayrollSheet;
use App\Modules\Payroll\Domain\PayrollRefusal;
use App\Modules\Payroll\Domain\PayrollRefused;
use App\Modules\Pdf\Application\Types\PayslipRows;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/** Which rows a payslip prints, from a line's components: the template rows, the non-zero extras, and a total that is the snapshot net. */
final class PayslipRowsTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    /**
     * @param  array<string, string>  $finals
     * @return array<string, array{computed: string, override: null, final: string}>
     */
    private static function components(array $finals): array
    {
        return array_map(fn (string $v) => ['computed' => $v, 'override' => null, 'final' => $v], $finals);
    }

    /** An office line: net = 9000 + 100 + 50 + 30 - 20 - 10. */
    private static function office(array $with = []): array
    {
        return self::components([
            'salary' => '9000.000000', 'insured_basic' => '2000.000000', 'incentives' => '7000.000000', 'travel' => '100.000000',
            'overtime' => '50.000000', 'tower' => '30.000000', 'lateness' => '20.000000', 'advances' => '10.000000', 'absence' => '0.000000',
            'insurance_company' => '500.000000', 'net' => '9150.000000', ...$with,
        ]);
    }

    /** An engineer line: net = 9000 + 200 + 100 + 50 - 10 - 40. */
    private static function engineer(array $with = []): array
    {
        return self::components([
            'salary' => '9000.000000', 'insured_basic' => '3000.000000', 'incentives' => '6000.000000', 'transport' => '200.000000',
            'outside' => '100.000000', 'overtime' => '50.000000', 'lateness' => '10.000000', 'advances' => '0.000000', 'absence' => '40.000000',
            'insurance_company' => '400.000000', 'net' => '9300.000000', ...$with,
        ]);
    }

    /** @return list<array{string, string, string}> [key, kind, amount] */
    private static function flat(array $result): array
    {
        return array_map(fn (array $r) => [$r['key'], $r['kind'], $r['amount']], $result['rows']);
    }

    public function test_office_prints_travel_and_tower_as_transport_and_never_repeats_tower(): void
    {
        $result = PayslipRows::of('office', self::office());

        $this->assertSame([
            ['insured_basic', 'add', '2000.000000'], ['incentives', 'add', '7000.000000'], ['travel', 'add', '100.000000'],
            ['overtime', 'add', '50.000000'], ['transport', 'add', '30.000000'], ['lateness', 'deduct', '20.000000'],
            ['advances', 'deduct', '10.000000'], ['absence', 'deduct', '0.000000'],
        ], self::flat($result));
        $this->assertSame(['9180.000000', '30.000000', '9150.000000'], [$result['additions'], $result['deductions'], $result['net']]);
    }

    public function test_engineer_and_permanent_worker_print_transport_and_outside_not_travel(): void
    {
        foreach (['engineer', 'permanent_worker'] as $group) {
            $keys = array_column(PayslipRows::of($group, self::engineer())['rows'], 'key');

            $this->assertSame(['insured_basic', 'incentives', 'overtime', 'transport', 'outside', 'lateness', 'advances', 'absence'], $keys, $group);
        }
    }

    public function test_zero_template_rows_still_print_in_order(): void
    {
        $zero = self::components([
            'salary' => '0.000000', 'insured_basic' => '0.000000', 'incentives' => '0.000000', 'transport' => '0.000000', 'outside' => '0.000000',
            'overtime' => '0.000000', 'lateness' => '0.000000', 'advances' => '0.000000', 'absence' => '0.000000', 'net' => '0.000000',
        ]);

        $result = PayslipRows::of('engineer', $zero);

        $this->assertCount(8, $result['rows']);
        $this->assertSame(['0.000000', '0.000000', '0.000000'], [$result['additions'], $result['deductions'], $result['net']]);
    }

    public function test_non_zero_extras_print_after_the_template_rows(): void
    {
        $extras = ['bonus' => '25.000000', 'unpaid_leave' => '5.000000', 'sick_cut' => '4.000000', 'not_employed' => '3.000000',
            'negligence' => '2.000000', 'deduction' => '1.000000', 'insurance_employee' => '60.000000', 'income_tax' => '70.000000', 'wages' => '0.000000'];
        $components = self::engineer([...$extras, 'net' => '9300.000000']);
        // net = 9300 + 25 - (5 + 4 + 3 + 2 + 1 + 60 + 70)
        $components['net'] = ['computed' => '9180.000000', 'override' => null, 'final' => '9180.000000'];

        $result = PayslipRows::of('engineer', $components);

        $this->assertSame(['bonus', 'unpaid_leave', 'sick_cut', 'not_employed', 'negligence', 'deduction', 'insurance_employee', 'income_tax'],
            array_column(array_slice($result['rows'], 8), 'key'));
        $this->assertSame(['add', 'deduct', 'deduct', 'deduct', 'deduct', 'deduct', 'deduct', 'deduct'], array_column(array_slice($result['rows'], 8), 'kind'));
        $this->assertSame('9180.000000', $result['net']);
    }

    public function test_insurance_company_salary_and_net_never_print(): void
    {
        foreach (['office' => self::office(), 'engineer' => self::engineer()] as $group => $components) {
            $keys = array_column(PayslipRows::of($group, $components)['rows'], 'key');

            $this->assertSame([], array_values(array_intersect($keys, ['insurance_company', 'salary', 'net'])), $group);
            $this->assertCount(count($keys), array_unique($keys), "{$group}: no row twice");
        }
    }

    public function test_additions_minus_deductions_equal_the_snapshot_net_for_each_of_the_three_types(): void
    {
        $this->cairo('2026-11-05 10:00');
        $this->signIn('hr');
        $this->leaveTypes();
        foreach (['office' => '2026-11-01', 'engineer' => '2026-10-26', 'permanent_worker' => '2026-10-26'] as $type => $start) {
            $id = $this->employee($type, '2026-01-01', ['insured_basic' => '2500']);
            $p = Period::startingAt(EmployeeType::from($type), $start);
            app(PayrollSheet::class)->saveEntry($p, $id, ['bonus' => '120', 'income_tax' => '33.5', 'insurance_employee' => '210'], null);

            $components = app(PayrollSheet::class)->employee($p, $id)['components'];
            $result = PayslipRows::of($type, $components);

            $this->assertSame(bcsub($result['additions'], $result['deductions'], 6), $result['net'], $type);
            $this->assertSame(bcadd($components['net']['final'], '0', 6), $result['net'], $type);
            $this->assertNotContains('salary', array_column($result['rows'], 'key'));
            $this->assertFalse(PayslipRows::netOverridden($type, $components), $type);
            if ($type !== 'office') {   // the field types now carry the bonus HR typed (Q24): one add row
                $bonus = array_values(array_filter($result['rows'], fn (array $r) => $r['key'] === 'bonus'));
                $this->assertCount(1, $bonus, $type);
                $this->assertSame(['add', '120.000000'], [$bonus[0]['kind'], $bonus[0]['amount']], $type);
            }
        }
    }

    public function test_an_overridden_component_prints_its_final_value(): void
    {
        $components = self::engineer();
        $components['transport'] = ['computed' => '200.000000', 'override' => ['id' => 'x', 'amount' => '250.000000', 'reason' => 'r', 'inputs_changed' => false], 'final' => '250.000000'];
        $components['net'] = ['computed' => '9300.000000', 'override' => null, 'final' => '9350.000000'];

        $rows = PayslipRows::of('engineer', $components)['rows'];

        $this->assertSame('250.000000', $rows[array_search('transport', array_column($rows, 'key'), true)]['amount']);
    }

    public function test_incentives_is_final_salary_minus_final_insured_basic_under_a_salary_override(): void
    {
        $components = self::office();
        $components['salary'] = ['computed' => '9000.000000', 'override' => ['id' => 'x', 'amount' => '9500.000000', 'reason' => 'r', 'inputs_changed' => false], 'final' => '9500.000000'];
        // An override on incentives itself is not used.
        $components['incentives'] = ['computed' => '7000.000000', 'override' => ['id' => 'y', 'amount' => '1.000000', 'reason' => 'r', 'inputs_changed' => false], 'final' => '1.000000'];
        $components['net'] = ['computed' => '9150.000000', 'override' => null, 'final' => '9650.000000'];

        $result = PayslipRows::of('office', $components);

        $this->assertSame('7500.000000', $result['rows'][1]['amount']);
        $this->assertSame('9650.000000', $result['net']);
    }

    public function test_blank_insured_basic_puts_all_of_the_salary_in_incentives(): void
    {
        $components = self::office(['insured_basic' => '0.000000']);
        $components['insured_basic'] = ['computed' => '0.000000', 'override' => null, 'final' => '0.000000'];

        $result = PayslipRows::of('office', $components);

        $this->assertSame(['0.000000', '9000.000000'], [$result['rows'][0]['amount'], $result['rows'][1]['amount']]);
        $this->assertSame('9150.000000', $result['net']);
    }

    public function test_insured_basic_above_salary_prints_negative_incentives_under_additions(): void
    {
        $components = self::office(['insured_basic' => '10000.000000']);

        $result = PayslipRows::of('office', $components);

        $this->assertSame(['incentives', 'add', '-1000.000000'], self::flat($result)[1]);
        $this->assertSame('9150.000000', $result['net']);
    }

    public function test_a_net_that_does_not_match_is_refused_with_the_employee_code(): void
    {
        $components = self::office();
        $components['net'] = ['computed' => '9150.000000', 'override' => ['id' => 'x', 'amount' => '9000.000000', 'reason' => 'r', 'inputs_changed' => false], 'final' => '9000.000000'];

        try {
            PayslipRows::of('office', $components, '17');
            $this->fail('expected PayrollRefused');
        } catch (PayrollRefused $e) {
            $this->assertSame(PayrollRefusal::PayslipNetMismatch, $e->reason);
            $this->assertSame([['field' => 'employee', 'code' => 'payslip_net_mismatch', 'message' => '17']], $e->details);
        }
    }
}
