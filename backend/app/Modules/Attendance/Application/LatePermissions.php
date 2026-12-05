<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Application;

use App\Modules\Attendance\Domain\AttendanceRefusal;
use App\Modules\Attendance\Domain\AttendanceRefused;
use App\Modules\Attendance\Domain\DayRules;
use App\Modules\Attendance\Domain\Employment;
use App\Modules\Attendance\Domain\Period;
use App\Modules\Attendance\Infrastructure\Eloquent\AttendanceRequest;
use App\Modules\Attendance\Infrastructure\PeriodGuard;
use App\Modules\Employees\Application\DayCrew;
use App\Modules\Employees\Application\EmployeeReach;
use App\Modules\Employees\Application\EmployeeRoster;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Identity\Application\Rbac\PermissionHolders;
use App\Modules\Notifications\Application\Notifier;
use App\Modules\Settings\Application\BusinessRules;
use App\Modules\Sites\Application\SiteService;
use App\Support\Database\ConcurrencyConflict;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Ramsey\Uuid\Uuid;

/**
 * The late permission (إذن تأخير; owner 2026-12-04, answers 1أ and س1–س4 أ). A site manager asks for one for a field employee they reach
 * on the date, and HR approves or refuses it with the other attendance requests. HR records one for anyone (office staff included),
 * approved at once. An approved permission never changes the stored day: payroll reads it and counts lateness only after its end
 * (DayRules::afterPermission). One permission a day per employee; none in a locked attendance period. Its two limits are settings,
 * blank = no limit (calculations §12).
 */
final class LatePermissions
{
    public const TYPE = 'late';

    public function __construct(
        private readonly DayCrew $crew,
        private readonly EmployeeRoster $roster,
        private readonly SiteService $sites,
        private readonly BusinessRules $rules,
        private readonly Notifier $notifier,
        private readonly PermissionHolders $holders,
    ) {}

    /**
     * @param  array{employee_id: string, date: string, from: string, to: string, reason?: string|null, site_id?: string|null}  $body
     * @param  string|null  $managerId  the site manager asking (their own reach), or null for HR
     * @return array<string, mixed>
     */
    public function record(array $body, string $userId, ?string $managerId): array
    {
        $employeeId = $body['employee_id'];

        return $this->crew->locked([$employeeId], function () use ($body, $employeeId, $userId, $managerId): array {
            $date = $body['date'];
            $employee = $this->roster->find($employeeId) ?? throw new ModelNotFoundException;
            $type = Employment::typeOn($employee, $date) ?? throw AttendanceRefused::because(AttendanceRefusal::EmployeeNotActive);
            $siteId = $body['site_id'] ?? null;
            if ($managerId !== null) {
                $mine = $siteId !== null && in_array($siteId, $this->sites->idsManagedBy($managerId), true);
                if ($type === EmployeeType::Office || ! $mine || ! EmployeeReach::reaches($employeeId, $managerId, $date)) {
                    throw AttendanceRefused::because(AttendanceRefusal::SiteNotInReach);
                }
            }
            PeriodGuard::assertOpen(Period::containing($type, $date));
            $minutes = DayRules::minutes($body['to']) - DayRules::minutes($body['from']);
            $request = AttendanceRequest::where(['employee_id' => $employeeId, 'date' => $date, 'type' => self::TYPE])->lockForUpdate()->first();
            if ($request !== null && $request->status !== 'refused') {
                throw AttendanceRefused::because(AttendanceRefusal::LatePermissionExists);
            }
            $this->assertLimits($employeeId, $date, $minutes, $request === null ? null : (string) $request->id, ['pending', 'approved']);

            $direct = in_array($userId, $this->holders->userIds('attendance_request.decide.all'), true);
            $request ??= new AttendanceRequest(['employee_id' => $employeeId, 'date' => $date, 'type' => self::TYPE, 'version' => 0]);
            $request->fill([
                'site_id' => $siteId, 'minutes' => $minutes, 'in_time' => $body['from'].':00', 'out_time' => $body['to'].':00',
                'reason' => $body['reason'] ?? null, 'requested_by' => $userId, 'version' => $request->version + 1,
                'status' => $direct ? 'approved' : 'pending', 'decided_by' => $direct ? $userId : null, 'decided_at' => $direct ? now() : null,
            ]);
            $request->save();
            if (! $direct) {
                foreach ($this->holders->userIds('attendance_request.decide.all') as $hr) {
                    $this->notifier->notifyOnce($hr, 'attendance_request_created', $date, [
                        'request_id' => $request->id, 'kind' => self::TYPE, 'status' => $request->status, 'site_id' => $request->site_id,
                    ], (string) Uuid::uuid5((string) $request->id, (string) $request->version));
                }
            }

            return self::row($request);
        });
    }

    /**
     * Takes a permission back: the site manager their own pending one, HR a pending or approved one. An approved one changes pay,
     * so its period must be open. The row is soft-deleted (the audit log keeps it).
     */
    public function withdraw(string $id, int $version, string $userId, ?string $managerId): void
    {
        $employeeId = (string) AttendanceRequest::where('type', self::TYPE)->findOrFail($id)->employee_id;
        $this->crew->locked([$employeeId], function () use ($id, $version, $userId, $managerId): void {
            $request = AttendanceRequest::where('type', self::TYPE)->find($id) ?? throw new ConcurrencyConflict;
            if ($request->version !== $version) {
                throw new ConcurrencyConflict;
            }
            $allowed = $managerId === null
                ? in_array($request->status, ['pending', 'approved'], true)
                : $request->status === 'pending' && $request->requested_by === $userId;
            if (! $allowed) {
                throw new ModelNotFoundException;
            }
            if ($request->status === 'approved') {
                $employee = $this->roster->find((string) $request->employee_id) ?? throw new ConcurrencyConflict;
                $type = Employment::typeOn($employee, (string) $request->date) ?? throw new ConcurrencyConflict;
                PeriodGuard::assertOpen(Period::containing($type, (string) $request->date));
            }
            $request->delete();
        });
    }

    /** HR's approval of a pending permission: the period is open and the month's limit still holds among the approved ones. */
    public function assertApprovable(AttendanceRequest $request): void
    {
        $employee = $this->roster->find((string) $request->employee_id) ?? throw new ConcurrencyConflict;
        $type = Employment::typeOn($employee, (string) $request->date) ?? throw AttendanceRefused::because(AttendanceRefusal::EmployeeNotActive);
        PeriodGuard::assertOpen(Period::containing($type, (string) $request->date));
        $this->assertLimits((string) $request->employee_id, (string) $request->date, (int) $request->minutes, (string) $request->id, ['approved']);
    }

    /**
     * The approved permissions' ends, for payroll.
     *
     * @param  list<string>  $employeeIds
     * @return array<string, array<string, string>> employee id → date → HH:MM
     */
    public function approvedUntil(array $employeeIds, string $from, string $to): array
    {
        $result = [];
        $rows = AttendanceRequest::where(['type' => self::TYPE, 'status' => 'approved'])->whereIn('employee_id', $employeeIds)
            ->whereBetween('date', [$from, $to])->get(['employee_id', 'date', 'out_time']);
        foreach ($rows as $r) {
            $result[(string) $r->employee_id][(string) $r->date] = substr((string) $r->out_time, 0, 5);
        }

        return $result;
    }

    /** @param list<string> $statuses the requests that count toward the month */
    private function assertLimits(string $employeeId, string $date, int $minutes, ?string $exceptId, array $statuses): void
    {
        $s = $this->rules->all();
        $maxMinutes = $s['late_permission_max_minutes'] ?? '';
        if ($maxMinutes !== '' && $minutes > (int) $maxMinutes) {
            throw AttendanceRefused::because(AttendanceRefusal::LatePermissionTooLong, ['max' => $maxMinutes]);
        }
        $maxCount = $s['late_permission_max_per_month'] ?? '';
        if ($maxCount === '') {
            return;
        }
        $month = substr($date, 0, 7);
        $count = AttendanceRequest::where(['employee_id' => $employeeId, 'type' => self::TYPE])->whereIn('status', $statuses)
            ->whereBetween('date', [$month.'-01', date('Y-m-t', (int) strtotime($month.'-01'))])
            ->when($exceptId !== null, fn ($q) => $q->where('id', '!=', $exceptId))->count();
        if ($count >= (int) $maxCount) {
            throw AttendanceRefused::because(AttendanceRefusal::LatePermissionMonthLimit, ['max' => $maxCount]);
        }
    }

    /** @return array<string, mixed> */
    private static function row(AttendanceRequest $r): array
    {
        return [
            'id' => $r->id, 'employee_id' => $r->employee_id, 'site_id' => $r->site_id, 'date' => (string) $r->date, 'type' => self::TYPE,
            'from' => substr((string) $r->in_time, 0, 5), 'to' => substr((string) $r->out_time, 0, 5), 'minutes' => $r->minutes,
            'status' => $r->status, 'reason' => $r->reason, 'version' => $r->version,
        ];
    }
}
