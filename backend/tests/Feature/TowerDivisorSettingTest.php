<?php

namespace Tests\Feature;

use App\Modules\Attendance\Application\AttendanceLocks;
use App\Modules\Attendance\Domain\Period;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Payroll\Application\PayrollClose;
use App\Modules\Payroll\Application\PayrollSheet;
use App\Modules\Settings\Application\BusinessRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\AttendanceFixtures;
use Tests\TestCase;

/** The divisor of the tower transport allowance is an HR setting seeded at 4 (owner, 2026-12-05, client question 27). */
class TowerDivisorSettingTest extends TestCase
{
    use AttendanceFixtures;
    use RefreshDatabase;

    public function test_the_migration_seeds_four_and_the_cached_map_carries_it(): void
    {
        BusinessRules::forgetCache();
        app(BusinessRules::class)->all();   // warm the forever cache first

        $this->assertSame('4', app(BusinessRules::class)->all()['tower_transport_divisor']);
        $this->assertSame('4', DB::table('settings')->where('key', 'tower_transport_divisor')->value('value'));
    }

    public function test_hr_may_set_five_and_four_point_five(): void
    {
        $this->signIn('hr');

        $this->putJson('/api/v1/settings', ['tower_transport_divisor' => '5'])->assertOk()->assertJsonPath('data.tower_transport_divisor', '5');
        $this->putJson('/api/v1/settings', ['tower_transport_divisor' => '4.5'])->assertOk()->assertJsonPath('data.tower_transport_divisor', '4.5');
    }

    public function test_arabic_digits_are_accepted_and_stored_as_ascii(): void
    {
        $this->signIn('hr');

        $this->putJson('/api/v1/settings', ['tower_transport_divisor' => '٤٫٥'])->assertOk()->assertJsonPath('data.tower_transport_divisor', '4.5');
        $this->assertSame('4.5', DB::table('settings')->where('key', 'tower_transport_divisor')->value('value'));
    }

    public function test_zero_negative_text_and_blank_are_refused_and_nothing_is_written(): void
    {
        $this->signIn('hr');

        foreach (['0', '0.0', '000', '0.000000', '-1', 'abc', '', '1000'] as $bad) {
            $this->putJson('/api/v1/settings', ['tower_transport_divisor' => $bad])->assertUnprocessable();
        }
        $this->assertSame('4', DB::table('settings')->where('key', 'tower_transport_divisor')->value('value'));
    }

    public function test_zero_is_refused_with_a_named_arabic_message(): void
    {
        $this->signIn('hr');

        $this->withHeader('Accept-Language', 'ar')->putJson('/api/v1/settings', ['tower_transport_divisor' => '0'])
            ->assertUnprocessable()
            ->assertJsonPath('error.details.0.message', 'يجب أن يكون قاسم بدل انتقالات البرج رقماً أكبر من صفر (حتى 6 أرقام عشرية).');
    }

    public function test_only_hr_and_the_developer_write_and_the_ceo_reads(): void
    {
        $this->signIn('manager');
        $this->putJson('/api/v1/settings', ['tower_transport_divisor' => '5'])->assertForbidden();
        $this->signIn('ceo');
        $this->putJson('/api/v1/settings', ['tower_transport_divisor' => '5'])->assertForbidden();
        $this->getJson('/api/v1/settings')->assertOk()->assertJsonPath('data.tower_transport_divisor', '4');
        $this->signIn('hr');
        $this->putJson('/api/v1/settings', ['tower_transport_divisor' => '5'])->assertOk();
    }

    public function test_a_closed_period_keeps_its_divisor_and_an_open_one_follows_the_setting(): void
    {
        $this->signIn('hr');
        $this->leaveTypes();
        $closed = Period::containing(EmployeeType::Office, '2026-09-10');
        $open = Period::containing(EmployeeType::Office, '2026-10-10');
        $id = $this->employee('office');
        foreach ([$closed, $open] as $p) {
            DB::table('payroll_entries')->insert(['id' => (string) Str::uuid7(), 'employee_id' => $id, 'employee_type' => 'office', 'period_start' => $p->start, 'tower_days' => 4, 'version' => 1, 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->cairo('2026-11-05 10:00');
        app(AttendanceLocks::class)->lock($closed->group, $closed->start, true);
        app(PayrollClose::class)->close($closed, null);
        $sheet = app(PayrollSheet::class);
        $tower = function (Period $p) use ($sheet) {
            $c = $sheet->sheet($p)['lines'][0]['components']['tower'];

            return is_array($c) ? $c['final'] : $c;
        };
        [$closedBefore, $openBefore] = [$tower($closed), $tower($open)];
        $this->assertGreaterThan(0, (float) $openBefore);
        $this->assertGreaterThan(0, (float) $closedBefore);

        app(BusinessRules::class)->update(['tower_transport_divisor' => '5']);

        $this->assertEquals($closedBefore, $tower($closed));
        $this->assertSame(bcdiv(bcmul($openBefore, '4', 6), '5', 6), $tower($open));
    }
}
