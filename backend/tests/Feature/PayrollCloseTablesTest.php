<?php

namespace Tests\Feature;

use App\Modules\Payroll\Infrastructure\Eloquent\PayrollPeriod;
use App\Modules\Payroll\Infrastructure\Eloquent\PayrollSnapshot;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PayrollCloseTablesTest extends TestCase
{
    use RefreshDatabase;

    private function period(array $over = []): PayrollPeriod
    {
        return PayrollPeriod::create($over + ['employee_type' => 'engineer', 'period_start' => '2026-10-26', 'period_end' => '2026-11-25', 'state' => 'open', 'version' => 1]);
    }

    private function snapshot(PayrollPeriod $p, array $over = []): PayrollSnapshot
    {
        return PayrollSnapshot::create($over + ['payroll_period_id' => $p->id, 'number' => 1, 'data' => ['lines' => []], 'outcome' => 'pending']);
    }

    public function test_period_is_unique_per_group_and_start(): void
    {
        $this->period();
        $this->expectException(QueryException::class);
        $this->period();
    }

    public function test_state_check_refuses_an_unknown_state(): void
    {
        $this->expectException(QueryException::class);
        $this->period(['state' => 'archived']);
    }

    public function test_outcome_check_refuses_an_unknown_outcome(): void
    {
        $p = $this->period();
        $this->expectException(QueryException::class);
        $this->snapshot($p, ['outcome' => 'maybe']);
    }

    public function test_snapshot_number_is_unique_per_period(): void
    {
        $p = $this->period();
        $this->snapshot($p);
        $this->expectException(QueryException::class);
        $this->snapshot($p);
    }

    public function test_snapshot_data_round_trips_decimal_strings(): void
    {
        $s = $this->snapshot($this->period(), ['data' => ['lines' => [['net' => '150.000000']]]]);

        $this->assertSame('150.000000', PayrollSnapshot::find($s->id)->data['lines'][0]['net']);
    }
}
