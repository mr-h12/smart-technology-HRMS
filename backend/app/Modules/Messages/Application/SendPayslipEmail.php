<?php

declare(strict_types=1);

namespace App\Modules\Messages\Application;

use App\Modules\Messages\Domain\Contracts\PayslipMailer;
use App\Modules\Messages\Infrastructure\Eloquent\EmployeeMessage;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Sends one logged payslip email (owner, 2026-12-16) once its payslip PDF is rendered: while the export is still pending it waits and
 * tries again; a failed or deleted export, or three failed sends, mark the message failed. A message no longer queued is left alone,
 * so a replayed job never sends twice. Logs carry the message id only, never the address.
 */
final class SendPayslipEmail implements ShouldQueue
{
    use Queueable;

    /** Waits for the PDF count as tries: 20 tries 30 s apart cover a slow render. */
    public int $tries = 20;

    public int $maxExceptions = 3;

    public int $timeout = 60;

    public function __construct(public readonly string $messageId)
    {
        $this->onConnection('redis')->onQueue('maintenance');
        $this->afterCommit();
    }

    public function handle(PayslipMailer $mailer): void
    {
        $m = EmployeeMessage::find($this->messageId);
        if ($m === null || $m->status !== 'queued') {
            return;
        }
        $export = DB::table('hr_form_exports')->where('id', $m->export_id)->whereNull('deleted_at')->first();
        if ($export === null || $export->status === 'failed') {
            $this->mark($m, 'failed', 'pdf_failed');

            return;
        }
        if ($export->status !== 'ready') {
            $this->release(30);

            return;
        }
        $pdf = Storage::disk('local')->get((string) $export->storage_path);
        if ($pdf === null) {
            $this->mark($m, 'failed', 'pdf_missing');

            return;
        }
        $month = substr((string) DB::table('payroll_periods')->where('id', $export->payroll_period_id)->value('period_end'), 0, 7);
        $mailer->send((string) $m->email, (string) __('messages.payslip_email.subject', ['month' => $this->month($month)], 'ar'), (string) $m->body, $pdf, "payslip-{$month}.pdf");
        $this->mark($m, 'sent', null);
    }

    public function failed(?Throwable $exception): void
    {
        Log::warning('messages.payslip_email_failed', ['message_id' => $this->messageId]);
        $m = EmployeeMessage::find($this->messageId);
        if ($m !== null && $m->status === 'queued') {
            $this->mark($m, 'failed', 'send_failed');
        }
    }

    private function mark(EmployeeMessage $m, string $status, ?string $failure): void
    {
        $m->update(['status' => $status, 'failure' => $failure, 'delivered_at' => $status === 'sent' ? now() : null]);
    }

    /** «10/2026» from «2026-10». */
    private function month(string $yearMonth): string
    {
        [$year, $month] = array_pad(explode('-', $yearMonth), 2, '');

        return (int) $month.'/'.$year;
    }
}
