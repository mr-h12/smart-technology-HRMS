<?php

namespace Tests\Feature;

use App\Modules\Employees\Infrastructure\Eloquent\Employee;
use App\Modules\Employees\Infrastructure\Eloquent\EmployeeDocument;
use App\Modules\Identity\Infrastructure\Eloquent\User;
use App\Modules\Notifications\Infrastructure\Eloquent\Notification;
use App\Modules\Reminders\Application\SendDateReminders;
use App\Modules\Settings\Application\BusinessRules;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/** Date reminders (spec 2026-11-26-date-reminders-design.md; calculations §11): HR hears before a contract end, probation end or document expiry. */
class DateRemindersTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    /** @var list<User> */
    private array $hr;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cairo('2026-06-01 08:00');
        $this->hr = [$this->makeUser('hr'), $this->makeUser('hr')];
        $this->makeUser('manager');
        $this->makeUser('ceo');
    }

    public function test_the_settings_are_seeded_with_the_spec_defaults(): void
    {
        $all = app(BusinessRules::class)->all();
        $this->assertSame(['30', '14', '30', '90'], [
            $all['reminder_days_contract_end'], $all['reminder_days_probation_end'], $all['reminder_days_document_expiry'], $all['probation_days'],
        ]);
    }

    public function test_a_contract_end_is_reminded_from_its_lead_day_to_its_day_once_to_each_hr_user(): void
    {
        $e = $this->employee('engineer', '2025-01-01', ['contract_end_date' => '2026-07-01']);   // reminder date 2026-06-01

        $this->send('2026-05-31');
        $this->assertSame(0, Notification::count());                                     // the day before the window
        $this->send('2026-06-01');
        $this->send('2026-06-15');
        $this->send('2026-07-01');

        $this->assertEqualsCanonicalizing([$this->hr[0]->id, $this->hr[1]->id], Notification::pluck('user_id')->all());
        $n = Notification::firstOrFail();
        $this->assertSame(['reminder_contract_end', '2026-07-01', $e], [$n->type, substr((string) $n->date, 0, 10), $n->ref]);
        $this->assertEquals(['employee_id' => $e, 'event_date' => '2026-07-01'], $n->data);
    }

    public function test_an_event_already_past_is_never_notified(): void
    {
        $this->employee('engineer', '2025-01-01', ['contract_end_date' => '2026-07-01']);
        $this->send('2026-07-02');
        $this->assertSame(0, Notification::count());
    }

    public function test_a_missed_day_is_made_up_by_the_next_run(): void
    {
        $this->employee('engineer', '2025-01-01', ['contract_end_date' => '2026-07-01']);
        $this->send('2026-06-10');   // nothing ran on 06-01 .. 06-09
        $this->assertSame(2, Notification::count());
    }

    public function test_a_changed_event_date_is_a_new_reminder(): void
    {
        $e = $this->employee('engineer', '2025-01-01', ['contract_end_date' => '2026-06-20']);
        $this->send('2026-06-01');
        Employee::whereKey($e)->update(['contract_end_date' => '2026-06-25']);
        $this->send('2026-06-02');

        $this->assertEqualsCanonicalizing(['2026-06-20', '2026-06-20', '2026-06-25', '2026-06-25'],
            Notification::pluck('date')->map(fn ($d) => substr((string) $d, 0, 10))->all());
    }

    public function test_probation_ends_hire_date_plus_probation_days_for_every_type(): void
    {
        // 2026-03-10 + 90 = 2026-06-08; reminder date 2026-05-25
        $laborer = $this->employee('day_laborer', '2026-03-10');
        $office = $this->employee('office', '2026-03-10');
        $this->employee('office', '2026-03-20');   // ends 06-18, window from 06-04

        $this->send('2026-06-01');

        $rows = Notification::where('user_id', $this->hr[0]->id)->get();
        $this->assertEqualsCanonicalizing([$laborer, $office], $rows->pluck('ref')->all());
        $this->assertSame(['reminder_probation_end'], $rows->pluck('type')->unique()->values()->all());
        $this->assertSame('2026-06-08', substr((string) $rows[0]->date, 0, 10));
    }

    public function test_a_changed_probation_setting_moves_the_end(): void
    {
        $e = $this->employee('office', '2026-05-01');   // 90 days: 07-30, outside the 14-day window
        app(BusinessRules::class)->update(['probation_days' => '40']);   // 06-10, inside

        $this->send('2026-06-01');
        $n = Notification::where('ref', $e)->firstOrFail();
        $this->assertSame('2026-06-10', substr((string) $n->date, 0, 10));
    }

    public function test_a_changed_lead_day_takes_effect_on_the_next_run(): void
    {
        $this->employee('engineer', '2025-01-01', ['contract_end_date' => '2026-08-01']);
        $this->send('2026-06-01');
        $this->assertSame(0, Notification::count());

        app(BusinessRules::class)->update(['reminder_days_contract_end' => '61']);
        $this->send('2026-06-01');
        $this->assertSame(2, Notification::count());
    }

    public function test_a_lead_of_zero_reminds_on_the_day_itself(): void
    {
        app(BusinessRules::class)->update(['reminder_days_contract_end' => '0']);
        $this->employee('engineer', '2025-01-01', ['contract_end_date' => '2026-06-02']);
        $this->send('2026-06-01');
        $this->assertSame(0, Notification::count());
        $this->send('2026-06-02');
        $this->assertSame(2, Notification::count());
    }

    public function test_each_document_with_an_expiry_is_reminded_by_its_own_id(): void
    {
        $e = $this->employee('engineer', '2025-01-01');
        $id = $this->document($e, 'national_id_copy', '2026-06-20');
        $this->document($e, 'other', null);
        $this->document($e, 'qualification', '2026-08-01');   // outside the 30-day window

        $this->send('2026-06-01');

        $n = Notification::where('user_id', $this->hr[0]->id)->sole();
        $this->assertSame(['reminder_document_expiry', $id], [$n->type, $n->ref]);
        $this->assertEquals(['employee_id' => $e, 'event_date' => '2026-06-20', 'document_id' => $id, 'kind' => 'national_id_copy'], $n->data);
    }

    public function test_only_the_latest_upload_of_each_kind_counts_and_each_other_document_counts_on_its_own(): void
    {
        $e = $this->employee('engineer', '2025-01-01');
        $renewed = $this->document($e, 'national_id_copy', '2026-06-10');            // the old card, renewed below
        $this->document($e, 'national_id_copy', '2033-06-10', '2026-06-01 09:00');
        $this->document($e, 'criminal_record', '2026-06-15');                         // the newest copy has no expiry
        $this->document($e, 'criminal_record', null, '2026-06-01 09:00');
        $current = $this->document($e, 'qualification', '2026-06-12', '2026-06-01 09:00');
        $this->document($e, 'qualification', '2026-06-25');                           // an older upload, even with a later date
        $license = $this->document($e, 'other', '2026-06-18');
        $permit = $this->document($e, 'other', '2026-06-22', '2026-06-01 09:00');

        $this->send('2026-06-01');

        $refs = Notification::where('user_id', $this->hr[0]->id)->orderBy('ref')->pluck('ref')->all();
        $expected = [$current, $license, $permit];
        sort($expected);
        $this->assertSame($expected, $refs);
        $this->assertNotContains($renewed, $refs);

        $this->actingAs($this->hr[0], 'api');
        $listed = array_map(fn (array $r) => $r['document_id'], [...$this->getJson('/api/v1/reminders')->json('data.due'), ...$this->getJson('/api/v1/reminders')->json('data.overdue')]);
        sort($listed);
        $this->assertSame($expected, $listed);
    }

    public function test_archived_and_deleted_employees_and_deleted_documents_are_left_out(): void
    {
        $this->employee('engineer', '2025-01-01', ['contract_end_date' => '2026-06-20', 'termination_date' => '2026-05-31']);
        $gone = $this->employee('engineer', '2025-01-01', ['contract_end_date' => '2026-06-20']);
        Employee::whereKey($gone)->delete();
        $kept = $this->employee('engineer', '2025-01-01');
        EmployeeDocument::whereKey($this->document($kept, 'national_id_copy', '2026-06-20'))->delete();

        $this->send('2026-06-01');
        $this->assertSame(0, Notification::count());
    }

    public function test_an_employee_terminated_on_the_run_day_is_still_reminded(): void
    {
        $this->employee('engineer', '2025-01-01', ['contract_end_date' => '2026-06-20', 'termination_date' => '2026-06-01']);
        $this->send('2026-06-01');
        $this->assertSame(2, Notification::count());
    }

    public function test_only_holders_of_reminder_view_all_hear(): void
    {
        $this->employee('engineer', '2025-01-01', ['contract_end_date' => '2026-06-20']);
        $this->makeUser('hr', ['is_active' => false]);
        $developer = $this->makeUser('developer'); // since 2026-12-24
        $this->send('2026-06-01');
        $this->assertEqualsCanonicalizing([$this->hr[0]->id, $this->hr[1]->id, $developer->id], Notification::pluck('user_id')->all());
    }

    public function test_the_inbox_names_the_employee(): void
    {
        $e = $this->employee('engineer', '2025-01-01', ['contract_end_date' => '2026-06-20']);
        $this->send('2026-06-01');
        $this->actingAs($this->hr[0], 'api');
        $this->getJson('/api/v1/notifications')->assertOk()
            ->assertJsonPath('data.0.type', 'reminder_contract_end')
            ->assertJsonPath('data.0.employee.id', $e);
    }

    public function test_the_list_shows_due_and_overdue_rows_by_date(): void
    {
        $due = $this->employee('engineer', '2025-01-01', ['contract_end_date' => '2026-06-20']);
        $late = $this->employee('engineer', '2025-01-01', ['contract_end_date' => '2026-05-15']);           // past, still employed
        $this->employee('engineer', '2025-01-01', ['contract_end_date' => '2026-05-15', 'termination_date' => '2026-05-15']);   // archived
        $this->employee('engineer', '2025-01-01', ['contract_end_date' => '2026-09-01']);                // not yet in its window
        $probation = $this->employee('office', '2026-03-10');                                             // ends 06-08
        $this->employee('office', '2025-01-01');                                                          // probation long past: not overdue
        $docExpired = $this->document($due, 'national_id_copy', '2026-04-01');

        $this->actingAs($this->hr[0], 'api');
        $res = $this->getJson('/api/v1/reminders')->assertOk();

        $this->assertSame([
            ['probation_end', $probation, '2026-06-08', '2026-05-25', 7],
            ['contract_end', $due, '2026-06-20', '2026-05-21', 19],
        ], array_map(fn (array $r) => [$r['type'], $r['employee']['id'], $r['event_date'], $r['reminder_date'], $r['days_left']], $res->json('data.due')));
        $this->assertSame([
            ['document_expiry', $due, '2026-04-01', $docExpired, 'national_id_copy', -61],
            ['contract_end', $late, '2026-05-15', null, null, -17],
        ], array_map(fn (array $r) => [$r['type'], $r['employee']['id'], $r['event_date'], $r['document_id'], $r['kind'], $r['days_left']], $res->json('data.overdue')));
        $this->assertSame(['id', 'code', 'name_ar', 'name_en'], array_keys($res->json('data.due.0.employee')));
    }

    public function test_only_reminder_view_all_may_read_the_list(): void
    {
        foreach (['manager' => 403, 'ceo' => 403, 'hr' => 200, 'developer' => 200] as $role => $status) {
            $this->actingAs($this->makeUser($role), 'api');
            $this->getJson('/api/v1/reminders')->assertStatus($status);
        }
    }

    public function test_hr_edits_the_settings_and_a_bad_value_is_refused(): void
    {
        $this->actingAs($this->hr[0], 'api');
        $this->putJson('/api/v1/settings', ['reminder_days_document_expiry' => '45', 'probation_days' => '60'])->assertOk()
            ->assertJsonPath('data.reminder_days_document_expiry', '45')->assertJsonPath('data.probation_days', '60');
        $this->putJson('/api/v1/settings', ['reminder_days_contract_end' => '-1'])->assertStatus(422);
    }

    public function test_a_bad_date_fails(): void
    {
        $this->artisan('reminders:send', ['date' => '2026-02-30'])->assertExitCode(1);
    }

    public function test_the_job_is_queued_on_maintenance_with_retries_daily_at_8_cairo(): void
    {
        $this->cairo('2026-06-01 00:30');   // still 05-31 in UTC: the default date must be Cairo's
        Queue::fake();
        $this->artisan('reminders:send')->assertSuccessful();
        Queue::assertPushedOn('maintenance', SendDateReminders::class, fn ($j) => $j->date === '2026-06-01' && $j->tries === 3 && $j->backoff() === [60, 300]);

        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'reminders:send'));
        $this->assertSame(['0 8 * * *', 'Africa/Cairo'], [$event?->expression, $event?->timezone]);
    }

    private function send(string $date): void
    {
        $this->artisan('reminders:send', ['date' => $date])->assertSuccessful();
    }

    /** @param  ?string  $uploadedAt  a later upload than the setUp clock, for a renewed copy */
    private function document(string $employeeId, string $kind, ?string $expiresAt, ?string $uploadedAt = null): string
    {
        $id = (string) EmployeeDocument::create([
            'employee_id' => $employeeId, 'kind' => $kind, 'expires_at' => $expiresAt,
            'original_name' => 'scan.pdf', 'mime' => 'application/pdf', 'size_bytes' => 1,
        ])->id;
        if ($uploadedAt !== null) {
            EmployeeDocument::whereKey($id)->update(['created_at' => $uploadedAt]);
        }

        return $id;
    }
}
