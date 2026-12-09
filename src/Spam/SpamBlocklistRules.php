<?php

declare(strict_types=1);

namespace J87NL\Mailbox\Spam;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use J87NL\Mailbox\Access\MailboxAccessResolver;
use J87NL\Mailbox\Enums\SpamBlocklistType;
use J87NL\Mailbox\Models\Mailbox;
use J87NL\Mailbox\Models\MailboxSpamBlocklistRule;

class SpamBlocklistRules
{
    /**
     * @return array<int|string, string>
     */
    public function mailboxOptions(Authenticatable $user): array
    {
        $options = $this->managedMailboxes($user)
            ->mapWithKeys(fn (Mailbox $mailbox): array => [
                (string) $mailbox->id => $mailbox->name,
            ])
            ->all();

        if (Gate::forUser($user)->denies('manageMailboxes')) {
            return $options;
        }

        return [
            MailboxSpamBlocklistRule::ALL_MAILBOXES => __('mailbox::mailbox.spam_blocklist_all_mailboxes'),
        ] + $options;
    }

    /**
     * @return Builder<MailboxSpamBlocklistRule>
     */
    public function visibleTo(Authenticatable $user): Builder
    {
        $mailboxIds = $this->managedMailboxes($user)->modelKeys();

        return MailboxSpamBlocklistRule::query()
            ->where(function (Builder $query) use ($mailboxIds): void {
                $query->whereIn('mailbox_id', $mailboxIds)
                    ->orWhereNull('mailbox_id');
            });
    }

    public function mayManage(?Authenticatable $user, MailboxSpamBlocklistRule $rule): bool
    {
        if (is_null($rule->mailbox_id)) {
            return Gate::forUser($user)->allows('manageMailboxes');
        }

        $mailbox = $rule->mailbox;

        return ! is_null($mailbox) && Gate::forUser($user)->allows('manageMailbox', $mailbox);
    }

    /**
     * @param  array{mailbox_id: string, type: string, pattern: string}  $validated
     */
    public function save(MailboxSpamBlocklistRule $rule, array $validated, ?Authenticatable $user): MailboxSpamBlocklistRule
    {
        $rule->fill([
            'mailbox_id' => MailboxSpamBlocklistRule::mailboxIdFrom($validated['mailbox_id']),
            'pattern' => $validated['pattern'],
            'type' => SpamBlocklistType::from($validated['type']),
        ]);

        if (! $rule->exists) {
            $rule->created_by = $user?->getAuthIdentifier();
        }

        $rule->save();

        return $rule;
    }

    /**
     * @return Collection<int, Mailbox>
     */
    private function managedMailboxes(Authenticatable $user): Collection
    {
        $mailboxes = Mailbox::query()
            ->orderBy('name')
            ->orderBy('id')
            ->get();

        app(MailboxAccessResolver::class)->preload($user, $mailboxes->modelKeys());

        return $mailboxes
            ->filter(fn (Mailbox $mailbox): bool => Gate::forUser($user)->allows('manageMailbox', $mailbox))
            ->values();
    }
}
