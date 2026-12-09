<?php

declare(strict_types=1);

namespace App\Modules\Pdf\Application\Types;

use App\Modules\Employees\Infrastructure\Eloquent\Employee;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use stdClass;

/** The offboarding case a resignation, clearance or end-of-service PDF is issued from, locked, with the employee's printed fields. */
final class OffboardingCase
{
    /**
     * @param  callable(stdClass): bool  $eligible  false answers 404, as for a subject of another type
     * @return array{stdClass, string, array<string, mixed>} the case, the employee id, and name_ar, name_en, code, gender, national_id, department
     */
    public static function load(string $subjectId, callable $eligible): array
    {
        $case = DB::table('employee_offboardings')->where('id', $subjectId)->whereNull('deleted_at')->lockForUpdate()->first();
        if ($case === null || ! $eligible($case)) {
            throw new ModelNotFoundException;
        }
        $employeeId = (string) $case->employee_id;
        $columns = ['name_ar', 'name_en', 'code', 'gender', 'national_id', 'department'];
        $employee = Employee::query()->withTrashed()->findOrFail($employeeId, $columns)->toArray();

        return [$case, $employeeId, array_intersect_key($employee, array_flip($columns))];
    }
}
