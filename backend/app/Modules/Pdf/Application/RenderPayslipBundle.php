<?php

declare(strict_types=1);

namespace App\Modules\Pdf\Application;

use App\Modules\Pdf\Domain\Contracts\PdfRendererInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/** Renders every current payslip of a period into one stored PDF (design 2026-11-29); the key names the set it was asked for. */
final class RenderPayslipBundle implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public readonly string $periodId, public readonly string $key)
    {
        $this->onConnection('redis')->onQueue('pdf');
        $this->afterCommit();
    }

    public function handle(PdfRendererInterface $renderer, PayslipBundle $bundle): void
    {
        try {
            $rows = $bundle->currentRows($this->periodId);
            $path = $bundle->path($this->periodId, $this->key);
            $disk = Storage::disk('local');
            // The set moved on since this job was queued (a reissue, a reopen): the newer set has its own request.
            if ($rows !== [] && $bundle->key($rows) === $this->key && ! $disk->exists($path)) {
                $pdf = $renderer->pdf($bundle->html($rows), 240);
                if (! str_starts_with($pdf, '%PDF-')) {
                    throw new RuntimeException('Invalid PDF output.');
                }
                $temporary = 'hr-forms/tmp/'.Str::uuid7().'.pdf';
                try {
                    if (! $disk->put($temporary, $pdf) || ! $disk->move($temporary, $path)) {
                        throw new RuntimeException('PDF storage unavailable.');
                    }
                } finally {
                    $disk->delete($temporary);
                }
                // Only the file of the set that is current now stands: a slow job whose set was replaced meanwhile must not delete the newer file.
                $keep = $bundle->path($this->periodId, $bundle->key($bundle->currentRows($this->periodId)));
                $disk->delete(array_values(array_filter($disk->files(PayslipBundle::directory($this->periodId)), fn (string $file) => $file !== $keep)));
            }
            Cache::forget(PayslipBundle::pendingKey($this->key));
        } catch (Throwable) {
            throw new RuntimeException('payslip_bundle_render_failed');
        }
    }

    public function failed(?Throwable $exception): void
    {
        PayslipBundle::markFailed($this->key);
        Log::warning('payslip_bundle_render_failed', ['payroll_period_id' => $this->periodId]);
    }
}
