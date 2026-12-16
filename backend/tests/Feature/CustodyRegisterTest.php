<?php

namespace Tests\Feature;

use App\Modules\Pdf\Application\RenderPdf;
use App\Modules\Pdf\Domain\Contracts\PdfRendererInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/** The custody register (عهدة, Release 3 item 5) and the mobile-line receipt «استلام خط موبايل». */
final class CustodyRegisterTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    private string $emp;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Storage::fake('local');
        $this->cairo('2026-12-07 12:00');
        $this->signIn('hr');
        $this->emp = $this->employee('office', '2026-01-01', ['name_ar' => 'منى مثال للاختبار', 'gender' => 'female']);
    }

    public function test_hr_hands_an_item_corrects_it_takes_it_back_and_the_audit_keeps_each_step(): void
    {
        $item = $this->postJson($this->path(), ['kind' => 'laptop', 'description' => 'لابتوب ديل', 'identifier' => 'SN-1', 'handed_on' => '2026-11-01'])
            ->assertCreated()->assertJsonPath('data.returned_on', null)->assertJsonPath('data.version', 1)->json('data');
        $this->putJson($this->path($item['id']), ['description' => 'لابتوب ديل 5420', 'version' => 1])->assertOk()->assertJsonPath('data.version', 2);
        $this->putJson($this->path($item['id']), ['description' => 'قديم', 'version' => 1])->assertStatus(409);

        $this->postJson($this->path($item['id']).'/return', ['returned_on' => '2026-10-01', 'version' => 2])->assertStatus(422)
            ->assertJsonPath('error.details.0.field', 'returned_on');   // before the hand-over
        $this->postJson($this->path($item['id']).'/return', ['returned_on' => '2026-12-08', 'version' => 2])->assertStatus(422);   // the future
        $this->postJson($this->path($item['id']).'/return', ['returned_on' => '2026-12-01', 'return_note' => 'سليم', 'version' => 2])
            ->assertOk()->assertJsonPath('data.returned_on', '2026-12-01')->assertJsonPath('data.version', 3);
        $this->postJson($this->path($item['id']).'/return', ['returned_on' => '2026-12-01', 'version' => 3])->assertStatus(409);   // back already
        $this->deleteJson($this->path($item['id']).'/return', ['version' => 3])->assertOk()->assertJsonPath('data.returned_on', null);

        $this->assertSame(4, DB::table('audit_log')->where('entity_id', $item['id'])->count());
    }

    public function test_the_list_puts_held_items_first_and_a_removed_one_goes(): void
    {
        $old = $this->postJson($this->path(), ['kind' => 'tool', 'description' => 'شنطة عدة', 'handed_on' => '2026-02-01'])->json('data');
        $this->postJson($this->path($old['id']).'/return', ['returned_on' => '2026-03-01', 'version' => 1])->assertOk();
        $line = $this->postJson($this->path(), ['kind' => 'mobile_line', 'description' => 'خط فودافون', 'identifier' => '01001234567', 'handed_on' => '2026-01-15'])->json('data');
        $wrong = $this->postJson($this->path(), ['kind' => 'other', 'description' => 'خطأ', 'handed_on' => '2026-05-01'])->json('data');

        $this->deleteJson($this->path($wrong['id']), ['version' => 1])->assertNoContent();
        $this->getJson($this->path())->assertOk()->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.items.0.id', $line['id'])->assertJsonPath('data.items.1.id', $old['id']);
    }

    public function test_a_mobile_line_needs_its_number_and_kinds_are_closed(): void
    {
        $this->postJson($this->path(), ['kind' => 'mobile_line', 'description' => 'خط', 'handed_on' => '2026-11-01'])->assertStatus(422)
            ->assertJsonPath('error.details.0.field', 'identifier');
        $this->postJson($this->path(), ['kind' => 'car', 'description' => 'x', 'handed_on' => '2026-11-01'])->assertStatus(422);
        $tool = $this->postJson($this->path(), ['kind' => 'tool', 'description' => 'x', 'handed_on' => '2026-11-01'])->json('data');
        $this->putJson($this->path($tool['id']), ['kind' => 'mobile_line', 'version' => 1])->assertStatus(422)->assertJsonPath('error.details.0.field', 'identifier');
    }

    public function test_custody_is_things_only_with_no_cash_kind_and_no_amount(): void
    {
        // owner 2026-12-14: no cash custody «عهدة مالية», and an item carries no amount
        $this->assertNull(DB::table('custody_kinds')->where('code', 'money')->first());
        $this->assertFalse(Schema::hasColumn('custody_items', 'amount'));
        $this->postJson($this->path(), ['kind' => 'money', 'description' => 'عهدة مشتريات', 'handed_on' => '2026-11-01'])->assertStatus(422)
            ->assertJsonPath('error.details.0.field', 'kind');
        $tool = $this->postJson($this->path(), ['kind' => 'tool', 'description' => 'شنطة عدة', 'amount' => '100', 'handed_on' => '2026-11-01'])
            ->assertCreated()->json('data');
        $this->assertArrayNotHasKey('amount', $tool);
    }

    public function test_hr_keeps_the_kinds_list_and_a_stopped_kind_is_not_offered_for_new_items(): void
    {
        $this->getJson('/api/v1/custody-kinds')->assertOk()->assertJsonCount(7, 'data.items');
        $kind = $this->postJson('/api/v1/custody-kinds', ['name_ar' => ' كاميرا ', 'name_en' => 'Camera'])->assertCreated()
            ->assertJsonPath('data.name_ar', 'كاميرا')->assertJsonPath('data.active', true)->json('data');
        $this->postJson('/api/v1/custody-kinds', ['name_ar' => 'كاميرا'])->assertStatus(422)->assertJsonPath('error.details.0.field', 'name_ar');

        $item = $this->postJson($this->path(), ['kind' => $kind['code'], 'description' => 'كاميرا كانون', 'handed_on' => '2026-11-01'])
            ->assertCreated()->assertJsonPath('data.kind_name_ar', 'كاميرا')->json('data');

        $this->patchJson("/api/v1/custody-kinds/{$kind['id']}", ['name_ar' => 'كاميرا تصوير', 'active' => false, 'version' => 1])->assertOk()
            ->assertJsonPath('data.active', false)->assertJsonPath('data.version', 2);
        $this->patchJson("/api/v1/custody-kinds/{$kind['id']}", ['active' => true, 'version' => 1])->assertStatus(409);

        $this->postJson($this->path(), ['kind' => $kind['code'], 'description' => 'x', 'handed_on' => '2026-11-01'])->assertStatus(422)
            ->assertJsonPath('error.details.0.field', 'kind');
        // the old item keeps its kind, under its new name, and can still be corrected
        $this->putJson($this->path($item['id']), ['description' => 'كاميرا كانون 90D', 'version' => 1])->assertOk()->assertJsonPath('data.kind_name_ar', 'كاميرا تصوير');

        $this->signIn('ceo');
        $this->getJson('/api/v1/custody-kinds')->assertOk();
        $this->postJson('/api/v1/custody-kinds', ['name_ar' => 'طابعة'])->assertForbidden();
    }

    public function test_the_leaving_date_waits_until_every_item_is_back(): void
    {
        $item = $this->postJson($this->path(), ['kind' => 'laptop', 'description' => 'لابتوب ديل', 'handed_on' => '2026-06-01'])->json('data');

        $this->patchJson("/api/v1/employees/{$this->emp}", ['termination_date' => '2026-12-05'])->assertStatus(409)
            ->assertJsonPath('error.code', 'employee_has_open_items')
            ->assertJsonPath('error.items', [['kind' => 'custody', 'id' => $item['id'], 'description' => 'لابتوب ديل']]);
        $this->assertNull(DB::table('employees')->where('id', $this->emp)->value('termination_date'));

        $this->postJson($this->path($item['id']).'/return', ['returned_on' => '2026-12-05', 'version' => 1])->assertOk();
        $this->patchJson("/api/v1/employees/{$this->emp}", ['termination_date' => '2026-12-05'])->assertOk();
    }

    public function test_an_employee_with_a_coming_termination_date_takes_no_new_custody(): void
    {
        $this->patchJson("/api/v1/employees/{$this->emp}", ['termination_date' => '2099-12-31'])->assertOk();

        $this->postJson($this->path(), ['kind' => 'laptop', 'description' => 'لابتوب', 'handed_on' => '2026-12-01'])->assertStatus(422)
            ->assertJsonPath('error.details.0.field', 'handed_on');
        $this->assertSame(0, DB::table('custody_items')->where('employee_id', $this->emp)->count());

        $this->patchJson("/api/v1/employees/{$this->emp}", ['termination_date' => null])->assertOk();
        $this->postJson($this->path(), ['kind' => 'laptop', 'description' => 'لابتوب', 'handed_on' => '2026-12-01'])->assertCreated();
    }

    public function test_who_reads_and_who_writes(): void
    {
        $this->signIn('ceo');
        $this->getJson($this->path())->assertOk();
        $this->postJson($this->path(), ['kind' => 'tool', 'description' => 'x', 'handed_on' => '2026-11-01'])->assertForbidden();
        $site = $this->workSite();
        $this->actingAs($this->managerOf($site), 'api');
        $this->getJson($this->path())->assertForbidden();
    }

    public function test_after_the_employee_left_only_returns_are_recorded(): void
    {
        $item = $this->postJson($this->path(), ['kind' => 'mobile_phone', 'description' => 'موبايل سامسونج', 'handed_on' => '2026-06-01'])->json('data');
        DB::table('employees')->where('id', $this->emp)->update(['termination_date' => '2026-11-30']);

        $this->postJson($this->path(), ['kind' => 'tool', 'description' => 'x', 'handed_on' => '2026-11-01'])->assertStatus(409)->assertJsonPath('error.code', 'employee_archived');
        $this->postJson($this->path($item['id']).'/return', ['returned_on' => '2026-12-02', 'version' => 1])->assertOk();
    }

    public function test_the_mobile_line_receipt_prints_the_line_and_the_day(): void
    {
        $line = $this->postJson($this->path(), ['kind' => 'mobile_line', 'description' => 'خط فودافون', 'identifier' => '01001234567', 'handed_on' => '2026-11-11'])->json('data');
        $tool = $this->postJson($this->path(), ['kind' => 'tool', 'description' => 'x', 'handed_on' => '2026-11-11'])->json('data');

        $this->generate($tool['id'])->assertNotFound();   // a receipt is for a mobile line only
        $export = $this->generate($line['id'])->assertAccepted()->json('data.id');
        $html = $this->render($export);
        foreach (['استلام خط موبايل', 'الاسم/', 'رقم الخط/', 'التوقيع/', 'تحريراً في'] as $phrase) {
            $this->assertStringContainsString($phrase, $html);
        }
        foreach (['منى مثال للاختبار', '01001234567', 'يوم الأربعاء الموافق 11 / 11 / 2026م'] as $value) {
            $this->assertStringContainsString("<bdi>{$value}</bdi>", $html);
        }
    }

    public function test_an_item_goes_to_repair_and_back_and_stays_open(): void
    {
        $item = $this->postJson($this->path(), ['kind' => 'laptop', 'description' => 'لابتوب', 'handed_on' => '2026-06-01'])
            ->assertJsonPath('data.status', 'held')->json('data');
        $this->postJson($this->path($item['id']).'/repair', ['in_repair' => true, 'version' => 1])->assertOk()
            ->assertJsonPath('data.status', 'in_repair')->assertJsonPath('data.returned_on', null);
        $this->postJson($this->path($item['id']).'/repair', ['in_repair' => true, 'version' => 2])->assertStatus(409);   // in repair already

        // in repair, the employee still answers for it
        $this->patchJson("/api/v1/employees/{$this->emp}", ['termination_date' => '2026-12-05'])->assertStatus(409)
            ->assertJsonPath('error.code', 'employee_has_open_items');
        $this->postJson($this->path($item['id']).'/repair', ['in_repair' => false, 'version' => 2])->assertOk()->assertJsonPath('data.status', 'held');
    }

    public function test_a_lost_or_retired_item_closes_with_a_reason_and_no_longer_holds_back_the_leaving_date(): void
    {
        $item = $this->postJson($this->path(), ['kind' => 'mobile_phone', 'description' => 'موبايل', 'handed_on' => '2026-06-01'])->json('data');
        $this->postJson($this->path($item['id']).'/return', ['status' => 'lost', 'returned_on' => '2026-12-01', 'version' => 1])->assertStatus(422)
            ->assertJsonPath('error.details.0.field', 'return_note');
        $this->postJson($this->path($item['id']).'/return', ['status' => 'held', 'returned_on' => '2026-12-01', 'version' => 1])->assertStatus(422);
        $this->postJson($this->path($item['id']).'/return', ['status' => 'lost', 'returned_on' => '2026-12-01', 'return_note' => 'اتسرق من الموقع', 'version' => 1])
            ->assertOk()->assertJsonPath('data.status', 'lost')->assertJsonPath('data.returned_on', '2026-12-01');
        $this->postJson($this->path($item['id']).'/repair', ['in_repair' => true, 'version' => 2])->assertStatus(409);   // closed

        $this->patchJson("/api/v1/employees/{$this->emp}", ['termination_date' => '2026-12-05'])->assertOk();
        DB::table('employees')->where('id', $this->emp)->update(['termination_date' => null]);

        // reopened by mistake: held again
        $this->deleteJson($this->path($item['id']).'/return', ['version' => 2])->assertOk()->assertJsonPath('data.status', 'held');
        $other = $this->postJson($this->path(), ['kind' => 'tool', 'description' => 'عدة', 'handed_on' => '2026-06-01'])->json('data');
        $this->postJson($this->path($other['id']).'/return', ['status' => 'retired', 'returned_on' => '2026-12-01', 'return_note' => 'خربانة', 'version' => 1])
            ->assertOk()->assertJsonPath('data.status', 'retired');
        $this->postJson($this->path($item['id']).'/return', ['returned_on' => '2026-12-01', 'version' => 3])->assertOk()->assertJsonPath('data.status', 'returned');
    }

    public function test_the_assets_page_lists_every_item_with_filters_and_counts(): void
    {
        $other = $this->employee('engineer', '2026-01-01', ['name_ar' => 'كريم مثال']);
        $laptop = $this->postJson($this->path(), ['kind' => 'laptop', 'description' => 'لابتوب ديل', 'identifier' => 'SN-77', 'handed_on' => '2026-06-01'])->json('data');
        $this->postJson("/api/v1/employees/{$other}/custody", ['kind' => 'mobile_line', 'description' => 'خط', 'identifier' => '01009998887', 'handed_on' => '2026-07-01'])->assertCreated();
        $tool = $this->postJson($this->path(), ['kind' => 'tool', 'description' => 'شنطة عدة', 'handed_on' => '2026-02-01'])->json('data');
        $this->postJson($this->path($tool['id']).'/return', ['status' => 'lost', 'returned_on' => '2026-03-01', 'return_note' => 'ضاعت', 'version' => 1])->assertOk();

        $all = $this->getJson('/api/v1/custody')->assertOk()->assertJsonCount(3, 'data')
            ->assertJsonPath('meta.counts', ['held' => 2, 'in_repair' => 0, 'returned' => 0, 'lost' => 1, 'retired' => 0])
            ->assertJsonPath('data.2.status', 'lost');   // open ones first
        $this->assertSame('كريم مثال', $all->json('data.0.employee.name_ar'));
        $this->getJson('/api/v1/custody?status=lost')->assertJsonCount(1, 'data')->assertJsonPath('meta.counts.held', 2);
        $this->getJson('/api/v1/custody?kind=laptop')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $laptop['id']);
        $this->getJson('/api/v1/custody?q=SN-77')->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/custody?q='.urlencode('كريم'))->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/custody?status=nothing')->assertStatus(422);

        // an archived employee's items stay listed
        DB::table('employees')->where('id', $other)->update(['termination_date' => '2026-11-30']);
        $this->getJson('/api/v1/custody')->assertJsonCount(3, 'data');

        $this->signIn('ceo');
        $this->getJson('/api/v1/custody')->assertOk();
        $this->actingAs($this->managerOf($this->workSite()), 'api');
        $this->getJson('/api/v1/custody')->assertForbidden();
    }

    private function path(?string $item = null): string
    {
        return "/api/v1/employees/{$this->emp}/custody".($item === null ? '' : "/{$item}");
    }

    private function generate(string $id): TestResponse
    {
        return $this->postJson('/api/v1/hr-form-exports', ['type' => 'mobile_line_receipt', 'subject_id' => $id, 'idempotency_key' => (string) Str::uuid7(), 'fields' => (object) []]);
    }

    private function render(string $export): string
    {
        $html = '';
        $renderer = $this->createMock(PdfRendererInterface::class);
        $renderer->expects($this->once())->method('pdf')->willReturnCallback(function (string $page) use (&$html): string {
            $html = $page;

            return '%PDF-1.7 line';
        });
        (new RenderPdf($export))->handle($renderer);

        return $html;
    }

    public function test_the_custody_list_refuses_a_holder_below_all_scope(): void
    {
        $this->actingAs($this->holderOf('custody.view.own'), 'api');
        $this->getJson('/api/v1/custody')->assertForbidden();
    }
}
