<?php

declare(strict_types=1);

namespace App\Modules\Reminders\Presentation;

use App\Modules\Attendance\Application\EffectiveDays;
use App\Modules\Reminders\Application\SendDateReminders;
use DateTimeImmutable;
use Illuminate\Console\Command;

/** Scheduled daily at 08:00 Cairo (routes/console.php); run by hand to replay a date. */
final class SendDateRemindersCommand extends Command
{
    protected $signature = 'reminders:send {date? : Y-m-d, defaults to today in Cairo}';

    protected $description = 'Queue the contract-end, probation-end and document-expiry reminders for HR';

    public function handle(): int
    {
        $date = $this->argument('date') ?? EffectiveDays::today();
        $parsed = is_string($date) ? DateTimeImmutable::createFromFormat('!Y-m-d', $date) : false;
        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            $this->error('The date must be Y-m-d.');

            return self::FAILURE;
        }
        SendDateReminders::dispatch($date);
        $this->info("Queued the date reminders for {$date}.");

        return self::SUCCESS;
    }
}
