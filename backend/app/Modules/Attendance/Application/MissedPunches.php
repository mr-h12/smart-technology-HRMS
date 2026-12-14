<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Application;

use App\Modules\Attendance\Domain\AttendanceRefusal;
use App\Modules\Attendance\Domain\AttendanceRefused;
use App\Modules\Attendance\Domain\Employment;
use App\Modules\Attendance\Domain\OffDays;
use App\Modules\Attendance\Domain\Period;
use App\Modules\Attendance\Infrastructure\Eloquent\AttendanceDay;
use App\Modules\Attendance\Infrastructure\Eloquent\MissedPunchDecision;
use App\Modules\Attendance\Infrastructure\Eloquent\OfficialHoliday;
use App\Modules\Attendance\Infrastructure\PeriodGuard;
use App\Modules\Employees\Application\EmployeeRoster;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Settings\Application\BusinessRules;
use App\Modules\Sites\Domain\LeaveCode;
use App\Modules\Sites\Infrastructure\Eloquent\Site;
use App\Support\Database\ConcurrencyConflict;
use App\Support\Money\Decimal;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * The daily «لم يبصم» list (F5, owner 2026-12-13): the office staff with no punch or half a punch on a date, and HR's choice for each,
 * «غياب» (the absent day-type), «مأمورية» (a day worked at the shift times) or «نسي البصمة» (a day worked, less a fraction of a day).
 * The list skips off days, a locked period, people not employed as office staff that day, and any day already stored by hand or by
 * leave; a day HR decided here stays on it, so the choice can change until the period locks. Each choice writes the attendance day
 * (source `entered`, HR's) and its decision row in one transaction, both audited. A later hand edit of the day voids the choice.
 *
 * @phpstan-type Decision array{choice: string, note: ?string, deduction_days: string}
 * @phpstan-type Item array{employee: array{id: string, code: int, name_ar: string, name_en: ?string}, kind: string, in_time: ?string, out_time: ?string, shift: array{start: string, end: string}, day_version: ?int, decision: Decision|null}
 */
final class MissedPunches
{
    public const CHOICES = ['absent', 'mission', 'forgot'];

    /** A technical cap like AttendanceDays::BULK_MAX_ROWS. */
    public const MAX_ROWS = 500;

    public function __construct(
        private readonly EmployeeRoster $roster,
        private readonly AttendanceDays $writes,
        private readonly BusinessRules $rules,
    ) {}

    /**
     * @return array{date: string, is_off_day: bool, period: array{start: string, end: string, is_locked: bool}, deduction_days: string, rows: list<Item>}
     *
     * @throws AttendanceRefused for a future date
     */
    public function list(string $date): array
    {
        self::assertNotFuture($date);
        $period = Period::containing(EmployeeType::Office, $date);
        $settings = $this->rules->all();
        $locked = PeriodGuard::isLocked($period);
        $off = $this->isOffDay($date, $settings);
        $rows = [];
        if (! $locked && ! $off) {
            $employees = $this->roster->withArchived()->allOfType(EmployeeType::Office, $date, $date);
            $ids = array_map(fn (array $e) => (string) $e['id'], $employees);
            $days = AttendanceDay::whereIn('employee_id', $ids)->where('date', $date)->get()->keyBy('employee_id');
            $decisions = MissedPunchDecision::whereIn('employee_id', $ids)->where('date', $date)->get()->keyBy('employee_id');
            foreach ($employees as $e) {
                $id = (string) $e['id'];
                $item = self::item($e, $date, $days->get($id), $decisions->get($id), $settings);
                if ($item !== null) {
                    $rows[] = $item;
                }
            }
            usort($rows, fn (array $a, array $b) => $a['employee']['code'] <=> $b['employee']['code']);
        }

        return [
            'date' => $date,
            'is_off_day' => $off,
            'period' => ['start' => $period->start, 'end' => $period->end, 'is_locked' => $locked],
            // «نسي البصمة» deducts one fraction of a day for everyone, no punch or half a punch alike (owner, 2026-12-14)
            'deduction_days' => $settings['missed_punch_deduction_days'],
            'rows' => $rows,
        ];
    }

    /**
     * HR's choices for one date, all or nothing. Each row names the attendance day's version HR saw (null when none was stored); a
     * row that left the list since, or whose day changed, is a 409 naming it.
     *
     * @param  list<array{employee_id: string, choice: string, note?: ?string, version: ?int}>  $rows
     *
     * @throws AttendanceRefused|ConcurrencyConflict|DayRulesViolated
     */
    public function decide(string $date, array $rows): void
    {
        self::assertNotFuture($date);
        $settings = $this->rules->all();
        $employees = $this->roster->findMany(array_map(fn (array $r) => $r['employee_id'], $rows), withTrashed: true);
        $order = array_keys($rows);
        // locked in employee id order, as AttendanceDays::bulk() locks them, so two requests cannot deadlock
        usort($order, fn (int $a, int $b) => strcmp($rows[$a]['employee_id'], $rows[$b]['employee_id']));
        try {
            DB::transaction(function () use ($date, $rows, $order, $employees, $settings): void {
                PeriodGuard::assertOpen(Period::containing(EmployeeType::Office, $date));
                if ($this->isOffDay($date, $settings)) {
                    throw new ConcurrencyConflict(array_map(fn (int $i) => "rows.{$i}", array_keys($rows)));
                }
                $absent = null;
                foreach ($order as $i) {
                    $r = $rows[$i];
                    $e = $employees[$r['employee_id']] ?? null;
                    $day = AttendanceDay::where(['employee_id' => $r['employee_id'], 'date' => $date])->lockForUpdate()->first();
                    $decision = MissedPunchDecision::where(['employee_id' => $r['employee_id'], 'date' => $date])->lockForUpdate()->first();
                    $item = $e === null ? null : self::item($e, $date, $day, $decision, $settings);
                    if ($e === null || $item === null || $item['day_version'] !== $r['version']) {
                        throw new ConcurrencyConflict(["rows.{$i}"]);
                    }
                    if ($r['choice'] === 'absent') {
                        $absent ??= Site::where(['kind' => 'leave', 'leave_code' => LeaveCode::Absent->value, 'active' => true])->value('id')
                            ?? throw AttendanceRefused::because(AttendanceRefusal::LeaveTypeMissing, ['code' => LeaveCode::Absent->value]);
                    }
                    $this->apply($e, $date, $item, $r, $decision, $absent === null ? null : (string) $absent, $settings);
                }
            });
        } catch (UniqueConstraintViolationException) {
            // a "no punch" row has no attendance day to lock: two requests deciding it at once both insert, and the loser is a stale write
            throw new ConcurrencyConflict(array_map(fn (int $i) => "rows.{$i}", array_keys($rows)));
        }
    }

    /**
     * Read only, for the office payroll (calculations §1): the «نسي البصمة» days still holding, as employee id → date → the fraction of
     * a day each deducts. A choice voided by a later hand edit of its day (another version) deducts nothing.
     *
     * @param  list<string>  $employeeIds
     * @return array<string, array<string, numeric-string>>
     */
    public function deductions(array $employeeIds, string $from, string $to): array
    {
        if ($employeeIds === []) {
            return [];
        }
        $rows = MissedPunchDecision::join('attendance_days', function ($j): void {
            $j->on('attendance_days.employee_id', '=', 'missed_punch_decisions.employee_id')->on('attendance_days.date', '=', 'missed_punch_decisions.date')
                ->on('attendance_days.version', '=', 'missed_punch_decisions.day_version')->whereNull('attendance_days.deleted_at');
        })->whereIn('missed_punch_decisions.employee_id', $employeeIds)->whereBetween('missed_punch_decisions.date', [$from, $to])
            ->where('missed_punch_decisions.choice', 'forgot')->where('missed_punch_decisions.deduction_days', '>', 0)
            ->get(['missed_punch_decisions.employee_id', 'missed_punch_decisions.date', 'missed_punch_decisions.deduction_days']);
        $out = [];
        foreach ($rows as $r) {
            $out[(string) $r->employee_id][substr((string) $r->date, 0, 10)] = Decimal::of((string) $r->deduction_days, 'deduction_days');
        }

        return $out;
    }

    /**
     * Writes one choice: the day, then the decision with the day's new version.
     *
     * @param  array<string, mixed>  $e  a roster row
     * @param  Item  $item
     * @param  array{employee_id: string, choice: string, note?: ?string, version: ?int}  $r
     * @param  array<string, string>  $settings
     */
    private function apply(array $e, string $date, array $item, array $r, ?MissedPunchDecision $decision, ?string $absentId, array $settings): void
    {
        ['start' => $start, 'end' => $end] = $item['shift'];
        $input = match ($r['choice']) {
            'absent' => ['version' => $r['version'], 'site_id' => $absentId],
            'mission' => ['version' => $r['version'], 'site_id' => null, 'in_time' => $start, 'out_time' => $end],
            // the punch the day has stays, so a late arrival is still late; the missing one is the shift's
            default => ['version' => $r['version'], 'site_id' => null, 'in_time' => $item['in_time'] ?? $start, 'out_time' => $item['out_time'] ?? $end],
        };
        $this->writes->writeCell($e, $date, $input, null, 'entered');
        $version = (int) AttendanceDay::where(['employee_id' => $e['id'], 'date' => $date])->value('version');

        $decision ??= new MissedPunchDecision(['employee_id' => $e['id'], 'date' => $date, 'version' => 0]);
        $note = trim((string) ($r['note'] ?? ''));
        $decision->fill([
            'kind' => $item['kind'],
            'punch_in' => $item['in_time'] === null ? null : $item['in_time'].':00',
            'punch_out' => $item['out_time'] === null ? null : $item['out_time'].':00',
            'choice' => $r['choice'],
            'deduction_days' => $r['choice'] === 'forgot' ? Decimal::of($settings['missed_punch_deduction_days'], 'deduction_days') : '0',
            'note' => $note === '' ? null : $note,
            'day_version' => $version,
        ]);
        if ($decision->exists && ! $decision->isDirty()) {
            return;
        }
        $decision->version = $decision->version + 1;
        $decision->save();
    }

    /**
     * The day's line on the list, or null when it is not on it. A decision still holding (its day at the version it wrote) keeps the
     * day on the list with the punch it found; otherwise no live day is «no punch», a fingerprint day with one time is «half punch»,
     * and every other day (both punches, leave, or stored by hand) is off the list.
     *
     * @param  array<string, mixed>  $e
     * @param  array<string, string>  $settings
     * @return Item|null
     */
    private static function item(array $e, string $date, ?AttendanceDay $day, ?MissedPunchDecision $decision, array $settings): ?array
    {
        if (Employment::typeOn($e, $date) !== EmployeeType::Office) {
            return null;
        }
        $live = $day !== null && ! $day->trashed() ? $day : null;
        $hm = fn (mixed $t) => $t === null ? null : substr((string) $t, 0, 5);
        $holds = $decision !== null && $live !== null && $decision->day_version === $live->version;
        if ($holds) {
            [$kind, $in, $out] = [(string) $decision->kind, $hm($decision->punch_in), $hm($decision->punch_out)];
        } elseif ($live === null || $live->source === 'derived') {
            [$kind, $in, $out] = ['none', null, null];
        } elseif ($live->source === 'fingerprint' && $live->site_id === null && ($live->in_time === null) !== ($live->out_time === null)) {
            [$kind, $in, $out] = ['half', $hm($live->in_time), $hm($live->out_time)];
        } else {
            return null;
        }
        $shift = Employment::shiftOn($e, $date);

        return [
            'employee' => ['id' => (string) $e['id'], 'code' => (int) $e['code'], 'name_ar' => (string) $e['name_ar'], 'name_en' => $e['name_en'] === null ? null : (string) $e['name_en']],
            'kind' => $kind,
            'in_time' => $in,
            'out_time' => $out,
            'shift' => ['start' => substr($shift['start'] ?? $settings['office_shift_start'], 0, 5), 'end' => substr($shift['end'] ?? $settings['office_shift_end'], 0, 5)],
            'day_version' => $live?->version,
            'decision' => $holds ? ['choice' => (string) $decision->choice, 'note' => $decision->note === null ? null : (string) $decision->note, 'deduction_days' => Decimal::of((string) $decision->deduction_days, 'deduction_days')] : null,
        ];
    }

    /** @param  array<string, string>  $settings */
    private function isOffDay(string $date, array $settings): bool
    {
        $weeklyOff = array_values(array_filter(array_map(fn (string $d) => strtolower(trim($d)), explode(',', $settings['weekly_off_office'] ?? ''))));

        return OffDays::leaveCodeFor($date, $weeklyOff, OfficialHoliday::datesBetween($date, $date) !== []) !== null;
    }

    private static function assertNotFuture(string $date): void
    {
        if ($date > EffectiveDays::today()) {
            throw AttendanceRefused::because(AttendanceRefusal::FutureDate);
        }
    }
}
