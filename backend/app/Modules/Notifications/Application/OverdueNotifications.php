<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Application;

use App\Modules\Attendance\Application\AttendanceRequests;
use App\Modules\Attendance\Application\OfficialHolidays;
use App\Modules\Employees\Application\DayCrew;
use App\Modules\Leave\Application\LeaveRequests;
use App\Modules\Leave\Application\LeaveYearEnds;
use App\Modules\Notifications\Domain\NotificationCategories;
use App\Modules\Notifications\Infrastructure\Eloquent\Notification;
use App\Modules\Payroll\Application\AdvanceLedger;
use App\Modules\Payroll\Application\PayrollClose;
use App\Modules\Settings\Application\BusinessRules;
use Illuminate\Support\Carbon;

/**
 * The reader's overdue notifications «متأخر», computed when read (design 2026-12-15): a request still waiting on its decision more than
 * `notification_overdue_working_days` working days after the notice arrived, a cash installment still unpaid after its due date, and a
 * contract, probation or document reminder whose date passed while it is unread. Working days leave out the office weekly off and official holidays.
 */
final class OverdueNotifications
{
    /** Each waiting-request type, and how its still-waiting ids are found. */
    private const WAITING = ['leave_requested', 'leave_escalated', 'leave_cashout_requested', 'attendance_request_created', 'wage_proposed', 'payroll_closed'];

    public function __construct(
        private readonly LeaveRequests $leave,
        private readonly LeaveYearEnds $yearEnds,
        private readonly AttendanceRequests $attendance,
        private readonly DayCrew $wages,
        private readonly PayrollClose $payroll,
        private readonly AdvanceLedger $advances,
        private readonly OfficialHolidays $holidays,
        private readonly BusinessRules $rules,
    ) {}

    /** @return list<string> notification ids */
    public function ids(string $userId, ?string $today = null): array
    {
        $today ??= now('Africa/Cairo')->toDateString();
        $mine = fn () => Notification::where('user_id', $userId);
        $overdue = [];

        $arrivedBefore = Carbon::parse($this->cutoff($today), 'Africa/Cairo')->addDay()->utc();
        $byType = [];
        foreach ($mine()->whereIn('type', self::WAITING)->where('created_at', '<', $arrivedBefore)->get(['id', 'type', 'ref', 'data']) as $n) {
            $key = (string) match ($n->type) {
                'attendance_request_created' => $n->data['request_id'] ?? '',
                'leave_cashout_requested' => $n->data['decision_id'] ?? '',
                default => $n->ref,
            };
            $byType[$n->type][$key][] = (string) $n->id;
        }
        foreach ($byType as $type => $refs) {
            foreach ($this->stillWaiting($type, array_map('strval', array_keys($refs))) as $ref) {
                array_push($overdue, ...$refs[$ref]);
            }
        }

        $reminders = $mine()->whereIn('type', NotificationCategories::DATED_REMINDERS)->whereNull('read_at')->where('date', '<', $today)->pluck('id');
        array_push($overdue, ...$reminders->map(fn (mixed $id) => (string) $id)->all());

        $installments = $mine()->where('type', 'advance_cash_installment_due')->where('date', '<', $today)->get(['id', 'data']);
        if ($installments->isNotEmpty()) {
            $unpaid = [];
            foreach ($this->advances->cashDue($today) as $r) {
                $unpaid[$r['advance_id'].'|'.$r['due_date']] = true;
            }
            foreach ($installments as $n) {
                if (isset($unpaid[($n->data['advance_id'] ?? '').'|'.($n->data['due_date'] ?? '')])) {
                    $overdue[] = (string) $n->id;
                }
            }
        }

        return array_values(array_unique($overdue));
    }

    /**
     * @param  list<string>  $refs
     * @return list<string>
     */
    private function stillWaiting(string $type, array $refs): array
    {
        return match ($type) {
            'leave_requested' => $this->leave->stillAwaiting($refs, false),
            'leave_escalated' => $this->leave->stillAwaiting($refs, true),
            'leave_cashout_requested' => $this->yearEnds->cashoutStillPending($refs),
            'attendance_request_created' => $this->attendance->stillPending($refs),
            'wage_proposed' => $this->wages->stillPending($refs),
            'payroll_closed' => $this->payroll->stillAwaitingApproval($refs),
            default => [],
        };
    }

    /** The last arrival date that is overdue today: more than N working days lie after it, up to today. */
    public function cutoff(string $today): string
    {
        $s = $this->rules->all();
        $needed = (int) ($s['notification_overdue_working_days'] ?? 2) + 1;
        $off = array_filter(array_map(fn (string $d) => strtolower(trim($d)), explode(',', (string) ($s['weekly_off_office'] ?? ''))));
        $day = Carbon::parse($today);
        $holidays = array_flip($this->holidays->datesBetween($day->copy()->subDays(120)->toDateString(), $today));
        for ($count = 0; ; $day = $day->subDay()) {
            if (! in_array(strtolower($day->englishDayOfWeek), $off, true) && ! isset($holidays[$day->toDateString()])) {
                $count++;
            }
            if ($count >= $needed || $day->toDateString() < Carbon::parse($today)->subDays(120)->toDateString()) {
                return $day->copy()->subDay()->toDateString();
            }
        }
    }
}
