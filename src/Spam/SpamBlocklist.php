<?php

declare(strict_types=1);

namespace J87NL\Mailbox\Spam;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use J87NL\Mailbox\Enums\SpamBlocklistType;
use J87NL\Mailbox\Models\MailboxMessage;
use J87NL\Mailbox\Models\MailboxSpamBlocklistRule;

class SpamBlocklist
{
    public function matchFor(MailboxMessage $message): ?MailboxSpamBlocklistRule
    {
        $sender = MailboxSpamBlocklistRule::normalizePattern(SpamBlocklistType::Sender, (string) $message->from_email);
        $subject = Str::lower((string) $message->subject);

        return MailboxSpamBlocklistRule::query()
            ->where(function (Builder $query) use ($message): void {
                $query->where('mailbox_id', $message->mailbox_id)
                    ->orWhereNull('mailbox_id');
            })
            ->where(function (Builder $query) use ($sender, $subject): void {
                $query->where(fn (Builder $senders): Builder => $senders
                    ->where('type', SpamBlocklistType::Sender->value)
                    ->where('pattern', $sender))
                    ->orWhere(fn (Builder $domains): Builder => $domains
                        ->where('type', SpamBlocklistType::Domain->value)
                        ->whereIn('pattern', $this->domainSuffixes($sender)))
                    ->when($subject !== '', fn (Builder $subjects): Builder => $subjects
                        ->orWhere('type', SpamBlocklistType::Subject->value));
            })
            ->orderBy('type')
            ->orderBy('id')
            ->cursor()
            ->first(fn (MailboxSpamBlocklistRule $rule): bool => $rule->type !== SpamBlocklistType::Subject || str_contains($subject, $rule->pattern));
    }

    /**
     * @return array<int, string>
     */
    private function domainSuffixes(string $sender): array
    {
        if (! str_contains($sender, '@')) {
            return [];
        }

        $labels = explode('.', Str::afterLast($sender, '@'));

        return collect(array_keys($labels))
            ->map(fn (int $index): string => implode('.', array_slice($labels, $index)))
            ->reject(fn (string $suffix): bool => $suffix === '')
            ->values()
            ->all();
    }
}
