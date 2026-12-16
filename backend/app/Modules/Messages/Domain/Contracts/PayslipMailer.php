<?php

declare(strict_types=1);

namespace App\Modules\Messages\Domain\Contracts;

/** Sends one payslip email (coding standards §12: mail behind an adapter). Throws when the mail server refuses it. */
interface PayslipMailer
{
    public function send(string $to, string $subject, string $text, string $pdf, string $filename): void;
}
