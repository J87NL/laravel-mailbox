<?php

declare(strict_types=1);

namespace J87NL\Mailbox\Actions;

use DirectoryTree\ImapEngine\Support\Str as ImapStr;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use J87NL\Mailbox\Connection\MailboxConnector;
use J87NL\Mailbox\Enums\AuditAction;
use J87NL\Mailbox\Enums\FolderRole;
use J87NL\Mailbox\Models\MailboxFolder;
use Throwable;

class DeleteFolder
{
    public function __construct(
        private readonly MailboxConnector $connector,
        private readonly RecordAudit $audit,
    ) {}

    public function handle(MailboxFolder $folder, ?Authenticatable $user): void
    {
        $this->assertDeletable($folder);

        $this->deleteRemote($folder);

        DB::transaction(function () use ($folder, $user): void {
            $this->audit->forMailbox($folder->mailbox, AuditAction::FolderDeleted, $user, targetPath: $folder->path);

            $folder->delete();
        });
    }

    public function deletable(MailboxFolder $folder): bool
    {
        return $folder->role === FolderRole::Custom
            && $folder->message_count <= 0
            && ! $this->hasMessages($folder)
            && ! $this->hasChildren($folder);
    }

    private function deleteRemote(MailboxFolder $folder): void
    {
        $remote = $this->connector->imap($folder->mailbox)->folders()->find(ImapStr::fromImapUtf7($folder->path));

        if (is_null($remote) && Str::contains($folder->path, ['*', '%'])) {
            $this->refuse('folder_delete_failed');
        }

        if (is_null($remote)) {
            return;
        }

        if ((int) ($remote->status()['MESSAGES'] ?? 0) > 0) {
            $this->refuse('folder_delete_not_empty');
        }

        try {
            $remote->delete();
        } catch (Throwable $exception) {
            report($exception);

            $this->refuse('folder_delete_failed');
        }
    }

    private function assertDeletable(MailboxFolder $folder): void
    {
        if ($folder->role !== FolderRole::Custom) {
            $this->refuse('folder_delete_not_custom');
        }

        if ($this->hasChildren($folder)) {
            $this->refuse('folder_delete_has_children');
        }

        if ($folder->message_count > 0 || $this->hasMessages($folder)) {
            $this->refuse('folder_delete_not_empty');
        }
    }

    private function hasMessages(MailboxFolder $folder): bool
    {
        return $folder->messages()
            ->exists();
    }

    private function hasChildren(MailboxFolder $folder): bool
    {
        if ($folder->delimiter === '') {
            return false;
        }

        $prefix = sprintf('%s%s', $folder->path, $folder->delimiter);

        return MailboxFolder::query()
            ->where('mailbox_id', $folder->mailbox_id)
            ->whereKeyNot($folder->id)
            ->pluck('path')
            ->contains(fn (string $path): bool => Str::startsWith($path, $prefix));
    }

    private function refuse(string $key): never
    {
        throw ValidationException::withMessages([
            'folder' => __(sprintf('mailbox::mailbox.%s', $key)),
        ]);
    }
}
