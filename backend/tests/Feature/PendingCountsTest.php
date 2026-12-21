<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\AttendanceFixtures;
use Tests\TestCase;

class PendingCountsTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    private string $employee;

    private string $site;

    private string $requester;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cairo('2026-10-20 09:00');
        $this->site = $this->workSite();
        $this->employee = $this->employee('engineer');
        $this->requester = $this->makeUser('manager')->id;
        $this->seedRequests();
    }

    private function seedRequests(): void
    {
        $day = 1;
        foreach (['pending', 'pending', 'escalated', 'approved', 'refused'] as $status) {
            $d = sprintf('2026-10-%02d', $day++);
            DB::table('leave_requests')->insert(['id' => (string) Str::uuid7(), 'employee_id' => $this->employee, 'kind' => 'annual', 'from_date' => $d, 'to_date' => $d, 'days' => 1, 'requested_by' => $this->requester, 'status' => $status]);
        }
        foreach (['pending', 'approved'] as $status) {
            DB::table('employee_wage_proposals')->insert(['id' => (string) Str::uuid7(), 'employee_id' => $this->employee, 'daily_wage' => 300, 'status' => $status]);
        }
        foreach (['pending', 'refused'] as $i => $status) {
            DB::table('fare_change_requests')->insert(['id' => (string) Str::uuid7(), 'employee_id' => $this->employee, 'site_id' => $this->site, 'requested_amount' => 20, 'reason' => 'x', 'status' => $status, 'refusal_reason' => $status === 'refused' ? 'no' : null]);
        }
        foreach (['pending', 'approved'] as $i => $status) {
            DB::table('attendance_requests')->insert(['id' => (string) Str::uuid7(), 'employee_id' => $this->employee, 'site_id' => $this->site, 'type' => 'advance', 'amount' => 50, 'date' => sprintf('2026-10-%02d', $i + 1), 'requested_by' => $this->requester, 'status' => $status]);
        }
    }

    public function test_hr_gets_the_counts_its_permissions_decide_and_only_pending_rows(): void
    {
        $this->actingAs($this->makeUser('hr'), 'api');

        $json = $this->getJson('/api/v1/notifications/pending-counts')->assertOk()->json('data');

        $this->assertEquals(['leave' => 2, 'wage_proposals' => 1, 'attendance_requests' => 1, 'performance_reviews' => 0], $json);
    }

    public function test_a_kind_the_reader_cannot_decide_is_absent_not_zero(): void
    {
        // the CEO decides escalated leave only (HR's 2 are the pending rows; the escalated one waits on the CEO): no wage, fare or attendance key, and only the escalated row
        $this->actingAs($this->makeUser('ceo'), 'api');

        $json = $this->getJson('/api/v1/notifications/pending-counts')->assertOk()->json('data');

        $this->assertEquals(['leave' => 1], $json);
    }

    public function test_a_site_manager_decides_nothing_and_gets_no_key(): void
    {
        $this->actingAs($this->managerOf($this->site), 'api');

        $json = $this->getJson('/api/v1/notifications/pending-counts')->assertOk()->json('data');

        $this->assertSame([], $json);
    }

    public function test_it_needs_a_signed_in_account(): void
    {
        $this->getJson('/api/v1/notifications/pending-counts')->assertUnauthorized();
    }
}
