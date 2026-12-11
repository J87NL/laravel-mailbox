<?php

declare(strict_types=1);

use J87NL\Mailbox\Actions\CreateFolder;
use J87NL\Mailbox\Actions\EnsureFolder;
use J87NL\Mailbox\Enums\FolderRole;
use J87NL\Mailbox\Models\Mailbox;
use J87NL\Mailbox\Models\MailboxFolder;
use J87NL\Mailbox\Support\PersonalNamespace;

function inboxNamespaceMailbox(): Mailbox
{
    $mailbox = mailbox();
    folder($mailbox, 'INBOX', FolderRole::Inbox, ['delimiter' => '.']);
    folder($mailbox, 'INBOX.Sent', FolderRole::Sent, ['delimiter' => '.']);
    folder($mailbox, 'INBOX.Trash', FolderRole::Trash, ['delimiter' => '.']);

    return $mailbox;
}

it('creates a top-level folder below INBOX when the server keeps every folder there', function (): void {
    $mailbox = inboxNamespaceMailbox();

    $created = app(CreateFolder::class)->handle($mailbox, 'Communicatie', null, null);

    expect($created->path)->toBe('INBOX.Communicatie')
        ->and(test()->connector->remote($mailbox)->folders()->find('INBOX.Communicatie'))->not->toBeNull()
        ->and(test()->connector->remote($mailbox)->folders()->find('Communicatie'))->toBeNull();
});

it('creates a top-level folder at the root when the server keeps folders there', function (): void {
    $mailbox = mailbox();
    folder($mailbox, 'INBOX');
    folder($mailbox, 'Sent', FolderRole::Sent);

    $created = app(CreateFolder::class)->handle($mailbox, 'Projects', null, null);

    expect($created->path)->toBe('Projects');
});

it('keeps the path of a subfolder below its parent', function (): void {
    $mailbox = inboxNamespaceMailbox();
    $parent = MailboxFolder::query()->where('path', 'INBOX.Sent')->sole();

    $created = app(CreateFolder::class)->handle($mailbox, '2026', $parent, null);

    expect($created->path)->toBe('INBOX.Sent.2026');
});

it('creates a missing fallback folder below INBOX', function (): void {
    $mailbox = inboxNamespaceMailbox();

    $junk = app(EnsureFolder::class)->handle($mailbox, FolderRole::Junk, 'Junk');

    expect($junk->path)->toBe('INBOX.Junk')
        ->and($junk->role)->toBe(FolderRole::Junk)
        ->and(test()->connector->remote($mailbox)->folders()->find('INBOX.Junk'))->not->toBeNull();
});

it('finds an existing fallback folder below INBOX without creating another', function (): void {
    $mailbox = inboxNamespaceMailbox();
    $existing = folder($mailbox, 'INBOX.Archive', FolderRole::Custom, ['delimiter' => '.']);

    $archive = app(EnsureFolder::class)->handle($mailbox, FolderRole::Archive, 'Archive');

    expect($archive->id)->toBe($existing->id)
        ->and(MailboxFolder::query()->where('mailbox_id', $mailbox->id)->count())->toBe(4);
});

it('derives the prefix only when every folder besides INBOX lives below it', function (array $paths, string $delimiter, string $prefix): void {
    $mailbox = mailbox();

    foreach ($paths as $path) {
        folder($mailbox, $path, $path === 'INBOX' ? FolderRole::Inbox : FolderRole::Custom, ['delimiter' => $delimiter]);
    }

    expect(app(PersonalNamespace::class)->prefix($mailbox))->toBe($prefix);
})->with([
    'no folders' => [[], '.', ''],
    'only INBOX' => [['INBOX'], '.', ''],
    'all below INBOX' => [['INBOX', 'INBOX.Sent', 'INBOX.Drafts'], '.', 'INBOX.'],
    'slash delimiter' => [['INBOX', 'INBOX/Sent'], '/', 'INBOX/'],
    'lowercase inbox' => [['inbox', 'inbox.Sent'], '.', 'INBOX.'],
    'mixed' => [['INBOX', 'INBOX.Sent', 'Archive'], '.', ''],
    'root folders' => [['INBOX', 'Sent', 'Trash'], '/', ''],
    'gmail' => [['INBOX', '[Gmail]', '[Gmail]/Sent Mail'], '/', ''],
    'INBOX look-alike' => [['INBOX', 'INBOXES'], '.', ''],
]);

it('does not prefix INBOX itself or a path that already has the prefix', function (): void {
    $mailbox = inboxNamespaceMailbox();
    $namespace = app(PersonalNamespace::class);

    expect($namespace->apply($mailbox, 'INBOX'))->toBe('INBOX')
        ->and($namespace->apply($mailbox, 'INBOX.Junk'))->toBe('INBOX.Junk')
        ->and($namespace->apply($mailbox, 'Junk'))->toBe('INBOX.Junk');
});
