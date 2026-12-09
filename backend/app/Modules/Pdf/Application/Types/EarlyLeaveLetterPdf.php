<?php

declare(strict_types=1);

namespace App\Modules\Pdf\Application\Types;

use App\Modules\Employees\Infrastructure\Eloquent\Employee;

/**
 * The company's «طلب انصراف باكراً» (docs/templates/طلب أنصراف باكرا.docx) as the second paper of the one-day early-leave permission
 * (owner 2026-12-09: a permission for one day, as the late one, never a standing change of hours). The paper's request is worded for
 * that day and window; the employee's department is added from the record. Every other value, the employee's drawn signature
 * included, is the «إذن انصراف»'s. HR or the site manager types only the job title.
 */
final class EarlyLeaveLetterPdf extends EarlyLeavePermissionPdf
{
    protected const TITLE = 'طلب انصراف باكراً';

    protected const VIEW = 'pdf.early-leave-letter';

    public function snapshot(string $subjectId, array $fields, ?string $scope, bool $showsPay): array
    {
        [$employeeId, $snapshot] = parent::snapshot($subjectId, $fields, $scope, $showsPay);

        return [$employeeId, [...$snapshot, 'department' => Employee::query()->withTrashed()->whereKey($employeeId)->value('department')]];
    }
}
