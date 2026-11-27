<?php

declare(strict_types=1);

namespace App\Modules\Pdf\Application\Types;

use App\Modules\Employees\Application\EmployeeService;
use App\Modules\Pdf\Infrastructure\FilePdfAssets;
use App\Support\Database\ConcurrencyConflict;
use App\Support\Localization\ArabicFormDate;
use App\Support\Localization\ArabicServiceDuration;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

final class OvertimeRequestPdf implements PdfDocument
{
    /**
     * Printable limits by snapshot key (option A), measured with the smoke's `long` case: every value at its limit, the name and the
     * department at their columns' 255 and the widest duration keep the page on one A4 page with a line of room.
     */
    public const LIMITS = ['job_title' => 160, 'reason' => 300];

    public function __construct(private readonly EmployeeService $employees) {}

    public function rules(): array
    {
        return [
            'job_title' => ['required', 'string', 'max:'.self::LIMITS['job_title']],
            'reason' => ['required', 'string', 'max:'.self::LIMITS['reason']],
            'paper_decision_date' => ['missing'],
        ];
    }

    public function normalise(array $fields): array
    {
        return $fields;
    }

    public function snapshot(string $subjectId, array $fields, ?string $scope, bool $showsPay): array
    {
        $request = DB::table('attendance_requests')->where(['id' => $subjectId, 'type' => 'overtime'])->whereNull('deleted_at')
            ->lockForUpdate()->first() ?? throw new ModelNotFoundException;
        $employeeId = (string) $request->employee_id;
        if ($scope !== null && ! $this->employees->isManagedBy($employeeId, $scope)) {
            throw new ModelNotFoundException;
        }
        $employee = $this->employees->show($employeeId, $scope);

        return [$employeeId, [
            ...array_intersect_key($employee, array_flip(['name_ar', 'name_en', 'code', 'department', 'gender'])),
            ...$fields,
            'checkout_time' => (string) $request->out_time,
            'minutes' => (int) $request->minutes,
            'overtime_request_id' => $subjectId, 'request_date' => (string) $request->date,
        ]];
    }

    public function subjectColumn(): string
    {
        return 'snapshot->overtime_request_id';
    }

    public function view(array $snapshot): array
    {
        return ['pdf.overtime-request', [
            'title' => 'طلب عمل إضافي',
            'logo' => FilePdfAssets::asset('letterhead/logo.png', 'image/png'),
            'workDate' => ArabicFormDate::onDay($snapshot['request_date']),
            'checkout' => substr($snapshot['checkout_time'], 0, 5),
            'duration' => ArabicServiceDuration::hoursAndMinutes($snapshot['minutes']),
        ]];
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
