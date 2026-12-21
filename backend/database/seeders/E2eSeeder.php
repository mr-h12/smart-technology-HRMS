<?php

namespace Database\Seeders;

use App\Modules\Attendance\Application\AttendanceDays;
use App\Modules\Attendance\Application\AttendanceLocks;
use App\Modules\Attendance\Application\EffectiveDays;
use App\Modules\Attendance\Domain\Period;
use App\Modules\Employees\Application\EmployeeService;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Identity\Infrastructure\Eloquent\Role;
use App\Modules\Identity\Infrastructure\Eloquent\User;
use App\Modules\Settings\Application\BusinessRules;
use App\Modules\Sites\Application\FareService;
use App\Modules\Sites\Infrastructure\Eloquent\Residence;
use App\Modules\Sites\Infrastructure\Eloquent\Site;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * The Playwright run's data (frontend/e2e), seeded by `php artisan e2e:reset` into the hrms_e2e database only. Every name is a fake
 * placeholder and every password is a public test value: this data never reaches a real database.
 *
 * Today (Cairo) decides the dates: the day laborers' previous half-month is fully recorded and its attendance locked, ready for
 * HR to close it, the CEO to approve it and HR to pay it; today's site day is empty, for the site manager.
 */
class E2eSeeder extends Seeder
{
    /** The accounts the specs sign in with (frontend/e2e/fixtures.ts reads the same values). */
    public const PASSWORD = 'e2e-password-1234';

    public const USERS = ['hr' => 'hr@e2e.test', 'ceo' => 'ceo@e2e.test', 'manager' => 'manager@e2e.test'];

    public function run(): void
    {
        $this->call(SitesSeeder::class);
        app(BusinessRules::class)->update(['worker_shift_start' => '09:00', 'worker_shift_end' => '16:00']);

        $users = [];
        foreach (self::USERS as $role => $email) {
            $users[$role] = User::create([
                'name' => ['hr' => 'HR-E2E', 'ceo' => 'CEO-E2E', 'manager' => 'Manager-E2E'][$role], 'email' => $email,
                'password' => self::PASSWORD, 'role_id' => Role::where('slug', $role)->value('id'), 'is_active' => true,
            ]);
        }
        Auth::setUser($users['hr']);   // the actor of the writes below, as HR's own entries are

        $site = Site::create(['name_ar' => 'موقع E2E', 'kind' => 'work', 'outside_alexandria' => false, 'active' => true]);
        DB::table('manager_sites')->insert(['manager_id' => $users['manager']->id, 'site_id' => $site->getKey()]);
        $residence = Residence::create(['name_ar' => 'سكن E2E']);
        app(FareService::class)->saveFare(['residence_id' => (string) $residence->getKey(), 'site_id' => (string) $site->getKey(), 'effective_from' => '2026-01-01', 'amount' => '35']);

        $employees = app(EmployeeService::class);
        $engineer = $employees->create(['name_ar' => 'مهندس E2E', 'gender' => 'male', 'type' => 'engineer', 'effective_from' => '2026-01-01', 'hire_date' => '2026-01-01', 'salary' => '7200'])['id'];
        $employees->assignManager($engineer, ['manager_id' => $users['manager']->id, 'effective_from' => '2026-01-01']);
        $laborer = $employees->create(['name_ar' => 'عامل يومية E2E', 'gender' => 'male', 'type' => 'day_laborer', 'effective_from' => '2026-01-01', 'hire_date' => '2026-01-01', 'daily_wage' => '360', 'residence_id' => $residence->getKey()])['id'];
        $employees->assignSite($laborer, ['site_id' => $site->getKey(), 'effective_from' => '2026-01-01']);

        // the laborer's previous half-month, every non-Friday day 09:00–16:00 at the site, then locked
        $p = Period::containing(EmployeeType::DayLaborer, EffectiveDays::today())->previous();
        foreach ($p->days() as $date) {
            if (date('N', (int) strtotime($date)) !== '5') {
                app(AttendanceDays::class)->save($laborer, $date, ['version' => null, 'site_id' => (string) $site->getKey(), 'in_time' => '09:00', 'out_time' => '16:00'], null);
            }
        }
        app(AttendanceLocks::class)->lock(EmployeeType::DayLaborer, $p->start, true);
    }
}
