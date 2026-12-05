<?php

namespace Tests\Feature;

use App\Modules\Identity\Infrastructure\Eloquent\Permission;
use App\Modules\Identity\Infrastructure\Eloquent\Role;
use App\Modules\Identity\Infrastructure\Eloquent\User;
use App\Modules\Pdf\Domain\PdfType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/** A payslip is pay-bearing: it is served by the existing hr-form-exports routes only to a caller with employee.view at All. */
final class PayslipPermissionsTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    private const API = '/api/v1/hr-form-exports';

    private string $employee;

    private string $period;

    private string $row;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->employee = $this->employee('office');
        $this->period = (string) Str::uuid7();
        DB::table('payroll_periods')->insert([
            'id' => $this->period, 'employee_type' => 'office', 'period_start' => '2026-11-01', 'period_end' => '2026-11-30',
            'state' => 'approved', 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->row = $this->payslip();
    }

    public function test_payslip_type_is_never_own_scope(): void
    {
        $this->assertFalse(PdfType::Payslip->ownScope());
        $this->assertNull(PdfType::Payslip->approvePermission());
        $this->assertSame('payslip-7-unsigned.pdf', PdfType::Payslip->fileName(7, 'unsigned'));
    }

    public function test_hr_and_developer_list_show_and_download_a_payslip(): void
    {
        foreach (['hr', 'developer'] as $slug) {
            $this->signIn($slug);
            $this->getJson(self::API.'?type=payslip')->assertOk()->assertJsonPath('data.0.id', $this->row)->assertJsonPath('data.0.type', 'payslip');
            $this->getJson(self::API.'/'.$this->row)->assertOk();
            $this->get(self::API.'/'.$this->row.'/download')->assertOk();
        }
    }

    public function test_ceo_lists_shows_and_downloads_but_cannot_generate(): void
    {
        $this->signIn('ceo');
        $this->getJson(self::API.'?type=payslip')->assertOk()->assertJsonPath('data.0.id', $this->row)
            ->assertJsonPath('data.0.actions', ['download']);
        $this->getJson(self::API.'/'.$this->row)->assertOk();
        $this->get(self::API.'/'.$this->row.'/download')->assertOk();
        $this->postJson(self::API, ['type' => 'payslip', 'subject_id' => $this->employee, 'idempotency_key' => (string) Str::uuid(), 'fields' => []])
            ->assertForbidden();
    }

    public function test_a_manager_holding_own_scope_generate_and_view_cannot_list_show_download_or_retry_a_payslip(): void
    {
        $manager = $this->managerOf($this->workSite());
        $this->homeSite($this->employee, (string) DB::table('manager_sites')->where('manager_id', $manager->id)->value('site_id'), '2026-01-01');
        $this->actingAs($manager, 'api');

        $list = $this->getJson(self::API.'?type=payslip&subject_id='.$this->employee);
        $this->assertTrue($list->status() === 422 || $list->json('data') === [], 'a scoped caller never lists a payslip');
        $this->getJson(self::API.'/'.$this->row)->assertNotFound();
        $this->get(self::API.'/'.$this->row.'/download')->assertNotFound();
        DB::table('hr_form_exports')->where('id', $this->row)->update(['status' => 'failed', 'failure_code' => 'render_failed', 'sha256' => null, 'size_bytes' => null]);
        $this->postJson(self::API.'/'.$this->row.'/retry')->assertNotFound();
    }

    public function test_a_caller_without_employee_view_all_does_not_see_payslip_rows_in_any_list_or_show(): void
    {
        $role = Role::create(['slug' => 'forms-only', 'name' => 'forms-only', 'name_ar' => 'forms-only']);
        $role->permissions()->attach(Permission::firstOrCreate(['resource' => 'hr_forms', 'action' => 'view', 'scope' => 'all'])->getKey());
        $this->actingAs($this->makeUser('forms-only'), 'api');

        $this->getJson(self::API)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::API.'?type=payslip')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::API.'?employee_id='.$this->employee)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::API.'/'.$this->row)->assertNotFound();
        $this->get(self::API.'/'.$this->row.'/download')->assertNotFound();
    }

    public function test_list_filters_by_period(): void
    {
        $other = (string) Str::uuid7();
        DB::table('payroll_periods')->insert([
            'id' => $other, 'employee_type' => 'office', 'period_start' => '2026-12-01', 'period_end' => '2026-12-31',
            'state' => 'approved', 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $second = $this->payslip($other, 2);
        $this->signIn('hr');

        $this->getJson(self::API.'?type=payslip&period_id='.$other)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $second);
        $this->getJson(self::API.'?type=payslip')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_post_hr_form_exports_refuses_type_payslip(): void
    {
        $this->signIn('hr');
        $this->postJson(self::API, ['type' => 'payslip', 'subject_id' => $this->employee, 'idempotency_key' => (string) Str::uuid(), 'fields' => []])
            ->assertStatus(422);
    }

    private function payslip(?string $period = null, int $serial = 1): string
    {
        $user = User::query()->value('id') ?? $this->makeUser('hr')->id;
        $id = (string) Str::uuid7();
        DB::table('hr_form_exports')->insert([
            'id' => $id, 'form_type' => 'payslip', 'serial_number' => $serial, 'stage' => 'unsigned', 'status' => 'ready',
            'employee_id' => $this->employee, 'requested_by' => $user, 'idempotency_key' => (string) Str::uuid7(),
            'template_version' => 2, 'snapshot' => json_encode(['shows_pay' => true, 'code' => 'E1']), 'storage_path' => "hr-forms/{$id}.pdf",
            'payroll_period_id' => $period ?? $this->period, 'sha256' => str_repeat('a', 64), 'size_bytes' => 18, 'created_by' => $user, 'updated_by' => $user,
            'created_at' => now()->addSeconds($serial), 'updated_at' => now(),
        ]);
        Storage::disk('local')->put("hr-forms/{$id}.pdf", '%PDF-1.7 synthetic');

        return $id;
    }
}
