<?php

declare(strict_types=1);

namespace J87NL\Mailbox\Actions;

use J87NL\Mailbox\Connection\MailboxConnector;
use J87NL\Mailbox\Enums\FolderRole;
use J87NL\Mailbox\Models\Mailbox;
use J87NL\Mailbox\Models\MailboxFolder;
use J87NL\Mailbox\Support\PersonalNamespace;

class EnsureFolder
{
    public function __construct(
        private readonly MailboxConnector $connector,
        private readonly PersonalNamespace $namespace,
    ) {}

    public function handle(Mailbox $mailbox, FolderRole $role, string $fallbackPath): MailboxFolder
    {
        $path = $this->namespace->apply($mailbox, $fallbackPath);

        $folder = $mailbox->folderWithRole($role)
            ?? $mailbox->folders()->where('path', $path)->first()
            ?? ($path === $fallbackPath ? null : $mailbox->folders()->where('path', $fallbackPath)->first());

        if ($folder) {
            return $folder;
        }

        $folders = $this->connector->imap($mailbox)->folders();

        $remote = $folders->find($path) ?? $this->namespace->create($folders, $path, reuseExisting: true);

        return MailboxFolder::query()
            ->create([
                'delimiter' => $remote->delimiter(),
                'flags' => $remote->flags(),
                'mailbox_id' => $mailbox->id,
                'name' => $remote->name(),
                'path' => $remote->path(),
                'role' => $role,
                'selectable' => true,
            ]);
    }
}
