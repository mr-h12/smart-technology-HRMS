<?php

namespace Tests\Feature;

use App\Modules\Payroll\Domain\PayrollRefusal;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\AttendanceFixtures;
use Tests\TestCase;

class PayslipSchemaTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    private const MIGRATIONS = ['2026_11_29_100001_add_payroll_period_to_hr_form_exports', '2026_11_29_100002_add_company_insurance_number_setting'];

    public function test_payroll_period_id_is_nullable_and_indexed(): void
    {
        $this->assertTrue(Schema::hasColumn('hr_form_exports', 'payroll_period_id'));
        $column = collect(Schema::getColumns('hr_form_exports'))->firstWhere('name', 'payroll_period_id');
        $this->assertTrue($column['nullable']);
        $index = collect(Schema::getIndexes('hr_form_exports'))->first(fn ($i) => $i['columns'] === ['payroll_period_id', 'employee_id']);
        $this->assertNotNull($index);
    }

    public function test_check_requires_a_period_exactly_for_payslip_rows(): void
    {
        $user = $this->signIn('hr');
        $period = $this->period();
        $employee = $this->employee('office');

        $this->assertRefused(fn () => $this->export('payslip', $user->id, $employee, null, 1));
        $this->assertRefused(fn () => $this->export('advance_request', $user->id, $employee, $period, 2));
        $this->export('advance_request', $user->id, $employee, null, 3);
        $this->export('payslip', $user->id, $employee, $period, 4);
        $this->assertSame(2, DB::table('hr_form_exports')->count());
    }

    public function test_deleting_a_period_with_a_payslip_row_is_restricted(): void
    {
        $user = $this->signIn('hr');
        $period = $this->period();
        $this->export('payslip', $user->id, $this->employee('office'), $period, 1);

        $this->assertRefused(fn () => DB::table('payroll_periods')->where('id', $period)->delete());
    }

    public function test_company_insurance_number_is_seeded_and_rejects_non_digits(): void
    {
        $this->signIn('developer');
        $this->getJson('/api/v1/settings')->assertOk()->assertJsonPath('data.company_insurance_number', '2836522');
        $this->putJson('/api/v1/settings', ['company_insurance_number' => 'abc'])->assertStatus(422)
            ->assertJsonPath('error.details.0.field', 'company_insurance_number');
        $this->putJson('/api/v1/settings', ['company_insurance_number' => str_repeat('1', 21)])->assertStatus(422);
        $this->putJson('/api/v1/settings', ['company_insurance_number' => '123'])->assertOk()->assertJsonPath('data.company_insurance_number', '123');
    }

    public function test_company_insurance_number_accepts_arabic_indic_digits(): void
    {
        $this->signIn('developer');
        $this->putJson('/api/v1/settings', ['company_insurance_number' => '٢٨٣٦٥٢٢'])->assertOk()->assertJsonPath('data.company_insurance_number', '2836522');
    }

    public function test_down_removes_column_and_setting(): void
    {
        foreach (array_reverse(self::MIGRATIONS) as $name) {
            $this->migration($name)->down();
        }
        $this->assertFalse(Schema::hasColumn('hr_form_exports', 'payroll_period_id'));
        $this->assertSame(0, DB::table('settings')->where('key', 'company_insurance_number')->count());

        foreach (self::MIGRATIONS as $name) {
            $this->migration($name)->up();
        }
        $this->assertTrue(Schema::hasColumn('hr_form_exports', 'payroll_period_id'));
        $this->assertSame('2836522', DB::table('settings')->where('key', 'company_insurance_number')->value('value'));
    }

    public function test_refusals_map_to_422_and_409(): void
    {
        $this->assertSame('payslip_net_mismatch', PayrollRefusal::PayslipNetMismatch->value);
        $this->assertSame(422, PayrollRefusal::PayslipNetMismatch->status());
        $this->assertSame('payslips_not_ready', PayrollRefusal::PayslipsNotReady->value);
        $this->assertSame(409, PayrollRefusal::PayslipsNotReady->status());
    }

    public function test_both_refusals_have_messages_in_both_languages(): void
    {
        foreach (['ar', 'en'] as $locale) {
            foreach (PayrollRefusal::cases() as $case) {
                $this->assertNotSame("errors.{$case->value}", trans("errors.{$case->value}", [], $locale), "{$case->value} lacks a {$locale} message");
            }
        }
    }

    private function migration(string $name): object
    {
        return require database_path("migrations/{$name}.php");
    }

    private function assertRefused(callable $write): void
    {
        DB::beginTransaction();
        try {
            $write();
            $this->fail('expected the database to refuse');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        } finally {
            DB::rollBack();
        }
    }

    private function period(): string
    {
        DB::table('payroll_periods')->insert([
            'id' => $id = (string) Str::uuid7(), 'employee_type' => 'office', 'period_start' => '2026-11-01', 'period_end' => '2026-11-30',
            'state' => 'approved', 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function export(string $type, string $user, string $employee, ?string $period, int $serial): void
    {
        $id = (string) Str::uuid7();
        DB::table('hr_form_exports')->insert([
            'id' => $id, 'form_type' => $type, 'serial_number' => $serial, 'stage' => 'unsigned', 'status' => 'pending',
            'employee_id' => $employee, 'requested_by' => $user, 'idempotency_key' => (string) Str::uuid7(),
            'template_version' => 1, 'snapshot' => '{}', 'storage_path' => "hr-forms/{$id}.pdf", 'payroll_period_id' => $period,
            'created_by' => $user, 'updated_by' => $user, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
