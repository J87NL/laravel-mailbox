<?php

declare(strict_types=1);

namespace J87NL\Mailbox\Enums;

enum SpamBlocklistType: string
{
    case Domain = 'domain';
    case Sender = 'sender';
    case Subject = 'subject';

    public function label(): string
    {
        return __(sprintf('mailbox::mailbox.spam_blocklist_type_%s', $this->value));
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return collect([
            self::Sender,
            self::Domain,
            self::Subject,
        ])
            ->mapWithKeys(fn (self $type): array => [
                $type->value => $type->label(),
            ])
            ->all();
    }
}
