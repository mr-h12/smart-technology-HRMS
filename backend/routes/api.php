<?php

use App\Modules\Attendance\Presentation\AttendanceController;
use App\Modules\Attendance\Presentation\AttendanceLockController;
use App\Modules\Attendance\Presentation\AttendanceRequestController;
use App\Modules\Attendance\Presentation\AttendanceSignoffController;
use App\Modules\Attendance\Presentation\FingerprintDeviceController;
use App\Modules\Attendance\Presentation\HolidayController;
use App\Modules\Attendance\Presentation\MissedPunchController;
use App\Modules\Attendance\Presentation\SiteDayController;
use App\Modules\Attendance\Presentation\SiteDayCrewController;
use App\Modules\Attendance\Presentation\TimePermissionController;
use App\Modules\Audit\Presentation\AuditLogController;
use App\Modules\Audit\Presentation\ErrorLogController;
use App\Modules\Audit\Presentation\RequestLogController;
use App\Modules\Custody\Presentation\CustodyController;
use App\Modules\Custody\Presentation\CustodyKindController;
use App\Modules\Employees\Presentation\EmployeeController;
use App\Modules\Employees\Presentation\EmployeeDocumentController;
use App\Modules\Employees\Presentation\WageProposalController;
use App\Modules\Identity\Presentation\AuthController;
use App\Modules\Identity\Presentation\RoleController;
use App\Modules\Identity\Presentation\UserController;
use App\Modules\Leave\Presentation\LeaveBalanceController;
use App\Modules\Leave\Presentation\LeaveRequestController;
use App\Modules\Leave\Presentation\LeaveYearEndController;
use App\Modules\Licence\Presentation\EnsureLicensed;
use App\Modules\Licence\Presentation\LicenceController;
use App\Modules\Messages\Presentation\MessageController;
use App\Modules\Notifications\Presentation\NotificationController;
use App\Modules\Offboarding\Presentation\OffboardingController;
use App\Modules\Onboarding\Presentation\CandidateController;
use App\Modules\Onboarding\Presentation\InterviewController;
use App\Modules\Onboarding\Presentation\JobController;
use App\Modules\Onboarding\Presentation\ProbationController;
use App\Modules\Payroll\Presentation\AdvanceController;
use App\Modules\Payroll\Presentation\InsuranceAmountController;
use App\Modules\Payroll\Presentation\PayrollController;
use App\Modules\Pdf\Presentation\AttendanceSheetController;
use App\Modules\Pdf\Presentation\PayslipController;
use App\Modules\Pdf\Presentation\PdfController;
use App\Modules\Pdf\Presentation\SignatureController;
use App\Modules\Performance\Presentation\PerformanceController;
use App\Modules\Reminders\Presentation\ReminderController;
use App\Modules\Reports\Presentation\DashboardController;
use App\Modules\Reports\Presentation\ReportController;
use App\Modules\Reports\Presentation\SiteCostController;
use App\Modules\Settings\Presentation\SettingController;
use App\Modules\Sites\Presentation\FareController;
use App\Modules\Sites\Presentation\ResidenceController;
use App\Modules\Sites\Presentation\SiteController;
use App\Modules\Training\Presentation\TrainingController;
use App\Modules\Warnings\Presentation\WarningController;
use App\Modules\Warnings\Presentation\WarningTemplateController;
use App\Support\Http\ApiEnvelope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// The only two calls a server without a licence still answers after its grace days.
Route::withoutMiddleware(EnsureLicensed::class)->group(function (): void {
    Route::get('/health', fn (Request $request) => ApiEnvelope::single($request, ['status' => 'ok']));
    Route::get('/licence', [LicenceController::class, 'show']);
});

Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:login');

// Everything else needs a session; every route but auth/* also names its permission.
Route::middleware('auth')->group(function (): void {
    Route::prefix('auth')->controller(AuthController::class)->group(function (): void {
        Route::post('logout', 'logout');
        Route::get('me', 'me');
        Route::post('view-as', 'startViewAs')->middleware('permission:user.impersonate');
        Route::post('view-as/end', 'endViewAs');
    });

    Route::controller(SignatureController::class)->middleware('permission:hr_signatures.manage')->group(function (): void {
        Route::get('me/hr-signature', 'show');
        Route::get('me/hr-signature/file', 'file');
        Route::post('me/hr-signature', 'store');
    });

    Route::prefix('hr-form-exports')->controller(PdfController::class)->whereUuid('export')->group(function (): void {
        Route::get('/', 'index')->middleware('permission:hr_forms.view');
        Route::post('/', 'store')->middleware('permission:hr_forms.generate');
        Route::get('{export}', 'show')->middleware('permission:hr_forms.view');
        Route::get('{export}/download', 'download')->middleware('permission:hr_forms.view');
        // Either sign permission passes the route; the use case checks the line's own (design 2026-12-14-system-signing).
        Route::post('{export}/sign', 'sign')->middleware('permission:hr_forms.sign_hr,hr_forms.sign_ceo,hr_forms.sign_manager');
        Route::post('{export}/retry', 'retry')->middleware('permission:hr_forms.generate,hr_forms.sign_hr,hr_forms.sign_ceo,hr_forms.sign_manager');
    });

    Route::prefix('attendance/requests')->controller(AttendanceRequestController::class)->middleware('permission:attendance_request.decide')->whereUuid('id')->group(function (): void {
        Route::get('/', 'index');
        Route::get('{id}', 'show');
        Route::post('{id}/approve', 'approve');
        Route::post('{id}/refuse', 'refuse');
    });

    Route::prefix('employees/wage-proposals')->controller(WageProposalController::class)->whereUuid('proposal')->group(function (): void {
        Route::get('/', 'index')->middleware('permission:employee.approve_wage');
        Route::get('mine', 'mine')->middleware('permission:employee.propose_laborer,employee.propose_wage');
        Route::get('mine/{proposal}', 'mineOne')->middleware('permission:employee.propose_laborer,employee.propose_wage');
        Route::post('{proposal}/approve', 'approve')->middleware('permission:employee.approve_wage');
        Route::post('{proposal}/refuse', 'refuse')->middleware('permission:employee.approve_wage');
    });

    // #79: a site manager's new daily wage for an existing day laborer in their reach today.
    Route::post('employees/{employee}/wage-proposals', [WageProposalController::class, 'propose'])->whereUuid('employee')
        ->middleware(['permission:employee.propose_wage', 'employee.scope']);

    Route::prefix('employees')->controller(EmployeeController::class)->group(function (): void {
        Route::get('/', 'index')->middleware('permission:employee.view');
        Route::get('summary', 'summary')->middleware('permission:employee.view');
        // The accounts the make-site-manager dialog may link: POST {employee}/site-manager's guards, less employee.scope (no employee yet).
        Route::get('site-manager-candidates', 'siteManagerCandidates')
            ->middleware(['permission:user.manage', 'permission:site.assign_manager', 'permission:employee.assign_manager']);
        Route::post('/', 'store')->middleware('permission:employee.create');
        Route::middleware([])->whereUuid('employee')->group(function (): void {
            Route::get('{employee}', 'show')->middleware(['permission:employee.view', 'employee.scope']);
            // archived_ok: these routes judge an archived employee themselves (EnsureEmployeeInScope).
            Route::patch('{employee}', 'update')->middleware(['permission:employee.edit', 'employee.scope:archived_ok']);
            Route::delete('{employee}', 'destroy')->middleware(['permission:employee.delete', 'employee.scope:archived_ok']);
            Route::patch('{employee}/code', 'changeCode')->middleware(['permission:employee.edit_code', 'employee.scope']);
            Route::post('{employee}/type-changes', 'typeChange')->middleware(['permission:employee.edit', 'employee.scope']);
            Route::post('{employee}/pay-changes', 'payChange')->middleware(['permission:employee.edit', 'employee.scope']);
            Route::post('{employee}/manager-assignments', 'assignManager')->middleware(['permission:employee.assign_manager', 'employee.scope']);
            Route::post('{employee}/site-assignments', 'assignSite')->middleware(['permission:employee.assign_site', 'employee.scope']);
            // Make site manager (owner, 2026-11-12): POST creates or links the account, PUT changes its sites and adds engineers.
            Route::post('{employee}/site-manager', 'makeSiteManager')
                ->middleware(['permission:user.manage', 'permission:site.assign_manager', 'permission:employee.assign_manager', 'employee.scope']);
            Route::put('{employee}/site-manager', 'updateSiteManager')
                ->middleware(['permission:site.assign_manager', 'permission:employee.assign_manager', 'employee.scope']);
        });
    });

    Route::prefix('employees')->whereUuid('employee')->group(function (): void {
        Route::post('{employee}/fare-overrides', [FareController::class, 'override'])->middleware(['permission:fare.manage', 'employee.scope']);
        Route::get('{employee}/fare', [FareController::class, 'show'])->middleware(['permission:employee.view', 'employee.scope']);
        Route::post('{employee}/documents', [EmployeeDocumentController::class, 'store'])->middleware(['permission:employee_document.edit', 'employee.scope']);
        Route::patch('{employee}/documents/{document}', [EmployeeDocumentController::class, 'update'])->middleware(['permission:employee_document.edit', 'employee.scope'])->whereUuid('document');
        Route::get('{employee}/documents/{document}/file', [EmployeeDocumentController::class, 'file'])->middleware(['permission:employee_document.view', 'employee.scope'])->whereUuid('document');
        Route::delete('{employee}/documents/{document}', [EmployeeDocumentController::class, 'destroy'])->middleware(['permission:employee_document.edit', 'employee.scope'])->whereUuid('document');
    });

    // HR's list of custody kinds, kept from Settings (owner 2026-12-09).
    Route::prefix('custody-kinds')->controller(CustodyKindController::class)->whereUuid('kind')->group(function (): void {
        Route::get('/', 'index')->middleware('permission:custody.view');
        Route::post('/', 'store')->middleware('permission:custody.manage');
        Route::patch('{kind}', 'update')->middleware('permission:custody.manage');
    });

    // Assets «العهد» (Release 4 item 4): every custody item across employees, read only.
    Route::get('custody', [CustodyController::class, 'all'])->middleware('permission:custody.view');

    // The custody register (عهدة, Release 3 item 5): a return and its correction are allowed after the employee left.
    Route::prefix('employees/{employee}/custody')->controller(CustodyController::class)->whereUuid(['employee', 'item'])->group(function (): void {
        Route::get('/', 'index')->middleware(['permission:custody.view', 'employee.scope']);
        Route::post('/', 'store')->middleware(['permission:custody.manage', 'employee.scope']);
        Route::put('{item}', 'update')->middleware(['permission:custody.manage', 'employee.scope:archived_ok']);
        Route::post('{item}/return', 'giveBack')->middleware(['permission:custody.manage', 'employee.scope:archived_ok']);
        Route::post('{item}/repair', 'repair')->middleware(['permission:custody.manage', 'employee.scope:archived_ok']);
        Route::delete('{item}/return', 'undoReturn')->middleware(['permission:custody.manage', 'employee.scope:archived_ok']);
        Route::delete('{item}', 'destroy')->middleware(['permission:custody.manage', 'employee.scope:archived_ok']);
    });

    // HR's ready-made violation texts for warnings, kept from Settings (owner 2026-12-09).
    Route::prefix('warning-templates')->controller(WarningTemplateController::class)->whereUuid('template')->group(function (): void {
        Route::get('/', 'index')->middleware('permission:warning.view');
        Route::post('/', 'store')->middleware('permission:warning.manage');
        Route::patch('{template}', 'update')->middleware('permission:warning.manage');
    });

    // Performance «تقييم الأداء» (owner 2026-12-15): half-year reviews by the site manager, approved by HR.
    Route::prefix('performance')->controller(PerformanceController::class)->whereUuid(['criterion', 'cycle', 'employee', 'review'])->group(function (): void {
        Route::get('criteria', 'criteria')->middleware('permission:performance.view,performance.rate');
        Route::post('criteria', 'addCriterion')->middleware('permission:performance.manage');
        Route::patch('criteria/{criterion}', 'changeCriterion')->middleware('permission:performance.manage');
        Route::get('cycles', 'cycles')->middleware('permission:performance.view,performance.rate');
        Route::post('cycles', 'openCycle')->middleware('permission:performance.manage');
        Route::patch('cycles/{cycle}', 'changeCycle')->middleware('permission:performance.manage');
        Route::get('cycles/{cycle}/roster', 'roster')->middleware('permission:performance.view,performance.rate');
        Route::put('cycles/{cycle}/reviews/{employee}', 'save')->middleware('permission:performance.manage,performance.rate');
        Route::post('reviews/{review}/submit', 'submit')->middleware('permission:performance.rate');
        Route::post('reviews/{review}/approve', 'approve')->middleware('permission:performance.manage');
        Route::post('reviews/{review}/return', 'sendBack')->middleware('permission:performance.manage');
    });
    // Candidates «المرشحين» (owner 2026-12-09): the offers HR makes before the person is an employee.
    Route::prefix('training')->controller(TrainingController::class)->whereUuid(['course', 'enrolment'])->group(function (): void {
        Route::get('courses', 'courses')->middleware('permission:training.view');
        Route::post('courses', 'addCourse')->middleware('permission:training.manage');
        Route::patch('courses/{course}', 'changeCourse')->middleware('permission:training.manage');
        Route::delete('courses/{course}', 'removeCourse')->middleware('permission:training.manage');
        Route::get('courses/{course}/enrolments', 'enrolments')->middleware('permission:training.view');
        Route::post('courses/{course}/enrolments', 'enrol')->middleware('permission:training.manage');
        Route::patch('enrolments/{enrolment}', 'changeEnrolment')->middleware('permission:training.manage');
        Route::delete('enrolments/{enrolment}', 'removeEnrolment')->middleware('permission:training.manage');
        Route::post('enrolments/{enrolment}/certificate', 'uploadCertificate')->middleware('permission:training.manage');
        Route::get('enrolments/{enrolment}/certificate', 'certificate')->middleware('permission:training.view');
    });
    Route::get('employees/{employee}/training', [TrainingController::class, 'ofEmployee'])->whereUuid('employee')->middleware('permission:training.view');
    Route::prefix('jobs')->controller(JobController::class)->whereUuid('job')->group(function (): void {
        Route::get('/', 'index')->middleware('permission:candidate.view');
        Route::get('{job}', 'show')->middleware('permission:candidate.view');
        Route::post('/', 'store')->middleware('permission:candidate.manage');
        Route::patch('{job}', 'update')->middleware('permission:candidate.manage');
        Route::delete('{job}', 'destroy')->middleware('permission:candidate.manage');
    });
    Route::prefix('candidates/{candidate}/interviews')->controller(InterviewController::class)->whereUuid(['candidate', 'interview'])->group(function (): void {
        Route::get('/', 'index')->middleware('permission:candidate.view');
        Route::post('/', 'store')->middleware('permission:candidate.manage');
        Route::patch('{interview}', 'update')->middleware('permission:candidate.manage');
        Route::delete('{interview}', 'destroy')->middleware('permission:candidate.manage');
    });
    Route::prefix('candidates')->controller(CandidateController::class)->whereUuid('candidate')->group(function (): void {
        Route::get('/', 'index')->middleware('permission:candidate.view');
        Route::get('{candidate}', 'show')->middleware('permission:candidate.view');
        Route::post('/', 'store')->middleware('permission:candidate.manage');
        Route::patch('{candidate}', 'update')->middleware('permission:candidate.manage');
        Route::post('{candidate}/hired', 'hired')->middleware(['permission:candidate.manage', 'permission:employee.create']);
        Route::post('{candidate}/stage', 'stage')->middleware('permission:candidate.manage');
        Route::post('{candidate}/cv', 'uploadCv')->middleware('permission:candidate.manage');
        Route::get('{candidate}/cv', 'cv')->middleware('permission:candidate.view');
        Route::delete('{candidate}', 'destroy')->middleware('permission:candidate.manage');
    });

    // The HR communication center (Release 3 item 3): messages logged on the employee file, opened in WhatsApp through wa.me.
    Route::prefix('employees/{employee}/messages')->controller(MessageController::class)->whereUuid('employee')->group(function (): void {
        Route::get('/', 'index')->middleware(['permission:message.view', 'employee.scope']);
        Route::post('/', 'store')->middleware(['permission:message.send', 'employee.scope']);
    });
    // A group send names its employees: MessageController::group() refuses message.send below `all` scope.
    Route::post('messages/group', [MessageController::class, 'group'])->middleware('permission:message.send');
    // Payslips «مفردات المرتب» on WhatsApp (owner 2026-12-16): approved periods only, for HR (both permissions, all scope).
    Route::get('messages/payslips/periods', [MessageController::class, 'payslipPeriods'])->middleware(['permission:message.send', 'permission:payroll.view']);
    Route::post('messages/payslips', [MessageController::class, 'payslips'])->middleware(['permission:message.send', 'permission:payroll.view']);
    Route::post('messages/payslips/email', [MessageController::class, 'payslipEmails'])->middleware(['permission:message.send', 'permission:payroll.view', 'permission:hr_forms.generate']);

    // The probation review (Release 3 item 6): HR's decision at the end of the 90-day probation.
    Route::prefix('employees/{employee}/probation')->controller(ProbationController::class)->whereUuid(['employee', 'review'])->group(function (): void {
        Route::get('/', 'show')->middleware(['permission:probation.view', 'employee.scope']);
        Route::post('/', 'store')->middleware(['permission:probation.decide', 'employee.scope']);
        Route::put('{review}', 'update')->middleware(['permission:probation.decide', 'employee.scope:archived_ok']);
        Route::delete('{review}', 'destroy')->middleware(['permission:probation.decide', 'employee.scope:archived_ok']);
    });

    // Offboarding (إنهاء الخدمة, Release 3 item 4): one case per employee; HR settles it after the employee left too.
    Route::prefix('employees/{employee}/offboarding')->controller(OffboardingController::class)->whereUuid(['employee', 'case'])->group(function (): void {
        Route::get('/', 'show')->middleware(['permission:offboarding.view', 'employee.scope']);
        Route::post('/', 'store')->middleware(['permission:offboarding.manage', 'employee.scope:archived_ok']);
        Route::put('{case}', 'update')->middleware(['permission:offboarding.manage', 'employee.scope:archived_ok']);
        Route::post('{case}/clearance', 'clear')->middleware(['permission:offboarding.manage', 'employee.scope:archived_ok']);
        Route::delete('{case}/clearance', 'unclear')->middleware(['permission:offboarding.manage', 'employee.scope:archived_ok']);
        Route::post('{case}/terminate', 'terminate')->middleware(['permission:offboarding.manage', 'employee.scope:archived_ok']);
        Route::delete('{case}', 'destroy')->middleware(['permission:offboarding.manage', 'employee.scope:archived_ok']);
    });

    // Warnings (إنذار, Release 3 item 2): none is given to an employee who left.
    Route::prefix('employees/{employee}/warnings')->controller(WarningController::class)->whereUuid(['employee', 'warning'])->group(function (): void {
        Route::get('/', 'index')->middleware(['permission:warning.view', 'employee.scope']);
        Route::post('/', 'store')->middleware(['permission:warning.manage', 'employee.scope']);
        Route::put('{warning}', 'update')->middleware(['permission:warning.manage', 'employee.scope']);
        Route::delete('{warning}', 'destroy')->middleware(['permission:warning.manage', 'employee.scope:archived_ok']);
    });

    Route::prefix('sites')->controller(SiteController::class)->group(function (): void {
        Route::get('/', 'index')->middleware('permission:site.view');
        Route::post('/', 'store')->middleware('permission:site.manage');
        Route::get('manager-candidates', 'managerCandidates')->middleware('permission:site.assign_manager');
        Route::get('manager-conflicts', 'managerConflicts')->middleware('permission:site.assign_manager');
        Route::middleware([])->whereUuid('site')->group(function (): void {
            Route::get('{site}', 'show')->middleware('permission:site.view');
            Route::patch('{site}', 'update')->middleware('permission:site.manage');
            Route::delete('{site}', 'destroy')->middleware('permission:site.manage');
            Route::post('{site}/allowance-rules', 'allowanceRule')->middleware('permission:site.manage');
            Route::put('{site}/managers', 'managers')->middleware('permission:site.assign_manager');
        });
    });

    Route::prefix('residences')->controller(ResidenceController::class)->group(function (): void {
        Route::get('/', 'index')->middleware('permission:site.view');
        Route::post('/', 'store')->middleware('permission:site.manage');
        Route::middleware([])->whereUuid('residence')->group(function (): void {
            Route::get('{residence}', 'show')->middleware('permission:site.view');
            Route::patch('{residence}', 'update')->middleware('permission:site.manage');
            Route::delete('{residence}', 'destroy')->middleware('permission:site.manage');
        });
    });

    Route::prefix('fares')->controller(FareController::class)->group(function (): void {
        Route::get('/', 'index')->middleware('permission:site.view');
        Route::post('/', 'store')->middleware('permission:fare.manage');
    });

    Route::get('team-fares', [FareController::class, 'team'])->middleware('permission:employee.view');

    Route::prefix('attendance')->controller(AttendanceController::class)->group(function (): void {
        Route::get('period', 'period')->middleware('permission:attendance.view');
        Route::get('grid', 'grid')->middleware('permission:attendance.view');
        Route::get('missing', 'missing')->middleware('permission:attendance.view');
        Route::get('sheet', 'sheet')->middleware('permission:attendance.view');
        Route::get('template', 'template')->middleware(['permission:attendance.view', 'permission:attendance.edit']);
        Route::post('import/preview', 'preview')->middleware(['permission:attendance.view', 'permission:attendance.edit']);
        Route::post('import/confirm', 'confirm')->middleware(['permission:attendance.view', 'permission:attendance.edit']);
        Route::get('site-workbook', 'siteWorkbook')->middleware(['permission:attendance.view', 'permission:attendance.edit']);
        Route::post('site-workbook/preview', 'siteWorkbookPreview')->middleware(['permission:attendance.view', 'permission:attendance.edit']);
        Route::post('site-workbook/confirm', 'siteWorkbookConfirm')->middleware(['permission:attendance.view', 'permission:attendance.edit']);
        Route::post('fingerprint-import/preview', 'fingerprintPreview')->middleware(['permission:attendance.view', 'permission:attendance.edit']);
        Route::post('fingerprint-import/confirm', 'fingerprintConfirm')->middleware(['permission:attendance.view', 'permission:attendance.edit']);
        Route::post('days/bulk', 'bulk')->middleware('permission:attendance.edit');
        // A registrar where() would replace whereUuid(), so the date shape goes on each route.
        Route::middleware([])->whereUuid('employee')->group(function (): void {
            $date = '\d{4}-\d{2}-\d{2}';
            Route::get('days/{employee}/{date}', 'show')->middleware(['permission:attendance.view', 'employee.scope'])->where('date', $date);
            // archived_ok: a day up to the termination date is still written (Employment refuses later ones).
            Route::put('days/{employee}/{date}', 'update')->middleware(['permission:attendance.edit', 'employee.scope:archived_ok'])->where('date', $date);
            Route::delete('days/{employee}/{date}', 'destroy')->middleware(['permission:attendance.edit', 'employee.scope:archived_ok'])->where('date', $date);
            Route::get('employees/{employee}/period', 'employeePeriod')->middleware(['permission:attendance.view', 'employee.scope']);
        });
    });

    Route::get('attendance/site-day', [SiteDayController::class, 'show'])->middleware('permission:attendance.record');
    Route::post('attendance/site-day', [SiteDayController::class, 'store'])->middleware('permission:attendance.record');
    // the site manager (record.own) or HR (edit.all) — RequestScope tells them apart
    foreach (['late-permissions' => 'late', 'early-leave-permissions' => 'early'] as $path => $kind) {
        Route::post("attendance/{$path}", [TimePermissionController::class, 'store'])->defaults('kind', $kind)->middleware('permission:attendance.record,attendance.edit');
        Route::delete("attendance/{$path}/{id}", [TimePermissionController::class, 'destroy'])->defaults('kind', $kind)->whereUuid('id')->middleware('permission:attendance.record,attendance.edit');
    }
    Route::put('attendance/early-leave-permissions/{id}/signature', [TimePermissionController::class, 'sign'])->whereUuid('id')->middleware('permission:attendance.record,attendance.edit');
    Route::prefix('attendance/site-day')->controller(SiteDayCrewController::class)->group(function (): void {
        Route::get('laborers', 'search')->middleware(['permission:attendance.record', 'permission:employee.crew']);
        Route::post('crew', 'update')->middleware(['permission:attendance.record', 'permission:employee.crew']);
        Route::post('laborers', 'store')->middleware(['permission:attendance.record', 'permission:employee.propose_laborer']);
    });

    // the site manager's «تم التوقيع» of their people's period (owner, 2026-12-02)
    Route::prefix('attendance/sign-off')->controller(AttendanceSignoffController::class)->group(function (): void {
        Route::get('/', 'show')->middleware('permission:attendance.record');
        Route::post('/', 'store')->middleware('permission:attendance.record');
    });

    Route::prefix('attendance/fingerprint-device')->controller(FingerprintDeviceController::class)->group(function (): void {
        Route::get('/', 'status')->middleware(['permission:attendance.view', 'permission:attendance.edit']);
        Route::post('pull', 'pull')->middleware(['permission:attendance.view', 'permission:attendance.edit', 'throttle:6,1']);
        Route::get('waiting', 'waiting')->middleware(['permission:attendance.view', 'permission:attendance.edit']);
        Route::post('waiting', 'decide')->middleware(['permission:attendance.view', 'permission:attendance.edit']);
        Route::get('settings', 'settings')->middleware('permission:fingerprint_device.manage');
        Route::put('settings', 'updateSettings')->middleware('permission:fingerprint_device.manage');
    });
    // the daily «لم يبصم» list (F5): read with attendance.view, decided with attendance.edit, both at all scope only (the controller checks)
    Route::get('attendance/missed-punches', [MissedPunchController::class, 'index'])->middleware('permission:attendance.view');
    Route::post('attendance/missed-punches', [MissedPunchController::class, 'store'])->middleware(['permission:attendance.view', 'permission:attendance.edit']);
    Route::prefix('attendance/locks')->controller(AttendanceLockController::class)->group(function (): void {
        Route::post('/', 'store')->middleware('permission:attendance.lock');
        Route::post('reopen', 'reopen')->middleware('permission:attendance.lock');
    });

    Route::prefix('attendance/holidays')->controller(HolidayController::class)->group(function (): void {
        Route::get('/', 'index')->middleware('permission:attendance.view');
        Route::post('/', 'store')->middleware('permission:holiday.manage');
        Route::middleware([])->whereUuid('holiday')->group(function (): void {
            Route::patch('{holiday}', 'update')->middleware('permission:holiday.manage');
            Route::delete('{holiday}', 'destroy')->middleware('permission:holiday.manage');
        });
    });

    // «ملخص المواقع»: read from frozen payroll snapshots only (design 2026-12-15); HR, the CEO and the developer.
    Route::get('dashboard', [DashboardController::class, 'show'])->middleware('permission:dashboard.view');
    Route::get('reports', [ReportController::class, 'show'])->middleware('permission:report.view');
    Route::get('reports/export', [ReportController::class, 'export'])->middleware('permission:report.view');
    Route::get('reports/pdf', [ReportController::class, 'pdfState'])->middleware('permission:report.view');
    Route::post('reports/pdf', [ReportController::class, 'pdfRequest'])->middleware('permission:report.view');
    Route::get('reports/pdf/download', [ReportController::class, 'pdfDownload'])->middleware('permission:report.view');
    Route::get('site-cost', [SiteCostController::class, 'show'])->middleware('permission:site_cost.view');
    Route::get('site-cost/export', [SiteCostController::class, 'export'])->middleware('permission:site_cost.view');
    Route::get('site-cost/pdf', [SiteCostController::class, 'pdfState'])->middleware('permission:site_cost.view');
    Route::post('site-cost/pdf', [SiteCostController::class, 'pdfRequest'])->middleware('permission:site_cost.view');
    Route::get('site-cost/pdf/download', [SiteCostController::class, 'pdfDownload'])->middleware('permission:site_cost.view');
    // No `.own` scope: payroll is HR's and the CEO's (design 2026-11-09), so site managers get 403. The controller checks the period.
    Route::get('payroll/summary', [PayrollController::class, 'summary'])->middleware('permission:payroll.view');
    Route::prefix('payroll/{group}/{period_start}')->controller(PayrollController::class)->whereUuid(['employee', 'override', 'payment'])->group(function (): void {
        Route::get('/', 'sheet')->middleware('permission:payroll.view');
        Route::get('employees/{employee}', 'employee')->middleware('permission:payroll.view');
        Route::put('employees/{employee}/entry', 'entry')->middleware('permission:payroll.manage');
        Route::post('employees/{employee}/overrides', 'addOverride')->middleware('permission:payroll.manage');
        Route::delete('employees/{employee}/overrides/{override}', 'revertOverride')->middleware('permission:payroll.manage');
        Route::post('close', 'close')->middleware('permission:payroll.close');
        Route::post('withdraw', 'withdraw')->middleware('permission:payroll.close');
        Route::post('approve', 'approve')->middleware('permission:payroll.approve');
        Route::post('refuse', 'refuse')->middleware('permission:payroll.approve');
        Route::post('payments', 'recordPayment')->middleware('permission:payroll.pay');
        Route::post('payments/bulk', 'recordBulk')->middleware('permission:payroll.pay');
        Route::post('payments/{payment}/cancel', 'cancelPayment')->middleware('permission:payroll.pay');
    });

    // Payslips of an approved period: both permissions are required (two middleware); the use case also needs pay visibility, and no scope.
    Route::prefix('payroll/{group}/{period_start}/payslips')->controller(PayslipController::class)->group(function (): void {
        Route::post('/', 'store')->middleware(['permission:hr_forms.generate', 'permission:payroll.view']);
        Route::get('/', 'index')->middleware(['permission:hr_forms.view', 'permission:payroll.view']);
        Route::post('bundle', 'bundle')->middleware(['permission:hr_forms.view', 'permission:payroll.view']);
        Route::get('bundle/download', 'download')->middleware(['permission:hr_forms.view', 'permission:payroll.view']);
    });

    // One employee's attendance sheet (E1, #170): any group and any period state, so no approved period; the payslip's two permissions, no scope.
    Route::post('payroll/{group}/{period_start}/employees/{employee}/attendance-pdf', [AttendanceSheetController::class, 'store'])
        ->whereUuid('employee')->middleware(['permission:hr_forms.generate', 'permission:payroll.view']);

    // The monthly insurance deduction per employee type (owner, 2026-12-23): payroll's permissions, no `.own` scope.
    Route::get('insurance-amounts', [InsuranceAmountController::class, 'index'])->middleware('permission:payroll.view');
    Route::put('insurance-amounts/{type}', [InsuranceAmountController::class, 'update'])->whereIn('type', ['office', 'engineer', 'permanent_worker'])->middleware('permission:payroll.manage');

    // Payroll's permissions, no `.own` scope: site managers get 403 on every route (spec 2026-11-28, "API").
    Route::prefix('advances')->controller(AdvanceController::class)->whereUuid(['employee', 'advance', 'repayment'])->group(function (): void {
        Route::get('open', 'open')->middleware('permission:payroll.view');
        Route::get('employees/{employee}', 'show')->middleware('permission:payroll.view');
        Route::get('employees/{employee}/limit', 'limit')->middleware('permission:payroll.view');
        Route::post('employees/{employee}/advances', 'add')->middleware('permission:payroll.manage');
        Route::put('employees/{employee}/plan', 'plan')->middleware('permission:payroll.manage');
        Route::put('employees/{employee}/advances/{advance}/installments', 'installments')->middleware('permission:payroll.manage');
        Route::post('employees/{employee}/repayments', 'repay')->middleware('permission:payroll.manage');
        Route::delete('employees/{employee}/advances/{advance}', 'deleteAdvance')->middleware('permission:payroll.manage');
        Route::delete('employees/{employee}/repayments/{repayment}', 'deleteRepayment')->middleware('permission:payroll.manage');
    });

    // Auth only: each account sees and marks only its own rows (the inbox filters by user).
    Route::prefix('notifications')->controller(NotificationController::class)->group(function (): void {
        Route::get('/', 'index');
        Route::get('pending-counts', 'pending');
        Route::post('read-all', 'readAll');
        Route::patch('{notification}/read', 'read')->whereUuid('notification');
    });

    Route::get('audit-log', [AuditLogController::class, 'index'])->middleware('permission:audit_log.view');
    Route::get('request-log', [RequestLogController::class, 'index'])->middleware('permission:system_log.view');
    Route::get('error-log', [ErrorLogController::class, 'index'])->middleware('permission:system_log.view');

    Route::get('settings', [SettingController::class, 'index'])->middleware('permission:setting.view');
    Route::put('settings', [SettingController::class, 'update'])->middleware('permission:setting.manage');

    Route::prefix('users')->controller(UserController::class)->group(function (): void {
        Route::get('/', 'index')->middleware('permission:user.view');
        Route::post('/', 'store')->middleware('permission:user.manage');
        Route::get('assignable-roles', 'assignableRoles')->middleware('permission:user.manage');
        Route::middleware([])->whereUuid(['user', 'session'])->group(function (): void {
            Route::get('{user}', 'show')->middleware('permission:user.view');
            Route::patch('{user}', 'update')->middleware('permission:user.manage');
            Route::delete('{user}', 'destroy')->middleware('permission:user.delete');
            Route::patch('{user}/deactivate', 'deactivate')->middleware('permission:user.manage');
            Route::patch('{user}/reactivate', 'reactivate')->middleware('permission:user.manage');
            Route::put('{user}/password', 'password')->middleware('permission:user.manage');
            Route::get('{user}/sessions', 'sessions')->middleware('permission:user.manage');
            Route::delete('{user}/sessions/{session}', 'terminateSession')->middleware('permission:user.manage');
        });
    });

    Route::controller(RoleController::class)->group(function (): void {
        Route::get('roles', 'index')->middleware('permission:role.view');
        Route::get('permissions', 'permissions')->middleware('permission:role.view');
        Route::post('roles', 'store')->middleware('permission:role.manage');
        Route::middleware([])->whereUuid('role')->group(function (): void {
            Route::patch('roles/{role}', 'update')->middleware('permission:role.manage');
            Route::patch('roles/{role}/permissions', 'syncPermissions')->middleware('permission:role.manage');
        });
    });

    Route::get('employees/{employee}/leave', [LeaveBalanceController::class, 'show'])->middleware(['permission:leave.view', 'employee.scope'])->whereUuid('employee');
    Route::put('employees/{employee}/leave/{year}', [LeaveBalanceController::class, 'adjust'])->middleware(['permission:leave.adjust', 'employee.scope'])
        ->whereUuid('employee')->where('year', '[0-9]{4}');
    Route::get('leave/balances', [LeaveBalanceController::class, 'index'])->middleware('permission:leave.view');

    Route::prefix('leave/requests')->controller(LeaveRequestController::class)->group(function (): void {
        Route::get('/', 'index')->middleware('permission:leave.view');
        Route::get('preview', 'preview')->middleware('permission:leave.request');
        Route::post('/', 'store')->middleware('permission:leave.request');
        Route::get('{id}', 'show')->middleware('permission:leave.view')->whereUuid('id');
        // The sick request's medical document: a site manager (own) on a request they filed, HR (.all) on any; a manager reads only their own upload.
        Route::post('{id}/document', 'uploadDocument')->middleware('permission:leave.request')->whereUuid('id');
        Route::get('{id}/document', 'document')->middleware('permission:leave.view')->whereUuid('id');
        // The requester or leave.request.all while undecided, leave.decide.all once approved; LeaveRequests checks it.
        Route::post('{id}/cancel', 'cancel')->middleware('permission:leave.view')->whereUuid('id');
        // Deciding also needs the permission the request's status asks for (pending: leave.decide, escalated: leave.decide_escalated); LeaveRequests checks it.
        Route::post('{id}/{action}', 'decide')->middleware('permission:leave.view')->whereUuid('id')->whereIn('action', ['approve', 'refuse', 'escalate']);
    });

    // Leave year end «رصيد آخر السنة»: HR chooses and closes (leave_year_end.manage), the CEO decides cash-outs (leave_year_end.approve); site managers get 403.
    Route::prefix('leave/year-end')->controller(LeaveYearEndController::class)->group(function (): void {
        Route::get('{year}', 'status')->middleware('permission:leave_year_end.manage,leave_year_end.approve')->where('year', '[0-9]{4}');
        Route::get('{year}/employees', 'employees')->middleware('permission:leave_year_end.manage,leave_year_end.approve')->where('year', '[0-9]{4}');
        Route::put('{year}/decisions', 'decide')->middleware('permission:leave_year_end.manage')->where('year', '[0-9]{4}');
        Route::post('{year}/close', 'close')->middleware('permission:leave_year_end.manage')->where('year', '[0-9]{4}');
        Route::post('{year}/reopen', 'reopen')->middleware('permission:leave_year_end.manage')->where('year', '[0-9]{4}');
        Route::post('decisions/{id}/approve', 'approve')->middleware('permission:leave_year_end.approve')->whereUuid('id');
        Route::post('decisions/{id}/refuse', 'refuse')->middleware('permission:leave_year_end.approve')->whereUuid('id');
    });

    // Date reminders: HR's upcoming and overdue contract ends, probation ends and document expiries.
    Route::get('reminders', [ReminderController::class, 'index'])->middleware('permission:reminder.view');
});
