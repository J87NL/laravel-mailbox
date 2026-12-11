<?php

declare(strict_types=1);

namespace J87NL\Mailbox\Support;

use J87NL\Mailbox\Models\Mailbox;
use J87NL\Mailbox\Models\MailboxFolder;

/**
 * Some servers (Dovecot or Courier with a personal namespace prefix) only accept new folders below INBOX, such as
 * `INBOX.Archive`, and refuse `CREATE Archive` with "Client tried to access nonexistent namespace". The prefix is
 * derived from the folders already synced: when every folder besides INBOX lives below INBOX, new top-level folders
 * go there too.
 */
class PersonalNamespace
{
    private const INBOX = 'INBOX';

    public function prefix(Mailbox $mailbox): string
    {
        $folders = $mailbox->folders()
            ->get(['delimiter', 'path'])
            ->reject(fn (MailboxFolder $folder): bool => strtoupper($folder->path) === self::INBOX);

        if ($folders->isEmpty()) {
            return '';
        }

        $prefixes = $folders
            ->map(fn (MailboxFolder $folder): ?string => $this->inboxPrefix($folder))
            ->unique();

        if ($prefixes->count() !== 1 || is_null($prefixes->first())) {
            return '';
        }

        return $prefixes->first();
    }

    /**
     * The path for a new folder that is not below another folder.
     */
    public function apply(Mailbox $mailbox, string $path): string
    {
        if (strtoupper($path) === self::INBOX) {
            return $path;
        }

        $prefix = $this->prefix($mailbox);

        if ($prefix === '' || str_starts_with(strtoupper($path), strtoupper($prefix))) {
            return $path;
        }

        return $prefix.$path;
    }

    private function inboxPrefix(MailboxFolder $folder): ?string
    {
        if ($folder->delimiter === '') {
            return null;
        }

        $prefix = self::INBOX.$folder->delimiter;

        return strlen($folder->path) > strlen($prefix) && str_starts_with(strtoupper($folder->path), $prefix)
            ? $prefix
            : null;
    }
}
