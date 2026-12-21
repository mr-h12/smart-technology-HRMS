<?php

declare(strict_types=1);

namespace App\Modules\Pdf\Domain\Contracts;

interface PdfRendererInterface
{
    public function pdf(string $html, int $timeout = 45): string;
}
