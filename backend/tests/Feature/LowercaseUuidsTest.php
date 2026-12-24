<?php

namespace Tests\Feature;

use App\Modules\Employees\Infrastructure\Eloquent\Employee;
use App\Modules\Payroll\Infrastructure\Eloquent\EmployeeAdvance;
use App\Modules\Settings\Application\BusinessRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/** An id typed in capitals names the same record, so it meets the same checks. */
class LowercaseUuidsTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    private string $e;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cairo('2026-12-20 10:00');
        $this->signIn('hr');
        $this->leaveTypes();
        $this->workSite();
        $this->e = $this->employee('engineer');
    }

    private function add(string $employee, string $amount, int $installments = 1): TestResponse
    {
        return $this->postJson("/api/v1/advances/employees/{$employee}/advances", ['idempotency_key' => fake()->uuid(), 'date' => '2026-12-10', 'amount' => $amount, 'installments' => $installments]);
    }

    public function test_the_advance_limit_holds_for_an_id_in_capitals(): void
    {
        app(BusinessRules::class)->update(['advance_limit_percent_same_period' => '50', 'advance_limit_percent_installments' => '50']);

        $this->add(strtoupper($this->e), '50000')->assertStatus(422)->assertJsonPath('error.code', 'advance_over_limit');
        $this->assertSame(0, EmployeeAdvance::where('employee_id', $this->e)->count());
        $this->add(strtoupper($this->e), '100')->assertCreated()->assertJsonPath('data.balance', '100.000000');
    }

    public function test_an_open_advance_holds_back_the_leaving_date_for_an_id_in_capitals(): void
    {
        $this->add($this->e, '1000', 5)->assertCreated();
        $version = Employee::findOrFail($this->e)->version;

        foreach ([$this->e, strtoupper($this->e)] as $id) {
            $this->patchJson("/api/v1/employees/{$id}", ['version' => $version, 'termination_date' => '2026-12-15'])
                ->assertStatus(409)->assertJsonPath('error.code', 'employee_has_open_items');
        }
    }

    public function test_route_query_and_body_ids_are_lowered_and_nothing_else(): void
    {
        Route::post('api/v1/_echo/{id}', fn (Request $r, string $id) => ['route' => $id, 'query' => $r->query('site_id'), 'body' => $r->json()->all()])->middleware('api');
        $upper = strtoupper($this->e);

        $this->postJson("/api/v1/_echo/{$upper}?site_id={$upper}", ['rows' => [['employee_id' => $upper]], 'ids' => [$upper], 'note' => "see {$upper}", 'password' => $upper, 'n' => 5])
            ->assertOk()->assertExactJson([
                'route' => $this->e, 'query' => $this->e,
                'body' => ['rows' => [['employee_id' => $this->e]], 'ids' => [$this->e], 'note' => "see {$upper}", 'password' => $upper, 'n' => 5],
            ]);
    }
}
