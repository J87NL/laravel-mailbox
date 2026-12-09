<?php

declare(strict_types=1);

namespace J87NL\Mailbox\Rules;

use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;
use J87NL\Mailbox\Enums\SpamBlocklistType;
use J87NL\Mailbox\Models\MailboxSpamBlocklistRule;

class SpamBlocklistPattern implements DataAwareRule, ValidationRule
{
    public const string DOMAIN_PATTERN = '/^(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/';

    public const int SUBJECT_MIN_LENGTH = 3;

    /**
     * @var array<string, mixed>
     */
    private array $data = [];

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

        if ($this->fits($type, MailboxSpamBlocklistRule::normalizePattern($type, $value))) {
            return;
        }

        $fail(__(sprintf('mailbox::mailbox.spam_blocklist_invalid_%s', $type->value)));
    }

    private function fits(SpamBlocklistType $type, string $pattern): bool
    {
        return match ($type) {
            SpamBlocklistType::Sender => filter_var($pattern, FILTER_VALIDATE_EMAIL) !== false,
            SpamBlocklistType::Domain => preg_match(self::DOMAIN_PATTERN, $pattern) === 1,
            SpamBlocklistType::Subject => mb_strlen($pattern) >= self::SUBJECT_MIN_LENGTH,
        };
    }
}
