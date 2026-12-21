<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Application;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

/**
 * One device pull on the `maintenance` queue, every 15 minutes and from HR's «سحب الآن». Unique, so a button press during a running
 * pull adds nothing. One try: a failed pull is counted by FingerprintDevices and the next scheduled one is the retry.
 */
final class PullFingerprints implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $tries = 1;

    public int $uniqueFor = 600;

    public function __construct()
    {
        $this->onQueue('maintenance');
    }

    public function handle(FingerprintDevices $devices): void
    {
        $devices->pull();
    }
}
