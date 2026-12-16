<?php

declare(strict_types=1);

namespace App\Modules\Messages\Infrastructure\Mail;

use App\Modules\Messages\Domain\Contracts\PayslipMailer;
use Illuminate\Support\Facades\Mail;

/** The payslip email through Laravel's configured mailer (Google SMTP in production, `log` until the owner sets it). */
final class LaravelPayslipMailer implements PayslipMailer
{
    public function send(string $to, string $subject, string $text, string $pdf, string $filename): void
    {
        Mail::to($to)->send(new PayslipMail($subject, $text, $pdf, $filename));
    }
}
