<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Application;

use App\Modules\Audit\Infrastructure\SystemLog;
use App\Modules\Identity\Application\Rbac\PermissionHolders;
use App\Modules\Notifications\Application\Notifier;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Tells every holder of payroll.manage.all about each cash installment due on or before $date that is not yet repaid (AdvanceLedger::cashDue):
 * payroll never deducts it, so HR collects it by hand. An installment stays due until repaid, so the next run makes up a missed or failed
 * one, and the alert is sent once per (user, advance, due date), whatever the amount later becomes. The data holds ids, a date and the unpaid amount.
 */
final class SendCashInstallmentAlert implements ShouldQueue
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

    public function handle(AdvanceLedger $ledger, Notifier $notifier, PermissionHolders $holders): void
    {
        $due = $ledger->cashDue($this->date);
        if ($due === []) {
            return;
        }
        foreach ($holders->userIds('payroll.manage.all') as $userId) {
            foreach ($due as $r) {
                // 'amount' is a deliberate exception to Notifier's ids-only rule: these holders already see advances, and the alert text needs it.
                $notifier->notifyOnce($userId, 'advance_cash_installment_due', $r['due_date'], ['employee_id' => $r['employee_id'], 'advance_id' => $r['advance_id'], 'due_date' => $r['due_date'], 'amount' => $r['amount']], $r['advance_id']);
            }
        }
    }

    public function failed(Throwable $e): void
    {
        Log::error('advances.cash_due_alert_failed', ['date' => $this->date, 'error' => SystemLog::message($e)]);
    }
}
