<?php

namespace Tests\Feature;

use App\Modules\Attendance\Domain\Period;
use App\Modules\Employees\Application\EmployeeService;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Payroll\Application\InsuranceAmounts;
use App\Modules\Payroll\Application\PayrollSheet;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollPeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/** The monthly insurance deduction per employee type (owner, 2026-12-23; calculations §5). */
class InsuranceAmountsTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    private const URL = '/api/v1/insurance-amounts';

    protected function setUp(): void
    {
        parent::setUp();
        $this->cairo('2027-01-20 10:00');
        $this->signIn('hr');
        $this->leaveTypes();
    }

    public function test_the_type_amount_is_deducted_from_the_insured_without_their_own(): void
    {
        foreach (['office', 'engineer', 'permanent_worker'] as $type) {
            $insured = $this->employee($type, '2026-01-01', ['insurance_no' => '123']);
            $uninsured = $this->employee($type);
            $own = $this->employee($type, '2026-01-01', ['insurance_no' => '123', 'insurance_deduction' => '450']);
            $ownUninsured = $this->employee($type, '2026-01-01', ['insurance_deduction' => '450']);
            $exempt = $this->employee($type, '2026-01-01', ['insurance_no' => '123', 'insurance_deduction' => '0']);
            $this->set($type, '2026-11-26', '٣٠٠')->assertOk();

            foreach ([[$insured, '300', true], [$uninsured, '0', false], [$own, '450', true], [$ownUninsured, '450', true], [$exempt, '0', true]] as [$id, $amount, $fixed]) {
                $line = $this->line($type, '2026-11-26', $id);
                $this->assertSame("{$amount}.000000", $line['components']['insurance_employee']['final']);
                $this->assertSame($fixed, $line['insurance_fixed']);
            }
            $this->assertSame(
                bcsub($this->line($type, '2026-11-26', $uninsured)['components']['net']['final'], '300', 6),
                $this->line($type, '2026-11-26', $insured)['components']['net']['final'],
            );
            $this->assertSame('0.000000', $this->line($type, '2026-10-26', $insured)['components']['insurance_employee']['final']);   // before December 2026
            // the sheet and the single line read the same amount
            $sheet = app(PayrollSheet::class)->sheet(Period::startingAt(EmployeeType::from($type), '2026-11-26'));
            $this->assertSame('1200.000000', $sheet['totals']['insurance_employee']);
        }
    }

    public function test_a_new_amount_starts_from_its_month_and_clearing_the_own_amount_returns_to_the_type(): void
    {
        $id = $this->employee('engineer', '2026-01-01', ['insurance_no' => '123']);
        $own = $this->employee('engineer', '2026-01-01', ['insurance_no' => '123', 'insurance_deduction' => '450']);
        $this->set('engineer', '2026-11-26', '300')->assertOk();
        $this->set('engineer', '2026-12-26', '350')->assertOk()
            ->assertJsonPath('data.1.amounts', [['effective_from' => '2026-12-26', 'amount' => '350.000000'], ['effective_from' => '2026-11-26', 'amount' => '300.000000']]);
        app(EmployeeService::class)->addPayChange($own, ['effective_from' => '2026-12-26', 'insurance_deduction' => null]);

        $this->assertSame('300.000000', $this->insurance('2026-11-26', $id));
        $this->assertSame('350.000000', $this->insurance('2026-12-26', $id));
        $this->assertSame('450.000000', $this->insurance('2026-11-26', $own));
        $this->assertSame('350.000000', $this->insurance('2026-12-26', $own));

        // the same month again replaces it, audited with both values
        $this->set('engineer', '2026-11-26', '320')->assertOk()->assertJsonCount(2, 'data.1.amounts');
        $this->assertSame('320.000000', $this->insurance('2026-11-26', $id));
        $this->assertSame(['CREATED', 'CREATED', 'UPDATED'], DB::table('audit_log')->where('entity_type', 'insurance_type_amounts')->orderBy('id')->pluck('event')->all());
    }

    public function test_hr_overrides_the_type_amount_for_one_period_and_a_typed_share_is_refused(): void
    {
        $id = $this->employee('engineer', '2026-01-01', ['insurance_no' => '123']);
        $this->set('engineer', '2026-11-26', '300')->assertOk();
        $url = "/api/v1/payroll/engineer/2026-11-26/employees/{$id}";
        $this->putJson("{$url}/entry", ['insurance_employee' => '100', 'version' => null])->assertUnprocessable();
        $this->postJson("{$url}/overrides", ['component' => 'insurance_employee', 'amount' => '100', 'reason' => 'Agreed'])->assertCreated()
            ->assertJsonPath('data.components.insurance_employee.final', '100.000000');
        $this->assertSame('300.000000', $this->insurance('2026-12-26', $id));
    }

    public function test_an_amount_never_changes_a_closed_payroll(): void
    {
        PayrollPeriod::create(['employee_type' => 'engineer', 'period_start' => '2026-12-26', 'period_end' => '2027-01-25', 'state' => 'closed']);
        $this->set('engineer', '2026-11-26', '300')->assertStatus(423);   // it would run into January
        $this->set('engineer', '2026-12-26', '300')->assertStatus(423);
        $this->set('office', '2026-12-26', '300')->assertOk();            // another type's payroll
        $this->set('engineer', '2027-01-26', '300')->assertOk();
        $this->assertSame(0, DB::table('insurance_type_amounts')->where(['employee_type' => 'engineer'])->where('effective_from', '<', '2027-01-26')->count());
    }

    public function test_the_body_is_validated_and_the_list_counts_who_has_a_number(): void
    {
        $this->employee('office', '2026-01-01', ['insurance_no' => '123']);
        $this->employee('office');
        foreach ([['2026-12-01', '300'], ['2026-10-26', '300'], ['2026-11-26', '-1'], ['2026-11-26', ''], ['', '300']] as [$from, $amount]) {
            $this->set('office', $from, $amount)->assertUnprocessable();
        }
        $this->putJson(self::URL.'/day_laborer', ['effective_from' => '2026-12-01', 'amount' => '300'])->assertNotFound();
        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.0', ['type' => 'office', 'insured' => 1, 'uninsured' => 1, 'amounts' => []]);
        $this->assertThrows(fn () => app(InsuranceAmounts::class)->set(EmployeeType::Office, '2026-12-27', '1'), ValidationException::class);
    }

    public function test_only_payroll_permissions_reach_it(): void
    {
        $this->signIn('ceo');
        $this->getJson(self::URL)->assertOk();
        $this->set('office', '2026-11-26', '300')->assertForbidden();
        $this->signIn('manager');
        $this->getJson(self::URL)->assertForbidden();
        $this->set('office', '2026-11-26', '300')->assertForbidden();
    }

    private function set(string $type, string $from, string $amount): TestResponse
    {
        return $this->putJson(self::URL."/{$type}", ['effective_from' => $from, 'amount' => $amount]);
    }

    /** @return array<string, mixed> */
    private function line(string $type, string $start, string $id): array
    {
        return app(PayrollSheet::class)->employee(Period::startingAt(EmployeeType::from($type), $start), $id);
    }

    private function insurance(string $start, string $id): string
    {
        return $this->line('engineer', $start, $id)['components']['insurance_employee']['final'];
    }
}
