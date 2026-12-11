<?php

declare(strict_types=1);

namespace J87NL\Mailbox\Actions;

use DirectoryTree\ImapEngine\Support\Str;
use Illuminate\Contracts\Auth\Authenticatable;
use J87NL\Mailbox\Connection\MailboxConnector;
use J87NL\Mailbox\Enums\AuditAction;
use J87NL\Mailbox\Enums\FolderRole;
use J87NL\Mailbox\Models\Mailbox;
use J87NL\Mailbox\Models\MailboxFolder;
use J87NL\Mailbox\Support\PersonalNamespace;

class CreateFolder
{
    public function __construct(
        private readonly MailboxConnector $connector,
        private readonly RecordAudit $audit,
        private readonly PersonalNamespace $namespace,
    ) {}

    public function handle(Mailbox $mailbox, string $name, ?MailboxFolder $parent, ?Authenticatable $user): MailboxFolder
    {
        $path = $parent
            ? sprintf('%s%s%s', Str::fromImapUtf7($parent->path), $parent->delimiter, $name)
            : $this->namespace->apply($mailbox, $name);

        $remote = $this->namespace->create($this->connector->imap($mailbox)->folders(), $path);

        $this->audit->forMailbox($mailbox, AuditAction::FolderCreated, $user, targetPath: $remote->path());

        return MailboxFolder::query()
            ->create([
                'delimiter' => $remote->delimiter(),
                'flags' => $remote->flags(),
                'mailbox_id' => $mailbox->id,
                'name' => $remote->name(),
                'path' => $remote->path(),
                'role' => FolderRole::Custom,
                'selectable' => true,
            ]);
    }
}
