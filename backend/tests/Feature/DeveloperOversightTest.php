<?php

namespace Tests\Feature;

use App\Modules\Audit\Application\AuditSubjects;
use App\Modules\Audit\Infrastructure\AuditLog;
use App\Modules\Identity\Domain\Authentication\IdentityAuditEvents;
use App\Modules\Identity\Infrastructure\Eloquent\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** What the developer got on 2026-12-24 (owner): deleting accounts, who signed in and when, and an audit log that names people. */
class DeveloperOversightTest extends TestCase
{
    use RefreshDatabase;

    private function login(User $u, string $password = 'secret123'): TestResponse
    {
        return $this->postJson('/api/v1/auth/login', ['email' => $u->email, 'password' => $password]);
    }

    private function engineer(string $name = 'أحمد علي'): string
    {
        return (string) $this->postJson('/api/v1/employees', ['name_ar' => $name, 'gender' => 'male', 'type' => 'engineer', 'effective_from' => '2026-01-01', 'salary' => '9000'])
            ->assertCreated()->json('data.id');
    }

    private function assertKept(TestResponse $r, string $message, User $u): void
    {
        $r->assertStatus(422)->assertJsonPath('error.details.0.field', 'account')->assertJsonPath('error.details.0.message', $message);
        $this->assertNotSoftDeleted('users', ['id' => $u->id]);
        $this->assertDatabaseMissing('audit_log', ['event' => 'USER_DELETED']);
    }

    public function test_the_developer_deletes_an_account_which_leaves_and_cannot_sign_in(): void
    {
        $hr = $this->makeUser('hr', ['name' => 'منى']);
        $token = $this->login($hr)->json('data.token');
        $dev = $this->signIn('developer');
        $this->deleteJson("/api/v1/users/{$hr->id}")->assertNoContent();

        $this->assertSoftDeleted('users', ['id' => $hr->id]);
        $this->assertNotContains($hr->id, $this->getJson('/api/v1/users')->json('data.*.id'));
        $this->getJson("/api/v1/users/{$hr->id}")->assertNotFound();
        $row = DB::table('audit_log')->where('event', 'USER_DELETED')->sole();
        $this->assertSame([$dev->id, $hr->id], [$row->user_id, $row->entity_id]);
        $this->assertEquals(['name' => 'منى', 'email' => $hr->email, 'role_id' => $hr->role_id, 'is_active' => true], json_decode($row->old_values, true));

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->login($hr)->assertUnauthorized();
    }

    public function test_what_a_deleted_account_did_keeps_its_name_and_its_email_is_free(): void
    {
        $hr = $this->signIn('hr', ['name' => 'منى', 'email' => 'mona@smart.test']);
        $site = $this->postJson('/api/v1/sites', ['name_ar' => 'سموحة', 'kind' => 'work'])->json('data.id');
        $this->signIn('developer');
        $this->deleteJson("/api/v1/users/{$hr->id}")->assertNoContent();

        $this->getJson("/api/v1/audit-log?entity_id={$site}")->assertOk()->assertJsonPath('data.0.user.name', 'منى');
        $this->postJson('/api/v1/users', ['name' => 'x', 'email' => 'mona@smart.test', 'password' => 'abcd1234', 'role_id' => $hr->role_id])->assertCreated();
    }

    public function test_only_the_developer_deletes_accounts_and_never_while_viewing_as(): void
    {
        $target = $this->makeUser('manager');
        foreach (['hr', 'ceo', 'manager'] as $slug) {
            $this->signIn($slug);
            $this->deleteJson("/api/v1/users/{$target->id}")->assertForbidden();
        }
        $this->app['auth']->forgetGuards();
        // A viewed role that holds the grant is still blocked.
        $holder = $this->holderOf('user.manage.all', 'user.delete.all');
        $dev = $this->login($this->makeUser('developer'))->json('data.token');
        $view = $this->withToken($dev)->postJson('/api/v1/auth/view-as', ['user_id' => $holder->id])->assertCreated()->json('data.token');
        $this->withToken($view)->deleteJson("/api/v1/users/{$target->id}")->assertForbidden();
        $this->assertNotSoftDeleted('users', ['id' => $target->id]);
    }

    public function test_a_holder_without_role_manage_cannot_delete_an_account_out_of_reach(): void
    {
        $ceo = $this->makeUser('ceo');
        $this->actingAs($this->holderOf('user.manage.all', 'user.delete.all'), 'api');
        $this->deleteJson("/api/v1/users/{$ceo->id}")->assertForbidden()->assertJsonPath('error.code', 'account_out_of_reach');
    }

    public function test_nobody_deletes_their_own_account_so_one_developer_always_remains(): void
    {
        $dev = $this->signIn('developer');
        $this->assertKept($this->deleteJson("/api/v1/users/{$dev->id}"), __('identity.delete_self'), $dev);
        $other = $this->makeUser('developer');
        $this->deleteJson("/api/v1/users/{$other->id}")->assertNoContent();
    }

    public function test_an_account_in_charge_of_a_site_or_an_engineer_is_kept_until_they_move(): void
    {
        $manager = $this->makeUser('manager');
        $other = $this->makeUser('manager');
        $this->signIn('developer');
        $site = $this->postJson('/api/v1/sites', ['name_ar' => 'سموحة', 'kind' => 'work'])->json('data.id');
        $this->putJson("/api/v1/sites/{$site}/managers", ['manager_ids' => [$manager->id]])->assertOk();
        $engineer = $this->engineer();
        $this->postJson("/api/v1/employees/{$engineer}/manager-assignments", ['manager_id' => $manager->id, 'effective_from' => '2026-02-01'])->assertSuccessful();
        $this->assertKept($this->deleteJson("/api/v1/users/{$manager->id}"), __('identity.delete_has_team', ['team' => 'سموحة، أحمد علي']), $manager);

        $this->putJson("/api/v1/sites/{$site}/managers", ['manager_ids' => []])->assertOk();
        $this->assertKept($this->deleteJson("/api/v1/users/{$manager->id}"), __('identity.delete_has_team', ['team' => 'أحمد علي']), $manager);

        $this->postJson("/api/v1/employees/{$engineer}/manager-assignments", ['manager_id' => $other->id, 'effective_from' => '2026-03-01'])->assertSuccessful();
        $this->deleteJson("/api/v1/users/{$manager->id}")->assertNoContent();
        $this->assertSame('manager', $this->getJson("/api/v1/employees/{$engineer}")->assertOk()->json('data.manager_assignments.0.manager_name'));
    }

    public function test_an_engineer_who_joins_the_account_later_keeps_it_too(): void
    {
        $manager = $this->makeUser('manager');
        $this->signIn('developer');
        $this->postJson("/api/v1/employees/{$this->engineer()}/manager-assignments", ['manager_id' => $manager->id, 'effective_from' => now()->addMonth()->toDateString()])->assertSuccessful();
        $this->assertKept($this->deleteJson("/api/v1/users/{$manager->id}"), __('identity.delete_has_team', ['team' => 'أحمد علي']), $manager);
    }

    public function test_the_employee_of_a_deleted_account_is_no_longer_a_site_manager(): void
    {
        $this->signIn('developer');
        $e = $this->engineer();
        $this->postJson("/api/v1/employees/{$e}/site-manager", ['email' => 'lead@smart.test', 'password' => 'abcd1234'])->assertSuccessful();
        $account = (string) DB::table('employees')->where('id', $e)->value('user_id');
        $this->deleteJson("/api/v1/users/{$account}")->assertNoContent();

        $this->getJson("/api/v1/employees/{$e}")->assertOk()->assertJsonPath('data.site_manager', null);
        $unlink = DB::table('audit_log')->where(['entity_type' => 'employees', 'entity_id' => $e, 'event' => 'UPDATED'])->orderByDesc('id')->first();
        $this->assertSame([$account, null], [json_decode($unlink->old_values, true)['user_id'], json_decode($unlink->new_values, true)['user_id']]);
        $this->postJson("/api/v1/employees/{$e}/site-manager", ['email' => 'lead@smart.test', 'password' => 'abcd1234'])->assertSuccessful();
    }

    public function test_the_accounts_list_tells_the_developer_when_each_last_came_in(): void
    {
        $hr = $this->makeUser('hr');
        $never = $this->makeUser('ceo');
        $this->travelTo('2026-10-16 08:00:00');
        $this->login($hr)->assertCreated();
        $this->travelTo('2026-10-16 09:00:00');
        $this->login($hr, 'wrong');
        $this->travelTo('2026-10-17 10:00:00');
        $dev = $this->login($this->makeUser('developer'))->json('data.token');
        $this->withToken($dev)->postJson('/api/v1/auth/view-as', ['user_id' => $hr->id])->assertCreated(); // not the account's own visit
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        $this->signIn('developer');
        $rows = collect($this->getJson('/api/v1/users')->assertOk()->json('data'))->keyBy('id');
        $this->assertSame(['2026-10-16T08:00:00.000000Z', '2026-10-16T08:00:00.000000Z'], [$rows[$hr->id]['last_login_at'], $rows[$hr->id]['last_activity_at']]);
        $this->assertSame([null, null], [$rows[$never->id]['last_login_at'], $rows[$never->id]['last_activity_at']]);

        $this->signIn('hr'); // holds user.view, not audit_log.view
        $this->assertArrayNotHasKey('last_login_at', $this->getJson('/api/v1/users')->assertOk()->json('data.0'));
    }

    public function test_the_audit_log_filters_by_event_and_by_every_way_in_and_out(): void
    {
        $hr = $this->makeUser('hr', ['name' => 'منى']);
        $this->login($hr);
        $this->login($hr, 'wrong');
        $this->postJson('/api/v1/auth/login', ['email' => 'ghost@smart.test', 'password' => 'x']);
        $this->signIn('developer');
        $this->postJson('/api/v1/sites', ['name_ar' => 'سموحة', 'kind' => 'work']);

        $this->assertSame(['LOGIN_SUCCEEDED'], $this->getJson('/api/v1/audit-log?event=LOGIN_SUCCEEDED')->assertOk()->json('data.*.event'));
        $all = $this->getJson('/api/v1/audit-log?event=SIGN_INS')->assertOk()->json('data');
        $this->assertEqualsCanonicalizing(['LOGIN_SUCCEEDED', 'LOGIN_FAILED', 'LOGIN_FAILED'], array_column($all, 'event'));
        $this->assertEqualsCanonicalizing(['منى', 'منى', 'ghost@smart.test'], array_map(fn (array $r) => $r['subject']['name'], $all));
        $this->assertNotNull($all[0]['ip_address']);
        $this->assertContains(IdentityAuditEvents::LOGOUT, IdentityAuditEvents::SIGN_INS);
    }

    public function test_each_audit_entry_names_what_it_is_about(): void
    {
        $this->signIn('developer');
        $e = $this->engineer();
        $code = (string) DB::table('employees')->where('id', $e)->value('code');
        $site = $this->postJson('/api/v1/sites', ['name_ar' => 'سموحة', 'kind' => 'work'])->json('data.id');
        $this->putJson("/api/v1/attendance/days/{$e}/2026-02-03", ['site_id' => $site])->assertSuccessful();
        $this->deleteJson("/api/v1/employees/{$e}")->assertNoContent(); // a deleted record keeps its name

        $subject = fn (string $type) => $this->getJson("/api/v1/audit-log?entity_type={$type}")->assertOk()->json('data.0.subject');
        $this->assertSame(['name' => 'أحمد علي', 'code' => $code, 'date' => null], $subject('employees'));
        $this->assertSame(['name' => 'أحمد علي', 'code' => $code, 'date' => null], $subject('employee_pay_changes'));
        $this->assertSame(['name' => 'أحمد علي', 'code' => $code, 'date' => '2026-02-03'], $subject('attendance_days'));
        $this->assertSame(['name' => 'سموحة', 'code' => null, 'date' => null], $subject('sites'));
        $this->assertNull($subject('settings'));
    }

    /** Every table the names are read from exists with the columns they need: a renamed column would break the whole page. */
    public function test_every_named_record_type_can_be_looked_up(): void
    {
        $this->signIn('developer');
        $types = (new \ReflectionClass(AuditSubjects::class))->getConstants();
        foreach ([...$types['OF_EMPLOYEE'], ...array_keys($types['NAMED']), ...$types['OF_SITE'], 'employees', 'advance_installments'] as $type) {
            AuditLog::record('TEST', $type, '01a1d56a-0000-7000-8000-000000000001');
            $this->getJson("/api/v1/audit-log?event=TEST&entity_type={$type}")->assertOk()->assertJsonPath('data.0.subject', null);
        }
    }

    public function test_the_developer_reads_the_upcoming_dates(): void
    {
        $this->signIn('developer');
        $this->getJson('/api/v1/reminders')->assertOk();
    }
}
