<?php

declare(strict_types=1);

namespace J87NL\Mailbox\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use J87NL\Mailbox\Enums\SpamBlocklistType;

/**
 * @property int $id
 * @property int|null $mailbox_id
 * @property SpamBlocklistType $type
 * @property string $pattern
 * @property int|string|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Mailbox|null $mailbox
 * @property-read Model|null $creator
 */
class MailboxSpamBlocklistRule extends Model
{
    public const string ALL_MAILBOXES = 'all';

    protected $table = 'mailbox_spam_blocklist';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::saving(function (self $rule): void {
            $rule->pattern = self::normalizePattern($rule->type, $rule->pattern);
        });
    }

    protected function casts(): array
    {
        return [
            'mailbox_id' => 'integer',
            'type' => SpamBlocklistType::class,
        ];
    }

    public static function normalizePattern(SpamBlocklistType $type, string $pattern): string
    {
        $normalized = Str::lower(trim($pattern));

        if ($type !== SpamBlocklistType::Domain) {
            return $normalized;
        }

        return trim($normalized, '.');
    }

    public static function mailboxIdFrom(mixed $value): ?int
    {
        if ($value === self::ALL_MAILBOXES || blank($value)) {
            return null;
        }

        return (int) $value;
    }

    public function mailboxOption(): string
    {
        return is_null($this->mailbox_id) ? self::ALL_MAILBOXES : (string) $this->mailbox_id;
    }

    public function mailboxLabel(): string
    {
        if (is_null($this->mailbox_id)) {
            return __('mailbox::mailbox.spam_blocklist_all_mailboxes');
        }

        return $this->mailbox->name ?? (string) $this->mailbox_id;
    }

    public function reason(): string
    {
        return __('mailbox::mailbox.spam_blocklist_reason', [
            'pattern' => $this->pattern,
            'type' => Str::lower($this->type->label()),
        ]);
    }

    /**
     * @return BelongsTo<Mailbox, $this>
     */
    public function mailbox(): BelongsTo
    {
        return $this->belongsTo(Mailbox::class);
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(config('mailbox.user_model'), 'created_by');
    }
}
