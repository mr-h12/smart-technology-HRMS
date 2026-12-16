<?php

declare(strict_types=1);

namespace App\Modules\Reports\Application;

use App\Modules\Pdf\Domain\Contracts\PdfRendererInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/** Renders one «التقارير» PDF on the `pdf` queue (HrReportsPdf); the key names the figures it was asked for. */
final class RenderHrReportPdf implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 180;

    /** @param  array{0: string, 1: string, 2: ?string, 3: ?string}  $filters  from, to, type, site */
    public function __construct(public readonly string $report, public readonly array $filters, public readonly string $key)
    {
        $this->onConnection('redis')->onQueue('pdf');
        $this->afterCommit();
    }

    public function handle(PdfRendererInterface $renderer, HrReportsPdf $pdf): void
    {
        try {
            $pdf->render($this->report, $this->filters, $this->key, fn (string $html) => $renderer->pdf($html, 150));
        } catch (Throwable) {
            throw new RuntimeException('hr_report_pdf_render_failed');
        }
    }

    public function failed(?Throwable $exception): void
    {
        HrReportsPdf::markFailed($this->key);
        Log::warning('hr_report_pdf_render_failed', ['key' => $this->key]);
    }
}
