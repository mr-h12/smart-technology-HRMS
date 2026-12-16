<?php

declare(strict_types=1);

namespace App\Modules\Reports\Domain;

/**
 * An amount printed in a report: a decimal string rounded to 2 decimals, never a float (CLAUDE.md, money invariant). The Excel writer
 * turns it into a number cell only at the file edge; the PDF prints `display()`.
 */
final readonly class ReportAmount
{
    /** @param  numeric-string  $value  already rounded to 2 decimals */
    public function __construct(public string $value) {}

    /** «12,345.60»: thousands separated, 2 decimals, from the string itself. */
    public function display(): string
    {
        $negative = str_starts_with($this->value, '-');
        [$whole, $fraction] = array_pad(explode('.', ltrim($this->value, '-')), 2, '');
        $grouped = (string) preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $whole === '' ? '0' : $whole);

        return ($negative ? '-' : '').$grouped.'.'.str_pad(substr($fraction, 0, 2), 2, '0');
    }
}
