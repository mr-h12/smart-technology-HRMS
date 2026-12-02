<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Infrastructure;

use App\Modules\Attendance\Domain\Contracts\PunchSourceInterface;
use App\Modules\Attendance\Domain\Punch;
use RuntimeException;
use Throwable;
use ZkTeco\TCP\Device;

/**
 * A ZKTeco device over its TCP protocol (msaied/zkteco 0.2.2, owner-approved 2026-11-29). Only the read methods are called:
 * users, the attendance log and the clock. Nothing on the device is cleared, written or set.
 */
final class ZkTecoPunchSource implements PunchSourceInterface
{
    private const TIMEOUT_SECONDS = 10.0;

    public function read(string $host, int $port, int $commKey): array
    {
        $device = new Device($host, $port, $commKey, self::TIMEOUT_SECONDS);
        try {
            $device->connect();
            $names = [];
            foreach ($device->users()->all() as $u) {
                $names[$u->userId] = $u->name;
            }
            $punches = [];
            $skipped = 0;
            foreach ($device->attendance()->all() as $r) {
                if (! ctype_digit($r->userId) || (int) $r->userId < 1) {
                    $skipped++;

                    continue;
                }
                $name = trim($names[$r->userId] ?? '', " \t\n\r\f\x0B");
                $punches[] = new Punch((int) $r->userId, $name === '' ? $r->userId : $name, $r->recordedAt->format('Y-m-d'), $r->recordedAt->format('H:i:s'));
            }
            $clock = $device->info()->time()->format('Y-m-d H:i:s');

            return ['punches' => $punches, 'skipped' => $skipped, 'device_time' => $clock];
        } catch (Throwable $e) {
            // the class name only: the package's message can name the host
            throw new RuntimeException('device_unreachable: '.$e::class, 0, $e);
        } finally {
            try {
                $device->disconnect();
            } catch (Throwable) {
                // already closed
            }
        }
    }
}
