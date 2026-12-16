<?php

namespace Tests\Feature;

use App\Modules\Notifications\Domain\NotificationCategories;
use App\Modules\Notifications\Domain\NotificationTypes;
use App\Modules\Settings\Application\BusinessRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/** The inbox's tabs and «متأخر» (design 2026-12-15). Today is Wednesday 2026-10-21; HR's weekly off is Friday and Saturday. */
class NotificationTabsTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    private string $hr;

    private string $employee;

    /** @var array<string, string> notification ids by name */
    private array $n = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->cairo('2026-10-21 09:00');
        $this->employee = $this->employee('engineer');
        $user = $this->makeUser('hr');
        $this->hr = (string) $user->id;
        $this->actingAs($user);

        $this->n['sunday'] = $this->notice('leave_requested', '2026-10-18', $this->leave('pending'), '2026-10-18 10:00');
        $this->n['monday'] = $this->notice('leave_requested', '2026-10-19', $this->leave('pending'), '2026-10-19 10:00');
        $this->n['decided'] = $this->notice('leave_requested', '2026-10-15', $this->leave('approved'), '2026-10-15 10:00');
        $this->n['escalatedForHr'] = $this->notice('leave_requested', '2026-10-14', $this->leave('escalated'), '2026-10-14 10:00');
        $this->n['contractPassed'] = $this->notice('reminder_contract_end', '2026-10-20', $this->employee, '2026-10-10 08:00');
        $this->n['contractRead'] = $this->notice('reminder_contract_end', '2026-10-19', $this->employee, '2026-10-09 08:00', true);
        $this->n['contractAhead'] = $this->notice('reminder_contract_end', '2026-10-25', $this->employee, '2026-10-15 08:00');
        $this->n['signed'] = $this->notice('attendance_signed', '2026-10-20', (string) Str::uuid7(), '2026-10-20 18:00');
        $this->n['answer'] = $this->notice('leave_decided', '2026-10-20', (string) Str::uuid7(), '2026-10-20 12:00');
    }

    public function test_every_known_type_sits_in_exactly_one_tab(): void
    {
        $all = array_merge(...array_values(NotificationCategories::TYPES));
        $this->assertSame(count($all), count(array_unique($all)));
        $this->assertEqualsCanonicalizing(NotificationTypes::KNOWN, $all);
    }

    public function test_the_page_gets_each_tabs_count_and_each_rows_category_and_overdue_mark(): void
    {
        $res = $this->getJson('/api/v1/notifications?tabs=1&per_page=50')->assertOk();

        $this->assertSame(['action' => 4, 'daily' => 1, 'upcoming' => 2, 'decisions' => 1, 'overdue' => 2], $res->json('meta.counts'));
        $rows = collect($res->json('data'))->keyBy('id');
        $this->assertSame('action', $rows[$this->n['sunday']]['category']);
        $this->assertTrue($rows[$this->n['sunday']]['overdue']);
        $this->assertFalse($rows[$this->n['monday']]['overdue']);
        $this->assertSame('daily', $rows[$this->n['signed']]['category']);
        $this->assertSame('decisions', $rows[$this->n['answer']]['category']);
        $this->assertNull($this->getJson('/api/v1/notifications')->json('meta.counts'));   // the bell asks for no tabs
    }

    public function test_overdue_is_a_request_still_waiting_past_two_working_days_and_an_unread_passed_reminder(): void
    {
        // Sunday's request waited Monday, Tuesday and Wednesday; Monday's only two days; the approved one and the one HR escalated no longer wait on HR.
        $ids = collect($this->getJson('/api/v1/notifications?category=overdue')->assertOk()->json('data'))->pluck('id')->all();

        $this->assertEqualsCanonicalizing([$this->n['sunday'], $this->n['contractPassed']], $ids);
    }

    public function test_an_official_holiday_is_not_a_working_day(): void
    {
        $this->holiday('2026-10-20');

        $ids = collect($this->getJson('/api/v1/notifications?category=overdue')->json('data'))->pluck('id')->all();

        $this->assertSame([$this->n['contractPassed']], $ids);
    }

    public function test_the_wait_is_a_setting(): void
    {
        $this->putJson('/api/v1/settings', ['notification_overdue_working_days' => '0'])->assertOk();
        $this->assertSame('0', app(BusinessRules::class)->all()['notification_overdue_working_days']);

        $ids = collect($this->getJson('/api/v1/notifications?category=overdue')->json('data'))->pluck('id')->all();

        $this->assertEqualsCanonicalizing([$this->n['sunday'], $this->n['monday'], $this->n['contractPassed']], $ids);
    }

    public function test_a_tab_lists_only_its_types_and_an_unknown_tab_is_refused(): void
    {
        $ids = collect($this->getJson('/api/v1/notifications?category=upcoming')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$this->n['contractPassed'], $this->n['contractRead'], $this->n['contractAhead']], $ids);

        $this->getJson('/api/v1/notifications?category=late')->assertStatus(422);
    }

    public function test_a_waiting_wage_proposal_and_attendance_request_are_overdue_and_a_decided_one_is_not(): void
    {
        $site = $this->workSite();
        $wage = fn (string $status) => tap((string) Str::uuid7(), fn (string $id) => DB::table('employee_wage_proposals')->insert(['id' => $id, 'employee_id' => $this->employee, 'daily_wage' => 300, 'status' => $status]));
        $request = fn (string $status, string $date) => tap((string) Str::uuid7(), fn (string $id) => DB::table('attendance_requests')->insert(['id' => $id, 'employee_id' => $this->employee, 'site_id' => $site, 'type' => 'advance', 'amount' => 50, 'date' => $date, 'requested_by' => $this->hr, 'status' => $status]));
        $waitingWage = $this->notice('wage_proposed', '2026-10-14', $wage('pending'), '2026-10-14 10:00');
        $this->notice('wage_proposed', '2026-10-13', $wage('approved'), '2026-10-13 10:00');
        // the attendance notice's ref is per request version: the request is found by data.request_id
        $waiting = $request('pending', '2026-10-12');
        $askAttendance = $this->notice('attendance_request_created', '2026-10-12', (string) Str::uuid7(), '2026-10-12 10:00', false, ['request_id' => $waiting]);
        $this->notice('attendance_request_created', '2026-10-11', (string) Str::uuid7(), '2026-10-11 10:00', false, ['request_id' => $request('approved', '2026-10-11')]);

        $ids = collect($this->getJson('/api/v1/notifications?category=overdue')->json('data'))->pluck('id')->all();

        $this->assertEqualsCanonicalizing([$this->n['sunday'], $this->n['contractPassed'], $waitingWage, $askAttendance], $ids);
    }

    private function leave(string $status): string
    {
        $id = (string) Str::uuid7();
        DB::table('leave_requests')->insert(['id' => $id, 'employee_id' => $this->employee, 'kind' => 'annual', 'from_date' => '2026-11-01', 'to_date' => '2026-11-01', 'days' => 1, 'requested_by' => $this->hr, 'status' => $status]);

        return $id;
    }

    /** @param  array<string, mixed>  $data */
    private function notice(string $type, string $date, string $ref, string $arrivedCairo, bool $read = false, array $data = []): string
    {
        $id = (string) Str::uuid7();
        $at = Carbon::parse($arrivedCairo, 'Africa/Cairo')->utc();
        DB::table('notifications')->insert(['id' => $id, 'user_id' => $this->hr, 'type' => $type, 'date' => $date, 'ref' => $ref,
            'data' => json_encode([...$data, 'employee_id' => $this->employee]), 'read_at' => $read ? $at : null, 'created_at' => $at, 'updated_at' => $at]);

        return $id;
    }
}
