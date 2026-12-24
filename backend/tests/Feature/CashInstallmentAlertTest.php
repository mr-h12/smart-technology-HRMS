<?php

namespace Tests\Feature;

use App\Modules\Employees\Infrastructure\Eloquent\Employee;
use App\Modules\Identity\Infrastructure\Eloquent\User;
use App\Modules\Notifications\Infrastructure\Eloquent\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/** The daily alert for cash advance installments that are due and not repaid (C4, #160). */
class CashInstallmentAlertTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    private const BASE = '/api/v1/advances';

    private User $hr;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cairo('2027-02-26 08:00');
        $this->hr = $this->signIn('hr');
        $this->makeUser('manager');
        $this->leaveTypes();
        $this->workSite();
    }

    public function test_a_due_cash_installment_notifies_a_payroll_manager_only(): void
    {
        $e = $this->employee('engineer');
        $a = $this->advance($e);
        $this->send('2027-02-26');

        $n = Notification::firstOrFail();
        $this->assertSame(1, Notification::count());
        $this->assertSame([$this->hr->id, 'advance_cash_installment_due', $a, '2027-02-26'], [$n->user_id, $n->type, $n->ref, substr((string) $n->date, 0, 10)]);
        $this->assertEquals(['employee_id' => $e, 'advance_id' => $a, 'due_date' => '2027-02-26', 'amount' => '500.000000'], $n->data);
    }

    public function test_salary_future_and_repaid_installments_are_ignored(): void
    {
        $e = $this->employee('engineer');
        $a = $this->advance($e);
        $this->send('2027-02-25');   // the cash row is dated tomorrow; the 26 Jan salary row is not cash
        $this->assertSame(0, Notification::count());

        $this->postJson(self::BASE."/employees/{$e}/repayments", ['idempotency_key' => fake()->uuid(), 'advance_id' => $a, 'date' => '2027-02-01', 'amount' => '500'])->assertCreated();
        $this->send('2027-02-27');
        $this->assertSame(0, Notification::count());
    }

    public function test_a_partly_repaid_installment_alerts_the_unpaid_rest(): void
    {
        $e = $this->employee('engineer');
        $a = $this->advance($e);
        $this->postJson(self::BASE."/employees/{$e}/repayments", ['idempotency_key' => fake()->uuid(), 'advance_id' => $a, 'date' => '2027-02-01', 'amount' => '200'])->assertCreated();
        $this->send('2027-02-26');
        $this->assertSame('300.000000', Notification::firstOrFail()->data['amount']);
    }

    public function test_a_rerun_adds_nothing_and_a_missed_day_is_made_up(): void
    {
        $e = $this->employee('engineer');
        $this->advance($e);
        $this->send('2027-03-02');   // nothing ran on the 26th
        $this->assertSame(1, Notification::count());
        $this->send('2027-03-02');
        $this->send('2027-03-03');
        $this->assertSame(1, Notification::count());
    }

    public function test_an_archived_employee_is_left_out(): void
    {
        $e = $this->employee('engineer');
        $this->advance($e);
        Employee::whereKey($e)->update(['termination_date' => '2027-02-10']);
        $this->send('2027-02-26');
        $this->assertSame(0, Notification::count());
    }

    private function send(string $date): void
    {
        $this->artisan('advances:alert-cash-due', ['date' => $date])->assertSuccessful();
    }

    /** 3000 over 1500 (salary) 26 Jan, 500 (cash) 26 Feb, 1000 (salary) 26 Mar 2027; returns the advance id. */
    private function advance(string $e): string
    {
        $adv = $this->postJson(self::BASE."/employees/{$e}/advances", ['idempotency_key' => fake()->uuid(), 'date' => '2026-11-20', 'amount' => '3000', 'installments' => 3, 'due_date' => '2027-01-26'])->assertCreated()->json('data.advances.0');
        $this->putJson(self::BASE."/employees/{$e}/advances/{$adv['id']}/installments", ['version' => $adv['version'], 'installments' => [
            ['due_date' => '2027-01-26', 'amount' => '1500', 'deduct_from_salary' => true],
            ['due_date' => '2027-02-26', 'amount' => '500', 'deduct_from_salary' => false],
            ['due_date' => '2027-03-26', 'amount' => '1000', 'deduct_from_salary' => true],
        ]])->assertOk();

        return $adv['id'];
    }
}
