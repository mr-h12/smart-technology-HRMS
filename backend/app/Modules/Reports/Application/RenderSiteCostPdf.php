<?php

declare(strict_types=1);

namespace App\Modules\Reports\Application;

use App\Modules\Pdf\Domain\Contracts\PdfRendererInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/** Renders one «ملخص المواقع» PDF on the `pdf` queue (SiteLaborCostPdf); the key names the figures it was asked for. */
final class RenderSiteCostPdf implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 180;

    /** @param  list<array{0: string, 1: string}>  $periods  [group, period start] */
    public function __construct(public readonly array $periods, public readonly ?string $month, public readonly string $key)
    {
        $this->onConnection('redis')->onQueue('pdf');
        $this->afterCommit();
    }

    public function handle(PdfRendererInterface $renderer, SiteLaborCostPdf $pdf): void
    {
        try {
            $pdf->render($this->periods, $this->month, $this->key, fn (string $html) => $renderer->pdf($html, 150));
        } catch (Throwable) {
            throw new RuntimeException('site_cost_pdf_render_failed');
        }
    }

    public function failed(?Throwable $exception): void
    {
        SiteLaborCostPdf::markFailed($this->key);
        Log::warning('site_cost_pdf_render_failed', ['key' => $this->key]);
    }
}
