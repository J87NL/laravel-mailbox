<?php

declare(strict_types=1);

namespace J87NL\Mailbox\Support;

use DirectoryTree\ImapEngine\Exceptions\ImapCommandException;
use DirectoryTree\ImapEngine\FolderInterface;
use DirectoryTree\ImapEngine\FolderRepositoryInterface;
use J87NL\Mailbox\Models\Mailbox;
use J87NL\Mailbox\Models\MailboxFolder;

/**
 * Some servers (Dovecot or Courier with a personal namespace prefix) only accept new folders below INBOX, such as
 * `INBOX.Archive`, and refuse `CREATE Archive` with "Client tried to access nonexistent namespace". The prefix is
 * derived from the folders already synced: when every selectable folder besides INBOX lives below INBOX, new
 * top-level folders go there too. When that guess is not possible, the prefix the server names in its refusal is used.
 */
class PersonalNamespace
{
    private const INBOX = 'INBOX';

    private const HINT = '/prefixed with: ([^\s)]+)\)/i';

    public function prefix(Mailbox $mailbox): string
    {
        $folders = $mailbox->folders()
            ->where('selectable', true)
            ->get(['delimiter', 'path'])
            ->reject(fn (MailboxFolder $folder): bool => strtoupper($folder->path) === self::INBOX);

        if ($folders->isEmpty()) {
            return '';
        }

        $prefixes = $folders
            ->map(fn (MailboxFolder $folder): ?string => $this->inboxPrefix($folder))
            ->unique(fn (?string $prefix): ?string => is_null($prefix) ? null : strtoupper($prefix));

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
        if ($path === '' || strtoupper($path) === self::INBOX) {
            return $path;
        }

        return $this->prefixed($this->prefix($mailbox), $path);
    }

    /**
     * Creates the folder, or, when the server refuses it and names the prefix it needs (Dovecot), the folder below that
     * prefix. With $reuseExisting an existing folder at the prefixed path is returned instead of created again.
     */
    public function create(FolderRepositoryInterface $folders, string $path, bool $reuseExisting = false): FolderInterface
    {
        try {
            return $folders->create($path);
        } catch (ImapCommandException $exception) {
            $prefix = preg_match(self::HINT, (string) $exception->response(), $matches) === 1 ? $matches[1] : '';
            $prefixed = $this->prefixed($prefix, $path);

            if ($prefixed === $path) {
                throw $exception;
            }

            return ($reuseExisting ? $folders->find($prefixed) : null) ?? $folders->create($prefixed);
        }
    }

    private function prefixed(string $prefix, string $path): string
    {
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

        $length = strlen(self::INBOX) + strlen($folder->delimiter);

        return strlen($folder->path) > $length && strtoupper(substr($folder->path, 0, $length)) === self::INBOX.$folder->delimiter
            ? substr($folder->path, 0, $length)
            : null;
    }
}
