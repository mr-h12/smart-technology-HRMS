<?php

use App\Modules\Employees\Application\EmployeeService;
use Database\Seeders\E2eSeeder;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

// The Playwright run's reset (frontend/e2e): rebuilds the hrms_e2e database with fake data. It refuses any database whose name does
// not end in _e2e, so a dev or real database is never wiped.
Artisan::command('e2e:reset', function () {
    $db = (string) DB::connection()->getDatabaseName();
    if (! str_ends_with($db, '_e2e') || app()->isProduction()) {
        $this->error("Refused: e2e:reset only runs on a database named *_e2e, not {$db}.");

        return 1;
    }
    $this->call('migrate:fresh', ['--seed' => true, '--seeder' => E2eSeeder::class, '--force' => true]);
    $this->call('cache:clear');

    return 0;
})->purpose('Rebuild the *_e2e database with the Playwright data');

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('attendance:alert-missing')->dailyAt('21:00')->timezone('Africa/Cairo');
Schedule::command('attendance:pull-fingerprints')->everyFifteenMinutes()->timezone('Africa/Cairo');
Schedule::command('leave:alert-anniversary')->dailyAt('08:00')->timezone('Africa/Cairo');
Schedule::command('reminders:send')->dailyAt('08:00')->timezone('Africa/Cairo');
Schedule::command('advances:alert-cash-due')->dailyAt('08:00')->timezone('Africa/Cairo');
Schedule::command('logs:prune')->dailyAt('03:00')->timezone('Africa/Cairo');
Schedule::call(fn (EmployeeService $employees) => $employees->deactivateArchivedAccounts())->dailyAt('00:05')->timezone('Africa/Cairo')->name('employees:deactivate-archived-accounts');
