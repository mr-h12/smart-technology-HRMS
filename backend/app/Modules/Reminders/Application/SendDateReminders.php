<?php

declare(strict_types=1);

namespace App\Modules\Reminders\Application;

use App\Modules\Audit\Infrastructure\SystemLog;
use App\Modules\Identity\Application\Rbac\PermissionHolders;
use App\Modules\Notifications\Application\Notifier;
use App\Modules\Reminders\Domain\ReminderType;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends each reminder due on $date (DateReminders::due) to every holder of reminder.view.all, once per (user, type, event date, ref):
 * an event stays due until its date, so a missed or failed run is made up by the next one, and an unchanged event never repeats.
 * The ref is the document for a document expiry, else the employee. The data holds ids and dates only (§9).
 */
final class SendDateReminders implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $tries = 3;

    public function __construct(public string $date)
    {
        $this->onQueue('maintenance');
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(DateReminders $reminders, Notifier $notifier, PermissionHolders $holders): void
    {
        $due = $reminders->due($this->date);
        if ($due === []) {
            return;
        }
        foreach ($holders->userIds('reminder.view.all') as $userId) {
            foreach ($due as $r) {
                $data = ['employee_id' => $r['employee_id'], 'event_date' => $r['event_date']];
                if ($r['document_id'] !== null) {
                    $data += ['document_id' => $r['document_id'], 'kind' => $r['kind']];
                }
                $notifier->notifyOnce($userId, ReminderType::from($r['type'])->notificationType(), $r['event_date'], $data, $r['document_id'] ?? $r['employee_id']);
            }
        }
    }

    public function failed(Throwable $e): void
    {
        Log::error('reminders.send_failed', ['date' => $this->date, 'error' => SystemLog::message($e)]);
    }
}
