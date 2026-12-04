<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Application;

use App\Modules\Attendance\Domain\AttendanceRefused;
use App\Modules\Attendance\Domain\Contracts\PunchFileReaderInterface;
use App\Modules\Attendance\Domain\DayRules;
use App\Modules\Attendance\Domain\Employment;
use App\Modules\Attendance\Domain\FingerprintDayStatus as Status;
use App\Modules\Attendance\Domain\OfficePunches;
use App\Modules\Attendance\Domain\Period;
use App\Modules\Attendance\Domain\Punch;
use App\Modules\Attendance\Infrastructure\Eloquent\AttendanceDay;
use App\Modules\Attendance\Infrastructure\PeriodGuard;
use App\Modules\Employees\Application\EmployeeRoster;
use App\Modules\Employees\Application\EmployeeRules;
use App\Modules\Employees\Domain\EmployeeType;
use App\Modules\Settings\Application\BusinessRules;
use App\Modules\Sites\Domain\SiteKind;
use App\Modules\Sites\Infrastructure\Eloquent\Site;
use App\Support\Database\ConcurrencyConflict;
use Illuminate\Support\Facades\DB;

/**
 * The fingerprint device's import for office staff (FP-4, docs/superpowers/specs/2026-11-17-fingerprint-import-design.md, "API").
 * Device names match employees by fingerprint name; each person-day's punches reduce to one office present day (OfficePunches).
 * The preview saves nothing; confirm plans again from the database and writes in one transaction, source `fingerprint`, HR's scope.
 *
 * @phpstan-type Existing array{in_time: ?string, out_time: ?string, source: string, leave_code: ?string, version: int}
 * @phpstan-type Day array{employee: array{id: string, code: int, name_ar: string, name_en: ?string}, date: string, in_time: ?string, out_time: ?string, punch_count: int, late_minutes: ?int, flags: list<string>, status: string, existing: Existing|null}
 * @phpstan-type Planned array{day: Day, row: array<string, mixed>, version: ?int}
 */
final class FingerprintImport
{
    /** Data rows across all sheets: a technical cap like AttendanceImport::MAX_ROWS. The October 2026 file has 548. */
    public const MAX_ROWS = 5000;

    public function __construct(
        private readonly EmployeeRoster $roster,
        private readonly AttendanceDays $writes,
        private readonly BusinessRules $rules,
        private readonly PunchFileReaderInterface $reader,
        private readonly int $maxRows = self::MAX_ROWS,
    ) {}

    /**
     * @return array{from: ?string, to: ?string, summary: array<string, int>, unmatched: list<array{device_name: string, device_user_ids: list<int>, days: int}>, days: list<Day>, errors: list<array{sheet: string, row: int, code: string, message: string}>}
     *
     * @throws AttendanceRefused for a file that is not the device's
     */
    public function preview(string $path): array
    {
        $plan = $this->plan($path);
        $days = array_column($plan['days'], 'day');
        $summary = ['punches' => $plan['punches'], 'days' => count($days), 'unmatched' => count($plan['unmatched']), 'errors' => count($plan['errors'])];
        foreach (Status::cases() as $s) {
            $summary[$s->value] = count(array_filter($days, fn (array $d) => $d['status'] === $s->value));
        }

        return ['from' => $plan['from'], 'to' => $plan['to'], 'summary' => $summary, 'unmatched' => $plan['unmatched'], 'days' => $days, 'errors' => $plan['errors']];
    }

    /**
     * @param  list<array{employee_id: string, date: string, version: int}>  $replace  HR's ticks, each with the version of the day HR saw
     * @return array{written: int, refreshed: int, replaced: int, unchanged: int, skipped: int, errors: list<array{employee_id: string, date: string, code: string, message: string}>}
     */
    public function confirm(string $path, array $replace): array
    {
        return $this->apply($this->plan($path)['days'], $replace);
    }

    /**
     * Writes the planned days: new and refresh always, a conflict or leave day only when ticked at the version HR saw. Confirm and
     * the device link both write through here; the device link passes no ticks, so it writes only new and refresh days.
     *
     * @param  list<Planned>  $days
     * @param  list<array{employee_id: string, date: string, version: int}>  $replace
     * @return array{written: int, refreshed: int, replaced: int, unchanged: int, skipped: int, errors: list<array{employee_id: string, date: string, code: string, message: string}>}
     */
    public function apply(array $days, array $replace): array
    {
        $ticks = [];
        foreach ($replace as $r) {
            $ticks[$r['employee_id'].'|'.$r['date']] = (int) $r['version'];
        }
        $result = ['written' => 0, 'refreshed' => 0, 'replaced' => 0, 'unchanged' => 0, 'skipped' => 0, 'errors' => []];
        $writes = [];
        foreach ($days as $p) {
            $d = $p['day'];
            $key = $d['employee']['id'].'|'.$d['date'];
            $status = Status::from($d['status']);
            if ($status === Status::Unchanged) {
                $result['unchanged']++;
            } elseif (in_array($status, [Status::New, Status::Refresh], true)) {
                $writes[] = [$p, $status === Status::New ? 'written' : 'refreshed'];
            } elseif (in_array($status, [Status::Conflict, Status::Leave], true) && isset($ticks[$key])) {
                if ($ticks[$key] === ($d['existing']['version'] ?? null)) {
                    $writes[] = [$p, 'replaced'];
                } else {
                    // the day changed since HR saw it: kept, and reported as every stale write is
                    $result['skipped']++;
                    $result['errors'][] = ['employee_id' => $d['employee']['id'], 'date' => $d['date'], 'code' => ConcurrencyConflict::CODE, 'message' => ConcurrencyConflict::message()];
                }
            } else {
                $result['skipped']++;   // locked, not office, or a conflict or leave day HR did not tick
            }
        }
        // Rows are locked in (employee id, date) order, as AttendanceImport::confirm() and bulk() lock them, so they cannot deadlock.
        usort($writes, fn (array $a, array $b) => strcmp($a[0]['day']['employee']['id'].$a[0]['day']['date'], $b[0]['day']['employee']['id'].$b[0]['day']['date']));
        DB::transaction(function () use ($writes, &$result): void {
            foreach ($writes as [$p, $counter]) {
                $d = $p['day'];
                try {
                    // writeCell is its own savepoint: a refused day never aborts the others
                    $this->writes->writeCell($p['row'], $d['date'], ['version' => $p['version'], 'site_id' => null, 'in_time' => $d['in_time'], 'out_time' => $d['out_time']], null, 'fingerprint');
                    $result[$counter]++;
                } catch (AttendanceRefused|ConcurrencyConflict|DayRulesViolated $e) {
                    $reason = AttendanceImport::reason($e);
                    $result['skipped']++;
                    $result['errors'][] = ['employee_id' => $d['employee']['id'], 'date' => $d['date'], 'code' => $reason['error'], 'message' => $reason['message']];
                }
            }
        });

        return $result;
    }

    /**
     * Reads the file, then plans its punches.
     *
     * @return array{from: ?string, to: ?string, punches: int, unmatched: list<array{device_name: string, device_user_ids: list<int>, days: int}>, days: list<Planned>, errors: list<array{sheet: string, row: int, code: string, message: string}>}
     */
    private function plan(string $path): array
    {
        $file = $this->reader->read($path, $this->maxRows, EffectiveDays::today());
        $errors = array_map(fn (array $e) => [
            'sheet' => $e['sheet'], 'row' => $e['row'], 'code' => $e['code']->value, 'message' => (string) __('attendance.fingerprint.'.$e['code']->value),
        ], $file['errors']);

        return [...$this->planFrom($file['punches']), 'errors' => $errors];
    }

    /**
     * Matches punches (from the file or the device) to employees and gives each matched person-day its status, from the database now.
     *
     * @param  list<Punch>  $punches
     * @return array{from: ?string, to: ?string, punches: int, unmatched: list<array{device_name: string, device_user_ids: list<int>, days: int}>, days: list<Planned>}
     */
    public function planFrom(array $punches): array
    {
        $dates = array_map(fn (Punch $p) => $p->date, $punches);

        $byName = $this->roster->byFingerprintNames(array_values(array_unique(array_map(fn (Punch $p) => $p->deviceName, $punches))));
        $times = [];       // employee id => date => list of H:i:s
        $employees = [];   // employee id => roster row
        /** @var array<string, array{device_name: string, ids: array<int, true>, dates: array<string, true>}> $unmatched in-file key => first spelling, ids, dates */
        $unmatched = [];
        foreach ($punches as $p) {
            $e = $byName[$p->deviceName] ?? null;
            if ($e === null) {
                // one line per name as the file spells it, case and ASCII spaces aside (decision 1)
                $k = EmployeeRules::fingerprintKey($p->deviceName);
                $unmatched[$k] ??= ['device_name' => $p->deviceName, 'ids' => [], 'dates' => []];
                $unmatched[$k]['ids'][$p->deviceUserId] = true;
                $unmatched[$k]['dates'][$p->date] = true;

                continue;
            }
            $employees[(string) $e['id']] = $e;
            // two device ids may resolve to one employee and both hold the same punch
            $times[(string) $e['id']][$p->date][$p->time] = true;
        }

        $stored = $this->storedDays(array_keys($employees), $dates);
        $settings = $this->rules->all();
        $locked = [];
        $days = [];
        foreach ($times as $id => $byDate) {
            $e = $employees[$id];
            foreach ($byDate as $date => $set) {
                $period = Period::containing(EmployeeType::Office, $date);
                $isLocked = $locked[$period->start] ??= PeriodGuard::isLocked($period);
                $days[] = $this->day($e, (string) $date, array_keys($set), $stored[$id][$date] ?? null, $isLocked, $settings);
            }
        }
        usort($days, fn (array $a, array $b) => [$a['day']['employee']['code'], $a['day']['date']] <=> [$b['day']['employee']['code'], $b['day']['date']]);

        $lines = array_map(function (array $u): array {
            $ids = array_keys($u['ids']);
            sort($ids);

            return ['device_name' => (string) $u['device_name'], 'device_user_ids' => $ids, 'days' => count($u['dates'])];
        }, array_values($unmatched));
        usort($lines, fn (array $a, array $b) => strcmp($a['device_name'], $b['device_name']));

        return [
            'from' => $dates === [] ? null : min($dates),
            'to' => $dates === [] ? null : max($dates),
            'punches' => count($punches),
            'unmatched' => $lines,
            'days' => $days,
        ];
    }

    /**
     * One person-day and its status, the first of the spec's table that applies.
     *
     * @param  array<string, mixed>  $e  an EmployeeRoster row
     * @param  non-empty-list<string>  $punchTimes  H:i:s, distinct
     * @param  array{row: AttendanceDay, kind: ?string, leave_code: ?string}|null  $stored  the live stored day
     * @param  array<string, string>  $settings
     * @return Planned
     */
    private function day(array $e, string $date, array $punchTimes, ?array $stored, bool $locked, array $settings): array
    {
        $shift = Employment::shiftOn($e, $date);
        // H:i on both sides, so the early-leave comparison never meets a stored HH:MM:SS
        $start = substr($shift['start'] ?? $settings['office_shift_start'], 0, 5);
        $end = substr($shift['end'] ?? $settings['office_shift_end'], 0, 5);
        $reduced = OfficePunches::reduce($punchTimes, $start, $end);
        [$in, $out] = [$reduced->inTime, $reduced->outTime];

        $row = $stored['row'] ?? null;
        $source = $row === null ? null : (string) $row->source;
        $hm = fn (mixed $t) => $t === null ? null : substr((string) $t, 0, 5);
        [$storedIn, $storedOut] = [$hm($row?->in_time), $hm($row?->out_time)];
        if ($source === 'fingerprint') {
            // a refresh never clears a stored time: a partial file after a full one keeps the punch it lacks (planner's call)
            [$in, $out] = [$in ?? $storedIn, $out ?? $storedOut];
        }

        $office = Employment::typeOn($e, $date) === EmployeeType::Office;
        $status = match (true) {
            ! $office => Status::NotOffice,
            $locked => Status::Locked,
            $row === null || $source === 'derived' => Status::New,
            $row->site_id === null && [$storedIn, $storedOut] === [$in, $out] => Status::Unchanged,
            $source === 'fingerprint' => Status::Refresh,
            ($stored['kind'] ?? null) === SiteKind::Leave->value => Status::Leave,
            default => Status::Conflict,
        };

        $flags = [];
        if ($office) {
            if (($in === null) !== ($out === null)) {
                $flags[] = 'missing_punch';
            }
            if ($out !== null && $out < $end) {
                $flags[] = 'early_leave';
            }
        }
        $showsStored = in_array($status, [Status::Unchanged, Status::Refresh, Status::Leave, Status::Conflict], true);

        return [
            'day' => [
                'employee' => ['id' => (string) $e['id'], 'code' => (int) $e['code'], 'name_ar' => (string) $e['name_ar'], 'name_en' => $e['name_en'] === null ? null : (string) $e['name_en']],
                'date' => $date,
                'in_time' => $in,
                'out_time' => $out,
                'punch_count' => $reduced->punchCount,
                'late_minutes' => $office && $in !== null ? DayRules::officeLateMinutes($in, $start, (int) $settings['office_grace_minutes']) : null,
                'flags' => $flags,
                'status' => $status->value,
                'existing' => $showsStored && $row !== null ? [
                    'in_time' => $storedIn, 'out_time' => $storedOut, 'source' => (string) $source,
                    'leave_code' => ($stored['kind'] ?? null) === SiteKind::Leave->value ? ($stored['leave_code'] ?? null) : null, 'version' => (int) $row->version,
                ] : null,
            ],
            'row' => $e,
            // writeCell checks it: a live row (a derived one too) needs its exact version, no live row needs null
            'version' => $row === null ? null : (int) $row->version,
        ];
    }

    /**
     * The live stored days of $ids between the file's first and last date, with their site's kind (a deleted site included).
     *
     * @param  list<string>  $ids
     * @param  list<string>  $dates
     * @return array<string, array<string, array{row: AttendanceDay, kind: ?string, leave_code: ?string}>>
     */
    private function storedDays(array $ids, array $dates): array
    {
        if ($ids === [] || $dates === []) {
            return [];
        }
        $rows = AttendanceDay::whereIn('employee_id', $ids)->whereBetween('date', [min($dates), max($dates)])->get();
        $sites = Site::withTrashed()->whereIn('id', $rows->pluck('site_id')->filter()->unique()->values()->all())->get(['id', 'kind', 'leave_code'])->keyBy('id');
        $out = [];
        foreach ($rows as $r) {
            $site = $r->site_id === null ? null : $sites->get($r->site_id);
            $out[(string) $r->employee_id][substr((string) $r->date, 0, 10)] = [
                'row' => $r, 'kind' => $site?->kind === null ? null : (string) $site->kind, 'leave_code' => $site?->leave_code === null ? null : (string) $site->leave_code,
            ];
        }

        return $out;
    }
}
