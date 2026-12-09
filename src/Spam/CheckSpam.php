<?php

declare(strict_types=1);

namespace J87NL\Mailbox\Spam;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use J87NL\Mailbox\Actions\MarkJunk;
use J87NL\Mailbox\Contracts\ClassifiesSpam;
use J87NL\Mailbox\Enums\AuditAction;
use J87NL\Mailbox\Enums\SpamFilterMode;
use J87NL\Mailbox\Enums\SpamStatus;
use J87NL\Mailbox\Models\Mailbox;
use J87NL\Mailbox\Models\MailboxAuditEntry;
use J87NL\Mailbox\Models\MailboxMessage;
use Throwable;

class CheckSpam
{
    public const DEFAULT_MAX_MOVES_PER_HOUR = 20;

    private const REASON_LENGTH = 255;

    public function __construct(
        private readonly ClassifiesSpam $classifier,
        private readonly MarkJunk $markJunk,
        private readonly SpamAllowlist $allowlist,
        private readonly SpamBlocklist $blocklist,
        private readonly SpamVerdictStore $verdicts,
    ) {}

    public function handle(MailboxMessage $message): void
    {
        $mailbox = $message->folder->mailbox;
        $mode = $mailbox->spamFilterMode();

        if (! $mode->isActive() || ! is_null($message->spam_checked_at)) {
            return;
        }

        if ($this->allowlist->matches($mailbox, $message->from_email)) {
            $this->store($message, null, null);

            return;
        }

        $verdict = $this->blocked($message) ?? $this->classify($message);

        if (is_null($verdict) || ! $verdict->hasScore()) {
            $this->store($message, null, null);

            return;
        }

        $status = $this->status($mode, (float) $verdict->score, $this->isHandled($message));

        if ($status === SpamStatus::Moved && $this->mayMove($mailbox) && $this->rememberAndMove($mailbox, $message, $verdict)) {
            return;
        }

        $this->store($message, $verdict, $status === SpamStatus::Moved ? SpamStatus::Suggested : $status);
    }

    private function blocked(MailboxMessage $message): ?SpamVerdict
    {
        try {
            $rule = $this->blocklist->matchFor($message);
        } catch (QueryException $exception) {
            report($exception);

            return null;
        }

        if (is_null($rule)) {
            return null;
        }

        return new SpamVerdict(1.0, $rule->reason());
    }

    private function classify(MailboxMessage $message): ?SpamVerdict
    {
        try {
            $verdict = $this->classifier->classify($message);
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }

        if (! $verdict->hasScore()) {
            Log::debug('The spam classifier gave no verdict, the message stays where it is.', [
                'mailbox_message_id' => $message->id,
                'reason' => $verdict->reason,
            ]);
        }

        return $verdict;
    }

    private function isHandled(MailboxMessage $message): bool
    {
        return $message->is_seen || $message->is_flagged || $message->is_answered;
    }

    private function status(SpamFilterMode $mode, float $score, bool $handled): ?SpamStatus
    {
        if ($mode === SpamFilterMode::Measure) {
            return null;
        }

        $thresholds = SpamThresholds::fromConfig();

        if ($mode === SpamFilterMode::Auto && ! $handled && $score >= $thresholds->move) {
            return SpamStatus::Moved;
        }

        if ($score >= $thresholds->suggest) {
            return SpamStatus::Suggested;
        }

        return null;
    }

    private function mayMove(Mailbox $mailbox): bool
    {
        $limit = config('mailbox.spam.max_moves_per_hour', self::DEFAULT_MAX_MOVES_PER_HOUR);

        if (is_null($limit)) {
            return true;
        }

        $moved = MailboxAuditEntry::query()
            ->where('mailbox_id', $mailbox->id)
            ->where('action', AuditAction::SpamMoved)
            ->where('created_at', '>=', now()->subHour())
            ->count();

        if ($moved < (int) $limit) {
            return true;
        }

        Log::warning('The spam filter reached its move limit for this mailbox, the message is only suggested as spam.', [
            'limit' => (int) $limit,
            'mailbox_id' => $mailbox->id,
        ]);

        return false;
    }

    private function rememberAndMove(Mailbox $mailbox, MailboxMessage $message, SpamVerdict $verdict): bool
    {
        $this->verdicts->remember($message, $verdict->score, $this->reason($verdict));

        return $this->moveToJunk($mailbox, $message, $verdict);
    }

    private function moveToJunk(Mailbox $mailbox, MailboxMessage $message, SpamVerdict $verdict): bool
    {
        try {
            $moved = $this->markJunk->junk($mailbox, collect([$message]), null, AuditAction::SpamMoved, [
                'reason' => $this->reason($verdict),
                'score' => $verdict->score,
            ]);
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }

        return $moved > 0;
    }

    private function reason(SpamVerdict $verdict): ?string
    {
        if (is_null($verdict->reason) || $verdict->reason === '') {
            return null;
        }

        return Str::limit($verdict->reason, self::REASON_LENGTH, '');
    }

    private function store(MailboxMessage $message, ?SpamVerdict $verdict, ?SpamStatus $status): void
    {
        $this->verdicts->remember($message, $verdict?->score, is_null($verdict) ? null : $this->reason($verdict));

        $message->forceFill([
            'spam_checked_at' => now(),
            'spam_reason' => is_null($verdict) ? null : $this->reason($verdict),
            'spam_score' => $verdict?->score,
            'spam_status' => $status,
        ])->save();
    }
}
