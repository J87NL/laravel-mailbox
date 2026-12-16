<?php

declare(strict_types=1);

namespace J87NL\Mailbox\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use J87NL\Mailbox\Database\Factories\MailboxFactory;
use J87NL\Mailbox\Enums\FolderRole;
use J87NL\Mailbox\Enums\SpamFilterMode;
use J87NL\Mailbox\Support\RawMessageCache;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property string|null $from_name
 * @property string|null $signature
 * @property string $authentication
 * @property string $imap_host
 * @property int $imap_port
 * @property string $imap_encryption
 * @property string $imap_username
 * @property string|null $imap_password
 * @property string $smtp_host
 * @property int $smtp_port
 * @property bool|null $smtp_tls
 * @property string $smtp_username
 * @property string|null $smtp_password
 * @property bool $append_sent
 * @property bool $conversation_view
 * @property bool $confirm_delete
 * @property SpamFilterMode|null $spam_filter_mode
 * @property bool $active
 * @property Carbon|null $synced_at
 * @property string|null $last_error
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Mailbox extends Model
{
    /** @use HasFactory<MailboxFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    protected $hidden = [
        'imap_password',
        'smtp_password',
    ];

    protected static function booted(): void
    {
        static::deleted(function (Mailbox $mailbox): void {
            app(RawMessageCache::class)->forgetMailbox($mailbox);
        });
    }

    protected static function newFactory(): MailboxFactory
    {
        return MailboxFactory::new();
    }

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'append_sent' => 'boolean',
            'confirm_delete' => 'boolean',
            'conversation_view' => 'boolean',
            'imap_password' => 'encrypted',
            'smtp_password' => 'encrypted',
            'smtp_tls' => 'boolean',
            'spam_filter_mode' => SpamFilterMode::class,
            'synced_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<MailboxAccess, $this>
     */
    public function accesses(): HasMany
    {
        return $this->hasMany(MailboxAccess::class);
    }

    /**
     * @return HasMany<MailboxContact, $this>
     */
    public function contacts(): HasMany
    {
        return $this->hasMany(MailboxContact::class);
    }

    /**
     * @return HasMany<MailboxAuditEntry, $this>
     */
    public function auditEntries(): HasMany
    {
        return $this->hasMany(MailboxAuditEntry::class);
    }

    /**
     * @return HasMany<MailboxFolder, $this>
     */
    public function folders(): HasMany
    {
        return $this->hasMany(MailboxFolder::class);
    }

    /**
     * @return HasMany<MailboxMessage, $this>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(MailboxMessage::class);
    }

    /**
     * @return HasMany<MailboxSpamAllowlistEntry, $this>
     */
    public function spamAllowlist(): HasMany
    {
        return $this->hasMany(MailboxSpamAllowlistEntry::class);
    }

    /**
     * @return HasMany<MailboxSpamBlocklistRule, $this>
     */
    public function spamBlocklist(): HasMany
    {
        return $this->hasMany(MailboxSpamBlocklistRule::class);
    }

    /**
     * @return HasMany<MailboxTemplate, $this>
     */
    public function templates(): HasMany
    {
        return $this->hasMany(MailboxTemplate::class);
    }

    public function folderWithRole(FolderRole $role): ?MailboxFolder
    {
        return $this->folders()->where('role', $role)->first();
    }

    public function spamFilterMode(): SpamFilterMode
    {
        return $this->spam_filter_mode ?? SpamFilterMode::Off;
    }

    public function usesOAuth(): bool
    {
        return $this->authentication === 'oauth';
    }
}
