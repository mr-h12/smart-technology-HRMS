<?php

namespace App\Providers;

use App\Modules\Attendance\Domain\Contracts\PunchFileReaderInterface;
use App\Modules\Attendance\Domain\Contracts\PunchSourceInterface;
use App\Modules\Attendance\Infrastructure\Eloquent\AttendanceDay;
use App\Modules\Attendance\Infrastructure\Eloquent\AttendanceRequest;
use App\Modules\Attendance\Infrastructure\XlsxPunchFileReader;
use App\Modules\Attendance\Infrastructure\ZkTecoPunchSource;
use App\Modules\Custody\Application\CustodyRegister;
use App\Modules\Employees\Application\EmployeeOpenItems;
use App\Modules\Employees\Application\EmployeeService;
use App\Modules\Employees\Infrastructure\Eloquent\Employee;
use App\Modules\Identity\Application\Administration\AccountDeleting;
use App\Modules\Identity\Infrastructure\BearerSessionResolver;
use App\Modules\Identity\Infrastructure\RolePermissions;
use App\Modules\Leave\Application\LeaveRequests;
use App\Modules\Messages\Domain\Contracts\PayslipMailer;
use App\Modules\Messages\Infrastructure\Mail\LaravelPayslipMailer;
use App\Modules\Payroll\Application\AdvanceDayPlans;
use App\Modules\Payroll\Application\AdvanceLedger;
use App\Modules\Payroll\Application\AdvanceWrites;
use App\Modules\Pdf\Domain\Contracts\PdfRendererInterface;
use App\Modules\Pdf\Infrastructure\BrowsershotPdfRenderer;
use App\Modules\Settings\Application\BusinessRules;
use App\Support\Database\StandardColumns;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(PdfRendererInterface::class, BrowsershotPdfRenderer::class);
        $this->app->bind(PayslipMailer::class, LaravelPayslipMailer::class);
        $this->app->bind(PunchFileReaderInterface::class, XlsxPunchFileReader::class);
        $this->app->bind(PunchSourceInterface::class, ZkTecoPunchSource::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        StandardColumns::register();

        // Migrations write grants and settings straight to the tables, past the services that clear the caches.
        Event::listen(MigrationsEnded::class, function (): void {
            RolePermissions::forgetAll();
            BusinessRules::forgetCache();
        });

        // Leave vetoes an employee delete, so Employees never depends on Leave (D4).
        Employee::deleting(fn (Employee $e) => app(LeaveRequests::class)->assertNoOpenRequests((string) $e->getKey()));

        // Leave's open requests hold back a termination date, the same way (owner, 2026-11-11).
        Event::listen(AccountDeleting::class, fn (AccountDeleting $e) => app(EmployeeService::class)->releaseAccount($e->userId));
        Event::listen(EmployeeOpenItems::class, fn (EmployeeOpenItems $e) => app(LeaveRequests::class)->openRequests($e->employeeId));

        // And custody still held (owner 2026-12-09: no leaving date until every item is back).
        Event::listen(EmployeeOpenItems::class, fn (EmployeeOpenItems $e) => app(CustodyRegister::class)->openItems($e->employeeId));

        // So does an advance balance left after the last pay period; the lock keeps a ledger write from moving it meanwhile.
        Event::listen(EmployeeOpenItems::class, function (EmployeeOpenItems $e): array {
            if ($e->date === null) {
                return [];
            }
            AdvanceWrites::lock($e->employeeId);

            return app(AdvanceLedger::class)->remainingAfter($e->employeeId, $e->date);
        });

        // A day's advance plan follows its day: dropped when the advance goes, refused while repayments stand on it.
        AttendanceDay::saving(fn (AttendanceDay $d) => app(AdvanceDayPlans::class)->follow($d));
        AttendanceDay::deleting(fn (AttendanceDay $d) => app(AdvanceDayPlans::class)->follow($d, true));
        AttendanceDay::saved(fn (AttendanceDay $d) => app(AdvanceDayPlans::class)->settled($d));
        AttendanceDay::deleted(fn (AttendanceDay $d) => app(AdvanceDayPlans::class)->settled($d, true));

        // A site manager's advance request stays within the employee's advance limit (owner, 2026-12-23).
        AttendanceRequest::saving(fn (AttendanceRequest $r) => app(AdvanceDayPlans::class)->requested($r));

        Auth::viaRequest('hrms-bearer-session', fn (Request $r) => app(BearerSessionResolver::class)->forRequest($r));

        // Per IP and address: one office behind one NAT cannot be throttled by one person's typos.
        RateLimiter::for('login', function (Request $r): Limit {
            $email = $r->input('email');

            return Limit::perMinutes(
                config()->integer('identity.rate_limit.login.decay_minutes'),
                config()->integer('identity.rate_limit.login.attempts'),
            )->by($r->ip().'|'.(is_string($email) ? mb_strtolower($email) : ''));
        });
    }
}
