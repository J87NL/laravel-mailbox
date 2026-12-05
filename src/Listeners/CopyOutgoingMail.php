<?php

declare(strict_types=1);

namespace J87NL\Mailbox\Listeners;

use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use J87NL\Mailbox\Jobs\StoreSentCopyJob;
use Symfony\Component\Mime\Message;

class CopyOutgoingMail
{
    public const string SKIP_HEADER = 'X-Mailbox-Skip-Sent-Copy';

    public function handle(MessageSent $event): void
    {
        if (! $this->wanted($event)) {
            return;
        }

        rescue(function () use ($event): void {
            $disk = (string) (config('mailbox.copy_outgoing_mail.disk') ?: 'local');
            $path = sprintf('mailbox/outgoing/%s.eml', Str::uuid()->toString());

            Storage::disk($disk)->put($path, $event->sent->toString());

            StoreSentCopyJob::dispatch($disk, $path);
        });
    }

    private function wanted(MessageSent $event): bool
    {
        if (trim((string) config('mailbox.copy_outgoing_mail.mailbox')) === '') {
            return false;
        }

        $original = $event->sent->getOriginalMessage();

        if ($original instanceof Message && $original->getHeaders()->has(self::SKIP_HEADER)) {
            return false;
        }

        return ! $this->excluded($event->data);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function excluded(array $data): bool
    {
        $sources = array_filter([
            $data['__laravel_mailable'] ?? null,
            $data['__laravel_notification'] ?? null,
        ], is_string(...));

        $excluded = array_map(strval(...), (array) config('mailbox.copy_outgoing_mail.except', []));

        return collect($sources)->contains(
            fn (string $source): bool => collect($excluded)->contains(fn (string $class): bool => is_a($source, $class, true)),
        );
    }
}
