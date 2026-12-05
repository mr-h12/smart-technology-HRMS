<?php

declare(strict_types=1);

namespace App\Modules\Pdf\Application\Types;

use App\Modules\Employees\Application\EmployeeService;
use App\Modules\Employees\Infrastructure\Eloquent\Employee;
use App\Modules\Pdf\Infrastructure\FilePdfAssets;
use App\Support\Database\ConcurrencyConflict;
use App\Support\Localization\ArabicFormDate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * The company's «إذن تأخير» (docs/templates/إذن تأخير.docx) as a letter in the framed style, layout approved by the owner on
 * 2026-12-04: every value comes from the late permission (its window, minutes, date and reason) and the employee; HR or the site
 * manager types only the job title. Addressed to HR's manager (answer 5أ). «المدير المسئول» is the site manager who asked for it, or
 * the employee's department manager when HR recorded it (4أ).
 */
final class LatePermissionPdf implements PdfDocument
{
    /** Printable limits by snapshot key, measured at their limit with the longest duration: the page stays one A4 page. */
    public const LIMITS = ['job_title' => 120];

    public function __construct(private readonly EmployeeService $employees) {}

    public function rules(): array
    {
        return [
            'job_title' => ['required', 'string', 'max:'.self::LIMITS['job_title']],
            'paper_decision_date' => ['missing'],
        ];
    }

    public function normalise(array $fields): array
    {
        return $fields;
    }

    public function snapshot(string $subjectId, array $fields, ?string $scope, bool $showsPay): array
    {
        $request = DB::table('attendance_requests')->where(['id' => $subjectId, 'type' => 'late'])->whereNull('deleted_at')
            ->lockForUpdate()->first() ?? throw new ModelNotFoundException;
        $employeeId = (string) $request->employee_id;
        // the site manager's reach on the permission's date, as the advance (own scope, answer 3أ)
        if ($scope !== null && ! $this->employees->isManagedBy($employeeId, $scope, (string) $request->date)) {
            throw new ModelNotFoundException;
        }
        // the letter's own fields only, read directly: a site manager's employee view leaves out the gender the wording needs
        $employee = Employee::query()->findOrFail($employeeId, ['name_ar', 'name_en', 'code', 'gender'])->toArray();
        // HR's own permission is decided by its recorder at once; any other was asked for by the site manager
        $byManager = $request->decided_by === null || $request->decided_by !== $request->requested_by;
        $manager = $byManager
            ? DB::table('users')->where('id', $request->requested_by)->value('name')
            : ($this->employees->show($employeeId)['current_manager']['name'] ?? null);

        return [$employeeId, [
            ...array_intersect_key($employee, array_flip(['name_ar', 'name_en', 'code', 'gender'])),
            ...$fields,
            'manager' => $manager,
            'from_time' => substr((string) $request->in_time, 0, 5),
            'to_time' => substr((string) $request->out_time, 0, 5),
            'minutes' => (int) $request->minutes,
            'reason' => $request->reason,
            'written_on' => Carbon::parse((string) $request->created_at)->setTimezone('Africa/Cairo')->toDateString(),
            'late_permission_id' => $subjectId, 'request_date' => (string) $request->date,
        ]];
    }

    public function subjectColumn(): string
    {
        return 'snapshot->late_permission_id';
    }

    public function view(array $snapshot): array
    {
        return ['pdf.late-permission', [
            'title' => 'إذن تأخير',
            'logo' => FilePdfAssets::asset('letterhead/logo.png', 'image/png'),
            'addressee' => 'السيد/ مدير الموارد البشرية',
            'duration' => self::duration($snapshot['minutes']),
            'day' => ArabicFormDate::onDay($snapshot['request_date']),
            'written' => ArabicFormDate::onDay($snapshot['written_on']),
            'from' => $snapshot['from_time'],
            'to' => $snapshot['to_time'],
        ]];
    }

    /**
     * The window's length as the paper words it, «ساعتين», in the approved draft's style: «ساعة ونصف», «ساعتين وربع», «45 دقيقة».
     */
    public static function duration(int $minutes): string
    {
        [$h, $m] = [intdiv($minutes, 60), $minutes % 60];
        $hours = match (true) {
            $h === 0 => '',
            $h === 1 => 'ساعة',
            $h === 2 => 'ساعتين',
            $h <= 10 => "{$h} ساعات",
            default => "{$h} ساعة",
        };
        $rest = match (true) {
            $m === 0 => '',
            $h > 0 && $m === 30 => 'نصف',
            $h > 0 && $m === 15 => 'ربع',
            $m === 1 => 'دقيقة واحدة',
            $m === 2 => 'دقيقتين',
            $m <= 10 => "{$m} دقائق",
            default => "{$m} دقيقة",
        };

        return implode(' و', array_filter([$hours, $rest], fn (string $part) => $part !== ''));
    }

    /** Never signed. */
    public function approval(stdClass $export, Authenticatable $actor, bool $lock): ?string
    {
        throw new ConcurrencyConflict;
    }

    /** Never signed. */
    public function signable(Builder $exports, Authenticatable $actor): Builder
    {
        return $exports->whereRaw('false');
    }
}
