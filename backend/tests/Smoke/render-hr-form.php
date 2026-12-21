<?php

declare(strict_types=1);

use App\Modules\Employees\Application\EmployeeService;
use App\Modules\Identity\Infrastructure\Eloquent\Role;
use App\Modules\Identity\Infrastructure\Eloquent\User;
use App\Modules\Leave\Application\LeaveRequests;
use App\Modules\Payroll\Domain\Component;
use App\Modules\Pdf\Application\PayslipBundle;
use App\Modules\Pdf\Application\PdfExports;
use App\Modules\Pdf\Application\RenderPdf;
use App\Modules\Pdf\Application\SignatureImages;
use App\Modules\Pdf\Application\Types\AdvanceRequestPdf;
use App\Modules\Pdf\Application\Types\ExperienceCertificatePdf;
use App\Modules\Pdf\Application\Types\LeaveRequestPdf;
use App\Modules\Pdf\Application\Types\OvertimeRequestPdf;
use App\Modules\Pdf\Application\Types\PayslipPdf;
use App\Modules\Pdf\Domain\Contracts\PdfRendererInterface;
use App\Modules\Pdf\Domain\PdfType;
use App\Modules\Sites\Infrastructure\Eloquent\Site;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// Every entry is merged over DEFAULTS. The values, dates and national IDs are those of the approved renders (leave on 55aebe3,
// certificate on 1c247fd), so a case's PDFs can be compared with its approved twin; serials match because each case runs in a
// fresh database. A case without an approved twin says 'twin' => false: with HRMS_SMOKE_GOLDENS set, every other case must have one.
const DEFAULTS = [
    'twin' => true, 'gender' => 'female', 'kind' => 'annual', 'archived' => false, 'escalate' => false, 'national_id' => '12345678901234', 'today' => '2026-11-17', 'long' => null,
    'hired' => '2022-01-01', 'type' => 'office', 'salary' => '9000', 'amount' => '250.5', 'code' => null, 'minutes' => 95,
    'values' => [
        'name_ar' => 'سارة مثال للاختبار', 'department' => 'اختبار', 'reason' => 'سبب تجريبي', 'job_title' => 'مهندسة اختبار',
        'notification_method' => 'الهاتف', 'manager_opinion' => 'رأي تجريبي', 'substitute' => 'بديل تجريبي',
        'repayment_method' => 'cash', 'previous_advance' => false, 'finance_remarks' => 'Synthetic finance remarks',
    ],
];
const MALE = ['name_ar' => 'أحمد مثال للاختبار', 'job_title' => 'مهندس اختبار'];
const CASES = [
    'leave-request' => [
        'female' => [],
        'male' => ['gender' => 'male', 'values' => MALE],
        'casual' => ['kind' => 'casual'],
        'unpaid' => ['kind' => 'unpaid'],
        'sick' => ['twin' => false, 'kind' => 'sick'],
        // HR escalates, the CEO decides and signs: the signature stands on the company manager's line.
        'escalate' => ['escalate' => true],
        // Long values that each still fit their line, so the copy prints at 16 pt.
        'everyday' => ['values' => ['name_ar' => 'سارة عبد الرحمن محمود عبد العزيز', 'job_title' => 'مدير إدارة الموارد البشرية', 'substitute' => 'محمود عبد الرحمن محمد السيدي']],
        'empty' => ['twin' => false, 'values' => ['department' => null, 'notification_method' => '', 'manager_opinion' => '', 'substitute' => '']],
        // The three values followed by a leader grow by one narrow letter per case: twelve value ends across one dot pitch.
        'leader-1' => ['twin' => false, 'values' => ['job_title' => 'مهندسة اختبار ا', 'department' => 'اختبار ا', 'notification_method' => 'الهاتف ا']],
        'leader-2' => ['twin' => false, 'values' => ['job_title' => 'مهندسة اختبار اا', 'department' => 'اختبار اا', 'notification_method' => 'الهاتف اا']],
        'leader-3' => ['twin' => false, 'values' => ['job_title' => 'مهندسة اختبار ااا', 'department' => 'اختبار ااا', 'notification_method' => 'الهاتف ااا']],
        'leader-4' => ['twin' => false, 'values' => ['job_title' => 'مهندسة اختبار اااا', 'department' => 'اختبار اااا', 'notification_method' => 'الهاتف اااا']],
        // Each run cuts every value from its pattern to its printable limit times the run's share (Latin, digits, brackets); a -wrap
        // run's reason is short repeated words, which wrap to more lines.
        'long' => ['gender' => 'male', 'long' => [
            'name_ar' => 'أحمد عبد الرحمن محمود مثال للاختبار ', 'department' => 'إدارة المشروعات والتشغيل (Site 2) ',
            'reason' => 'ظروف عائلية تتطلب السفر إلى القاهرة (Cairo 2026) لإنهاء إجراءات رسمية ', 'wrap' => 'ظروف مرضية ',
            'job_title' => 'QA/QC Engineer (Site) مهندس جودة ', 'notification_method' => 'Tel:01001234567/واتساب_الموظف',
            'manager_opinion' => 'لا مانع بشرط تسليم الأعمال الجارية (Report 12) ', 'substitute' => 'محمود علي حسن (Site Engineer) ',
        ]],
    ],
    'experience-certificate' => [
        'female' => ['national_id' => '68014522315405', 'today' => '2026-11-18'],
        'male' => ['gender' => 'male', 'values' => MALE, 'national_id' => '26569523878298', 'today' => '2026-11-18'],
        'archived-female' => ['archived' => true, 'national_id' => '67247010871558', 'today' => '2026-11-18'],
        'archived-male' => ['gender' => 'male', 'values' => MALE, 'archived' => true, 'national_id' => '94782826867964', 'today' => '2026-11-18'],
        // A run per size step, in one database in the approved order, each with its approved national ID. The name leads with one
        // unbroken token of 60 «ص» (a [lead, pattern] pair), and the long service starts in 2010.
        'long' => ['gender' => 'male', 'hired' => '2010-03-01', 'today' => '2026-11-18',
            'national_id' => ['0.25' => '59390832739947', '0.6' => '75742786499134', '1' => '21823199372246'], 'long' => [
                'name_ar' => ['صصصصصصصصصصصصصصصصصصصصصصصصصصصصصصصصصصصصصصصصصصصصصصصصصصصصصصصصصصصص ', 'أحمد عبد الرحمن محمود مثال للاختبار '],
                'department' => 'إدارة المشروعات والتشغيل (Site 2) ', 'job_title' => 'QA/QC Engineer (Site) مهندس جودة ',
            ]],
        // The name's last word wraps by under 7 pt, so it would stand on the first line beside «المسمى» without the pair's gutter;
        // the national ID beside it is always 14 digits.
        'halves-full' => ['twin' => false, 'today' => '2026-11-18', 'values' => ['name_ar' => 'سارة عبد الرحمن محمود عبد العزيز إبراهيم محمود']],
    ],
    'overtime-request' => [
        'female' => [],
        'male' => ['gender' => 'male', 'values' => MALE],
        'empty' => ['values' => ['department' => null]],
        // Every value at its printable limit, the name and the department at their columns' 255, the duration with the most words
        // (61 minutes, «ساعة واحدة ودقيقة واحدة») and the largest code.
        'long' => ['gender' => 'male', 'values' => MALE, 'minutes' => 61, 'code' => 2147483647, 'long' => [
            'name_ar' => 'أحمد عبد الرحمن محمود مثال للاختبار ', 'department' => 'إدارة المشروعات والتشغيل (Site 2) ',
            'job_title' => 'QA/QC Engineer (Site) مهندس جودة ', 'reason' => 'ظروف عائلية تتطلب السفر إلى القاهرة (Cairo 2026) لإنهاء إجراءات رسمية ',
        ]],
    ],
    // Two runs of one request: HR's copy (hr) and the copy without the salary of a site manager of the worker's home site (manager).
    'advance-request' => [
        'female' => ['type' => 'permanent_worker'],
        'male' => ['type' => 'permanent_worker', 'gender' => 'male', 'values' => MALE],
        'day-laborer' => ['type' => 'day_laborer'],
        'empty' => ['type' => 'permanent_worker', 'hired' => null,
            'values' => ['department' => null, 'previous_advance' => null, 'finance_remarks' => '']],
        // Every value at its printable limit, the widest amount and salary of a money column, and the largest code.
        'long' => ['type' => 'permanent_worker', 'gender' => 'male', 'values' => MALE,
            'salary' => '888888888888.88', 'amount' => '999999999999.99', 'code' => 2147483647, 'long' => [
                'name_ar' => 'أحمد عبد الرحمن محمود مثال للاختبار ', 'department' => 'إدارة المشروعات والتشغيل (Site 2) ',
                'job_title' => 'QA/QC Engineer (Site) مهندس جودة ', 'reason' => 'ظروف عائلية تتطلب السفر إلى القاهرة (Cairo 2026) لإنهاء إجراءات رسمية ',
                'finance_remarks' => 'لا مانع بشرط تسليم الأعمال الجارية (Report 12) ',
            ]],
    ],
    // The payslip is rendered from a synthetic snapshot line (the issuer, and the approved period behind it, are PHPUnit's): 'pay' is the
    // employee's pay method, 'paid' the one payment of the period ('bank_transfer', 'cash' or none), 'extras' the non-zero extra rows.
    'payslip' => [
        'office' => ['twin' => false, 'type' => 'office', 'gender' => 'male', 'values' => MALE, 'pay' => 'bank', 'paid' => null],
        'engineer' => ['twin' => false, 'type' => 'engineer', 'gender' => 'male', 'values' => MALE, 'pay' => 'cash', 'paid' => null, 'extras' => ['bonus' => '75.5', 'income_tax' => '12.25']],
        'permanent-worker' => ['twin' => false, 'type' => 'permanent_worker', 'gender' => 'male', 'values' => MALE, 'pay' => 'cash', 'paid' => 'cash'],
        'female' => ['twin' => false, 'type' => 'engineer', 'pay' => 'bank', 'paid' => 'bank_transfer'],
        'unpaid-bank' => ['twin' => false, 'type' => 'office', 'pay' => 'bank', 'paid' => null],
        'unpaid-cash' => ['twin' => false, 'type' => 'office', 'pay' => 'cash', 'paid' => null],
        'paid-bank' => ['twin' => false, 'type' => 'office', 'pay' => 'bank', 'paid' => 'bank_transfer'],
        'paid-cash' => ['twin' => false, 'type' => 'office', 'pay' => 'cash', 'paid' => 'cash'],
        // The longest values: a 255-character name and bank account, 12 non-zero extra rows, both payment lines.
        'long' => ['twin' => false, 'type' => 'engineer', 'gender' => 'male', 'pay' => 'bank', 'paid' => 'both', 'longest' => true, 'values' => ['name_ar' => 'أحمد عبد الرحمن محمود مثال للاختبار '],
            'extras' => ['travel' => '12.34', 'wages' => '12.34', 'allowance' => '12.34', 'tower' => '12.34', 'bonus' => '12.34', 'unpaid_leave' => '12.34', 'sick_cut' => '12.34',
                'not_employed' => '12.34', 'deduction' => '12.34', 'negligence' => '12.34', 'insurance_employee' => '12.34', 'income_tax' => '12.34']],
    ],
    // The combined payslip PDF: 'rows' payslips (every other one female) through the bundle's own HTML and the real renderer with its 240 s timeout.
    'payslip-bundle' => ['bundle' => ['twin' => false, 'rows' => 3], 'bundle60' => ['twin' => false, 'rows' => 60]],
];

$form = getenv('HRMS_SMOKE_FORM') ?: 'experience-certificate';
$caseName = getenv('HRMS_SMOKE_CASE') ?: 'female';
$entry = CASES[$form][$caseName] ?? null;
if ($entry === null) {
    fwrite(STDERR, "Unknown case: {$form} {$caseName}\n");
    exit(1);
}
$case = [...DEFAULTS, ...$entry, 'values' => [...DEFAULTS['values'], ...$entry['values'] ?? []]];
$values = $case['values'];
$run = getenv('HRMS_SMOKE_RUN') ?: '.';
$leave = $form === 'leave-request';
$advance = $form === 'advance-request';
$overtime = $form === 'overtime-request';
$payslip = $form === 'payslip';
if ($case['long'] !== null && ($run !== '.' || $overtime)) {
    // A request form's runs are its copies, each at share 1; the overtime has one run, the case's folder.
    $share = $advance || $overtime ? 1.0 : (float) str_replace('-wrap', '', $run);
    $patterns = [...$case['long'], ...(str_ends_with($run, '-wrap') ? ['reason' => $case['long']['wrap']] : [])];
    $limits = match (true) {
        $advance => AdvanceRequestPdf::LIMITS,
        // The record values have no limit below their columns.
        $overtime => ['name_ar' => 255, 'department' => 255, ...OvertimeRequestPdf::LIMITS],
        $leave => LeaveRequestPdf::LIMITS,
        default => ExperienceCertificatePdf::LIMITS,
    };
    foreach ($limits as $key => $limit) {
        [$lead, $pattern] = is_array($patterns[$key]) ? $patterns[$key] : ['', $patterns[$key]];
        $value = mb_substr($lead.str_repeat($pattern, 40), 0, (int) floor($limit * $share));
        // The approved certificate runs were trimmed, as the API trims what it stores; the approved leave runs were not.
        $values[$key] = $leave ? $value : rtrim($value);
    }
}
Carbon::setTestNow(Carbon::parse((getenv('HRMS_SMOKE_TODAY') ?: $case['today']).' 12:00', 'Africa/Cairo'));
$ceo = fn (): User => User::firstOrCreate(['email' => 'ceo@synthetic.test'], ['name' => 'ceo', 'password' => Str::random(24), 'role_id' => Role::where('slug', 'ceo')->value('id'), 'is_active' => true]);
try {
    if ($argv[1] === 'rows') {
        echo $case['rows'];
    } elseif ($argv[1] === 'bundle') {
        // N employees with one payslip row each (consecutive serials), rendered as the job does; the seconds go to stderr.
        $hr = User::firstOrCreate(['email' => 'hr@synthetic.test'], ['name' => 'hr', 'password' => Str::random(24), 'role_id' => Role::where('slug', 'hr')->value('id'), 'is_active' => true]);
        $periodId = (string) Str::uuid7();
        DB::table('payroll_periods')->insert(['id' => $periodId, 'employee_type' => 'engineer', 'period_start' => '2026-10-26', 'period_end' => '2026-11-25',
            'state' => 'approved', 'version' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $finals = ['salary' => '9000', 'insured_basic' => '2700', 'incentives' => '6300', 'overtime' => '150.5', 'lateness' => '35.25', 'advances' => '500', 'absence' => '0', 'transport' => '300', 'outside' => '80'];
        $net = '0';
        foreach ($finals as $key => $value) {
            $net = bcadd($net, bcmul($value, (string) Component::from($key)->sign(), 6), 6);
        }
        $components = array_map(fn (string $v) => ['computed' => $v, 'override' => null, 'final' => $v], [...$finals, 'net' => $net]);
        for ($i = 1; $i <= $case['rows']; $i++) {
            $employee = app(EmployeeService::class)->create([
                'name_ar' => "موظف رقم {$i} للاختبار", 'gender' => $i % 2 ? 'male' : 'female', 'type' => 'engineer', 'effective_from' => '2022-01-01', 'hire_date' => '2022-01-01',
                'salary' => '9000', 'national_id' => (string) (12345678901234 + $i), 'insurance_no' => '7782'.$i, 'pay_method' => 'cash',
            ])['id'];
            [, $snapshot] = app(PayslipPdf::class)->snapshot($employee, [
                'line' => ['employee' => ['id' => $employee, 'code' => (string) $i], 'components' => $components],
                'period' => ['id' => $periodId, 'group' => 'engineer', 'start' => '2026-10-26', 'end' => '2026-11-25', 'number' => 1],
                'payments' => [], 'company_insurance_number' => '2836522',
            ], null, true);
            app(PdfExports::class)->storeUnsigned(PdfType::Payslip, $employee, $hr->id, (string) Str::uuid7(), $snapshot, null, $periodId, $i);
        }
        $html = app(PayslipBundle::class)->html(DB::table('hr_form_exports')->where('payroll_period_id', $periodId)->orderBy('serial_number')->get()->all());
        $started = microtime(true);
        echo app(PdfRendererInterface::class)->pdf($html, 240);
        fwrite(STDERR, sprintf("render_seconds=%.1f\n", microtime(true) - $started));
    } elseif ($argv[1] === 'runs') {
        // The runs of the case, each rendered into its own folder under the case's ("." is the case's folder itself). The long
        // runs are the top of every value-size step (the leave's 16 pt one is the longest reason it takes), in the approved order;
        // the leave's each have a -wrap copy.
        $shares = [LeaveRequestPdf::REASON_AT_16[1] / LeaveRequestPdf::LIMITS['reason'], ...array_column(LeaveRequestPdf::SIZES, 0)];
        echo match (true) {
            $advance => 'hr manager',
            $overtime, $payslip, $case['long'] === null => '.',
            $leave => implode(' ', array_merge(...array_map(fn (float $share): array => [$share, "{$share}-wrap"], $shares))),
            default => implode(' ', array_column(ExperienceCertificatePdf::SIZES, 0)),
        };
    } elseif ($argv[1] === 'twin') {
        echo $case['twin'] ? 'yes' : 'no';
    } elseif ($argv[1] === 'salary') {
        // The gender and the salary text HR's advance copy prints; the smoke requires both on hr and forbids them on manager.
        echo $case['gender'].' '.($case['type'] === 'day_laborer' ? 'غير متاح' : bcround($case['salary'], 2));
    } elseif ($argv[1] === 'setup' && $advance && $run === 'manager') {
        $request = DB::table('attendance_requests')->where('type', 'advance')->sole();
        $manager = User::where('email', 'manager@synthetic.test')->firstOrFail();
        [$row] = app(PdfExports::class)->create(PdfType::AdvanceRequest, $request->id, (string) Str::uuid7(),
            array_intersect_key($values, array_flip(['job_title', 'reason', 'repayment_method', 'previous_advance', 'finance_remarks'])), $manager, $manager->id);
        RenderPdf::dispatch($row->id);
        echo $row->id;
    } elseif ($argv[1] === 'setup') {
        $employee = app(EmployeeService::class)->create([
            'name_ar' => $values['name_ar'], 'gender' => $case['gender'], 'type' => $case['type'], 'effective_from' => $case['hired'] ?? '2022-01-01',
            'hire_date' => $case['hired'], ...($case['type'] === 'day_laborer' ? ['daily_wage' => '330'] : ['salary' => $case['salary']]),
            // The runs of one case share a database: a run takes its own approved ID, else the next ID (the leave prints none).
            'national_id' => is_array($case['national_id']) ? $case['national_id'][$run]
                : (string) ((int) $case['national_id'] + DB::table('employees')->count()), 'department' => $values['department'],
            ...($case['archived'] ? ['termination_date' => now('Africa/Cairo')->subMonth()->toDateString()] : []),
            ...($payslip ? ['insurance_no' => '77820297', 'pay_method' => $case['pay'], 'bank_account' => $case['pay'] === 'bank' ? ($case['longest'] ?? false ? str_repeat('1234567890', 25).'12345' : '101366820') : null] : []),
        ])['id'];
        // The service issues the code itself.
        if ($case['code'] !== null) {
            DB::table('employees')->where('id', $employee)->update(['code' => $case['code']]);
        }
        $hr = User::firstOrCreate(['email' => 'hr@synthetic.test'], ['name' => 'hr', 'password' => Str::random(24), 'role_id' => Role::where('slug', 'hr')->value('id'), 'is_active' => true]);
        if ($payslip) {
            $name = ($case['longest'] ?? false) ? rtrim(mb_substr(str_repeat($values['name_ar'], 40), 0, 255)) : $values['name_ar'];
            DB::table('employees')->where('id', $employee)->update(['name_ar' => $name]);
            $group = $case['type'];
            $monthly = $group !== 'office';
            [$start, $end] = $monthly ? ['2026-10-26', '2026-11-25'] : ['2026-11-01', '2026-11-30'];
            $periodId = (string) Str::uuid7();
            DB::table('payroll_periods')->insert(['id' => $periodId, 'employee_type' => $group, 'period_start' => $start, 'period_end' => $end,
                'state' => 'approved', 'version' => 1, 'created_at' => now(), 'updated_at' => now()]);
            // The net is the sum of the signed components, as the engines make it.
            $finals = ['salary' => '9000', 'insured_basic' => '2700', 'incentives' => '6300', 'overtime' => '150.5', 'lateness' => '35.25', 'advances' => '500', 'absence' => '0',
                ...($monthly ? ['transport' => '300', 'outside' => '80'] : ['travel' => '200', 'tower' => '120']), ...($case['extras'] ?? [])];
            $net = '0';
            foreach ($finals as $key => $value) {
                $net = bcadd($net, bcmul($value, (string) Component::from($key)->sign(), 6), 6);
            }
            $components = array_map(fn (string $v) => ['computed' => $v, 'override' => null, 'final' => $v], [...$finals, 'net' => $net]);
            $paid = $case['paid'] === 'both' ? ['bank_transfer', 'cash'] : array_filter([$case['paid']]);
            [, $snapshot] = app(PayslipPdf::class)->snapshot($employee, [
                'line' => ['employee' => ['id' => $employee, 'code' => '1'], 'components' => $components],
                'period' => ['id' => $periodId, 'group' => $group, 'start' => $start, 'end' => $end, 'number' => 1],
                'payments' => [$employee => array_map(fn (string $method, int $i) => ['method' => $method, 'paid_on' => '2026-12-0'.($i + 1)], array_values($paid), array_keys(array_values($paid)))],
                'company_insurance_number' => '2836522',
            ], null, true);
            $row = app(PdfExports::class)->storeUnsigned(PdfType::Payslip, $employee, $hr->id, (string) Str::uuid7(), $snapshot, null, $periodId);
        } elseif ($advance || $overtime) {
            $id = (string) Str::uuid7();
            $site = Site::create(['name_ar' => 'موقع تجريبي', 'kind' => 'work']);
            $requestedBy = $hr;
            if ($advance) {
                // The worker is homed on the site, in reach of its manager, who logged the advance as the site-day save does.
                app(EmployeeService::class)->assignSite($employee, ['site_id' => $site->id, 'effective_from' => '2022-01-01']);
                $requestedBy = User::create(['name' => 'manager', 'email' => 'manager@synthetic.test', 'password' => Str::random(24), 'role_id' => Role::where('slug', 'manager')->value('id'), 'is_active' => true]);
                DB::table('manager_sites')->insert(['manager_id' => $requestedBy->id, 'site_id' => $site->id]);
            }
            DB::table('attendance_requests')->insert(['id' => $id, 'employee_id' => $employee, 'site_id' => $site->id,
                'date' => now('Africa/Cairo')->toDateString(), 'type' => $advance ? 'advance' : 'overtime', 'requested_by' => $requestedBy->id,
                ...($advance ? ['amount' => $case['amount']] : ['minutes' => $case['minutes'], 'in_time' => '09:00', 'out_time' => '17:35'])]);
            [$row] = app(PdfExports::class)->create($advance ? PdfType::AdvanceRequest : PdfType::OvertimeRequest, $id, (string) Str::uuid7(),
                array_intersect_key($values, array_flip(['job_title', 'reason', ...($advance ? ['repayment_method', 'previous_advance', 'finance_remarks'] : [])])), $hr, null);
        } elseif ($leave) {
            // The migrations seed the annual, casual and unpaid leave day-types; the sick one comes from the sites seeder.
            Site::firstOrCreate(['kind' => 'leave', 'leave_code' => 'sick'], ['name_ar' => 'اجازة مرضي', 'active' => true]);
            $requests = app(LeaveRequests::class);
            $from = now('Africa/Cairo')->next('Monday')->toDateString();
            $request = $requests->submit(['employee_id' => $employee, 'kind' => $case['kind'], 'from_date' => $from, 'to_date' => $from, 'note' => $values['reason']], $hr->id, null);
            Auth::setUser($hr);
            if ($case['escalate']) {
                $request = $requests->escalate($request['id'], $request['version'], null, $hr);
                Auth::setUser($ceo());
                $requests->approve($request['id'], $request['version'], $ceo());
                Auth::setUser($hr);
            } else {
                $requests->approve($request['id'], $request['version'], $hr);
            }
            [$row] = app(PdfExports::class)->create(PdfType::LeaveRequest, $request['id'], (string) Str::uuid7(),
                array_intersect_key($values, array_flip(['job_title', 'notification_method', 'manager_opinion', 'substitute'])), $hr, null);
        } else {
            [$row] = app(PdfExports::class)->create(PdfType::ExperienceCertificate, $employee, (string) Str::uuid7(), ['job_title' => $values['job_title']], $hr, null);
        }
        RenderPdf::dispatch($row->id);
        echo $row->id;
    } elseif ($argv[1] === 'approve') {
        $decider = $leave && ! $case['escalate'] ? User::where('email', 'hr@synthetic.test')->firstOrFail() : $ceo();
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAADwAAAAUCAYAAADRA14pAAAA2klEQVR4nO1YwQ2DMAy0rUzBDt2nI3af7pA1UiHhqo1CsA/apKQnIfGIz3c5QwScUqKRIDQYhAZD+Faj6XJ9PjvxfmM6c8LTi9nWEK9wvTw1ebItN0CsCxGRvYyx2zCSUo9mTYYR4bWa1mMtiHCr6J6S3TSMjqTW1WqOTNnLEbYWIGY/iVIPTzjBSppjJtYjSu+tTT0oaVnjz4/MWFjH+ceDR7hHTK2+NuLo5uVcceF5M3z0G9krCuGw9okLb2hldm8d2oPnhPem1OPxswbWkf414Sj4/8eDzo0Hs4qzCU6LdigAAAAASUVORK5CYII=');
        $tmp = tempnam(sys_get_temp_dir(), 'sig');
        file_put_contents($tmp, $png);
        try {
            app(SignatureImages::class)->replace($decider->id, new UploadedFile($tmp, 'synthetic.png', 'image/png', null, true));
        } finally {
            unlink($tmp);
        }
        Auth::setUser($decider);
        $row = app(PdfExports::class)->approve($argv[2], $decider);
        RenderPdf::dispatch($row->id);
        echo $row->id;
    } elseif ($argv[1] === 'export') {
        $row = DB::table('hr_form_exports')->where('id', $argv[2])->firstOrFail();
        if ($row->status !== 'ready') {
            fwrite(STDERR, "PDF state: {$row->status}\n");
            exit(2);
        }
        $pdf = Storage::disk('local')->get($row->storage_path);
        if (! str_starts_with($pdf, '%PDF-') || hash('sha256', $pdf) !== $row->sha256 || strlen($pdf) !== $row->size_bytes) {
            exit(3);
        }
        echo $pdf;
    } else {
        throw new InvalidArgumentException('Expected runs, twin, salary, setup, approve or export.');
    }

} catch (Throwable $e) {
    fwrite(STDERR, get_class($e).': '.$e->getMessage().PHP_EOL);
    exit(1);
}
