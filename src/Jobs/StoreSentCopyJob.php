<?php

declare(strict_types=1);

namespace J87NL\Mailbox\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use J87NL\Mailbox\Actions\StoreSentCopy;
use J87NL\Mailbox\Connection\MailboxConnector;
use J87NL\Mailbox\Models\Mailbox;
use Throwable;

class StoreSentCopyJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    /**
     * @var array<int, int>
     */
    public array $backoff = [
        60,
        300,
    ];

    public function __construct(
        public readonly string $disk,
        public readonly string $path,
    ) {
        $this->onQueue(config('mailbox.copy_outgoing_mail.queue'));
    }

    public function handle(StoreSentCopy $storeSentCopy, MailboxConnector $connector): void
    {
        $mailbox = self::mailbox();
        $message = Storage::disk($this->disk)->get($this->path);

        if (is_null($mailbox) || is_null($message)) {
            Log::warning('Mailbox: no copy of an outgoing mail stored, the mailbox or the message is missing.', [
                'mailbox' => config('mailbox.copy_outgoing_mail.mailbox'),
                'path' => $this->path,
            ]);
            $this->forget();

            return;
        }

        try {
            $storeSentCopy->handle($mailbox, $message);
        } finally {
            rescue(fn () => $connector->disconnect($mailbox));
        }

        $this->forget();
    }

    public function failed(?Throwable $exception): void
    {
        Log::warning('Mailbox: storing a copy of an outgoing mail in Sent failed.', [
            'exception' => $exception?->getMessage(),
            'mailbox' => config('mailbox.copy_outgoing_mail.mailbox'),
            'path' => $this->path,
        ]);

        $this->forget();
    }

    public static function mailbox(): ?Mailbox
    {
        $configured = trim((string) config('mailbox.copy_outgoing_mail.mailbox'));

        if ($configured === '') {
            return null;
        }

        return Mailbox::query()
            ->where('active', true)
            ->when(
                ctype_digit($configured),
                fn ($query) => $query->whereKey((int) $configured),
                fn ($query) => $query->whereRaw('lower(email) = ?', [mb_strtolower($configured)]),
            )
            ->first();
    }

    private function forget(): void
    {
        rescue(fn (): bool => Storage::disk($this->disk)->delete($this->path));
    }
}
