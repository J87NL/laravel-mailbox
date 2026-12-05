<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use J87NL\Mailbox\Actions\SendMessage;
use J87NL\Mailbox\Enums\FolderRole;
use J87NL\Mailbox\Jobs\SyncFolderJob;
use J87NL\Mailbox\Listeners\CopyOutgoingMail;
use J87NL\Mailbox\Tests\Support\InvoiceMail;
use J87NL\Mailbox\Tests\Support\ReminderMail;
use Symfony\Component\Mime\Email;

beforeEach(function (): void {
    Bus::fake([SyncFolderJob::class]);

    config([
        'mail.default' => 'array',
        'mailbox.copy_outgoing_mail.mailbox' => 'Team@Example.com',
    ]);
});

it('stores the exact sent message with its attachment in Sent, flagged seen', function (): void {
    $mailbox = mailbox();
    $sent = folder($mailbox, 'Sent', FolderRole::Sent);

    Mail::to('customer@example.org')->send(new InvoiceMail);

    $delivered = app('mailer')->getSymfonyTransport()->messages()->first();

    expect(test()->connector->appended)->toHaveCount(1)
        ->and(test()->connector->appended[0]['folder'])->toBe('Sent')
        ->and(test()->connector->appended[0]['flags'])->toBe(['\\Seen'])
        ->and(test()->connector->appended[0]['message'])->toBe($delivered->toString())
        ->and(test()->connector->appended[0]['message'])->toContain('invoice.pdf')
        ->and(Storage::disk('local')->allFiles('mailbox/outgoing'))->toBeEmpty();

    Bus::assertDispatched(SyncFolderJob::class, fn (SyncFolderJob $job): bool => $job->folderId === $sent->id);
});

it('finds the mailbox by its id', function (): void {
    $mailbox = mailbox();
    config(['mailbox.copy_outgoing_mail.mailbox' => (string) $mailbox->id]);

    Mail::to('customer@example.org')->send(new InvoiceMail);

    expect(test()->connector->appended)->toHaveCount(1);
});

it('stores nothing when the feature is off', function (): void {
    mailbox();
    config(['mailbox.copy_outgoing_mail.mailbox' => null]);

    Mail::to('customer@example.org')->send(new InvoiceMail);

    expect(test()->connector->appended)->toBeEmpty()
        ->and(Storage::disk('local')->allFiles())->toBeEmpty();
});

it('skips excluded mailables and their subclasses', function (string $mail): void {
    mailbox();
    config(['mailbox.copy_outgoing_mail.except' => [InvoiceMail::class]]);

    Mail::to('customer@example.org')->send(new $mail);

    expect(test()->connector->appended)->toBeEmpty()
        ->and(Storage::disk('local')->allFiles())->toBeEmpty();
})->with([
    'the mailable' => [InvoiceMail::class],
    'a subclass' => [ReminderMail::class],
]);

it('skips mail that carries the skip header', function (): void {
    mailbox();

    Mail::to('customer@example.org')->send(
        (new InvoiceMail)->withSymfonyMessage(fn (Email $email) => $email->getHeaders()->addTextHeader(CopyOutgoingMail::SKIP_HEADER, '1')),
    );

    expect(test()->connector->appended)->toBeEmpty();
});

it('honours append_sent and an inactive mailbox', function (array $attributes): void {
    mailbox($attributes);

    Mail::to('customer@example.org')->send(new InvoiceMail);

    expect(test()->connector->appended)->toBeEmpty()
        ->and(Storage::disk('local')->allFiles('mailbox/outgoing'))->toBeEmpty();
})->with([
    'append_sent off' => [['append_sent' => false]],
    'inactive' => [['active' => false]],
]);

it('does not store a second copy of mail sent from the mailbox itself', function (): void {
    $mailbox = mailbox();
    folder($mailbox, 'Sent', FolderRole::Sent);

    app(SendMessage::class)->handle($mailbox, [
        'body' => '<p>Hello</p>',
        'subject' => 'Hello',
        'to' => 'customer@example.org',
    ], null);

    expect(test()->connector->appended)->toHaveCount(1);
});

it('never fails the send when storing the copy fails', function (): void {
    Exceptions::fake();
    mailbox();
    test()->connector->appendFailure = new RuntimeException('IMAP down');

    Mail::to('customer@example.org')->send(new InvoiceMail);

    expect(app('mailer')->getSymfonyTransport()->messages())->toHaveCount(1)
        ->and(test()->connector->appended)->toBeEmpty()
        ->and(Storage::disk('local')->allFiles('mailbox/outgoing'))->toBeEmpty();

    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'IMAP down');
});
