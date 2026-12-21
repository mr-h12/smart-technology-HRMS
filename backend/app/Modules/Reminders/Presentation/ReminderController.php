<?php

declare(strict_types=1);

namespace App\Modules\Reminders\Presentation;

use App\Modules\Employees\Application\EmployeeRoster;
use App\Modules\Reminders\Application\DateReminders;
use App\Support\Http\ApiEnvelope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** HR's upcoming-dates list (reminder.view.all, checked on the route): {due, overdue}, each row naming its employee. */
final class ReminderController
{
    public function __construct(private readonly DateReminders $reminders, private readonly EmployeeRoster $roster) {}

    public function index(Request $request): JsonResponse
    {
        $today = now('Africa/Cairo')->toDateString();
        $due = $this->reminders->due($today);
        $overdue = $this->reminders->overdue($today);
        $names = $this->roster->names(array_values(array_unique(array_column([...$due, ...$overdue], 'employee_id'))));
        $named = fn (array $rows) => array_map(function (array $r) use ($names): array {
            $employee = $names[$r['employee_id']];
            unset($r['employee_id']);

            return [...$r, 'employee' => $employee];
        }, $rows);

        return ApiEnvelope::single($request, ['due' => $named($due), 'overdue' => $named($overdue)]);
    }
}
