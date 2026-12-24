<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Application;

use App\Modules\Attendance\Domain\Contracts\PunchSourceInterface;
use App\Modules\Attendance\Domain\FingerprintDayStatus as Status;
use App\Modules\Attendance\Domain\Punch;
use App\Modules\Attendance\Infrastructure\Eloquent\FingerprintDayKeep;
use App\Modules\Attendance\Infrastructure\Eloquent\FingerprintDevice;
use App\Modules\Attendance\Infrastructure\Eloquent\FingerprintPunch;
use App\Modules\Audit\Infrastructure\AuditLog;
use App\Modules\Audit\Infrastructure\SystemLog;
use App\Modules\Identity\Application\Rbac\PermissionHolders;
use App\Modules\Notifications\Application\Notifier;
use App\Support\Database\ConcurrencyConflict;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * The fingerprint device link (docs/superpowers/specs/2026-11-29-fingerprint-device-link-design.md). A pull stores the device's new
 * punches, then plans every person-day that gained one with the import's rules: new and refresh days are written at once, conflict
 * and leave days wait for HR (the waiting list), where HR replaces or keeps each. A kept day waits again only after a newer punch.
 *
 * @phpstan-import-type Planned from FingerprintImport
 */
final class FingerprintDevices
{
    /** Failed pulls in a row (every 15 minutes: one hour) before HR and the Developer hear of it once (owner, 2026-11-29). */
    public const FAILURES_BEFORE_NOTICE = 4;

    /** How far back the waiting list looks: about four office periods, so a day of a period not yet locked is never missed. */
    private const WAITING_DAYS = 120;

    public function __construct(
        private readonly FingerprintImport $import,
        private readonly PunchSourceInterface $source,
        private readonly Notifier $notifier,
        private readonly PermissionHolders $holders,
    ) {}

    public static function device(): FingerprintDevice
    {
        return FingerprintDevice::query()->orderBy('created_at')->firstOrFail();
    }

    /** @return array<string, mixed> what HR sees: the link's state, never its address or key */
    public function status(): array
    {
        $d = self::device();

        return [
            'enabled' => $d->enabled,
            'configured' => $d->host !== null,
            'last_pull_at' => $d->last_pull_at?->toIso8601String(),
            'last_success_at' => $d->last_success_at?->toIso8601String(),
            'last_error' => $d->last_error,
            'failures' => $d->failures,
            'device_time' => $d->device_time,
            'server_time' => now('Africa/Cairo')->format('Y-m-d H:i:s'),
            'punches' => FingerprintPunch::query()->count(),
            'waiting' => count($this->waiting()['days']),
        ];
    }

    /** @return array{enabled: bool, host: ?string, port: int, comm_key_set: bool, version: int} the Developer's settings, the key as set or not */
    public function settings(): array
    {
        $d = self::device();

        return ['enabled' => $d->enabled, 'host' => $d->host, 'port' => $d->port, 'comm_key_set' => $d->comm_key !== null, 'version' => $d->version];
    }

    /**
     * @param  array{enabled: bool, host: ?string, port: int, comm_key?: ?string, clear_comm_key?: bool, version: int}  $input
     * @return array{enabled: bool, host: ?string, port: int, comm_key_set: bool, version: int}
     */
    public function updateSettings(array $input): array
    {
        DB::transaction(function () use ($input): void {
            $d = FingerprintDevice::query()->orderBy('created_at')->lockForUpdate()->firstOrFail();
            if ($d->version !== $input['version']) {
                throw new ConcurrencyConflict;
            }
            $before = ['enabled' => $d->enabled, 'host' => $d->host, 'port' => $d->port, 'comm_key_set' => $d->comm_key !== null];
            $d->fill(['enabled' => $input['enabled'], 'host' => $input['host'], 'port' => $input['port']]);
            if (($input['clear_comm_key'] ?? false) === true) {
                $d->comm_key = null;
            } elseif (($input['comm_key'] ?? null) !== null) {
                $d->comm_key = $input['comm_key'];
            }
            $d->version++;
            $d->save();
            $after = ['enabled' => $d->enabled, 'host' => $d->host, 'port' => $d->port, 'comm_key_set' => $d->comm_key !== null];
            // the key itself never reaches the audit log, only whether one is set
            AuditLog::record('UPDATED', 'fingerprint_devices', (string) $d->getKey(), $before, $after);
        });

        return $this->settings();
    }

    /**
     * One pull: read the device, store its new punches, write the new and refresh days they make, and tell HR when days wait.
     * A failure is counted, not thrown: the next scheduled pull is the retry.
     *
     * @return array{stored: int, written: int, refreshed: int, waiting: int, unmatched: int}|null null when the link is off or failed
     */
    public function pull(): ?array
    {
        $d = self::device();
        if (! $d->enabled || $d->host === null) {
            return null;
        }
        $now = now();
        try {
            $read = $this->source->read((string) $d->host, $d->port, (int) ($d->comm_key ?? 0));
        } catch (Throwable $e) {
            $this->failed($d, $e);

            return null;
        }

        $result = DB::transaction(function () use ($read, $now): array {
            $fresh = $this->store($read['punches'], $now);
            $affected = [];   // date => device names that gained a punch that day
            foreach ($fresh as $p) {
                $affected[$p->date][$p->deviceName] = true;
            }
            $plan = $this->import->planFrom($this->storedFor($affected));
            $days = array_values(array_filter($plan['days'], fn (array $p) => isset($affected[$p['day']['date']])));
            // a newer punch brings a kept day back to the waiting list
            foreach ($days as $p) {
                FingerprintDayKeep::query()->where(['employee_id' => $p['day']['employee']['id'], 'date' => $p['day']['date']])->get()->each->delete();
            }
            $written = $this->import->apply($days, []);
            $waiting = count(array_filter($days, fn (array $p) => in_array($p['day']['status'], [Status::Conflict->value, Status::Leave->value], true)));

            return ['stored' => count($fresh), 'written' => $written['written'], 'refreshed' => $written['refreshed'], 'waiting' => $waiting, 'unmatched' => count($plan['unmatched'])];
        });

        $d->fill(['last_pull_at' => $now, 'last_success_at' => $now, 'last_error' => null, 'failures' => 0, 'failure_notified' => false, 'device_time' => $read['device_time']])->save();
        if ($result['waiting'] > 0) {
            $ref = (string) Str::uuid7();   // one notice per pull that leaves days waiting (owner, 2026-11-29)
            foreach ($this->holders->userIds('attendance.edit.all') as $id) {
                $this->notifier->notifyOnce($id, 'fingerprint_days_waiting', EffectiveDays::today(), ['count' => $result['waiting']], $ref);
            }
        }

        return $result;
    }

    /**
     * The conflict and leave days of the stored punches over the last two periods that HR has not kept at their current version.
     *
     * @return array{days: list<array<string, mixed>>, unmatched: list<array{device_name: string, device_user_ids: list<int>, days: int}>}
     */
    public function waiting(): array
    {
        $plan = $this->import->planFrom($this->storedSince(now('Africa/Cairo')->subDays(self::WAITING_DAYS)->toDateString()));
        $keeps = [];
        foreach (FingerprintDayKeep::query()->get(['employee_id', 'date', 'kept_version']) as $k) {
            $keeps[$k->employee_id.'|'.substr((string) $k->date, 0, 10)] = (int) $k->kept_version;
        }
        $days = [];
        foreach ($plan['days'] as $p) {
            $d = $p['day'];
            $kept = $keeps[$d['employee']['id'].'|'.$d['date']] ?? null;
            if (in_array($d['status'], [Status::Conflict->value, Status::Leave->value], true) && $kept !== ($d['existing']['version'] ?? null)) {
                $days[] = $d;
            }
        }

        return ['days' => $days, 'unmatched' => $plan['unmatched']];
    }

    /**
     * HR's decision on waiting days: replace writes the ticked ones at the version HR saw; keep records HR's keep at that version.
     *
     * @param  list<array{employee_id: string, date: string, version: int}>  $replace
     * @param  list<array{employee_id: string, date: string, version: int}>  $keep
     * @return array{replaced: int, kept: int, errors: list<array{employee_id: string, date: string, code: string, message: string}>}
     */
    public function decide(array $replace, array $keep): array
    {
        $plan = $this->import->planFrom($this->storedSince(now('Africa/Cairo')->subDays(self::WAITING_DAYS)->toDateString()));
        $byKey = [];
        foreach ($plan['days'] as $p) {
            $byKey[$p['day']['employee']['id'].'|'.$p['day']['date']] = $p;
        }
        // only days that still wait: a tick on a day that is new or refreshed by now does nothing here (the pull writes it)
        $ticked = array_values(array_filter(array_map(fn (array $r) => $byKey[$r['employee_id'].'|'.$r['date']] ?? null, $replace),
            fn (?array $p) => $p !== null && in_array($p['day']['status'], [Status::Conflict->value, Status::Leave->value], true)));
        $result = $this->import->apply($ticked, $replace);

        $kept = 0;
        DB::transaction(function () use ($keep, $byKey, &$kept, &$result): void {
            foreach ($keep as $k) {
                $day = $byKey[$k['employee_id'].'|'.$k['date']]['day'] ?? null;
                if ($day === null || ! in_array($day['status'], [Status::Conflict->value, Status::Leave->value], true) || ($day['existing']['version'] ?? null) !== $k['version']) {
                    $result['errors'][] = ['employee_id' => $k['employee_id'], 'date' => $k['date'], 'code' => ConcurrencyConflict::CODE, 'message' => ConcurrencyConflict::message()];

                    continue;
                }
                FingerprintDayKeep::query()->where(['employee_id' => $k['employee_id'], 'date' => $k['date']])->get()->each->delete();
                FingerprintDayKeep::create(['employee_id' => $k['employee_id'], 'date' => $k['date'], 'kept_version' => $k['version'], 'kept_at' => now()]);
                $kept++;
            }
        });

        return ['replaced' => $result['replaced'], 'kept' => $kept, 'errors' => $result['errors']];
    }

    /**
     * Inserts the punches not stored yet and returns them (one per device user, date and time).
     *
     * @param  list<Punch>  $punches
     * @return list<Punch>
     */
    private function store(array $punches, \DateTimeInterface $now): array
    {
        if ($punches === []) {
            return [];
        }
        $dates = array_map(fn (Punch $p) => $p->date, $punches);
        $known = [];
        foreach (DB::table('fingerprint_punches')->whereBetween('date', [min($dates), max($dates)])->get(['device_user_id', 'date', 'time']) as $r) {
            $known[$r->device_user_id.'|'.$r->date.'|'.$r->time] = true;
        }
        $fresh = [];
        foreach ($punches as $p) {
            $key = $p->deviceUserId.'|'.$p->date.'|'.$p->time;
            if (! isset($known[$key])) {
                $known[$key] = true;
                $fresh[] = $p;
            }
        }
        foreach (array_chunk($fresh, 500) as $chunk) {
            DB::table('fingerprint_punches')->insertOrIgnore(array_map(fn (Punch $p) => [
                'id' => (string) Str::uuid7(), 'device_user_id' => $p->deviceUserId, 'device_name' => $p->deviceName, 'date' => $p->date, 'time' => $p->time, 'pulled_at' => $now,
            ], $chunk));
        }

        return $fresh;
    }

    /**
     * Every stored punch of the device names and dates that gained one, so a day is planned from all its punches.
     *
     * @param  array<string, array<string, true>>  $affected  date => device names
     * @return list<Punch>
     */
    private function storedFor(array $affected): array
    {
        if ($affected === []) {
            return [];
        }
        $rows = DB::table('fingerprint_punches')->whereIn('date', array_keys($affected))->orderBy('date')->orderBy('time')->get();

        return array_values(array_map(self::punch(...), array_filter($rows->all(), fn (object $r) => isset($affected[(string) ((array) $r)['date']][(string) ((array) $r)['device_name']]))));
    }

    /** @return list<Punch> */
    private function storedSince(string $from): array
    {
        return array_values(array_map(self::punch(...), DB::table('fingerprint_punches')->where('date', '>=', $from)->orderBy('date')->orderBy('time')->get()->all()));
    }

    private static function punch(object $r): Punch
    {
        /** @var array{device_user_id: int|string, device_name: string, date: string, time: string} $a */
        $a = (array) $r;

        return new Punch((int) $a['device_user_id'], $a['device_name'], substr($a['date'], 0, 10), substr($a['time'], 0, 8));
    }

    private function failed(FingerprintDevice $d, Throwable $e): void
    {
        // no host, key or personal data in the log; the code says what went wrong
        Log::warning('attendance.fingerprint_pull_failed', ['error' => SystemLog::message($e)]);
        $d->fill(['last_pull_at' => now(), 'last_error' => 'device_unreachable', 'failures' => $d->failures + 1]);
        if ($d->failures >= self::FAILURES_BEFORE_NOTICE && ! $d->failure_notified) {
            $ids = array_values(array_unique([...$this->holders->userIds('attendance.edit.all'), ...$this->holders->userIds('fingerprint_device.manage.all')]));
            foreach ($ids as $id) {
                $this->notifier->notifyOnce($id, 'fingerprint_device_down', EffectiveDays::today(), ['failures' => $d->failures], (string) Str::uuid7());
            }
            $d->failure_notified = true;
        }
        $d->save();
    }
}
