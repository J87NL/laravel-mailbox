<?php

declare(strict_types=1);

namespace J87NL\Mailbox\Jobs;

use DirectoryTree\ImapEngine\Exceptions\ImapConnectionClosedException;
use DirectoryTree\ImapEngine\Exceptions\ImapConnectionFailedException;
use DirectoryTree\ImapEngine\Exceptions\ImapConnectionTimedOutException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use J87NL\Mailbox\Connection\MailboxConnector;
use J87NL\Mailbox\Models\MailboxFolder;
use J87NL\Mailbox\Sync\SyncBudget;
use J87NL\Mailbox\Sync\SyncFolderMessages;

class SyncFolderJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public const DEFAULT_TIMEOUT = 55;

    public int $tries = 1;

    public int $timeout = self::DEFAULT_TIMEOUT;

    public bool $failOnTimeout = true;

    public int $uniqueFor = 120;

    public function __construct(
        public readonly int $folderId,
    ) {
        $this->onQueue(config('mailbox.sync.queue'));
        $this->timeout = (int) config('mailbox.sync.job_timeout_seconds', self::DEFAULT_TIMEOUT);
    }

    public function uniqueId(): string
    {
        return (string) $this->folderId;
    }

    public function handle(MailboxConnector $connector, SyncFolderMessages $sync): void
    {
        $folder = MailboxFolder::query()
            ->with('mailbox')
            ->find($this->folderId);

        if (is_null($folder) || ! $folder->mailbox->active) {
            return;
        }

        $budget = SyncBudget::fromConfig();

        try {
            $connector->readUntil($folder->mailbox, $budget->readDeadline());
            $sync->handle($folder, $budget);
            $budget->reportDeferred([
                'mailbox_folder_id' => $folder->id,
                'mailbox_id' => $folder->mailbox_id,
            ]);
        } catch (ImapConnectionClosedException|ImapConnectionFailedException|ImapConnectionTimedOutException $exception) {
            $folder->mailbox->update(['last_error' => sprintf('%s: %s', $folder->path, $exception->getMessage())]);
        } finally {
            $connector->disconnect($folder->mailbox);
        }
    }
}
