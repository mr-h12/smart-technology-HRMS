<?php

namespace Tests\Feature;

use App\Modules\Identity\Infrastructure\Eloquent\User;
use App\Modules\Notifications\Infrastructure\Eloquent\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/** Performance (lite) «تقييم الأداء» (design 2026-12-15-performance): cycles, criteria, the site manager's draft → HR's decision. */
final class PerformanceTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    private User $hr;

    private User $m;

    private string $site;

    private string $worker;

    private string $office;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cairo('2026-12-15 10:00');
        $this->hr = $this->signIn('hr');
        $this->site = $this->workSite();
        $this->m = $this->managerOf($this->site);
        $this->worker = $this->employee('permanent_worker');
        $this->homeSite($this->worker, $this->site, '2026-01-01');
        $this->office = $this->employee('office');
        $this->homeSite($this->employee('day_laborer'), $this->site, '2026-01-01');   // day laborers are not rated
        $this->employee('engineer', '2027-01-01');                                      // hired after the reference date
    }

    /** @return array<string, int> every active criterion scored $n */
    private function scores(int ...$n): array
    {
        $ids = DB::table('performance_criteria')->where('active', true)->orderBy('sort')->pluck('id')->all();

        return array_combine($ids, array_map(fn (int $i) => $n[$i] ?? $n[0], array_keys($ids)));
    }

    private function cycle(): array
    {
        $this->actingAs($this->hr, 'api');

        return $this->postJson('/api/v1/performance/cycles', ['year' => 2026, 'half' => 2])->assertCreated()->json('data');
    }

    private function review(array $cycle, string $employee, array $body): TestResponse
    {
        return $this->putJson("/api/v1/performance/cycles/{$cycle['id']}/reviews/{$employee}", $body);
    }

    /** @return list<string> */
    private function names(array $cycle): array
    {
        return array_column(array_column($this->getJson("/api/v1/performance/cycles/{$cycle['id']}/roster")->assertOk()->json('data.items'), 'employee'), 'name_ar');
    }

    public function test_hr_opens_a_cycle_once_and_keeps_the_criteria(): void
    {
        $c = $this->cycle();
        $this->assertSame(['2026-07-01', '2026-12-31', 'open'], [$c['start'], $c['end'], $c['status']]);
        $this->postJson('/api/v1/performance/cycles', ['year' => 2026, 'half' => 2])->assertUnprocessable()->assertJsonPath('error.details.0.field', 'half');

        $criteria = $this->getJson('/api/v1/performance/criteria')->assertOk()->json('data.items');
        $this->assertCount(5, $criteria);
        $this->patchJson("/api/v1/performance/criteria/{$criteria[4]['id']}", ['active' => false, 'version' => 1])->assertOk();
        $this->postJson('/api/v1/performance/criteria', ['name_ar' => ' المبادرة '])->assertCreated()->assertJsonPath('data.name_ar', 'المبادرة');
        $this->assertSame(5, DB::table('performance_criteria')->where('active', true)->count());

        $this->actingAs($this->m, 'api');
        $this->postJson('/api/v1/performance/cycles', ['year' => 2027, 'half' => 1])->assertForbidden();
        $this->postJson('/api/v1/performance/criteria', ['name_ar' => 'x'])->assertForbidden();
    }

    public function test_the_site_manager_drafts_and_submits_and_hr_returns_then_approves(): void
    {
        $c = $this->cycle();
        $this->actingAs($this->m, 'api');
        $this->assertSame(['Worker-1'], $this->names($c));   // their reach only: no office staff, no day laborer
        $this->review($c, $this->office, ['scores' => $this->scores(3)])->assertUnprocessable()->assertJsonPath('error.details.0.field', 'employee');
        $this->review($c, $this->worker, ['scores' => array_slice($this->scores(3), 0, 4, true)])->assertUnprocessable()->assertJsonPath('error.details.0.field', 'scores');
        $this->review($c, $this->worker, ['scores' => $this->scores(6)])->assertUnprocessable();

        $r = $this->review($c, $this->worker, ['scores' => $this->scores(4, 5, 3, 4, 5), 'note' => ' شغال كويس '])->assertOk()->json('data');
        $this->assertSame(['draft', '4.20', 'شغال كويس', 'manager'], [$r['status'], $r['score'], $r['note'], $r['rater_name']]);
        $r = $this->postJson("/api/v1/performance/reviews/{$r['id']}/submit", ['version' => $r['version']])->assertOk()->json('data');
        $this->assertSame('submitted', $r['status']);
        $this->review($c, $this->worker, ['scores' => $this->scores(5), 'version' => $r['version']])->assertUnprocessable()->assertJsonPath('error.details.0.field', 'review');

        $this->actingAs($this->hr, 'api');
        $this->assertSame(1, $this->getJson('/api/v1/notifications/pending-counts')->json('data.performance_reviews'));
        $sent = fn (string $type, User $to) => Notification::where(['user_id' => $to->id, 'type' => $type, 'data->review_id' => $r['id']])->count();
        $this->assertSame(1, $sent('performance_submitted', $this->hr));
        $this->assertContains('performance_submitted', array_column($this->getJson('/api/v1/notifications')->assertOk()->json('data'), 'type'));
        $this->postJson("/api/v1/performance/reviews/{$r['id']}/return", ['reason' => ' ', 'version' => $r['version']])->assertUnprocessable();
        $r = $this->postJson("/api/v1/performance/reviews/{$r['id']}/return", ['reason' => 'راجع درجة السلامة', 'version' => $r['version']])->assertOk()->json('data');
        $this->assertSame(['returned', 'راجع درجة السلامة'], [$r['status'], $r['return_reason']]);
        $this->assertSame(1, $sent('performance_returned', $this->m));

        $this->actingAs($this->m, 'api');
        $r = $this->review($c, $this->worker, ['scores' => $this->scores(4), 'version' => $r['version']])->assertOk()->json('data');
        $this->assertSame(['returned', '4.00'], [$r['status'], $r['score']]);
        $r = $this->postJson("/api/v1/performance/reviews/{$r['id']}/submit", ['version' => $r['version']])->assertOk()->json('data');
        $this->assertSame(2, $sent('performance_submitted', $this->hr));   // handed in again on the same day: a notice of its own
        $this->postJson("/api/v1/performance/reviews/{$r['id']}/approve", ['version' => $r['version']])->assertForbidden();

        $this->actingAs($this->hr, 'api');
        $r = $this->postJson("/api/v1/performance/reviews/{$r['id']}/approve", ['version' => $r['version']])->assertOk()->json('data');
        $this->assertSame('approved', $r['status']);
        $this->review($c, $this->worker, ['scores' => $this->scores(3), 'version' => $r['version']])->assertUnprocessable()->assertJsonPath('error.details.0.field', 'edit_reason');
        $r = $this->review($c, $this->worker, ['scores' => $this->scores(3), 'version' => $r['version'], 'edit_reason' => 'غياب متكرر'])->assertOk()->json('data');
        $this->assertSame(['approved', '3.00', 'غياب متكرر', 'manager'], [$r['status'], $r['score'], $r['edit_reason'], $r['rater_name']]);

        $this->actingAs($this->m, 'api');   // the site manager sees HR's change to their review
        $this->assertSame('3.00', $this->getJson("/api/v1/performance/cycles/{$c['id']}/roster")->json('data.items.0.review.score'));
        // submit, return, edit, submit, approve, HR's edit
        $this->assertSame(6, DB::table('audit_log')->where(['entity_id' => $r['id'], 'event' => 'UPDATED'])->count());
    }

    public function test_hr_rates_anyone_at_once_and_the_ceo_only_reads(): void
    {
        $c = $this->cycle();
        $this->assertSame(['Worker-1', 'Office-1'], $this->names($c));
        $r = $this->review($c, $this->office, ['scores' => $this->scores(5)])->assertOk()->json('data');
        $this->assertSame(['approved', '5.00'], [$r['status'], $r['score']]);
        $this->review($c, $this->worker, ['scores' => $this->scores(2)])->assertOk();

        $this->actingAs($this->m, 'api');   // HR rated the worker: the site manager sees that it is rated, not the review
        $row = $this->getJson("/api/v1/performance/cycles/{$c['id']}/roster")->json('data.items.0');
        $this->assertSame([null, true], [$row['review'], $row['rated_by_other']]);
        $this->review($c, $this->worker, ['scores' => $this->scores(5), 'version' => 1])->assertUnprocessable()->assertJsonPath('error.details.0.field', 'review');

        $this->signIn('ceo');
        $this->assertSame('5.00', $this->getJson("/api/v1/performance/cycles/{$c['id']}/roster")->json('data.items.1.review.score'));
        $this->review($c, $this->office, ['scores' => $this->scores(1), 'version' => 1])->assertForbidden();
    }

    public function test_the_average_rounds_half_up_as_the_dialog_shows_it(): void
    {
        $c = $this->cycle();
        DB::table('performance_criteria')->whereIn('sort', [4, 5])->update(['active' => false]);
        $r = $this->review($c, $this->office, ['scores' => $this->scores(5, 5, 4)])->assertOk()->json('data');
        $this->assertSame('4.67', $r['score']);
        $r = $this->review($c, $this->office, ['scores' => $this->scores(1, 1, 2), 'version' => $r['version'], 'edit_reason' => 'تصحيح'])->assertOk()->json('data');
        $this->assertSame('1.33', $r['score']);
    }

    public function test_a_closed_cycle_refuses_writes_until_hr_reopens_it(): void
    {
        $c = $this->cycle();
        $c = $this->patchJson("/api/v1/performance/cycles/{$c['id']}", ['status' => 'closed', 'version' => $c['version']])->assertOk()->json('data');
        $this->review($c, $this->office, ['scores' => $this->scores(4)])->assertUnprocessable()->assertJsonPath('error.details.0.field', 'cycle');
        $this->patchJson("/api/v1/performance/cycles/{$c['id']}", ['status' => 'open', 'version' => $c['version']])->assertOk();
        $this->review($c, $this->office, ['scores' => $this->scores(4)])->assertOk();
    }
}
