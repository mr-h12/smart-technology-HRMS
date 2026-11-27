<?php

declare(strict_types=1);

namespace App\Modules\Pdf\Application\Types;

use App\Modules\Employees\Application\EmployeeService;
use App\Modules\Employees\Domain\EffectiveDated;
use App\Modules\Employees\Infrastructure\Eloquent\Employee;
use App\Modules\Pdf\Infrastructure\FilePdfAssets;
use App\Support\Database\ConcurrencyConflict;
use App\Support\Localization\ArabicFormDate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use stdClass;

final class AdvanceRequestPdf implements PdfDocument
{
    /**
     * Printable limits by snapshot key (option A), measured with the smoke's `long` case: every value at its limit keeps both copies
     * on one A4 page with a line of room. The record values are below their columns' 255, so snapshot() refuses a longer one.
     */
    public const LIMITS = ['name_ar' => 80, 'department' => 83, 'job_title' => 71, 'reason' => 258, 'finance_remarks' => 175];

    public function __construct(private readonly EmployeeService $employees) {}

    public function rules(): array
    {
        return [
            'job_title' => ['required', 'string', 'max:'.self::LIMITS['job_title']],
            'reason' => ['required', 'string', 'max:'.self::LIMITS['reason']],
            'repayment_method' => ['required', 'in:receipts,cash,salary_deduction'],
            'previous_advance' => ['nullable', 'boolean'],
            'finance_remarks' => ['nullable', 'string', 'max:'.self::LIMITS['finance_remarks']],
            'paper_decision_date' => ['missing'],
        ];
    }

    public function normalise(array $fields): array
    {
        return [...$fields, 'previous_advance' => isset($fields['previous_advance']) ? (bool) $fields['previous_advance'] : null, 'finance_remarks' => $fields['finance_remarks'] ?? ''];
    }

    /**
     * A caller without pay gets the copy without the salary, which then is never read (not read and dropped). Reach is judged on the
     * request's date, so a site manager's PDF of a past site day still works after the worker moved.
     */
    public function snapshot(string $subjectId, array $fields, ?string $scope, bool $showsPay): array
    {
        $request = DB::table('attendance_requests')->where(['id' => $subjectId, 'type' => 'advance'])->whereNull('deleted_at')
            ->lockForUpdate()->first() ?? throw new ModelNotFoundException;
        $employeeId = (string) $request->employee_id;
        $date = (string) $request->date;
        if ($scope !== null && ! $this->employees->isManagedBy($employeeId, $scope, $date)) {
            throw new ModelNotFoundException;
        }
        $employee = $showsPay ? $this->employees->show($employeeId)
            : Employee::query()->findOrFail($employeeId, ['name_ar', 'name_en', 'code', 'department', 'gender', 'hire_date'])->toArray();
        // A record value is typed in the employee's record, so it is refused here; HR shortens the record.
        foreach (['name_ar', 'department'] as $field) {
            if (mb_strlen((string) $employee[$field]) > self::LIMITS[$field]) {
                throw ValidationException::withMessages([$field => __('errors.form_value_too_long', ['attribute' => __("validation.attributes.{$field}"), 'max' => self::LIMITS[$field]])]);
            }
        }

        return [$employeeId, [
            ...array_intersect_key($employee, array_flip(['name_ar', 'name_en', 'code', 'department', 'gender'])),
            ...$fields,
            'shows_pay' => $showsPay,
            'hire_date' => $employee['hire_date'],
            'amount' => (string) $request->amount,
            ...($showsPay ? ['salary' => EffectiveDated::at($employee['pay_changes'], $date)['salary'] ?? null] : []),
            'advance_request_id' => $subjectId, 'request_date' => $date,
        ]];
    }

    public function subjectColumn(): string
    {
        return 'snapshot->advance_request_id';
    }

    /**
     * The view prints the salary row when the key `salary` exists. A snapshot whose copy flag (missing counted as true) says otherwise
     * is refused, so the job fails and nothing prints.
     */
    public function view(array $snapshot): array
    {
        if (($snapshot['shows_pay'] ?? true) !== array_key_exists('salary', $snapshot)) {
            throw new RuntimeException('The advance snapshot\'s copy markers disagree.');
        }

        return ['pdf.advance-request', [
            'title' => 'طلب سلفة',
            'logo' => FilePdfAssets::asset('letterhead/logo.png', 'image/png'),
            'requestDate' => ArabicFormDate::onDay($snapshot['request_date']),
            'hireDate' => $snapshot['hire_date'] === null ? null : ArabicFormDate::onDay($snapshot['hire_date']),
            'amount' => bcround($snapshot['amount'], 2),
            'salary' => ($snapshot['salary'] ?? null) === null ? null : bcround($snapshot['salary'], 2),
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
