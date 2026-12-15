<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Presentation\Console;

use App\Modules\Attendance\Application\EffectiveDays;
use App\Modules\Payroll\Application\SendCashInstallmentAlert;
use DateTimeImmutable;
use Illuminate\Console\Command;

/** Scheduled daily at 08:00 Cairo (routes/console.php); run by hand to replay a date. */
final class AlertCashInstallmentsDueCommand extends Command
{
    protected $signature = 'advances:alert-cash-due {date? : Y-m-d, defaults to today in Cairo}';

    protected $description = 'Queue the alert for cash advance installments that are due and not yet repaid';

    public function handle(): int
    {
        $date = $this->argument('date') ?? EffectiveDays::today();
        $parsed = is_string($date) ? DateTimeImmutable::createFromFormat('!Y-m-d', $date) : false;
        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            $this->error('The date must be Y-m-d.');

            return self::FAILURE;
        }
        SendCashInstallmentAlert::dispatch($date);
        $this->info("Queued the cash installment alert for {$date}.");

        return self::SUCCESS;
    }
}
