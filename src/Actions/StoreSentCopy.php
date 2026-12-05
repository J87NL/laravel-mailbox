<?php

declare(strict_types=1);

namespace J87NL\Mailbox\Actions;

use DirectoryTree\ImapEngine\Enums\ImapFlag;
use J87NL\Mailbox\Connection\MailboxConnector;
use J87NL\Mailbox\Enums\FolderRole;
use J87NL\Mailbox\Jobs\SyncFolderJob;
use J87NL\Mailbox\Models\Mailbox;

class StoreSentCopy
{
    public function __construct(
        private readonly MailboxConnector $connector,
        private readonly EnsureFolder $ensureFolder,
    ) {}

    public function handle(Mailbox $mailbox, string $message): bool
    {
        if (! $mailbox->append_sent) {
            return false;
        }

        $sent = $this->ensureFolder->handle($mailbox, FolderRole::Sent, 'Sent');

        $this->connector->append($sent, $message, [ImapFlag::Seen->value]);

        rescue(fn () => SyncFolderJob::dispatch($sent->id));

        return true;
    }
}
