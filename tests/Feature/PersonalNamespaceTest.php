<?php

declare(strict_types=1);

use DirectoryTree\ImapEngine\Connection\ImapCommand;
use DirectoryTree\ImapEngine\Connection\Responses\TaggedResponse;
use DirectoryTree\ImapEngine\Connection\Tokens\Atom;
use DirectoryTree\ImapEngine\Exceptions\ImapCommandException;
use DirectoryTree\ImapEngine\FolderRepositoryInterface;
use DirectoryTree\ImapEngine\MailboxInterface;
use DirectoryTree\ImapEngine\Support\Str as Utf7;
use J87NL\Mailbox\Actions\CreateFolder;
use J87NL\Mailbox\Actions\EnsureFolder;
use J87NL\Mailbox\Connection\MailboxConnector;
use J87NL\Mailbox\Enums\FolderRole;
use J87NL\Mailbox\Models\Mailbox;
use J87NL\Mailbox\Models\MailboxAuditEntry;
use J87NL\Mailbox\Models\MailboxFolder;
use J87NL\Mailbox\Support\PersonalNamespace;
use J87NL\Mailbox\Testing\RecordingFolder;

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
    'mixed' => [['INBOX', 'INBOX.Sent', 'Archive'], '.', ''],
    'root folders' => [['INBOX', 'Sent', 'Trash'], '/', ''],
    'gmail' => [['INBOX', '[Gmail]', '[Gmail]/Sent Mail'], '/', ''],
    'INBOX look-alike' => [['INBOX', 'INBOXES'], '.', ''],
    'stored spelling' => [['inbox', 'inbox.Sent'], '.', 'inbox.'],
]);

it('does not prefix INBOX itself or a path that already has the prefix', function (): void {
    $mailbox = inboxNamespaceMailbox();
    $namespace = app(PersonalNamespace::class);

    expect($namespace->apply($mailbox, 'INBOX'))->toBe('INBOX')
        ->and($namespace->apply($mailbox, 'INBOX.Junk'))->toBe('INBOX.Junk')
        ->and($namespace->apply($mailbox, 'Junk'))->toBe('INBOX.Junk');
});

it('ignores folders that cannot be selected, such as a shared namespace root', function (): void {
    $mailbox = inboxNamespaceMailbox();
    folder($mailbox, 'shared', FolderRole::Custom, ['delimiter' => '.', 'selectable' => false]);

    expect(app(PersonalNamespace::class)->prefix($mailbox))->toBe('INBOX.');
});

it('creates a top-level folder below the prefix the server names when no folders are synced yet', function (): void {
    $mailbox = mailbox();
    folder($mailbox, 'INBOX', FolderRole::Inbox, ['delimiter' => '.']);
    test()->connector->remote($mailbox)->requiredPrefix = 'INBOX.';

    $created = app(CreateFolder::class)->handle($mailbox, 'Communicatie', null, null);

    expect($created->path)->toBe('INBOX.Communicatie')
        ->and(test()->connector->remote($mailbox)->folders()->find('INBOX.Communicatie'))->not->toBeNull();
});

it('creates a missing fallback folder below the prefix the server names', function (): void {
    $mailbox = mailbox();
    test()->connector->remote($mailbox)->requiredPrefix = 'INBOX.';

    $sent = app(EnsureFolder::class)->handle($mailbox, FolderRole::Sent, 'Sent');

    expect($sent->path)->toBe('INBOX.Sent');
});

it('rethrows a refusal that names no prefix', function (): void {
    $refusal = ImapCommandException::make(
        new ImapCommand('TAG1', 'CREATE', ['Archive']),
        new TaggedResponse([new Atom('TAG1'), new Atom('NO'), new Atom('Mailbox already exists')]),
    );
    $folders = Mockery::mock(FolderRepositoryInterface::class);
    $folders->shouldReceive('create')->once()->with('Archive')->andThrow($refusal);
    $folders->shouldNotReceive('firstOrCreate');

    expect(fn () => app(PersonalNamespace::class)->create($folders, 'Archive'))
        ->toThrow(ImapCommandException::class, 'Mailbox already exists');
});

it('stores a non-ASCII top-level folder below INBOX', function (): void {
    $mailbox = inboxNamespaceMailbox();

    $created = app(CreateFolder::class)->handle($mailbox, 'Été', null, null);

    expect($created->path)->toBe(Utf7::toImapUtf7('INBOX.Été'));
});

it('uses a configured fallback path that already has the prefix as it is', function (): void {
    $mailbox = inboxNamespaceMailbox();

    $archive = app(EnsureFolder::class)->handle($mailbox, FolderRole::Archive, 'INBOX.Archief');

    expect($archive->path)->toBe('INBOX.Archief');
});

function refusal(string $path, string $response): ImapCommandException
{
    return ImapCommandException::make(
        new ImapCommand('TAG2', 'CREATE', [$path]),
        new TaggedResponse([new Atom('TAG2'), new Atom('NO'), new Atom($response)]),
    );
}

it('reads the prefix from the response Dovecot sends', function (): void {
    $folders = Mockery::mock(FolderRepositoryInterface::class);
    $folders->shouldReceive('create')->once()->with('Communicatie')->andThrow(refusal('Communicatie', 'Client tried to access nonexistent namespace. (Mailbox name should probably be prefixed with: INBOX.) (0.001 + 0.000 secs).'));
    $folders->shouldReceive('create')->once()->with('INBOX.Communicatie')->andReturn($created = new RecordingFolder('INBOX.Communicatie'));

    expect(app(PersonalNamespace::class)->create($folders, 'Communicatie'))->toBe($created);
});

it('does not read a prefix from the folder name in the command', function (): void {
    $name = 'x (Mailbox name should probably be prefixed with: Y)';
    $folders = Mockery::mock(FolderRepositoryInterface::class);
    $folders->shouldReceive('create')->once()->with($name)->andThrow(refusal($name, 'Mailbox already exists'));

    expect(fn () => app(PersonalNamespace::class)->create($folders, $name))
        ->toThrow(ImapCommandException::class, 'Mailbox already exists');
});

it('refuses to create a top-level folder that already exists below the prefix the server names', function (): void {
    $mailbox = mailbox();
    folder($mailbox, 'INBOX', FolderRole::Inbox, ['delimiter' => '.']);
    $folders = Mockery::mock(FolderRepositoryInterface::class);
    $folders->shouldReceive('create')->once()->with('Communicatie')->andThrow(refusal('Communicatie', 'Client tried to access nonexistent namespace. (Mailbox name should probably be prefixed with: INBOX.)'));
    $folders->shouldReceive('create')->once()->with('INBOX.Communicatie')->andThrow(refusal('INBOX.Communicatie', 'Mailbox already exists'));
    $folders->shouldNotReceive('find', 'firstOrCreate');
    $imap = Mockery::mock(MailboxInterface::class);
    $imap->shouldReceive('folders')->andReturn($folders);
    $connector = Mockery::mock(MailboxConnector::class);
    $connector->shouldReceive('imap')->andReturn($imap);
    app()->instance(MailboxConnector::class, $connector);

    expect(fn () => app(CreateFolder::class)->handle($mailbox, 'Communicatie', null, null))
        ->toThrow(ImapCommandException::class, 'Mailbox already exists');

    expect(MailboxAuditEntry::query()->count())->toBe(0)
        ->and(MailboxFolder::query()->where('path', 'INBOX.Communicatie')->exists())->toBeFalse();
});

it('reuses an existing fallback folder below the prefix the server names', function (): void {
    $mailbox = mailbox();
    $remote = test()->connector->remote($mailbox);
    $remote->requiredPrefix = 'INBOX.';
    $remote->addFolder(new RecordingFolder('INBOX.Sent'));

    $sent = app(EnsureFolder::class)->handle($mailbox, FolderRole::Sent, 'Sent');

    expect($sent->path)->toBe('INBOX.Sent')
        ->and(collect($remote->folders()->get())->filter(fn ($folder): bool => $folder->path() === 'INBOX.Sent'))->toHaveCount(1);
});
