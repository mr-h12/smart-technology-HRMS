<?php

declare(strict_types=1);

namespace App\Modules\Pdf\Application\Types;

use App\Modules\Employees\Infrastructure\Eloquent\Employee;
use App\Modules\Pdf\Infrastructure\FilePdfAssets;
use App\Support\Database\ConcurrencyConflict;
use App\Support\Localization\ArabicFormDate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * The company's «نموذج انذار» (docs/templates/نموذج انذار.docx): the warning's day and HR's text, addressed to the employee with
 * their department; HR types only the job title. Masculine or feminine wording from the employee's gender.
 */
final class WarningPdf implements PdfDocument
{
    public const LIMITS = ['job_title' => 80];

    public function rules(): array
    {
        return ['job_title' => ['required', 'string', 'max:'.self::LIMITS['job_title']], 'paper_decision_date' => ['missing']];
    }

    public function normalise(array $fields): array
    {
        return $fields;
    }

    public function snapshot(string $subjectId, array $fields, ?string $scope, bool $showsPay): array
    {
        $w = DB::table('employee_warnings')->where('id', $subjectId)->whereNull('deleted_at')->lockForUpdate()->first() ?? throw new ModelNotFoundException;
        $employeeId = (string) $w->employee_id;
        $employee = Employee::query()->withTrashed()->findOrFail($employeeId, ['name_ar', 'name_en', 'code', 'gender', 'department'])->toArray();

        return [$employeeId, [
            ...array_intersect_key($employee, array_flip(['name_ar', 'name_en', 'code', 'gender', 'department'])),
            ...$fields,
            'warning_id' => $subjectId,
            'issued_on' => (string) $w->issued_on,
            'body' => (string) $w->body,
        ]];
    }

    public function subjectColumn(): string
    {
        return 'snapshot->warning_id';
    }

    public function view(array $snapshot): array
    {
        return ['pdf.warning', [
            'title' => 'نموذج انذار',
            'logo' => FilePdfAssets::asset('letterhead/logo.png', 'image/png'),
            'day' => ArabicFormDate::onDay($snapshot['issued_on']),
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
