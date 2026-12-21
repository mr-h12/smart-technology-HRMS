<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/** The advances ledger tables and the move of office staff's typed advances out of payroll_entries (spec "Data", "Office data migration"). */
class AdvanceMigrationTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    private function migration(): object
    {
        return require database_path('migrations/2026_11_28_000001_create_advances_ledger.php');
    }

    /** The schema as it was before the migration: the tables gone, the column back. DDL rolls back with the test transaction. */
    private function before(): void
    {
        DB::statement('drop table if exists advance_installments');   // a later table that references the advances
        $this->migration()->down();
    }

    private function entry(string $employeeId, string $type, string $advances): string
    {
        $id = (string) Str::uuid7();
        DB::table('payroll_entries')->insert([
            'id' => $id, 'employee_id' => $employeeId, 'employee_type' => $type, 'period_start' => '2026-10-01',
            'advances' => $advances, 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    /** @param array<string, mixed> $row */
    private function advance(string $employeeId, array $row): void
    {
        DB::table('employee_advances')->insert([
            'id' => (string) Str::uuid7(), 'employee_id' => $employeeId, 'source' => 'manual', 'date' => '2026-10-01',
            'amount' => '100', 'installments' => 1, 'version' => 1, 'created_at' => now(), 'updated_at' => now(), ...$row,
        ]);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function badRows(): array
    {
        return [
            'manual with no amount' => [['amount' => null]],
            'manual with zero amount' => [['amount' => '0']],
            'day with an amount' => [['source' => 'day', 'amount' => '100']],
            'installments 0' => [['installments' => 0]],
            'installments 121' => [['installments' => 121]],
            'unknown source' => [['source' => 'other']],
            'version 0' => [['version' => 0]],
        ];
    }

    /** @param array<string, mixed> $row */
    #[DataProvider('badRows')]
    public function test_check_constraints_refuse_bad_rows(array $row): void
    {
        $this->expectException(QueryException::class);
        $this->advance($this->employee('office'), $row);
    }

    public function test_day_plan_is_unique_per_employee_and_date(): void
    {
        $e = $this->employee('day_laborer');
        $this->advance($e, ['source' => 'day', 'amount' => null, 'installments' => 3]);
        $this->expectException(QueryException::class);
        $this->advance($e, ['source' => 'day', 'amount' => null, 'installments' => 2]);
    }

    public function test_a_soft_deleted_day_plan_does_not_block_a_new_one(): void
    {
        $e = $this->employee('day_laborer');
        $this->advance($e, ['source' => 'day', 'amount' => null, 'installments' => 3, 'deleted_at' => now()]);
        $this->advance($e, ['source' => 'day', 'amount' => null, 'installments' => 2]);
        $this->assertSame(2, DB::table('employee_advances')->count());
    }

    public function test_two_manual_advances_on_one_date_are_allowed(): void
    {
        $e = $this->employee('office');
        $this->advance($e, []);
        $this->advance($e, []);
        $this->assertSame(2, DB::table('employee_advances')->count());
    }

    public function test_a_repayment_needs_an_advance_and_a_positive_amount(): void
    {
        $e = $this->employee('office');
        $this->advance($e, ['id' => $a = (string) Str::uuid7()]);
        $row = ['id' => (string) Str::uuid7(), 'employee_id' => $e, 'advance_id' => $a, 'date' => '2026-10-05', 'amount' => '10', 'version' => 1, 'created_at' => now(), 'updated_at' => now()];
        DB::table('advance_repayments')->insert($row);
        $this->assertSame(1, DB::table('advance_repayments')->count());

        $this->expectException(QueryException::class);
        DB::table('advance_repayments')->insert([...$row, 'id' => (string) Str::uuid7(), 'amount' => '0']);
    }

    public function test_office_entry_advances_become_manual_advances(): void
    {
        $e = $this->employee('office');
        $this->before();
        $entry = $this->entry($e, 'office', '750');
        $this->entry($this->employee('office'), 'office', '0');

        $this->migration()->up();

        $row = DB::table('employee_advances')->first();
        $this->assertSame(1, DB::table('employee_advances')->count());
        $this->assertSame([$e, 'manual', '2026-10-01', '750.000000', 1, $entry], [$row->employee_id, $row->source, $row->date, $row->amount, $row->installments, $row->legacy_entry_id]);
        $this->assertNotEmpty($row->note);
        $this->assertFalse(Schema::hasColumn('payroll_entries', 'advances'));
    }

    public function test_an_advance_is_dated_no_earlier_than_the_hire_date(): void
    {
        $e = $this->employee('office', '2026-10-15');
        $this->before();
        $this->entry($e, 'office', '750');

        $this->migration()->up();

        $this->assertSame('2026-10-15', DB::table('employee_advances')->value('date'));
    }

    public function test_the_move_writes_a_created_audit_row_per_advance(): void
    {
        $e = $this->employee('office');
        $this->before();
        $this->entry($e, 'office', '750');

        $this->migration()->up();

        $id = DB::table('employee_advances')->value('id');
        $audit = DB::table('audit_log')->where('entity_type', 'employee_advances')->where('entity_id', $id)->get();
        $this->assertSame(['CREATED', null], [$audit[0]->event, $audit[0]->old_values]);
        $this->assertSame(1, $audit->count());
        $this->assertSame('750.000000', json_decode($audit[0]->new_values, true)['amount']);
    }

    public function test_down_restores_the_column(): void
    {
        $e = $this->employee('office');
        $this->before();
        $entry = $this->entry($e, 'office', '750');
        $this->migration()->up();
        $this->advance($e, ['amount' => '5']);   // a ledger row with no entry behind it stays out of the column

        $this->migration()->down();

        $this->assertSame('750.000000', DB::table('payroll_entries')->where('id', $entry)->value('advances'));
        $this->assertFalse(Schema::hasTable('employee_advances'));
        $this->assertFalse(Schema::hasTable('advance_repayments'));
    }

    public function test_non_office_row_with_advances_aborts_the_migration_naming_the_row_id(): void
    {
        $this->before();
        $entry = $this->entry($this->employee('day_laborer'), 'day_laborer', '40');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($entry);
        $this->migration()->up();
    }
}
