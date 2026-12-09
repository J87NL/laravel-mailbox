<?php

declare(strict_types=1);

namespace J87NL\Mailbox;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Mail\Events\MessageSent as LaravelMessageSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use J87NL\Mailbox\Access\MailboxAccessResolver;
use J87NL\Mailbox\Commands\AddMailboxCommand;
use J87NL\Mailbox\Commands\GrantAccessCommand;
use J87NL\Mailbox\Commands\PruneBodiesCommand;
use J87NL\Mailbox\Commands\SyncCommand;
use J87NL\Mailbox\Commands\ThreadCommand;
use J87NL\Mailbox\Connection\MailboxConnector;
use J87NL\Mailbox\Contracts\ClassifiesSpam;
use J87NL\Mailbox\Contracts\ResolvesAccessors;
use J87NL\Mailbox\Contracts\ResolvesInlineImageUrls;
use J87NL\Mailbox\Enums\AccessLevel;
use J87NL\Mailbox\Events\MessageReceived;
use J87NL\Mailbox\Html\NoInlineImageUrls;
use J87NL\Mailbox\Listeners\CopyOutgoingMail;
use J87NL\Mailbox\Listeners\QueueSpamCheck;
use J87NL\Mailbox\Models\Mailbox;
use J87NL\Mailbox\Models\MailboxSpamBlocklistRule;
use J87NL\Mailbox\Spam\NullSpamClassifier;
use J87NL\Mailbox\Spam\SpamBlocklistRules;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

class MailboxServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('mailbox')
            ->hasConfigFile()
            ->hasTranslations()
            ->hasMigrations([
                'create_mailbox_tables',
                'add_signature_to_mailboxes_table',
                'create_mailbox_contacts_table',
                'add_sent_at_index_to_mailbox_messages_table',
                'add_conversations_to_mailbox_tables',
                'add_message_count_to_mailbox_folders_table',
                'create_mailbox_templates_table',
                'add_confirm_delete_to_mailboxes_table',
                'add_spam_filter_to_mailbox_tables',
                'create_mailbox_spam_allowlist_table',
                'add_server_spam_to_mailbox_messages_table',
                'create_mailbox_spam_verdicts_table',
                'create_mailbox_spam_blocklist_table',
            ])
            ->hasCommands([
                AddMailboxCommand::class,
                GrantAccessCommand::class,
                PruneBodiesCommand::class,
                SyncCommand::class,
                ThreadCommand::class,
            ]);
    }

    public function packageRegistered(): void
    {
        $this->app->scoped(MailboxConnector::class);
        $this->app->bindIf(ResolvesInlineImageUrls::class, NoInlineImageUrls::class);
        $this->app->bindIf(ClassifiesSpam::class, NullSpamClassifier::class);
        $this->app->scoped(MailboxAccessResolver::class);
        $this->app->scoped(ResolvesAccessors::class, fn (): ResolvesAccessors => $this->app->make(config('mailbox.access.resolver')));
    }

    public function packageBooted(): void
    {
        Event::listen(MessageReceived::class, QueueSpamCheck::class);
        Event::listen(LaravelMessageSent::class, CopyOutgoingMail::class);

        $this->app->booted(function (): void {
            self::defineAbilities();
        });
    }

    public static function defineAbilities(): void
    {
        $levels = [
            'accessMailbox' => AccessLevel::Read,
            'manageMailbox' => AccessLevel::Manage,
            'workInMailbox' => AccessLevel::Write,
        ];

        foreach ($levels as $ability => $level) {
            self::defineUnlessDefined($ability, fn (?Authenticatable $user, Mailbox $mailbox): bool => app(MailboxAccessResolver::class)->allows($user, $mailbox, $level));
        }

        self::defineUnlessDefined('accessAnyMailbox', fn (?Authenticatable $user): bool => app(MailboxAccessResolver::class)->allowsAny($user));
        self::defineUnlessDefined('manageMailboxes', fn (?Authenticatable $user): bool => app(MailboxAccessResolver::class)->isAdmin($user));
        self::defineUnlessDefined('manageSpamBlocklistRule', fn (?Authenticatable $user, MailboxSpamBlocklistRule $rule): bool => app(SpamBlocklistRules::class)->mayManage($user, $rule));
    }

    private static function defineUnlessDefined(string $ability, Closure $callback): void
    {
        if (Gate::has($ability)) {
            return;
        }

        Gate::define($ability, $callback);
    }
}
