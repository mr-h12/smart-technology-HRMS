<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Domain\Contracts;

use App\Modules\Attendance\Domain\Punch;

/**
 * The fingerprint device, read only (device link spec, "Reading the device"): its whole attendance log as punches, each named
 * by the user's name stored on the device and timed by the device's own clock (taken as Africa/Cairo, as the file's times are).
 */
interface PunchSourceInterface
{
    /**
     * @return array{punches: list<Punch>, skipped: int, device_time: ?string} skipped: records whose user id is not a positive number;
     *                                                                         device_time: the device clock, Y-m-d H:i:s
     *
     * @throws \RuntimeException when the device cannot be reached or read
     */
    public function read(string $host, int $port, int $commKey): array;
}
