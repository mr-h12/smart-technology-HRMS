<?php

namespace Tests\Feature;

use App\Modules\Identity\Infrastructure\Eloquent\Permission;
use App\Modules\Identity\Infrastructure\Eloquent\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/** The HR communication center (Release 3 item 3): messages logged on the file and opened in WhatsApp through wa.me. */
final class EmployeeMessagesTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    private string $emp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cairo('2026-12-07 12:00');
        $this->signIn('hr');
        $this->emp = $this->employee('office', '2026-01-01', ['name_ar' => 'منى مثال', 'phone' => '01012345678']);
    }

    public function test_a_message_is_logged_and_answers_its_wa_me_link_with_the_name_filled_in(): void
    {
        $m = $this->postJson($this->path(), ['kind' => 'congratulation', 'body' => 'مبروك يا {الاسم} على المولود'])->assertCreated()->json('data');
        $this->assertSame('مبروك يا منى مثال على المولود', $m['body']);
        $this->assertSame('https://wa.me/201012345678?text='.rawurlencode('مبروك يا منى مثال على المولود'), $m['wa_url']);
        $this->assertSame('hr', $m['sent_by']);
        $this->getJson($this->path())->assertOk()->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.phone', '01012345678');
        $this->postJson($this->path(), ['kind' => 'party', 'body' => 'نص'])->assertStatus(422);

        $none = $this->employee('office', '2026-01-01');
        $this->postJson("/api/v1/employees/{$none}/messages", ['kind' => 'alert', 'body' => 'تنبيه'])->assertStatus(422);
    }

    public function test_a_group_send_logs_one_per_reachable_number_and_names_who_was_skipped(): void
    {
        $other = $this->employee('engineer', '2026-01-01', ['name_ar' => 'أحمد مثال', 'phone' => '01198765432']);
        $noPhone = $this->employee('engineer', '2026-01-01', ['name_ar' => 'بلا رقم']);
        $left = $this->employee('engineer', '2026-01-01', ['name_ar' => 'ترك العمل', 'phone' => '01234567890']);
        DB::table('employees')->where('id', $left)->update(['termination_date' => '2026-11-30']);

        $res = $this->postJson('/api/v1/messages/group', ['kind' => 'condolence', 'body' => 'البقاء لله يا {الاسم}', 'employee_ids' => [$this->emp, $other, $noPhone, $left]])
            ->assertCreated()->json('data');
        $this->assertCount(2, $res['sent']);
        $this->assertEqualsCanonicalizing(['بلا رقم', 'ترك العمل'], array_column($res['skipped'], 'name_ar'));
        $this->assertSame(2, DB::table('employee_messages')->where('batch_id', $res['batch_id'])->count());
        $this->assertContains('البقاء لله يا أحمد مثال', array_column($res['sent'], 'body'));
        $this->postJson('/api/v1/messages/group', ['kind' => 'alert', 'body' => 'x1', 'employee_ids' => [$this->emp, '01900000-0000-7000-8000-000000000000']])->assertStatus(422);
    }

    public function test_the_ceo_reads_and_a_site_manager_does_not(): void
    {
        $this->signIn('ceo');
        $this->getJson($this->path())->assertOk();
        $this->postJson($this->path(), ['kind' => 'alert', 'body' => 'تنبيه'])->assertForbidden();
        $this->postJson('/api/v1/messages/group', ['kind' => 'alert', 'body' => 'تنبيه', 'employee_ids' => [$this->emp]])->assertForbidden();
        $this->actingAs($this->managerOf($this->workSite()), 'api')->getJson($this->path())->assertForbidden();
    }

    public function test_a_group_send_below_all_scope_is_refused_even_when_a_role_holds_it(): void
    {
        Role::where('slug', 'manager')->sole()->permissions()->attach(Permission::firstOrCreate(['resource' => 'message', 'action' => 'send', 'scope' => 'own'])->getKey());
        $this->actingAs($this->managerOf($this->workSite()), 'api');
        $this->postJson('/api/v1/messages/group', ['kind' => 'alert', 'body' => 'تنبيه', 'employee_ids' => [$this->emp]])->assertForbidden();
        $this->assertSame(0, DB::table('employee_messages')->count());
    }

    private function path(): string
    {
        return "/api/v1/employees/{$this->emp}/messages";
    }
}
