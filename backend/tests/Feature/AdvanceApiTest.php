<?php

namespace Tests\Feature;

use App\Modules\Attendance\Application\AttendanceLocks;
use App\Modules\Attendance\Domain\Period;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Payroll\Application\PayrollClose;
use App\Modules\Payroll\Infrastructure\Eloquent\EmployeeAdvance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/** The advances API (spec 2026-11-28, "API") over AdvanceLedger and AdvanceWrites: HR writes, the CEO reads, site managers get nothing. */
class AdvanceApiTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    private const BASE = '/api/v1/advances';

    private string $site;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cairo('2026-12-01 10:00');
        $this->signIn('hr');
        $this->leaveTypes();
        $this->site = $this->workSite();
    }

    public function test_hr_adds_an_advance_plans_it_repays_and_deletes_with_the_ledger_in_every_answer(): void
    {
        $e = $this->employee('office');
        $url = self::BASE."/employees/{$e}";

        $a = $this->postJson("{$url}/advances", ['idempotency_key' => fake()->uuid(), 'date' => '2026-10-10', 'amount' => '100', 'installments' => 1, 'note' => 'Opening'])
            ->assertCreated()
            ->assertJsonPath('data.balance', '0.000000')   // one payment, deducted in October
            ->assertJsonPath('data.advances.0.amount', '100.000000')
            ->json('data.advances.0');

        $this->putJson("{$url}/plan", ['advance_id' => $a['id'], 'installments' => 3, 'version' => 1])
            ->assertOk()->assertJsonPath('data.advances.0.installments', 3)->assertJsonPath('data.advances.0.version', 2)
            ->assertJsonPath('data.balance', '33.333334');   // October and November deducted, December due
        $this->getJson($url.'?as_of=2026-10-31')->assertOk()->assertJsonPath('data.as_of', '2026-10-31')->assertJsonPath('data.balance', '66.666667');

        $repayment = $this->postJson("{$url}/repayments", ['idempotency_key' => fake()->uuid(), 'advance_id' => $a['id'], 'date' => '2026-11-20', 'amount' => '10'])
            ->assertCreated()->assertJsonPath('data.repayments.0.amount', '10.000000')->json('data.repayments.0');

        $this->deleteJson("{$url}/repayments/{$repayment['id']}", ['reason' => 'Typed twice', 'version' => 1])
            ->assertOk()->assertJsonCount(0, 'data.repayments');
        $this->deleteJson("{$url}/advances/{$a['id']}", ['reason' => 'Mistake', 'version' => 2])
            ->assertOk()->assertJsonCount(0, 'data.advances');
    }

    public function test_a_repeated_key_adds_one_advance_and_one_repayment(): void
    {
        $e = $this->employee('office');
        $url = self::BASE."/employees/{$e}";
        $body = ['idempotency_key' => fake()->uuid(), 'date' => '2026-10-10', 'amount' => '100', 'installments' => 3];
        $a = $this->postJson("{$url}/advances", $body)->assertCreated()->json('data.advances.0.id');
        $this->postJson("{$url}/advances", $body)->assertCreated()->assertJsonCount(1, 'data.advances')->assertJsonPath('data.advances.0.id', $a);
        $this->postJson("{$url}/advances", ['amount' => '200'] + $body)->assertStatus(409)->assertJsonPath('error.code', 'concurrency_conflict');   // the key is another request's
        $this->postJson("{$url}/advances", ['idempotency_key' => fake()->uuid()] + $body)->assertCreated()->assertJsonCount(2, 'data.advances');   // a second advance alike

        $pay = ['idempotency_key' => fake()->uuid(), 'advance_id' => $a, 'date' => '2026-10-20', 'amount' => '10'];
        $r = $this->postJson("{$url}/repayments", $pay)->assertCreated()->json('data.repayments.0');
        $this->postJson("{$url}/repayments", $pay)->assertCreated()->assertJsonCount(1, 'data.repayments');
        $this->postJson("{$url}/repayments", ['date' => '2026-10-21'] + $pay)->assertStatus(409);

        $this->deleteJson("{$url}/repayments/{$r['id']}", ['reason' => 'x', 'version' => 1])->assertOk();
        $this->postJson("{$url}/repayments", $pay)->assertCreated()->assertJsonCount(0, 'data.repayments');   // a late retry brings nothing back
    }

    public function test_hr_plans_and_repays_a_day_advance_by_its_date(): void
    {
        $e = $this->employee('engineer');
        $this->day($e, '2026-11-10', '90');
        $url = self::BASE."/employees/{$e}";

        $this->putJson("{$url}/plan", ['day' => '2026-11-10', 'installments' => 3, 'version' => null])
            ->assertOk()->assertJsonPath('data.advances.0.source', 'day')->assertJsonPath('data.advances.0.installments', 3);
        $this->postJson("{$url}/repayments", ['idempotency_key' => fake()->uuid(), 'day' => '2026-11-10', 'date' => '2026-11-30', 'amount' => '5'])->assertCreated();
        $this->putJson("{$url}/plan", ['day' => '2026-11-11', 'installments' => 2, 'version' => null])->assertNotFound();   // no advance that day
    }

    public function test_the_day_field_reads_arabic_indic_digits_like_date(): void
    {
        $e = $this->employee('engineer');
        $this->day($e, '2026-11-10', '90');

        $this->putJson(self::BASE."/employees/{$e}/plan", ['day' => '٢٠٢٦-١١-١٠', 'installments' => 3, 'version' => null])->assertOk();
    }

    public function test_developer_writes_the_ceo_reads_and_cannot_write(): void
    {
        $e = $this->employee('office');
        $a = $this->advance($e);
        $this->actingAs($this->makeUser('developer'), 'api');
        $this->postJson(self::BASE."/employees/{$e}/advances", ['idempotency_key' => fake()->uuid(), 'date' => '2026-10-11', 'amount' => '5', 'installments' => 1])->assertCreated();

        $this->actingAs($this->makeUser('ceo'), 'api');
        foreach ($this->routes($e, $a) as $i => [$method, $uri, $body]) {
            $r = $this->json($method, $uri, $body);
            $i < 2 ? $r->assertOk() : $r->assertForbidden()->assertJsonPath('error.code', 'permission_denied');
        }
        $this->assertSame(1, EmployeeAdvance::count() - 1);   // nothing the CEO sent was written
    }

    public function test_a_site_manager_gets_403_on_every_route_before_any_404(): void
    {
        $e = $this->employee('office');
        $a = $this->advance($e);
        $this->actingAs($this->managerOf($this->site), 'api');

        foreach ([...$this->routes($e, $a), ['GET', self::BASE.'/employees/0198a7b0-0000-7000-8000-000000000000', []]] as [$method, $uri, $body]) {
            $this->json($method, $uri, $body)->assertForbidden()->assertJsonPath('error.code', 'permission_denied');
        }
    }

    public function test_bad_ids_and_unknown_rows_are_404(): void
    {
        $e = $this->employee('office');
        $unknown = '0198a7b0-0000-7000-8000-000000000000';

        $this->getJson(self::BASE.'/employees/not-a-uuid')->assertNotFound();
        $this->getJson(self::BASE."/employees/{$unknown}")->assertNotFound();
        $this->postJson(self::BASE."/employees/{$unknown}/advances", ['idempotency_key' => fake()->uuid(), 'date' => '2026-10-10', 'amount' => '5', 'installments' => 1])->assertNotFound();
        $this->deleteJson(self::BASE."/employees/{$e}/advances/not-a-uuid", ['reason' => 'x', 'version' => 1])->assertNotFound();
        $this->deleteJson(self::BASE."/employees/{$e}/advances/{$unknown}", ['reason' => 'x', 'version' => 1])->assertNotFound();
        $this->deleteJson(self::BASE."/employees/{$e}/repayments/{$unknown}", ['reason' => 'x', 'version' => 1])->assertNotFound();
        $this->putJson(self::BASE."/employees/{$e}/plan", ['advance_id' => $unknown, 'installments' => 2, 'version' => 1])->assertNotFound();
    }

    public function test_a_bad_body_is_a_field_422_before_any_lookup(): void
    {
        $e = $this->employee('office');
        $a = $this->advance($e);
        $url = self::BASE."/employees/{$e}";
        $unknown = '0198a7b0-0000-7000-8000-000000000000';

        $this->refused($this->postJson("{$url}/advances", ['idempotency_key' => fake()->uuid(), 'date' => '10/10/2026', 'amount' => '0', 'installments' => 0]), 'date', 'amount', 'installments');
        $this->refused($this->postJson("{$url}/advances", ['idempotency_key' => fake()->uuid(), 'date' => '2026-10-10', 'amount' => '5', 'installments' => 121]), 'installments');
        $this->refused($this->postJson("{$url}/advances", ['idempotency_key' => fake()->uuid(), 'date' => '2026-10-10', 'amount' => '5', 'installments' => '2']), 'installments');   // JSON integer only
        $this->refused($this->postJson("{$url}/advances", ['idempotency_key' => fake()->uuid(), 'date' => '2026-10-10', 'amount' => 5.5, 'installments' => 1]), 'amount');
        $this->refused($this->postJson("{$url}/advances", ['idempotency_key' => fake()->uuid(), 'date' => '2026-10-10', 'amount' => '5', 'installments' => 1, 'note' => str_repeat('x', 501)]), 'note');
        $this->refused($this->postJson(self::BASE."/employees/{$unknown}/advances", []), 'idempotency_key', 'date', 'amount', 'installments');   // 422 before the 404
        $this->refused($this->getJson("{$url}?as_of=yesterday"), 'as_of');
        $this->refused($this->putJson("{$url}/plan", ['installments' => 2]), 'advance_id', 'day');                              // neither
        $this->refused($this->putJson("{$url}/plan", ['advance_id' => $a, 'day' => '2026-10-10', 'installments' => 2]), 'advance_id', 'day');   // both
        $this->refused($this->putJson("{$url}/plan", ['advance_id' => 'x', 'installments' => 2]), 'advance_id');
        $this->refused($this->putJson("{$url}/plan", ['advance_id' => $a, 'installments' => 0, 'version' => 0]), 'installments', 'version');
        $this->refused($this->postJson("{$url}/repayments", ['idempotency_key' => fake()->uuid(), 'advance_id' => $a, 'date' => 'x', 'amount' => '-1']), 'date', 'amount');
        $this->refused($this->deleteJson("{$url}/advances/{$a}", []), 'reason', 'version');
        $this->refused($this->deleteJson("{$url}/repayments/{$a}", ['reason' => '']), 'reason', 'version');
    }

    public function test_domain_refusals_keep_their_codes(): void
    {
        $e = $this->employee('office', '2026-03-01');
        $a = $this->advance($e);
        $url = self::BASE."/employees/{$e}";

        $this->postJson("{$url}/advances", ['idempotency_key' => fake()->uuid(), 'date' => '2026-02-01', 'amount' => '5', 'installments' => 1])->assertStatus(422)->assertJsonPath('error.code', 'employee_not_employed');
        $this->postJson("{$url}/advances", ['idempotency_key' => fake()->uuid(), 'date' => '2026-12-02', 'amount' => '5', 'installments' => 1])->assertStatus(422)->assertJsonPath('error.code', 'date_out_of_range');
        $this->postJson("{$url}/repayments", ['idempotency_key' => fake()->uuid(), 'advance_id' => $a, 'date' => '2026-11-30', 'amount' => '999'])->assertStatus(422)->assertJsonPath('error.code', 'repayment_exceeds_balance');
        $this->putJson("{$url}/plan", ['advance_id' => $a, 'installments' => 2, 'version' => 9])->assertStatus(409)->assertJsonPath('error.code', 'concurrency_conflict');
        $this->postJson("{$url}/repayments", ['idempotency_key' => fake()->uuid(), 'advance_id' => $a, 'date' => '2026-10-20', 'amount' => '1'])->assertCreated();
        $this->deleteJson("{$url}/advances/{$a}", ['reason' => 'x', 'version' => 1])->assertStatus(422)->assertJsonPath('error.code', 'advance_has_repayments');
    }

    public function test_a_due_date_stores_equal_installments_one_per_period_and_refuses_one_before_the_advance(): void
    {
        $e = $this->employee('engineer');
        $url = self::BASE."/employees/{$e}";

        $this->postJson("{$url}/advances", ['idempotency_key' => fake()->uuid(), 'date' => '2026-11-20', 'amount' => '3000', 'installments' => 3, 'due_date' => '2026-11-15'])
            ->assertStatus(422)->assertJsonPath('error.code', 'due_date_before_advance');
        $r = $this->postJson("{$url}/advances", ['idempotency_key' => fake()->uuid(), 'date' => '2026-11-20', 'amount' => '100', 'installments' => 3, 'due_date' => '2027-01-26'])->assertCreated();
        $this->assertSame(
            [['date' => '2027-01-26', 'amount' => '33.330000', 'deduct_from_salary' => true], ['date' => '2027-02-26', 'amount' => '33.330000', 'deduct_from_salary' => true], ['date' => '2027-03-26', 'amount' => '33.340000', 'deduct_from_salary' => true]],
            $r->json('data.advances.0.installments_schedule'),
        );
        $r->assertJsonPath('data.advances.0.due_date', '2027-01-26');

        // a later due date rewrites the rows; a count change alone keeps the first date
        $id = $r->json('data.advances.0.id');
        $this->putJson("{$url}/plan", ['advance_id' => $id, 'installments' => 2, 'version' => 1])->assertOk()->assertJsonPath('data.advances.0.installments_schedule.1.date', '2027-02-26');
    }

    public function test_an_installment_in_a_closed_period_is_refused(): void
    {
        $e = $this->employee('office');
        $p = Period::startingAt(EmployeeType::Office, '2026-09-26');
        app(AttendanceLocks::class)->lock($p->group, $p->start, true);
        app(PayrollClose::class)->close($p, null);

        $this->postJson(self::BASE."/employees/{$e}/advances", ['idempotency_key' => fake()->uuid(), 'date' => '2026-10-02', 'amount' => '90', 'installments' => 1, 'due_date' => '2026-10-20'])
            ->assertStatus(423)->assertJsonPath('error.code', 'payroll_period_closed');
    }

    public function test_a_frozen_period_is_423_with_the_period_in_details(): void
    {
        $e = $this->employee('office');
        $a = $this->advance($e, '90', 3);
        $p = Period::startingAt(EmployeeType::Office, '2026-09-26');
        app(AttendanceLocks::class)->lock($p->group, $p->start, true);
        app(PayrollClose::class)->close($p, null);

        $r = $this->putJson(self::BASE."/employees/{$e}/plan", ['advance_id' => $a, 'installments' => 2, 'version' => 1])
            ->assertStatus(423)->assertJsonPath('error.code', 'payroll_period_closed');
        $this->assertStringContainsString('2026-09-26', json_encode($r->json('error.details')));
    }

    public function test_open_lists_who_owes_with_the_next_installment_searchable_and_paginated(): void
    {
        $one = $this->employee('office');
        $two = $this->employee('office');
        $this->employee('office');   // owes nothing
        $this->advance($one, '90', 3);   // Oct 30, Nov 30 deducted by 1 Dec; Dec 30 due
        $this->advance($two, '60', 3);

        $rows = $this->getJson(self::BASE.'/open')->assertOk()
            ->assertJsonPath('meta.pagination.total', 2)
            ->assertJsonPath('data.0.employee.id', $one)
            ->assertJsonPath('data.0.balance', '30.000000')
            ->assertJsonPath('data.0.next_installment', ['period_group' => 'office', 'period_start' => '2026-11-26', 'period_end' => '2026-12-25', 'amount' => '30.000000'])
            ->json('data');
        $this->assertSame(['employee', 'balance', 'next_installment', 'cash_repayment'], array_keys($rows[0]));

        $this->getJson(self::BASE.'/open?q=Office-2')->assertOk()->assertJsonPath('meta.pagination.total', 1)->assertJsonPath('data.0.employee.id', $two);
        $this->getJson(self::BASE.'/open?per_page=1&page=2')->assertOk()->assertJsonPath('data.0.employee.id', $two)->assertJsonPath('meta.pagination.has_next_page', false);
        $this->refused($this->getJson(self::BASE.'/open?per_page=101'), 'per_page');
    }

    /** A manual advance dated 10 Oct 2026; its id. */
    private function advance(string $employeeId, string $amount = '100', int $installments = 1): string
    {
        return $this->postJson(self::BASE."/employees/{$employeeId}/advances", ['idempotency_key' => fake()->uuid(), 'date' => '2026-10-10', 'amount' => $amount, 'installments' => $installments])
            ->assertCreated()->json('data.advances.0.id');
    }

    private function day(string $employeeId, string $date, string $amount): void
    {
        $this->putDay($employeeId, $date, ['site_id' => $this->site, 'in_time' => '08:00', 'out_time' => '17:00', 'advance_amount' => $amount, 'version' => null])->assertOk();
    }

    /** @return list<array{string, string, array<string, mixed>}> the two reads, then the six writes */
    private function routes(string $employeeId, string $advance): array
    {
        $url = self::BASE."/employees/{$employeeId}";

        return [
            ['GET', $url, []],
            ['GET', self::BASE.'/open', []],
            ['POST', "{$url}/advances", ['idempotency_key' => fake()->uuid(), 'date' => '2026-10-10', 'amount' => '5', 'installments' => 1]],
            ['PUT', "{$url}/plan", ['advance_id' => $advance, 'installments' => 2, 'version' => 1]],
            ['POST', "{$url}/repayments", ['idempotency_key' => fake()->uuid(), 'advance_id' => $advance, 'date' => '2026-11-01', 'amount' => '1']],
            ['DELETE', "{$url}/advances/{$advance}", ['reason' => 'x', 'version' => 1]],
            ['DELETE', "{$url}/repayments/{$advance}", ['reason' => 'x', 'version' => 1]],
            ['PUT', "{$url}/advances/{$advance}/installments", ['version' => 1, 'installments' => [['due_date' => '2026-11-01', 'amount' => '100']]]],
        ];
    }

    /** A 422 whose field errors are exactly these fields. */
    private function refused(TestResponse $response, string ...$fields): TestResponse
    {
        $response->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
        $this->assertEqualsCanonicalizing($fields, array_values(array_unique(array_column($response->json('error.details'), 'field'))));

        return $response;
    }
}
