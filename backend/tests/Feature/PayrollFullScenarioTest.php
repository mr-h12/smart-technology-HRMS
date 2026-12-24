<?php

namespace Tests\Feature;

use App\Modules\Attendance\Application\AttendanceLocks;
use App\Modules\Employees\Application\EmployeeService;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Identity\Infrastructure\Eloquent\User;
use App\Modules\Settings\Application\BusinessRules;
use App\Modules\Sites\Infrastructure\Eloquent\Residence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/**
 * The full payroll scenario of docs/superpowers/plans/2026-11-29-payroll-full-test-plan.md §2: an office employee, an engineer, a
 * permanent worker, a day laborer (two periods, a wage change between them) and a site manager who is also an employee, on three
 * sites (Alexandria with no allowance, Alexandria with a 25% allowance, outside Alexandria with a fixed 100). Every input goes
 * through the API as the role that makes it: HR's days, entries and advances, the site manager's day and wage proposal, HR's
 * approvals, the CEO's approval. Every expected figure was computed by hand from docs/calculations.md before the run.
 *
 * Known gap: a late permission does not exist yet (owner, 2026-12-02: to be built for every type), so the office employee's
 * 4 November lateness (30 chargeable minutes, 18.75) is charged; the plan's 7,187.50 with the permission is 7,168.75 without it.
 * Names are fake placeholders.
 */
class PayrollFullScenarioTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    private const OFFICE = '2026-10-26';

    private const FIELD = '2026-10-26';

    private const DAY_1 = '2026-11-01';

    private const DAY_2 = '2026-11-16';

    /** @var array<string, string> */
    private array $leave;

    private string $siteA;

    private string $siteB;

    private string $siteC;

    private User $hr;

    private User $manager;

    private string $office;

    private string $engineer;

    private string $worker;

    private string $laborer;

    private string $managerEmployee;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cairo('2026-11-01 08:00');
        $this->hr = $this->signIn('hr');
        $this->leave = $this->leaveTypes();
        app(BusinessRules::class)->update(['worker_shift_start' => '09:00', 'worker_shift_end' => '16:00']);   // the owner's field shift (R19)

        $this->siteA = $this->workSite('Site-A');
        $this->siteB = $this->workSite('Site-B');
        $this->siteC = $this->workSite('Site-C', true);   // outside Alexandria
        $this->postJson("/api/v1/sites/{$this->siteB}/allowance-rules", ['effective_from' => '2026-01-01', 'mode' => 'share_of_wage', 'value' => '0.25'])->assertCreated();
        $this->postJson("/api/v1/sites/{$this->siteC}/allowance-rules", ['effective_from' => '2026-01-01', 'mode' => 'fixed', 'value' => '100'])->assertCreated();
        $this->manager = $this->managerOf($this->siteA, $this->siteB);
        $this->managerOf($this->siteC);

        $r1 = (string) Residence::create(['name_ar' => 'Residence-1'])->getKey();
        $r2 = (string) Residence::create(['name_ar' => 'Residence-2'])->getKey();
        foreach ([[$r1, $this->siteA, '35'], [$r1, $this->siteB, '40'], [$r2, $this->siteA, '30']] as [$r, $s, $amount]) {
            $this->postJson('/api/v1/fares', ['residence_id' => $r, 'site_id' => $s, 'effective_from' => '2026-01-01', 'amount' => $amount])->assertCreated();
        }

        $this->office = $this->employee('office', '2026-01-01', ['salary' => '8000', 'raise' => '1000', 'insured_basic' => '6000']);
        $this->engineer = $this->employee('engineer', '2026-01-01', ['salary' => '7200']);
        app(EmployeeService::class)->assignManager($this->engineer, ['manager_id' => $this->manager->id, 'effective_from' => '2026-01-01']);
        $this->postJson("/api/v1/employees/{$this->engineer}/fare-overrides", ['site_id' => $this->siteB, 'effective_from' => '2026-01-01', 'amount' => '40'])->assertCreated();
        $this->worker = $this->employee('permanent_worker', '2026-01-01', ['salary' => '5760', 'residence_id' => $r2]);
        $this->homeSite($this->worker, $this->siteA, '2026-01-01');
        $this->laborer = $this->employee('day_laborer', '2026-01-01', ['daily_wage' => '360', 'residence_id' => $r1]);
        $this->homeSite($this->laborer, $this->siteA, '2026-01-01');
        $this->postJson("/api/v1/employees/{$this->laborer}/fare-overrides", ['site_id' => $this->siteC, 'effective_from' => '2026-01-01', 'amount' => '60'])->assertCreated();
        $this->managerEmployee = $this->employee('engineer', '2026-01-01', ['salary' => '8640']);
        DB::table('employees')->where('id', $this->managerEmployee)->update(['user_id' => $this->manager->id]);   // the site manager is also an employee
    }

    public function test_office_employee(): void
    {
        $this->cairo('2026-11-30 12:00');
        // lateness: 5 + 0 + 30 (no late permission yet) + 45 = 80 chargeable minutes, less 10 exempted = 70 × 0.625
        foreach (['2026-11-02' => '09:20', '2026-11-03' => '09:10', '2026-11-04' => '09:45', '2026-11-05' => '10:00'] as $date => $in) {
            $this->day($this->office, $date, ['site_id' => null, 'in_time' => $in, 'out_time' => '17:00']);
        }
        $this->leaveDay($this->office, ['2026-11-09' => 'absent', '2026-11-10' => 'absent', '2026-11-11' => 'unpaid', '2026-11-12' => 'sick', '2026-11-16' => 'annual', '2026-11-17' => 'annual']);
        $this->entry('office', self::OFFICE, $this->office, [
            'ot_minutes' => 120, 'travel_days' => 1, 'tower_days' => 2, 'bonus' => '500', 'negligence' => '100', 'lateness_exemption_minutes' => 10,
            'insurance_employee' => '700', 'insurance_company' => '1300', 'income_tax' => '150',
        ]);
        $this->postJson("/api/v1/advances/employees/{$this->office}/advances", ['idempotency_key' => fake()->uuid(), 'date' => '2026-11-01', 'amount' => '3000', 'installments' => 3])->assertCreated();

        $this->assertLine('office', self::OFFICE, $this->office, [
            'salary' => '9000', 'travel' => '300', 'tower' => '150', 'overtime' => '112.5', 'bonus' => '500',
            'lateness' => '43.75', 'absence' => '600', 'unpaid_leave' => '300', 'sick_cut' => '0', 'negligence' => '100',
            'insurance_employee' => '700', 'income_tax' => '150', 'advances' => '1000',
            'insurance_company' => '1300', 'insured_basic' => '6000', 'incentives' => '3000', 'net' => '7168.75',
        ]);
    }

    public function test_engineer_with_overtime_the_site_manager_wrote_and_hr_approved(): void
    {
        // 3 Nov: the site manager writes 09:00–17:30; the 90 minutes wait for HR as a request, then HR approves them
        $this->cairo('2026-11-03 18:00');
        $this->actingAs($this->manager, 'api');
        $rows = $this->postJson('/api/v1/attendance/site-day', ['site_id' => $this->siteA, 'date' => '2026-11-03', 'rows' => [
            ['employee_id' => $this->engineer, 'site_id' => $this->siteA, 'in_time' => '09:00', 'out_time' => '17:30', 'version' => null],
        ]])->assertOk()->json('data.rows');
        $request = collect($rows)->firstWhere('employee.id', $this->engineer)['requests']['overtime'];
        $this->assertSame([90, 'pending'], [$request['minutes'], $request['status']]);

        $this->cairo('2026-11-30 12:00');
        $this->actingAs($this->hr, 'api');
        $this->day($this->engineer, '2026-11-02', ['site_id' => $this->siteA, 'in_time' => '09:25', 'out_time' => '16:00']);   // 25 raw, 10 chargeable
        $this->day($this->engineer, '2026-11-04', ['site_id' => $this->siteC, 'in_time' => '09:00', 'out_time' => '16:00', 'outside_minutes' => 120]);
        $this->day($this->engineer, '2026-11-05', ['site_id' => $this->siteA, 'in_time' => '09:00', 'out_time' => '15:00']);   // early: a flag only
        foreach (['2026-11-08', '2026-11-09', '2026-11-10', '2026-11-11', '2026-11-12'] as $date) {
            $this->day($this->engineer, $date, ['site_id' => $this->siteB, 'in_time' => '09:00', 'out_time' => '16:00', ...($date === '2026-11-10' ? ['advance_amount' => '400'] : [])]);
        }
        $this->leaveDay($this->engineer, ['2026-11-15' => 'absent']);
        $this->entry('engineer', self::FIELD, $this->engineer, ['deduction' => '150', 'deduction_reason' => 'Scenario', 'insurance_employee' => '500', 'income_tax' => '80']);

        $before = ['salary' => '7200', 'transport' => '200', 'overtime' => '0', 'outside' => '60', 'lateness' => '7.5', 'absence' => '240',
            'deduction' => '150', 'insurance_employee' => '500', 'income_tax' => '80', 'advances' => '400', 'net' => '6082.5'];
        $this->assertLine('engineer', self::FIELD, $this->engineer, $before);

        $this->postJson("/api/v1/attendance/requests/{$request['id']}/approve", ['version' => $request['version']])->assertOk();
        $line = $this->assertLine('engineer', self::FIELD, $this->engineer, [...$before, 'overtime' => '67.5', 'net' => '6150']);
        $this->assertContains('early_departure:60', $this->dayFlags('engineer', self::FIELD, $this->engineer, '2026-11-05'));
        $this->assertNotContains('no_fare', $line['flags'], 'an engineer without an override at a site gets 0 and no flag');
    }

    public function test_permanent_worker(): void
    {
        $this->cairo('2026-11-30 12:00');
        $this->day($this->worker, '2026-11-02', ['site_id' => $this->siteA, 'in_time' => '09:40', 'out_time' => '16:00', 'transport' => 'full']);   // 25 chargeable × 0.4 × 2
        foreach (['2026-11-04', '2026-11-05', '2026-11-08', '2026-11-09', '2026-11-10', '2026-11-11', '2026-11-12', '2026-11-14', '2026-11-15'] as $date) {
            $this->day($this->worker, $date, ['site_id' => $this->siteA, 'in_time' => '09:00', 'out_time' => '16:00', 'transport' => 'full']);
        }
        foreach (['2026-11-16', '2026-11-17'] as $date) {
            $this->day($this->worker, $date, ['site_id' => $this->siteA, 'in_time' => '09:00', 'out_time' => '16:00', 'transport' => 'half']);
        }
        // 3 Nov outside Alexandria: out 18:00 → 120 OT minutes, plus 50 outside money; no transport that day
        $this->day($this->worker, '2026-11-03', ['site_id' => $this->siteC, 'in_time' => '09:00', 'out_time' => '18:00', 'outside_amount' => '50', 'transport' => 'none']);
        $this->leaveDay($this->worker, ['2026-11-18' => 'absent']);
        $this->entry('permanent_worker', self::FIELD, $this->worker, ['insurance_employee' => '300']);

        $this->assertLine('permanent_worker', self::FIELD, $this->worker, [
            'salary' => '5760', 'transport' => '330', 'overtime' => '72', 'outside' => '50', 'lateness' => '20', 'absence' => '192',
            'insurance_employee' => '300', 'net' => '5700',
        ]);
    }

    public function test_day_laborer_first_half_and_its_site_costs(): void
    {
        $this->cairo('2026-11-30 12:00');
        foreach (['2026-11-01', '2026-11-05', '2026-11-07', '2026-11-08'] as $date) {
            $this->day($this->laborer, $date, ['site_id' => $this->siteA, 'in_time' => '09:00', 'out_time' => '16:00']);
        }
        $this->day($this->laborer, '2026-11-02', ['site_id' => $this->siteA, 'in_time' => '09:35', 'out_time' => '16:00']);   // 35 raw, 20 chargeable
        $this->day($this->laborer, '2026-11-03', ['site_id' => $this->siteA, 'in_time' => '09:00', 'out_time' => '17:00']);   // HR's departure: 60 OT at once
        $this->day($this->laborer, '2026-11-04', ['site_id' => $this->siteA, 'in_time' => '09:00', 'out_time' => '13:00']);   // early: full wage, a flag
        $this->day($this->laborer, '2026-11-09', ['site_id' => $this->siteA, 'in_time' => '09:00', 'out_time' => '16:00', 'advance_amount' => '500']);
        foreach (['2026-11-10', '2026-11-12', '2026-11-14'] as $date) {
            $this->day($this->laborer, $date, ['site_id' => $this->siteB, 'in_time' => '09:00', 'out_time' => '16:00']);
        }
        $this->day($this->laborer, '2026-11-15', ['site_id' => $this->siteC, 'in_time' => '09:00', 'out_time' => '16:00']);
        $this->leaveDay($this->laborer, ['2026-11-11' => 'absent']);
        $this->putJson("/api/v1/advances/employees/{$this->laborer}/plan", ['day' => '2026-11-09', 'installments' => 2, 'version' => null])->assertOk();

        $this->assertLine('day_laborer', self::DAY_1, $this->laborer, [
            'wages' => '4320', 'allowance' => '370', 'transport' => '460', 'overtime' => '67.5', 'lateness' => '30', 'advances' => '250', 'net' => '4937.5',
        ]);
        $this->assertContains('early_departure:180', $this->dayFlags('day_laborer', self::DAY_1, $this->laborer, '2026-11-04'));

        // site costing (§8): each worked day's total by its site; together they are the net plus the advance
        $cost = [];
        foreach ($this->getJson('/api/v1/payroll/day_laborer/'.self::DAY_1."/employees/{$this->laborer}")->assertOk()->json('data.days') as $d) {
            $cost[$d['site_id']] = bcadd($cost[$d['site_id']] ?? '0', $d['day_cost'], 6);
        }
        $this->assertSame(['3197.500000', '1470.000000', '520.000000'], [$cost[$this->siteA], $cost[$this->siteB], $cost[$this->siteC]]);
    }

    public function test_day_laborer_second_half_with_a_wage_the_site_manager_proposed(): void
    {
        $this->cairo('2026-11-30 12:00');
        foreach (['2026-11-16', '2026-11-17', '2026-11-18', '2026-11-19', '2026-11-21', '2026-11-23', '2026-11-24', '2026-11-25', '2026-11-26', '2026-11-28'] as $date) {
            $this->day($this->laborer, $date, ['site_id' => $this->siteA, 'in_time' => '09:00', 'out_time' => '16:00']);
        }

        $this->actingAs($this->manager, 'api');
        $proposal = $this->postJson("/api/v1/employees/{$this->laborer}/wage-proposals", ['daily_wage' => '400', 'reason' => 'Scenario'])->assertCreated()->json('data.id');
        $this->getJson('/api/v1/employees/wage-proposals/mine')->assertOk()->assertJsonMissingPath('data.0.proposed_wage');   // no figure in the list

        $this->actingAs($this->hr, 'api');
        $this->postJson("/api/v1/employees/wage-proposals/{$proposal}/approve", ['version' => 1, 'effective_from' => '2026-11-23'])->assertOk();

        // 5 days at 360 before 23 Nov, 5 at 400 from it, each with the 35 fare
        $this->assertLine('day_laborer', self::DAY_2, $this->laborer, ['wages' => '3800', 'transport' => '350', 'net' => '4150']);
    }

    public function test_site_manager_who_is_an_employee_is_recorded_by_hr_and_reaches_nothing_of_pay(): void
    {
        $this->cairo('2026-11-30 12:00');
        foreach (['2026-11-02', '2026-11-03'] as $date) {
            $this->day($this->managerEmployee, $date, ['site_id' => $this->siteA, 'in_time' => '09:30', 'out_time' => '16:00']);   // 15 chargeable × 0.6 × 1.5
        }
        $this->leaveDay($this->managerEmployee, ['2026-11-04' => 'sick']);
        $this->assertLine('engineer', self::FIELD, $this->managerEmployee, ['salary' => '8640', 'lateness' => '27', 'sick_cut' => '0', 'net' => '8613']);

        $this->actingAs($this->manager, 'api');
        $listed = array_column(array_column($this->getJson("/api/v1/attendance/site-day?site_id={$this->siteA}&date=2026-11-30")->assertOk()->json('data.rows'), 'employee'), 'id');
        $this->assertNotContains($this->managerEmployee, $listed, 'a site manager never reaches their own record');
        $this->assertEqualsCanonicalizing([$this->worker, $this->laborer, $this->engineer], $listed);
        $this->getJson('/api/v1/payroll/engineer/'.self::FIELD)->assertForbidden();
        $this->getJson("/api/v1/advances/employees/{$this->engineer}")->assertForbidden();
    }

    public function test_period_cycle_lock_close_ceo_approve_and_payout(): void
    {
        $this->cairo('2026-11-30 12:00');
        $this->day($this->laborer, '2026-11-02', ['site_id' => $this->siteA, 'in_time' => '09:00', 'out_time' => '16:00']);
        $path = '/api/v1/payroll/day_laborer/'.self::DAY_1;

        $this->postJson("{$path}/close", ['version' => null])->assertStatus(422)->assertJsonPath('error.code', 'period_not_locked');
        app(AttendanceLocks::class)->lock(EmployeeType::DayLaborer, self::DAY_1, true);
        $this->postJson("{$path}/close", ['version' => null])->assertOk()->assertJsonPath('data.payroll.state', 'closed');
        $this->day($this->laborer, '2026-11-03', ['site_id' => $this->siteA, 'in_time' => '09:00', 'out_time' => '16:00'], 423);   // frozen

        $this->postJson("{$path}/approve", ['version' => $this->periodVersion()])->assertForbidden();   // only the CEO approves
        $this->signIn('ceo');
        $this->postJson("{$path}/approve", ['version' => $this->periodVersion()])->assertOk()->assertJsonPath('data.payroll.state', 'approved');

        $this->actingAs($this->hr, 'api');
        $net = $this->line('day_laborer', self::DAY_1, $this->laborer)['components']['net']['final'];
        $this->assertSame('395.000000', $net);   // one day: 360 wage + 35 fare
        $this->postJson("{$path}/payments", ['idempotency_key' => fake()->uuid(), 'employee_id' => $this->laborer, 'amount' => '395.00', 'paid_on' => '2026-11-30', 'method' => 'cash', 'version' => $this->periodVersion()])->assertOk();
        $this->assertSame('paid', $this->line('day_laborer', self::DAY_1, $this->laborer)['payout']['status']);
    }

    private function periodVersion(): int
    {
        return (int) DB::table('payroll_periods')->where(['employee_type' => 'day_laborer', 'period_start' => self::DAY_1])->value('version');
    }

    /** @param  array<string, mixed>  $body */
    private function day(string $employeeId, string $date, array $body, int $status = 200): void
    {
        $version = DB::table('attendance_days')->where(['employee_id' => $employeeId, 'date' => $date])->whereNull('deleted_at')->value('version');
        $this->putDay($employeeId, $date, ['version' => $version, ...$body])->assertStatus($status);
    }

    /** @param  array<string, string>  $days  date → leave code */
    private function leaveDay(string $employeeId, array $days): void
    {
        foreach ($days as $date => $code) {
            $this->day($employeeId, $date, ['site_id' => $this->leave[$code]]);
        }
    }

    /** @param  array<string, mixed>  $body */
    private function entry(string $group, string $start, string $employeeId, array $body): void
    {
        $this->putJson("/api/v1/payroll/{$group}/{$start}/employees/{$employeeId}/entry", ['version' => null, ...$body])->assertOk();
    }

    /** @return array<string, mixed> */
    private function line(string $group, string $start, string $employeeId): array
    {
        $lines = $this->getJson("/api/v1/payroll/{$group}/{$start}")->assertOk()->json('data.lines');
        $line = collect($lines)->firstWhere('employee.id', $employeeId);
        $this->assertNotNull($line, "no line for the employee in {$group} {$start}");

        return $line;
    }

    /**
     * Each component's final value against the hand-computed one (6 decimals, as stored).
     *
     * @param  array<string, string>  $expected
     * @return array<string, mixed> the line
     */
    private function assertLine(string $group, string $start, string $employeeId, array $expected): array
    {
        $line = $this->line($group, $start, $employeeId);
        $actual = [];
        foreach (array_keys($expected) as $c) {
            $actual[$c] = $line['components'][$c]['final'] ?? 'missing';
        }
        $this->assertSame(array_map(fn (string $v) => bcadd($v, '0', 6), $expected), $actual, "{$group} {$start}");

        return $line;
    }

    /** @return list<string> */
    private function dayFlags(string $group, string $start, string $employeeId, string $date): array
    {
        $days = $this->getJson("/api/v1/payroll/{$group}/{$start}/employees/{$employeeId}")->assertOk()->json('data.days');

        return collect($days)->firstWhere('date', $date)['flags'] ?? [];
    }
}
