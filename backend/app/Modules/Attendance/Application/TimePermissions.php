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
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * A one-day time permission: the late permission (إذن تأخير, LatePermissions) and the early-leave permission (إذن انصراف,
 * EarlyLeavePermissions). A site manager asks for one for a field employee they reach on the date, and HR approves or refuses it with
 * the other attendance requests. HR records one for anyone (office staff included), approved at once. An approved permission never
 * changes the stored day: payroll reads its window. One permission of a kind a day per employee; none in a locked attendance period.
 * Each kind has two limits in settings, blank = no limit (calculations §12).
 */
abstract class TimePermissions
{
    /** The attendance request type. */
    public const TYPE = '';

    /** The prefix of the two limit settings (`<prefix>_max_minutes`, `<prefix>_max_per_month`). */
    protected const SETTING = '';

    /** Whether the employee's drawn signature may be kept on this kind (only the early-leave permission, owner 2026-12-06). */
    protected const SIGNABLE = false;

    /** @return array{exists: AttendanceRefusal, too_long: AttendanceRefusal, month_limit: AttendanceRefusal} */
    abstract protected function refusals(): array;

    public function __construct(
        private readonly DayCrew $crew,
        private readonly EmployeeRoster $roster,
        private readonly SiteService $sites,
        private readonly BusinessRules $rules,
        private readonly Notifier $notifier,
        private readonly PermissionHolders $holders,
        private readonly PermissionSignatures $signatures,
    ) {}

    /**
     * The optional `signature` (a PNG data URL) is the employee's signature drawn for them: the site manager's for a field employee, or
     * HR's for office staff when `early_leave_hr_signs_office` is on (owner, 2026-12-06).
     *
     * @param  array{employee_id: string, date: string, from: string, to: string, reason?: string|null, site_id?: string|null, signature?: string|null}  $body
     * @param  string|null  $managerId  the site manager asking (their own reach), or null for HR
     * @return array<string, mixed>
     */
    public function record(array $body, string $userId, ?string $managerId): array
    {
        $employeeId = $body['employee_id'];
        $signature = $this->storeSignature($body['signature'] ?? null);

        try {
            return $this->crew->locked([$employeeId], fn (): array => $this->write($body, $employeeId, $userId, $managerId, $signature));
        } catch (Throwable $e) {
            if ($signature !== null) {
                $this->signatures->discard($signature['path']);
            }
            throw $e;
        }
    }

    /**
     * Adds the employee's signature to a permission recorded without one, while it is not refused: the site manager who asked for it,
     * or HR for office staff when the setting is on (owner, 2026-12-06). It changes no pay, so a locked period does not stop it.
     *
     * @return array<string, mixed>
     */
    public function sign(string $id, int $version, string $dataUrl, string $userId, ?string $managerId): array
    {
        $employeeId = (string) AttendanceRequest::where('type', static::TYPE)->findOrFail($id)->employee_id;
        $signature = $this->storeSignature($dataUrl) ?? throw self::signatureRefused('signature_not_allowed');

        try {
            return $this->crew->locked([$employeeId], function () use ($id, $version, $userId, $managerId, $signature): array {
                $request = AttendanceRequest::where('type', static::TYPE)->lockForUpdate()->find($id) ?? throw new ConcurrencyConflict;
                if ($request->version !== $version) {
                    throw new ConcurrencyConflict;
                }
                if ($managerId !== null ? $request->requested_by !== $userId : ! $this->hrSigns((string) $request->employee_id, (string) $request->date)) {
                    throw self::signatureRefused('signature_not_allowed');
                }
                if ($request->status === 'refused') {
                    throw new ModelNotFoundException;
                }
                if ($request->employee_signature_path !== null) {
                    throw self::signatureRefused('signature_exists');
                }
                $request->fill([...self::signedBy($signature, $userId), 'version' => $request->version + 1])->save();

                return self::row($request);
            });
        } catch (Throwable $e) {
            $this->signatures->discard($signature['path']);
            throw $e;
        }
    }

    /**
     * @param  array{employee_id: string, date: string, from: string, to: string, reason?: string|null, site_id?: string|null, signature?: string|null}  $body
     * @param  array{path: string, checksum: string}|null  $signature
     * @return array<string, mixed>
     */
    private function write(array $body, string $employeeId, string $userId, ?string $managerId, ?array $signature): array
    {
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
        if ($signature !== null && $managerId === null && ! $this->hrSigns($employeeId, $date)) {
            throw self::signatureRefused('signature_not_allowed');
        }
        PeriodGuard::assertOpen(Period::containing($type, $date));
        $minutes = DayRules::minutes($body['to']) - DayRules::minutes($body['from']);
        $request = AttendanceRequest::where(['employee_id' => $employeeId, 'date' => $date, 'type' => static::TYPE])->lockForUpdate()->first();
        if ($request !== null && $request->status !== 'refused') {
            throw AttendanceRefused::because($this->refusals()['exists']);
        }
        $this->assertLimits($employeeId, $type, $date, $minutes, $request === null ? null : (string) $request->id, ['pending', 'approved']);

        $direct = in_array($userId, $this->holders->userIds('attendance_request.decide.all'), true);
        $request ??= new AttendanceRequest(['employee_id' => $employeeId, 'date' => $date, 'type' => static::TYPE, 'version' => 0]);
        $request->fill([
            'site_id' => $siteId, 'minutes' => $minutes, 'in_time' => $body['from'].':00', 'out_time' => $body['to'].':00',
            'reason' => $body['reason'] ?? null, 'requested_by' => $userId, 'version' => $request->version + 1,
            'status' => $direct ? 'approved' : 'pending', 'decided_by' => $direct ? $userId : null, 'decided_at' => $direct ? now() : null,
            ...($signature === null ? self::unsigned() : self::signedBy($signature, $userId)),
        ]);
        $request->save();
        if (! $direct) {
            foreach ($this->holders->userIds('attendance_request.decide.all') as $hr) {
                $this->notifier->notifyOnce($hr, 'attendance_request_created', $date, [
                    'request_id' => $request->id, 'kind' => static::TYPE, 'status' => $request->status, 'site_id' => $request->site_id,
                ], (string) Uuid::uuid5((string) $request->id, (string) $request->version));
            }
        }

        return self::row($request);
    }

    /**
     * Takes a permission back: the site manager their own pending one, HR a pending or approved one. An approved one changes pay,
     * so its period must be open. The row is soft-deleted (the audit log keeps it).
     */
    public function withdraw(string $id, int $version, string $userId, ?string $managerId): void
    {
        $employeeId = (string) AttendanceRequest::where('type', static::TYPE)->findOrFail($id)->employee_id;
        $this->crew->locked([$employeeId], function () use ($id, $version, $userId, $managerId): void {
            $request = AttendanceRequest::where('type', static::TYPE)->find($id) ?? throw new ConcurrencyConflict;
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
        $this->assertLimits((string) $request->employee_id, $type, (string) $request->date, (int) $request->minutes, (string) $request->id, ['approved']);
    }

    /**
     * The approved permissions' ends, for payroll (a late permission covers the shift start up to its end).
     *
     * @param  list<string>  $employeeIds
     * @return array<string, array<string, string>> employee id → date → HH:MM
     */
    public function approvedUntil(array $employeeIds, string $from, string $to): array
    {
        return $this->approved($employeeIds, $from, $to, 'out_time');
    }

    /**
     * The approved permissions' starts, for payroll (an early-leave permission covers its start up to the shift end).
     *
     * @param  list<string>  $employeeIds
     * @return array<string, array<string, string>> employee id → date → HH:MM
     */
    public function approvedFrom(array $employeeIds, string $from, string $to): array
    {
        return $this->approved($employeeIds, $from, $to, 'in_time');
    }

    /**
     * @param  list<string>  $employeeIds
     * @return array<string, array<string, string>>
     */
    private function approved(array $employeeIds, string $from, string $to, string $column): array
    {
        $result = [];
        $rows = AttendanceRequest::where(['type' => static::TYPE, 'status' => 'approved'])->whereIn('employee_id', $employeeIds)
            ->whereBetween('date', [$from, $to])->get(['employee_id', 'date', $column]);
        foreach ($rows as $r) {
            $result[(string) $r->employee_id][(string) $r->date] = substr((string) $r->{$column}, 0, 5);
        }

        return $result;
    }

    /** @return array{path: string, checksum: string}|null */
    private function storeSignature(?string $dataUrl): ?array
    {
        if ($dataUrl === null || $dataUrl === '') {
            return null;
        }
        if (! static::SIGNABLE) {
            throw self::signatureRefused('signature_not_allowed');
        }

        return $this->signatures->store($dataUrl);
    }

    /** HR signs for an employee who is office staff on the date, when the setting lets HR sign (a site manager signs for the field). */
    private function hrSigns(string $employeeId, string $date): bool
    {
        $employee = $this->roster->find($employeeId) ?? throw new ModelNotFoundException;

        return Employment::typeOn($employee, $date) === EmployeeType::Office && ($this->rules->all()['early_leave_hr_signs_office'] ?? '0') === '1';
    }

    /**
     * @param  array{path: string, checksum: string}  $signature
     * @return array<string, mixed>
     */
    private static function signedBy(array $signature, string $userId): array
    {
        return ['employee_signature_path' => $signature['path'], 'employee_signature_checksum' => $signature['checksum'],
            'employee_signed_by' => $userId, 'employee_signed_at' => now()];
    }

    /** @return array<string, null> a refused permission asked for again starts unsigned */
    private static function unsigned(): array
    {
        return ['employee_signature_path' => null, 'employee_signature_checksum' => null, 'employee_signed_by' => null, 'employee_signed_at' => null];
    }

    private static function signatureRefused(string $key): ValidationException
    {
        return ValidationException::withMessages(['signature' => __('attendance.'.$key)]);
    }

    /** @param list<string> $statuses the requests that count toward the attendance period */
    private function assertLimits(string $employeeId, EmployeeType $type, string $date, int $minutes, ?string $exceptId, array $statuses): void
    {
        $s = $this->rules->all();
        $maxMinutes = $s[static::SETTING.'_max_minutes'] ?? '';
        if ($maxMinutes !== '' && $minutes > (int) $maxMinutes) {
            throw AttendanceRefused::because($this->refusals()['too_long'], ['max' => $maxMinutes]);
        }
        $maxCount = $s[static::SETTING.'_max_per_month'] ?? '';
        if ($maxCount === '') {
            return;
        }
        $period = Period::containing($type, $date);
        $count = AttendanceRequest::where(['employee_id' => $employeeId, 'type' => static::TYPE])->whereIn('status', $statuses)
            ->whereBetween('date', [$period->start, $period->end])
            ->when($exceptId !== null, fn ($q) => $q->where('id', '!=', $exceptId))->count();
        if ($count >= (int) $maxCount) {
            throw AttendanceRefused::because($this->refusals()['month_limit'], ['max' => $maxCount]);
        }
    }

    /** @return array<string, mixed> */
    private static function row(AttendanceRequest $r): array
    {
        return [
            'id' => $r->id, 'employee_id' => $r->employee_id, 'site_id' => $r->site_id, 'date' => (string) $r->date, 'type' => static::TYPE,
            'from' => substr((string) $r->in_time, 0, 5), 'to' => substr((string) $r->out_time, 0, 5), 'minutes' => $r->minutes,
            'status' => $r->status, 'reason' => $r->reason, 'version' => $r->version, 'employee_signed' => $r->employee_signature_path !== null,
        ];
    }
}
