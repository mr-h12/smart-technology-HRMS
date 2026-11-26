<?php

namespace Tests;

use App\Modules\Pdf\Application\RenderPdf;
use App\Modules\Pdf\Domain\Contracts\PdfRendererInterface;

/** Runs the render job on an HR form export with a mocked renderer. Use in a TestCase. */
trait RendersHrForms
{
    /** The HTML the render job gave the renderer. */
    protected function html(string $id): string
    {
        $html = '';
        $renderer = $this->createMock(PdfRendererInterface::class);
        $renderer->expects($this->once())->method('pdf')->willReturnCallback(function (string $page) use (&$html): string {
            $html = $page;

            return '%PDF-1.7 synthetic';
        });
        (new RenderPdf($id))->handle($renderer);

        return $html;
    }
}
