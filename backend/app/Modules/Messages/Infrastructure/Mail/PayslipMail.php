<?php

declare(strict_types=1);

namespace App\Modules\Messages\Infrastructure\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Attachment;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** The payslip email: the logged text as its body and the issued payslip PDF attached (owner, 2026-12-16). */
final class PayslipMail extends Mailable
{
    use Queueable;

    public function __construct(public readonly string $subjectLine, public readonly string $text, public readonly string $pdf, public readonly string $filename) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->subjectLine);
    }

    public function content(): Content
    {
        return new Content(view: 'mail.payslip', with: ['text' => $this->text]);
    }

    /** @return list<Attachment> */
    public function attachments(): array
    {
        return [Attachment::fromData(fn () => $this->pdf, $this->filename)->withMime('application/pdf')];
    }
}
