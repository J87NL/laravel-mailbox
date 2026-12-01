<?php

declare(strict_types=1);

use Illuminate\Validation\ValidationException;
use J87NL\Mailbox\Actions\DeleteFolder;
use J87NL\Mailbox\Enums\AuditAction;
use J87NL\Mailbox\Enums\FolderRole;
use J87NL\Mailbox\Models\MailboxAuditEntry;
use J87NL\Mailbox\Models\MailboxFolder;
use J87NL\Mailbox\Testing\RecordingFolder;

it('deletes an empty custom folder on the server and locally and audits it', function (): void {
    $mailbox = mailbox();
    $folder = folder($mailbox, 'INBOX.Prullenbak', FolderRole::Custom, ['delimiter' => '.']);
    $remote = remoteFolder($mailbox, 'INBOX.Prullenbak');
    $user = user();

    app(DeleteFolder::class)->handle($folder, $user);

    expect($remote->operations)->toBe([
        [
            'type' => 'delete_folder',
        ],
    ])
        ->and(MailboxFolder::query()
            ->whereKey($folder->id)
            ->exists())->toBeFalse()
        ->and(MailboxAuditEntry::query()
            ->sole()->only(['action', 'target_path', 'user_id']))->toBe([
                'action' => AuditAction::FolderDeleted,
                'target_path' => 'INBOX.Prullenbak',
                'user_id' => $user->id,
            ]);
});

it('refuses to delete a folder with a system role', function (): void {
    $mailbox = mailbox();
    $folder = folder($mailbox, 'INBOX.Trash', FolderRole::Trash);
    $remote = remoteFolder($mailbox, 'INBOX.Trash');

    expect(fn () => app(DeleteFolder::class)->handle($folder, null))
        ->toThrow(ValidationException::class);

    expect($remote->operations)->toBe([])
        ->and($folder->exists)->toBeTrue()
        ->and(app(DeleteFolder::class)->deletable($folder))->toBeFalse();
});

it('refuses to delete a custom folder with stored messages', function (): void {
    $mailbox = mailbox();
    $folder = folder($mailbox, 'Projects', FolderRole::Custom);
    $remote = remoteFolder($mailbox, 'Projects');
    storedMessage($folder, 1);

    expect(fn () => app(DeleteFolder::class)->handle($folder, null))
        ->toThrow(ValidationException::class);

    expect($remote->operations)->toBe([])
        ->and(app(DeleteFolder::class)->deletable($folder))->toBeFalse();
});

it('refuses to delete a custom folder that still has messages on the server', function (): void {
    $mailbox = mailbox();
    $folder = folder($mailbox, 'Projects', FolderRole::Custom);
    $remote = remoteFolder($mailbox, 'Projects');
    $remote->status = ['MESSAGES' => 3];

    expect(fn () => app(DeleteFolder::class)->handle($folder, null))
        ->toThrow(ValidationException::class);

    expect($remote->operations)->toBe([])
        ->and(MailboxFolder::query()
            ->whereKey($folder->id)
            ->exists())->toBeTrue()
        ->and(MailboxAuditEntry::query()
            ->count())->toBe(0);
});

it('refuses to delete a custom folder with subfolders', function (): void {
    $mailbox = mailbox();
    $folder = folder($mailbox, 'Projects', FolderRole::Custom);
    folder($mailbox, 'Projects/2026', FolderRole::Custom);
    folder($mailbox, 'Projects-old', FolderRole::Custom);
    $remote = remoteFolder($mailbox, 'Projects');

    expect(fn () => app(DeleteFolder::class)->handle($folder, null))
        ->toThrow(ValidationException::class);

    expect($remote->operations)->toBe([])
        ->and(app(DeleteFolder::class)->deletable($folder))->toBeFalse()
        ->and(app(DeleteFolder::class)->deletable(MailboxFolder::query()
            ->where('path', 'Projects-old')
            ->sole()))->toBeTrue();
});

it('only removes the row of a custom folder that is already gone on the server', function (): void {
    $mailbox = mailbox();
    $folder = folder($mailbox, 'Gone', FolderRole::Custom);

    app(DeleteFolder::class)->handle($folder, null);

    expect(MailboxFolder::query()
        ->whereKey($folder->id)
        ->exists())->toBeFalse()
        ->and(MailboxAuditEntry::query()
            ->sole()->action)->toBe(AuditAction::FolderDeleted);
});

it('keeps the folder when the server refuses to delete it', function (): void {
    $mailbox = mailbox();
    $folder = folder($mailbox, 'Projects', FolderRole::Custom);
    $remote = new class('Projects') extends RecordingFolder
    {
        public function delete(): void
        {
            throw new RuntimeException('NO Mailbox has children');
        }
    };
    test()->connector->remote($mailbox)->addFolder($remote);

    expect(fn () => app(DeleteFolder::class)->handle($folder, null))
        ->toThrow(ValidationException::class);

    expect(MailboxFolder::query()
        ->whereKey($folder->id)
        ->exists())->toBeTrue()
        ->and(MailboxAuditEntry::query()
            ->count())->toBe(0);
});
