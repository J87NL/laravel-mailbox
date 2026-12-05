<?php

declare(strict_types=1);

namespace J87NL\Mailbox\Tests\Support;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class InvoiceMail extends Mailable
{
    public function envelope(): Envelope
    {
        return new Envelope(
            from: 'team@example.com',
            subject: 'Your invoice',
        );
    }

    public function content(): Content
    {
        return new Content(
            htmlString: '<p>Please find your invoice attached.</p>',
        );
    }

    /**
     * @return array<int, Attachment>
     */
    public function attachments(): array
    {
        return [
            Attachment::fromData(fn (): string => str_repeat('%PDF-1.7 invoice ', 20000), 'invoice.pdf')
                ->withMime('application/pdf'),
        ];
    }
}
