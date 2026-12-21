<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Application;

use App\Modules\Attendance\Domain\AttendanceAuditEvents;
use App\Modules\Attendance\Domain\AttendanceRefusal;
use App\Modules\Attendance\Domain\AttendanceRefused;
use App\Modules\Attendance\Domain\Employment;
use App\Modules\Attendance\Domain\Period;
use App\Modules\Attendance\Infrastructure\Eloquent\AttendanceSignoff;
use App\Modules\Audit\Infrastructure\AuditLog;
use App\Modules\Employees\Application\DayCrew;
use App\Modules\Employees\Application\EmployeeRoster;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Identity\Application\Rbac\PermissionHolders;
use App\Modules\Identity\Infrastructure\Eloquent\User;
use App\Modules\Notifications\Application\Notifier;
use App\Modules\Sites\Application\SiteService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

/**
 * The site manager's «تم التوقيع» (owner, 2026-11-29 and 2026-12-02). A site manager signs each engineer, permanent worker and day
 * laborer they reach on the period's last day, for the whole period (1أ), one by one or all at once, from that last day on. A person
 * with a missing day or an open day (arrival, no departure) in the period cannot be signed (2ب). After signing, only HR edits the
 * person's days in the period, and the period is never sent back to the site manager; there is no unsign. HR hears of each signing at
 * once (3أ). Payroll close lists the people nobody signed, as a warning that never blocks (3أ, 4أ). Office staff have no sign-off.
 */
final class AttendanceSignoffs
{
    /** The types a site manager signs. */
    public const GROUPS = [EmployeeType::Engineer, EmployeeType::PermanentWorker, EmployeeType::DayLaborer];

    public function __construct(
        private readonly EmployeeRoster $roster,
        private readonly EffectiveDays $days,
        private readonly SiteService $sites,
        private readonly DayCrew $crew,
        private readonly Notifier $notifier,
        private readonly PermissionHolders $holders,
    ) {}

    /**
     * The site manager's period: the people of the group they reach on its last day, each with their missing and open days and their
     * sign-off. `can_sign` is false before the last day. `next_start` is null for a period that has not started.
     *
     * @return array{group: string, start: string, end: string, prev_start: string, next_start: ?string, can_sign: bool, rows: list<array<string, mixed>>}
     */
    public function period(string $managerId, EmployeeType $g, ?string $start): array
    {
        $p = $start === null ? Period::containing($g, EffectiveDays::today()) : Period::startingAt($g, $start);
        $people = $this->reached($managerId, $p);
        $counts = $this->counts($p, $people);
        $signed = $this->signed($p, array_column($people, 'id'));
        $next = $p->next();

        return [
            'group' => $g->value,
            'start' => $p->start,
            'end' => $p->end,
            'prev_start' => $p->previous()->start,
            'next_start' => $next->start > EffectiveDays::today() ? null : $next->start,
            'can_sign' => EffectiveDays::today() >= $p->end,
            'rows' => array_map(fn (array $e) => [
                'employee' => ['id' => $e['id'], 'code' => $e['code'], 'name_ar' => $e['name_ar'], 'name_en' => $e['name_en']],
                ...$counts[$e['id']],
                'signoff' => $signed[$e['id']] ?? null,
            ], $people),
        ];
    }

    /**
     * Signs $employeeIds (each reached on the period's last day) for the period starting at $start, all or nothing. Someone already
     * signed is skipped. One audit event per person and one notice to HR per call.
     *
     * @param  list<string>  $employeeIds
     * @return int how many were signed now
     */
    public function sign(string $managerId, EmployeeType $g, string $start, array $employeeIds): int
    {
        $p = Period::startingAt($g, $start);
        if (EffectiveDays::today() < $p->end) {
            throw AttendanceRefused::because(AttendanceRefusal::SignoffTooEarly, ['end' => $p->end]);
        }

        $signedNow = $this->crew->locked($employeeIds, function () use ($managerId, $p, $employeeIds): array {
            $reached = array_column($this->reached($managerId, $p), null, 'id');
            $people = [];
            foreach ($employeeIds as $id) {
                $people[] = $reached[$id] ?? throw new ModelNotFoundException;
            }
            $already = $this->signed($p, $employeeIds);
            $counts = $this->counts($p, $people);
            $incomplete = [];
            foreach ($people as $i => $e) {
                if (! isset($already[$e['id']]) && ($counts[$e['id']]['missing'] > 0 || $counts[$e['id']]['open'] > 0)) {
                    $incomplete[] = ['field' => "employee_ids.{$i}", 'code' => AttendanceRefusal::SignoffIncomplete->value, 'message' => __('attendance.refusal.signoff_incomplete')];
                }
            }
            if ($incomplete !== []) {
                throw AttendanceRefused::because(AttendanceRefusal::SignoffIncomplete, [], $incomplete);
            }

            $done = [];
            foreach ($people as $e) {
                if (isset($already[$e['id']])) {
                    continue;
                }
                $row = AttendanceSignoff::create([
                    'employee_id' => $e['id'], 'employee_type' => $p->group->value, 'period_start' => $p->start, 'period_end' => $p->end,
                    'signed_by' => $managerId, 'signed_at' => now(),
                ]);
                AuditLog::record(AttendanceAuditEvents::SIGNED, 'attendance_signoffs', (string) $row->getKey(), null, [
                    'employee_id' => $e['id'], 'group' => $p->group->value, 'period_start' => $p->start, 'signed_by' => $managerId,
                ]);
                $done[] = $e['id'];
            }

            return $done;
        });

        if ($signedNow !== []) {
            $data = ['group' => $g->value, 'period_start' => $p->start, 'count' => count($signedNow), 'manager_name' => (string) User::whereKey($managerId)->value('name')];
            $ref = Uuid::uuid7()->toString();
            foreach ($this->holders->userIds('attendance.edit.all') as $hr) {
                $this->notifier->notifyOnce($hr, 'attendance_signed', EffectiveDays::today(), $data, $ref);
            }
        }

        return count($signedNow);
    }

    /**
     * Which of these employees have the period of their type on $date signed: then only HR edits their day on $date.
     *
     * @param  list<array<string, mixed>>  $employees  roster rows
     * @return array<string, true> by employee id
     */
    public function signedOn(array $employees, string $date): array
    {
        $byPeriod = [];
        foreach ($employees as $e) {
            $type = Employment::typeOn($e, $date);
            if ($type !== null && in_array($type, self::GROUPS, true)) {
                $byPeriod[$type->value][] = (string) $e['id'];
            }
        }
        $out = [];
        foreach ($byPeriod as $type => $ids) {
            $start = Period::containing(EmployeeType::from($type), $date)->start;
            foreach (AttendanceSignoff::where(['employee_type' => $type, 'period_start' => $start])->whereIn('employee_id', $ids)->pluck('employee_id') as $id) {
                $out[(string) $id] = true;
            }
        }

        return $out;
    }

    /**
     * The sign-offs of these employees in the period, by employee id.
     *
     * @param  list<string>  $employeeIds
     * @return array<string, array{by: array{id: string, name: string}, at: string}>
     */
    public function signed(Period $p, array $employeeIds): array
    {
        if ($employeeIds === [] || ! in_array($p->group, self::GROUPS, true)) {
            return [];
        }
        $rows = AttendanceSignoff::where(['employee_type' => $p->group->value, 'period_start' => $p->start])->whereIn('employee_id', $employeeIds)->get();
        $names = User::withTrashed()->whereIn('id', $rows->pluck('signed_by')->unique()->values())->pluck('name', 'id');
        $out = [];
        foreach ($rows as $r) {
            $out[(string) $r->employee_id] = ['by' => ['id' => (string) $r->signed_by, 'name' => (string) ($names[$r->signed_by] ?? '')], 'at' => (string) $r->signed_at?->toJSON()];
        }

        return $out;
    }

    /**
     * Payroll close's warning (4أ): the people of these lines nobody signed, each with the site manager who reaches them on the period's
     * last day (null when none does: then nobody can sign them, and HR knows why). Empty for office.
     *
     * @param  list<array{id: string, code: int, name_ar: string, name_en: ?string}>  $employees
     * @return list<array{employee: array{id: string, code: int, name_ar: string, name_en: ?string}, manager: ?array{id: string, name: string}}>
     */
    public function unsigned(Period $p, array $employees): array
    {
        if (! in_array($p->group, self::GROUPS, true) || $employees === []) {
            return [];
        }
        $signed = $this->signed($p, array_column($employees, 'id'));
        $left = array_values(array_filter($employees, fn (array $e) => ! isset($signed[$e['id']])));
        if ($left === []) {
            return [];
        }
        $managerOf = [];
        foreach ($this->managerIds() as $m) {
            foreach ($this->reached($m, $p) as $e) {
                $managerOf[$e['id']] ??= $m;
            }
        }
        $names = User::withTrashed()->whereIn('id', array_values(array_unique($managerOf)))->pluck('name', 'id');

        return array_map(fn (array $e) => [
            'employee' => ['id' => $e['id'], 'code' => $e['code'], 'name_ar' => $e['name_ar'], 'name_en' => $e['name_en']],
            'manager' => isset($managerOf[$e['id']]) ? ['id' => $managerOf[$e['id']], 'name' => (string) ($names[$managerOf[$e['id']]] ?? '')] : null,
        ], $left);
    }

    /**
     * Who $managerId signs in the period: the people of its group they reach on its last day (1أ), by code. Their own employee record is
     * never in their reach (EmployeeReach), so a site manager who is also an employee is signed by nobody: HR records their days.
     *
     * @return list<array<string, mixed>>
     */
    private function reached(string $managerId, Period $p): array
    {
        $people = $p->group === EmployeeType::Engineer ? $this->roster->engineersOf($managerId, $p->end) : [];
        if ($p->group !== EmployeeType::Engineer) {
            foreach ($this->sites->idsManagedBy($managerId) as $site) {
                $people = [...$people, ...$this->roster->onSite($site, $p->end, $managerId)];
            }
        }
        $byId = [];
        foreach ($people as $e) {
            if (Employment::typeOn($e, $p->end) === $p->group) {
                $byId[$e['id']] = $e;
            }
        }
        $rows = array_values($byId);
        usort($rows, fn (array $a, array $b) => $a['code'] <=> $b['code']);

        return $rows;
    }

    /**
     * Per person, the period's missing days (no stored and no derived day, up to today) and open days (a stored day with an arrival and
     * no departure).
     *
     * @param  list<array<string, mixed>>  $people
     * @return array<string, array{missing: int, open: int}>
     */
    private function counts(Period $p, array $people): array
    {
        $out = [];
        foreach ($this->days->forPeriod($p, $people) as $id => $days) {
            $missing = 0;
            $open = 0;
            foreach ($days as $d) {
                $missing += $d['state'] === 'missing' ? 1 : 0;
                $open += $d['state'] === 'stored' && $d['in_time'] !== null && $d['out_time'] === null ? 1 : 0;
            }
            $out[(string) $id] = ['missing' => $missing, 'open' => $open];
        }

        return $out;
    }

    /** @return list<string> every account that manages a site or has an engineer assigned */
    private function managerIds(): array
    {
        return array_values(array_unique([
            ...DB::table('manager_sites')->distinct()->pluck('manager_id')->map(fn ($id) => (string) $id)->all(),
            ...DB::table('employee_manager_assignments')->whereNull('deleted_at')->distinct()->pluck('manager_id')->map(fn ($id) => (string) $id)->all(),
        ]));
    }
}
