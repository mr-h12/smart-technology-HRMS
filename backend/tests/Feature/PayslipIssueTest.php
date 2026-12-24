<?php

namespace Tests\Feature;

use App\Modules\Attendance\Application\AttendanceLocks;
use App\Modules\Attendance\Domain\Period;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Identity\Domain\Rbac\AuthorizationRefused;
use App\Modules\Identity\Infrastructure\Eloquent\Permission;
use App\Modules\Identity\Infrastructure\Eloquent\Role;
use App\Modules\Payroll\Application\PayrollClose;
use App\Modules\Payroll\Application\PayrollSheet;
use App\Modules\Pdf\Application\PayslipIssuer;
use App\Modules\Pdf\Application\PdfExports;
use App\Modules\Pdf\Application\RenderPdf;
use App\Modules\Pdf\Domain\PdfType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\PayoutFixtures;
use Tests\ReopenedPayroll;
use Tests\TestCase;

/** Issuing the payslips of an approved period: one transaction, consecutive serials, the owner's skip rule for an overridden net. */
final class PayslipIssueTest extends TestCase
{
    use PayoutFixtures;
    use RefreshDatabase;

    private const PERIOD_START = '2026-09-26';

    protected function setUp(): void
    {
        parent::setUp();
        $this->payoutSetUp();
        Queue::fake();
    }

    private function url(string $group = 'engineer', string $start = self::PERIOD_START): string
    {
        return "/api/v1/payroll/{$group}/{$start}/payslips";
    }

    /**
     * An approved engineer period of $count employees (codes ascending); $netOverridden of them (from the first) have their net pinned by hand.
     *
     * @return array{0: Period, 1: list<string>}
     */
    private function approved(int $count = 3, int $netOverridden = 0, string $from = self::PERIOD_START): array
    {
        $ids = array_map(fn () => $this->employee('engineer'), range(1, $count));
        $p = Period::startingAt(EmployeeType::Engineer, $from);
        app(AttendanceLocks::class)->lock($p->group, $p->start, true);
        foreach (array_slice($ids, 0, $netOverridden) as $id) {
            app(PayrollSheet::class)->addOverride($p, $id, 'net', '1234.500000', 'fixture');
        }
        app(PayrollClose::class)->close($p, null);
        app(PayrollClose::class)->approve($p, $this->periodVersion($p));

        return [$p, $ids];
    }

    /** @param  array<string, mixed>  $extra */
    private function issue(Period $p, array $extra = [], ?string $key = null, ?int $version = null)
    {
        return $this->postJson($this->url($p->group->value, $p->start), [
            'version' => $version ?? $this->periodVersion($p), 'idempotency_key' => $key ?? (string) Str::uuid(), ...$extra,
        ]);
    }

    /** @return list<object> the period's payslip rows by serial */
    private function rows(): array
    {
        return DB::table('hr_form_exports')->where('form_type', 'payslip')->orderBy('serial_number')->get()->all();
    }

    public function test_reserve_serials_returns_the_first_of_a_consecutive_block_and_advances_the_counter(): void
    {
        DB::table('hr_form_serial_counters')->insert(['form_type' => 'payslip', 'last_serial' => 5]);
        $exports = app(PdfExports::class);

        $this->assertSame(6, DB::transaction(fn () => $exports->reserveSerials(PdfType::Payslip, 3)));
        $this->assertSame(8, (int) DB::table('hr_form_serial_counters')->where('form_type', 'payslip')->value('last_serial'));
        $this->assertSame(9, DB::transaction(fn () => $exports->reserveSerials(PdfType::Payslip, 1)));
    }

    public function test_reserve_serials_starts_a_new_type_at_one(): void
    {
        $this->assertSame(1, DB::transaction(fn () => app(PdfExports::class)->reserveSerials(PdfType::Payslip, 2)));
        $this->assertSame(3, DB::transaction(fn () => app(PdfExports::class)->reserveSerials(PdfType::Payslip, 1)));
    }

    public function test_reserve_serials_rolls_back_with_the_transaction(): void
    {
        DB::table('hr_form_serial_counters')->insert(['form_type' => 'payslip', 'last_serial' => 5]);
        try {
            DB::transaction(function (): void {
                app(PdfExports::class)->reserveSerials(PdfType::Payslip, 4);
                throw new RuntimeException('boom');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame(5, (int) DB::table('hr_form_serial_counters')->where('form_type', 'payslip')->value('last_serial'));
    }

    public function test_hr_bulk_issues_one_row_per_snapshot_line_with_consecutive_serials_in_code_order(): void
    {
        [$p, $ids] = $this->approved(3);

        $response = $this->issue($p)->assertStatus(202)->assertJsonPath('data.skipped', [])->assertJsonCount(3, 'data.rows');

        $rows = $this->rows();
        $this->assertSame([1, 2, 3], array_map(fn ($r) => (int) $r->serial_number, $rows));
        $this->assertSame($ids, array_map(fn ($r) => $r->employee_id, $rows), 'serials follow the employee code');
        $this->assertSame([1, 2, 3], $response->json('data.rows.*.serial_number'));
        $this->assertSame('payslip', $response->json('data.rows.0.type'));
        $this->assertTrue($response->json('data.rows.0.shows_pay'));
        $this->assertSame($this->periodId($p), $rows[0]->payroll_period_id);
        Queue::assertPushed(RenderPdf::class, 3);
        $this->assertSame(1, (int) json_decode($rows[0]->snapshot, true)['snapshot_number']);
    }

    public function test_one_employee_issues_one_row_and_a_reprint_takes_a_new_serial_and_supersedes_the_earlier_row(): void
    {
        [$p, $ids] = $this->approved(2);

        $this->issue($p, ['employee_id' => $ids[1]])->assertStatus(202)->assertJsonCount(1, 'data.rows')->assertJsonPath('data.rows.0.serial_number', 1);
        $this->issue($p, ['employee_id' => $ids[1]])->assertStatus(202)->assertJsonPath('data.rows.0.serial_number', 2);

        [$first, $second] = $this->rows();
        $this->assertNull($first->regenerated_from_id);
        $this->assertSame($first->id, $second->regenerated_from_id);
    }

    public function test_a_second_bulk_supersedes_each_employees_earlier_row_and_keeps_it_listed(): void
    {
        [$p] = $this->approved(2);
        $this->issue($p)->assertStatus(202);
        $this->issue($p)->assertStatus(202);

        $rows = $this->rows();
        $this->assertCount(4, $rows);
        $this->assertSame([$rows[0]->id, $rows[1]->id], [$rows[2]->regenerated_from_id, $rows[3]->regenerated_from_id]);
        $this->assertSame([3, 4], array_map(fn ($r) => (int) $r->serial_number, array_slice($rows, 2)));
        $this->getJson('/api/v1/hr-form-exports?type=payslip&period_id='.$this->periodId($p))->assertJsonCount(4, 'data');
        $this->getJson($this->url('engineer', $p->start))->assertOk()->assertJsonPath('data.rows.*.serial_number', [3, 4]);
    }

    public function test_october_payslip_does_not_supersede_septembers(): void
    {
        [$sept, $ids] = $this->approved(1);
        $this->issue($sept)->assertStatus(202);
        $oct = Period::startingAt(EmployeeType::Engineer, '2026-10-26');
        app(AttendanceLocks::class)->lock($oct->group, $oct->start, true);
        app(PayrollClose::class)->close($oct, null);
        app(PayrollClose::class)->approve($oct, $this->periodVersion($oct));
        $this->issue($oct)->assertStatus(202);

        $rows = $this->rows();
        $this->assertCount(2, $rows);
        $this->assertSame($ids[0], $rows[1]->employee_id);
        $this->assertNull($rows[1]->regenerated_from_id);
        $this->assertNotSame($rows[0]->payroll_period_id, $rows[1]->payroll_period_id);
    }

    public function test_open_closed_and_stale_periods_are_refused_wrong_state_and_write_nothing(): void
    {
        $id = $this->employee('engineer');
        $p = Period::startingAt(EmployeeType::Engineer, self::PERIOD_START);
        $this->issue($p, [], null, 0)->assertStatus(409)->assertJsonPath('error.code', 'payroll_wrong_state');

        app(AttendanceLocks::class)->lock($p->group, $p->start, true);
        app(PayrollClose::class)->close($p, null);
        $this->issue($p)->assertStatus(409)->assertJsonPath('error.code', 'payroll_wrong_state');

        app(PayrollClose::class)->approve($p, $this->periodVersion($p));
        ReopenedPayroll::of($p);
        app(PayrollClose::class)->close($p, $this->periodVersion($p));
        $this->issue($p)->assertStatus(409)->assertJsonPath('error.code', 'payroll_wrong_state');

        $this->assertSame([], $this->rows());
        $this->assertSame(0, DB::table('hr_form_serial_counters')->where('form_type', 'payslip')->count());
        $this->assertNotNull($id);
    }

    /** Day laborers get payslips since 2026-12-18 (owner): their group passes, and a half month not yet approved is refused like any other. */
    public function test_day_laborer_group_is_served_and_an_unapproved_half_month_is_409(): void
    {
        $this->postJson($this->url('day_laborer', '2026-09-01'), ['version' => 1, 'idempotency_key' => (string) Str::uuid()])->assertStatus(409);
        $this->postJson($this->url('nope', '2026-09-01'), ['version' => 1, 'idempotency_key' => (string) Str::uuid()])
            ->assertStatus(422)->assertJsonPath('error.details.0.field', 'group');
    }

    public function test_stale_version_is_409_and_writes_nothing(): void
    {
        [$p] = $this->approved(1);

        $this->issue($p, [], null, $this->periodVersion($p) + 1)->assertStatus(409)->assertJsonPath('error.code', 'concurrency_conflict');
        $this->assertSame([], $this->rows());
    }

    public function test_replay_of_the_same_key_returns_the_same_rows_with_200_and_queues_nothing(): void
    {
        [$p] = $this->approved(2);
        $key = (string) Str::uuid();
        $first = $this->issue($p, [], $key)->assertStatus(202);
        Queue::fake();

        $again = $this->issue($p, [], $key)->assertOk();

        $this->assertSame($first->json('data.rows.*.id'), $again->json('data.rows.*.id'));
        $this->assertCount(2, $this->rows());
        Queue::assertNothingPushed();
    }

    public function test_same_key_with_another_employee_or_period_is_409(): void
    {
        [$p, $ids] = $this->approved(2);
        $key = (string) Str::uuid();
        $this->issue($p, [], $key)->assertStatus(202);
        $this->issue($p, ['employee_id' => $ids[0]], $key)->assertStatus(409)->assertJsonPath('error.code', 'concurrency_conflict');

        $oct = Period::startingAt(EmployeeType::Engineer, '2026-10-26');
        app(AttendanceLocks::class)->lock($oct->group, $oct->start, true);
        app(PayrollClose::class)->close($oct, null);
        app(PayrollClose::class)->approve($oct, $this->periodVersion($oct));
        $this->issue($oct, [], $key)->assertStatus(409)->assertJsonPath('error.code', 'concurrency_conflict');
        $this->assertCount(2, $this->rows());
    }

    public function test_two_bulks_with_different_keys_never_duplicate_a_serial_and_the_second_supersedes(): void
    {
        [$p] = $this->approved(2);
        $this->issue($p)->assertStatus(202);
        $this->issue($p)->assertStatus(202);

        $serials = array_map(fn ($r) => (int) $r->serial_number, $this->rows());
        $this->assertSame([1, 2, 3, 4], $serials);
    }

    public function test_failure_in_the_middle_rolls_back_every_row_and_the_counter(): void
    {
        [$p] = $this->approved(3);
        $inserted = 0;
        DB::listen(function ($query) use (&$inserted): void {
            if (str_contains($query->sql, 'insert into "hr_form_exports"') && ++$inserted === 3) {
                throw new RuntimeException('boom');
            }
        });

        $this->issue($p)->assertStatus(500);

        $this->assertSame([], $this->rows());
        $this->assertSame(0, DB::table('hr_form_serial_counters')->where('form_type', 'payslip')->where('last_serial', '>', 0)->count());
        $this->assertSame(0, DB::table('audit_log')->where('event', 'CREATED')->where('entity_type', 'hr_form_exports')->count());
    }

    public function test_each_row_writes_a_created_audit_entry_without_figures(): void
    {
        [$p] = $this->approved(2);
        $this->issue($p)->assertStatus(202);

        $audits = DB::table('audit_log')->where('entity_type', 'hr_form_exports')->where('event', 'CREATED')->get();
        $this->assertCount(2, $audits);
        $new = json_decode((string) $audits[0]->new_values, true);
        $this->assertSame(['group' => 'engineer', 'period_start' => '2026-09-26', 'snapshot_number' => 1], $new['fields']);
        $this->assertStringNotContainsString('net', (string) $audits[0]->new_values);
    }

    public function test_empty_group_answers_an_empty_list_and_spends_no_serial(): void
    {
        $p = Period::startingAt(EmployeeType::PermanentWorker, self::PERIOD_START);
        app(AttendanceLocks::class)->lock($p->group, $p->start, true);
        app(PayrollClose::class)->close($p, null);
        app(PayrollClose::class)->approve($p, $this->periodVersion($p));

        $this->issue($p)->assertOk()->assertJsonPath('data.rows', [])->assertJsonPath('data.skipped', []);
        $this->assertSame(0, DB::table('hr_form_serial_counters')->where('form_type', 'payslip')->count());
    }

    public function test_archived_leaver_in_the_snapshot_gets_a_payslip(): void
    {
        [$p, $ids] = $this->approved(2);
        DB::table('employees')->where('id', $ids[1])->update(['deleted_at' => now()]);

        $this->issue($p)->assertStatus(202)->assertJsonCount(2, 'data.rows');
    }

    public function test_employee_not_in_the_snapshot_is_404(): void
    {
        [$p] = $this->approved(1);

        $this->issue($p, ['employee_id' => (string) Str::uuid7()])->assertNotFound();
        $this->assertSame([], $this->rows());
    }

    public function test_a_bulk_with_one_overridden_net_issues_n_minus_one_rows_and_returns_that_employee_in_skipped(): void
    {
        [$p, $ids] = $this->approved(3, 1);

        $response = $this->issue($p)->assertStatus(202)->assertJsonCount(2, 'data.rows');

        $this->assertSame([['employee_id' => $ids[0], 'code' => 'net_overridden']], $response->json('data.skipped'));
        $rows = $this->rows();
        $this->assertSame([1, 2], array_map(fn ($r) => (int) $r->serial_number, $rows), 'serials stay consecutive over the kept lines');
        $this->assertSame([$ids[1], $ids[2]], array_map(fn ($r) => $r->employee_id, $rows));
        $this->assertSame(2, DB::table('audit_log')->where('entity_type', 'hr_form_exports')->where('event', 'CREATED')->count());
    }

    public function test_a_single_issue_for_an_employee_with_an_overridden_net_is_refused_payslip_net_mismatch(): void
    {
        [$p, $ids] = $this->approved(2, 1);

        $code = (string) DB::table('employees')->where('id', $ids[0])->value('code');
        $this->issue($p, ['employee_id' => $ids[0]])->assertStatus(422)->assertJsonPath('error.code', 'payslip_net_mismatch')
            ->assertJsonPath('error.message', __('errors.payslip_net_mismatch', ['code' => $code]));
        $this->assertSame([], $this->rows());
        $this->assertSame(0, DB::table('hr_form_serial_counters')->where('form_type', 'payslip')->where('last_serial', '>', 0)->count());
    }

    public function test_a_bulk_where_every_net_is_overridden_issues_nothing_and_spends_no_serial(): void
    {
        [$p, $ids] = $this->approved(2, 2);

        $this->issue($p)->assertOk()->assertJsonPath('data.rows', [])->assertJsonCount(2, 'data.skipped');
        $this->assertSame(0, DB::table('hr_form_serial_counters')->where('form_type', 'payslip')->where('last_serial', '>', 0)->count());
        $this->assertNotEmpty($ids);
    }

    public function test_a_replay_of_a_bulk_with_a_skipped_employee_returns_the_same_rows_and_skipped(): void
    {
        [$p, $ids] = $this->approved(3, 1);
        $key = (string) Str::uuid();
        $first = $this->issue($p, [], $key)->assertStatus(202);

        $again = $this->issue($p, [], $key)->assertOk();

        $this->assertSame($first->json('data.rows.*.id'), $again->json('data.rows.*.id'));
        $this->assertSame([['employee_id' => $ids[0], 'code' => 'net_overridden']], $again->json('data.skipped'));
        $this->assertCount(2, $this->rows());
    }

    public function test_each_row_is_queued_for_render_and_a_dispatch_failure_marks_only_that_row_failed(): void
    {
        [$p] = $this->approved(2);
        $calls = 0;
        Bus::shouldReceive('dispatch')->twice()->andReturnUsing(function () use (&$calls): void {
            if (++$calls === 2) {
                throw new RuntimeException('Connection refused');
            }
        });

        $this->issue($p)->assertStatus(202)->assertJsonPath('data.rows.0.status', 'pending')->assertJsonPath('data.rows.1.status', 'failed')
            ->assertJsonPath('data.rows.1.actions', ['retry']);
    }

    public function test_reopen_keeps_issued_rows_and_issuing_needs_approved_again_with_new_serials(): void
    {
        [$p] = $this->approved(2);
        $this->issue($p)->assertStatus(202);
        ReopenedPayroll::of($p);

        $this->issue($p)->assertStatus(409)->assertJsonPath('error.code', 'payroll_wrong_state');
        $this->assertCount(2, $this->rows());
        $this->getJson('/api/v1/hr-form-exports?type=payslip&period_id='.$this->periodId($p))->assertJsonCount(2, 'data');

        app(PayrollClose::class)->close($p, $this->periodVersion($p));
        app(PayrollClose::class)->approve($p, $this->periodVersion($p));
        $this->issue($p)->assertStatus(202)->assertJsonPath('data.rows.*.serial_number', [3, 4]);
        $this->assertSame(2, (int) json_decode($this->rows()[2]->snapshot, true)['snapshot_number']);
        $this->getJson($this->url('engineer', $p->start))->assertOk()->assertJsonCount(2, 'data.rows');
    }

    public function test_the_issuer_refuses_a_scoped_caller(): void
    {
        [$p] = $this->approved(1);
        $this->expectException(AuthorizationRefused::class);

        app(PayslipIssuer::class)->issue($p, $this->periodVersion($p), null, (string) Str::uuid(), auth('api')->user(), 'some-user');
    }

    public function test_hr_and_developer_may_issue(): void
    {
        [$p] = $this->approved(1);
        $this->issue($p)->assertStatus(202);
        $this->signIn('developer');
        $this->issue($p)->assertStatus(202);
    }

    public function test_another_actor_replaying_a_key_makes_their_own_rows_and_never_reads_the_first_actors(): void
    {
        [$p] = $this->approved(2);
        $key = (string) Str::uuid();
        $first = $this->issue($p, [], $key)->assertStatus(202);
        $this->signIn('developer');

        $second = $this->issue($p, [], $key)->assertStatus(202);

        $this->assertEmpty(array_intersect($first->json('data.rows.*.id'), $second->json('data.rows.*.id')));
        $this->assertCount(4, $this->rows());
    }

    public function test_group_is_case_sensitive_and_a_malformed_or_off_boundary_start_is_422(): void
    {
        $body = ['version' => 1, 'idempotency_key' => (string) Str::uuid()];
        $this->postJson($this->url('Engineer'), $body)->assertStatus(422);
        $this->postJson($this->url('engineer', '2026-09-27'), $body)->assertStatus(422);
        $this->postJson($this->url('engineer', '26-09-2026'), $body)->assertStatus(422);
        $this->getJson($this->url('engineer', '2026-09-27'))->assertStatus(422);
        $this->assertSame([], $this->rows());
    }

    public function test_ceo_gets_403_on_issue(): void
    {
        [$p] = $this->approved(1);
        $this->signIn('ceo');
        $this->issue($p)->assertForbidden();
        $this->assertSame([], $this->rows());
    }

    public function test_manager_gets_403_on_every_payslip_route(): void
    {
        [$p] = $this->approved(1);
        $this->actingAs($this->managerOf($this->workSite()), 'api');
        $this->issue($p)->assertForbidden();
        $this->getJson($this->url('engineer', $p->start))->assertForbidden();
        $this->assertSame([], $this->rows());
    }

    public function test_hr_without_payroll_view_gets_403(): void
    {
        [$p] = $this->approved(1);
        $role = Role::create(['slug' => 'generate-only', 'name' => 'g', 'name_ar' => 'g']);
        $role->permissions()->attach(Permission::firstOrCreate(['resource' => 'hr_forms', 'action' => 'generate', 'scope' => 'all'])->getKey());
        $role->permissions()->attach(Permission::firstOrCreate(['resource' => 'employee', 'action' => 'view', 'scope' => 'all'])->getKey());
        $this->actingAs($this->makeUser('generate-only'), 'api');

        $this->issue($p)->assertForbidden();
    }

    public function test_a_caller_with_generate_but_no_employee_view_all_gets_403(): void
    {
        [$p] = $this->approved(1);
        $role = Role::create(['slug' => 'no-pay', 'name' => 'n', 'name_ar' => 'n']);
        foreach ([['hr_forms', 'generate'], ['hr_forms', 'view'], ['payroll', 'view']] as [$resource, $action]) {
            $role->permissions()->attach(Permission::firstOrCreate(['resource' => $resource, 'action' => $action, 'scope' => 'all'])->getKey());
        }
        $this->actingAs($this->makeUser('no-pay'), 'api');

        $this->issue($p)->assertForbidden();
        $this->assertSame([], $this->rows());
    }

    public function test_the_list_of_a_period_answers_the_current_rows_and_an_empty_bundle(): void
    {
        [$p] = $this->approved(2);
        $this->getJson($this->url('engineer', $p->start))->assertOk()->assertJsonPath('data.rows', [])->assertJsonPath('data.bundle', ['status' => 'none', 'rows' => 0]);
        $this->issue($p)->assertStatus(202);

        $this->getJson($this->url('engineer', $p->start))->assertOk()->assertJsonCount(2, 'data.rows')->assertJsonPath('data.bundle.rows', 2);
    }

    private function periodId(Period $p): string
    {
        return (string) DB::table('payroll_periods')->where(['employee_type' => $p->group->value, 'period_start' => $p->start])->value('id');
    }
}
