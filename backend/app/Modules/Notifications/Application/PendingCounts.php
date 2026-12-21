<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Application;

use App\Modules\Attendance\Application\AttendanceRequests;
use App\Modules\Employees\Application\DayCrew;
use App\Modules\Identity\Application\Rbac\AuthorizeAction;
use App\Modules\Identity\Domain\Rbac\Scope;
use App\Modules\Leave\Application\LeaveRequests;
use App\Modules\Performance\Application\PerformanceReviews;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * The requests waiting on the reader's decision, counted now by each module's own pending definition. A kind appears only when the reader holds the permission
 * that decides it, the one its screen's route asks for: leave.decide (pending) and leave.decide_escalated (escalated), both `all`; attendance_request.decide
 * (`all`, as its list requires); employee.approve_wage; performance.manage (`all`) for the submitted reviews. No fare kind: site managers stopped sending fare requests (owner, 2026-12-15). A site manager holds none of them, so gets no key.
 */
final class PendingCounts
{
    public function __construct(
        private readonly AuthorizeAction $authorize,
        private readonly LeaveRequests $leave,
        private readonly DayCrew $wages,
        private readonly AttendanceRequests $attendance,
        private readonly PerformanceReviews $performance,
    ) {}

    /** @return array<string, int> any of leave, wage_proposals, attendance_requests, performance_reviews */
    public function for(Authenticatable $reader): array
    {
        $all = fn (string $ability): bool => $this->authorize->decide($reader, $ability)->allows(Scope::All);
        $counts = [];
        $pending = $all('leave.decide');
        $escalated = $all('leave.decide_escalated');
        if ($pending || $escalated) {
            $counts['leave'] = $this->leave->awaitingCount($pending, $escalated);
        }
        if ($this->authorize->decide($reader, 'employee.approve_wage')->granted()) {
            $counts['wage_proposals'] = $this->wages->pendingCount();
        }
        if ($all('attendance_request.decide')) {
            $counts['attendance_requests'] = $this->attendance->pendingCount();
        }
        if ($all('performance.manage')) {
            $counts['performance_reviews'] = $this->performance->pendingCount();
        }

        return $counts;
    }
}
