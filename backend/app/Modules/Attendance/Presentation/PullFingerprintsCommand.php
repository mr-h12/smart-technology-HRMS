<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Presentation;

use App\Modules\Attendance\Application\FingerprintDevices;
use App\Modules\Attendance\Application\PullFingerprints;
use Illuminate\Console\Command;

/** Scheduled every 15 minutes (routes/console.php); does nothing while the device link is off. */
final class PullFingerprintsCommand extends Command
{
    protected $signature = 'attendance:pull-fingerprints';

    protected $description = 'Queue a pull of the fingerprint device';

    public function handle(): int
    {
        if (! FingerprintDevices::device()->enabled) {
            $this->info('The fingerprint device link is off.');

            return self::SUCCESS;
        }
        PullFingerprints::dispatch();
        $this->info('Queued a fingerprint device pull.');

        return self::SUCCESS;
    }
}
