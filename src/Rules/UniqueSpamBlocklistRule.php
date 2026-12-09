<?php

declare(strict_types=1);

namespace J87NL\Mailbox\Rules;

use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Translation\PotentiallyTranslatedString;
use J87NL\Mailbox\Enums\SpamBlocklistType;
use J87NL\Mailbox\Models\MailboxSpamBlocklistRule;

class UniqueSpamBlocklistRule implements DataAwareRule, ValidationRule
{
    /**
     * @var array<string, mixed>
     */
    private array $data = [];

    public function __construct(
        private readonly ?int $ignoreId = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    /**
     * @param  Closure(string): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $type = SpamBlocklistType::tryFrom(is_string($this->data['type'] ?? null) ? $this->data['type'] : '');

        if (is_null($type) || ! is_string($value)) {
            return;
        }

        $exists = MailboxSpamBlocklistRule::query()
            ->where('mailbox_id', MailboxSpamBlocklistRule::mailboxIdFrom($this->data['mailbox_id'] ?? null))
            ->where('type', $type->value)
            ->where('pattern', MailboxSpamBlocklistRule::normalizePattern($type, $value))
            ->when(! is_null($this->ignoreId), fn (Builder $query): Builder => $query->whereKeyNot($this->ignoreId))
            ->exists();

        if (! $exists) {
            return;
        }

        $fail(__('mailbox::mailbox.spam_blocklist_duplicate'));
    }
}
