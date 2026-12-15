<?php

declare(strict_types=1);

namespace App\Modules\Pdf\Presentation;

use App\Modules\Attendance\Application\AttendanceGrid;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Identity\Presentation\RequestScope;
use App\Modules\Pdf\Application\PdfExports;
use App\Modules\Pdf\Domain\PdfType;
use App\Support\Http\ApiEnvelope;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** The printable attendance of one employee in one payroll period (E1, #170): any group, any period state, no money. */
final class AttendanceSheetController
{
    public function __construct(private readonly PdfExports $exports, private readonly AttendanceGrid $grid, private readonly ExportRows $presenter) {}

    public function store(Request $request, string $group, string $periodStart, string $employee): JsonResponse
    {
        Validator::make(['group' => $group], ['group' => [Rule::enum(EmployeeType::class)]])->validate();
        $p = $this->grid->periodAt(EmployeeType::from($group), $periodStart);
        $key = $request->validate(['idempotency_key' => ['required', 'uuid']])['idempotency_key'];
        $actor = $request->user() ?? throw new AuthenticationException;
        [$row, $made] = $this->exports->create(PdfType::AttendanceSheet, $employee, $key, ['group' => $p->group->value, 'period_start' => $p->start], $actor,
            RequestScope::narrowestOwnerId($request, 'hr_forms.generate', 'payroll.view'));

        return ApiEnvelope::single($request, $made ? $this->presenter->queued($row, $actor) : $this->presenter->row($row, $actor), 202);
    }
}
