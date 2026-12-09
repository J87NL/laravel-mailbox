<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use J87NL\Mailbox\Enums\AuditAction;
use J87NL\Mailbox\Enums\FolderRole;
use J87NL\Mailbox\Enums\SpamBlocklistType;
use J87NL\Mailbox\Enums\SpamStatus;
use J87NL\Mailbox\Forms\SpamBlocklistRuleForm;
use J87NL\Mailbox\Jobs\SyncFolderJob;
use J87NL\Mailbox\Models\Mailbox;
use J87NL\Mailbox\Models\MailboxAuditEntry;
use J87NL\Mailbox\Models\MailboxMessage;
use J87NL\Mailbox\Models\MailboxSpamBlocklistRule;
use J87NL\Mailbox\Spam\CheckSpam;
use J87NL\Mailbox\Spam\SpamAllowlist;
use J87NL\Mailbox\Testing\FakeSpamClassifier;

function blocklistMailbox(string $mode = 'measure'): Mailbox
{
    $mailbox = mailbox(['spam_filter_mode' => $mode]);
    folder($mailbox);
    folder($mailbox, 'Spam', FolderRole::Junk);
    remoteFolder($mailbox, 'Spam');

    return $mailbox;
}

/**
 * @param  array<string, mixed>  $attributes
 */
function blocklistMessage(Mailbox $mailbox, array $attributes = []): MailboxMessage
{
    $uid = (int) MailboxMessage::query()->max('uid') + 1;

    remoteFolder($mailbox, 'INBOX')->setMessages([remoteMessage($uid)]);

    return storedMessage($mailbox->folderWithRole(FolderRole::Inbox), $uid, [
        'from_email' => 'info@sou.unaerp.edu.br',
        'subject' => 'Grow your traffic',
        ...$attributes,
    ])->load('folder.mailbox');
}

function blocklistRule(?Mailbox $mailbox, SpamBlocklistType $type, string $pattern): MailboxSpamBlocklistRule
{
    return MailboxSpamBlocklistRule::query()
        ->create([
            'mailbox_id' => $mailbox?->id,
            'pattern' => $pattern,
            'type' => $type,
        ]);
}

function checkBlocklist(MailboxMessage $message): MailboxMessage
{
    app(CheckSpam::class)->handle($message);

    return $message->refresh();
}

beforeEach(function (): void {
    Bus::fake([SyncFolderJob::class]);

    $this->classifier = FakeSpamClassifier::install()->score(0.1, 'ham');
});

it('scores a blocked sender as certain spam without asking the classifier', function (string $pattern, string $sender): void {
    $mailbox = blocklistMailbox();
    blocklistRule($mailbox, SpamBlocklistType::Sender, $pattern);

    $message = checkBlocklist(blocklistMessage($mailbox, ['from_email' => $sender]));

    expect($message->spam_score)->toBe(1.0)
        ->and($message->spam_reason)->toBe(sprintf('Blocklist rule: sender %s', mb_strtolower(trim($pattern))))
        ->and($this->classifier->classified)->toBe([]);
})->with([
    'exact' => ['spam@example.com', 'spam@example.com'],
    'other case and spaces' => ['  Spam@Example.com ', 'SPAM@example.COM'],
]);

it('only blocks the exact sender address', function (string $sender): void {
    $mailbox = blocklistMailbox();
    blocklistRule($mailbox, SpamBlocklistType::Sender, 'spam@blocked.test');

    expect(checkBlocklist(blocklistMessage($mailbox, ['from_email' => $sender]))->spam_score)->toBe(0.1);
})->with([
    'other user' => ['ham@blocked.test'],
    'subdomain' => ['spam@mail.blocked.test'],
    'longer local part' => ['nospam@blocked.test'],
]);

it('blocks a domain, its subdomains and every domain under a suffix', function (string $pattern, string $sender): void {
    $mailbox = blocklistMailbox();
    blocklistRule(null, SpamBlocklistType::Domain, $pattern);

    $message = checkBlocklist(blocklistMessage($mailbox, ['from_email' => $sender]));

    expect($message->spam_score)->toBe(1.0)
        ->and($message->spam_reason)->toBe(sprintf('Blocklist rule: domain %s', $pattern))
        ->and($this->classifier->classified)->toBe([]);
})->with([
    'suffix matches a deep subdomain' => ['edu.br', 'info@sou.unaerp.edu.br'],
    'suffix matches itself' => ['edu.br', 'someone@edu.br'],
    'domain matches itself' => ['unaerp.edu.br', 'info@unaerp.edu.br'],
    'domain matches upper case sender' => ['unaerp.edu.br', 'Info@SOU.Unaerp.EDU.br'],
]);

it('never blocks a domain that only ends in the same letters', function (string $sender): void {
    $mailbox = blocklistMailbox();
    blocklistRule(null, SpamBlocklistType::Domain, 'edu.br');

    expect(checkBlocklist(blocklistMessage($mailbox, ['from_email' => $sender]))->spam_score)->toBe(0.1);
})->with([
    'glued prefix' => ['info@fooedu.br'],
    'glued subdomain' => ['info@sou.fooedu.br'],
    'other tld' => ['info@edu.br.example.com'],
]);

it('blocks a subject that contains the pattern, whatever the case', function (string $subject): void {
    $mailbox = blocklistMailbox();
    blocklistRule($mailbox, SpamBlocklistType::Subject, 'Casino Bonus');

    $message = checkBlocklist(blocklistMessage($mailbox, ['subject' => $subject]));

    expect($message->spam_score)->toBe(1.0)
        ->and($message->spam_reason)->toBe('Blocklist rule: subject casino bonus');
})->with([
    'exact' => ['casino bonus'],
    'inside a sentence' => ['Claim your CASINO BONUS today'],
]);

it('takes percent signs and underscores in a subject pattern literally', function (): void {
    $mailbox = blocklistMailbox();
    blocklistRule($mailbox, SpamBlocklistType::Subject, '100%_free');

    expect(checkBlocklist(blocklistMessage($mailbox, ['subject' => '100 percent and free']))->spam_score)->toBe(0.1);
});

it('applies a rule of one mailbox to that mailbox only and a global rule to every mailbox', function (): void {
    $mailbox = blocklistMailbox();
    $other = blocklistMailbox();
    blocklistRule($mailbox, SpamBlocklistType::Sender, 'spam@blocked.test');
    blocklistRule(null, SpamBlocklistType::Sender, 'global@blocked.test');

    expect(checkBlocklist(blocklistMessage($mailbox, ['from_email' => 'spam@blocked.test']))->spam_score)->toBe(1.0)
        ->and(checkBlocklist(blocklistMessage($other, ['from_email' => 'global@blocked.test']))->spam_score)->toBe(1.0)
        ->and(checkBlocklist(blocklistMessage($other, ['from_email' => 'spam@blocked.test']))->spam_score)->toBe(0.1);
});

it('writes the reason in the language of the app', function (): void {
    app()->setLocale('nl');
    $mailbox = blocklistMailbox();
    blocklistRule($mailbox, SpamBlocklistType::Sender, 'spam@example.com');

    expect(checkBlocklist(blocklistMessage($mailbox, ['from_email' => 'spam@example.com']))->spam_reason)
        ->toBe('Blokkeerregel: afzender spam@example.com');
});

it('moves a blocked message to the junk folder in auto mode', function (): void {
    $mailbox = blocklistMailbox('auto');
    blocklistRule($mailbox, SpamBlocklistType::Domain, 'edu.br');

    app(CheckSpam::class)->handle(blocklistMessage($mailbox));

    expect(MailboxAuditEntry::query()
        ->where('mailbox_id', $mailbox->id)
        ->where('action', AuditAction::SpamMoved)
        ->exists())->toBeTrue()
        ->and($this->classifier->classified)->toBe([]);
});

it('only suggests a blocked message once the mailbox reached its move limit', function (): void {
    config()->set('mailbox.spam.max_moves_per_hour', 0);
    $mailbox = blocklistMailbox('auto');
    blocklistRule($mailbox, SpamBlocklistType::Domain, 'edu.br');

    expect(checkBlocklist(blocklistMessage($mailbox))->spam_status)->toBe(SpamStatus::Suggested);
});

it('lets the allowlist win from the blocklist', function (): void {
    $mailbox = blocklistMailbox('auto');
    blocklistRule($mailbox, SpamBlocklistType::Domain, 'edu.br');
    app(SpamAllowlist::class)->add($mailbox, 'info@sou.unaerp.edu.br');

    $message = checkBlocklist(blocklistMessage($mailbox));

    expect($message->spam_checked_at)->not->toBeNull()
        ->and($message->spam_score)->toBeNull()
        ->and($message->spam_status)->toBeNull()
        ->and($message->mailbox_folder_id)->toBe($mailbox->folderWithRole(FolderRole::Inbox)->id);
});

it('still asks the classifier when the blocklist cannot be read', function (): void {
    $mailbox = blocklistMailbox();
    $message = blocklistMessage($mailbox);

    Schema::drop('mailbox_spam_blocklist');

    expect(checkBlocklist($message)->spam_score)->toBe(0.1)
        ->and($this->classifier->classified)->toBe([$message->id]);
});

it('never reads the blocklist for a mailbox whose spam filter is off', function (): void {
    $mailbox = blocklistMailbox('off');
    blocklistRule($mailbox, SpamBlocklistType::Domain, 'edu.br');
    $message = blocklistMessage($mailbox);
    $queries = collect();

    DB::listen(fn ($query) => $queries->push($query->sql));

    expect(checkBlocklist($message)->spam_checked_at)->toBeNull()
        ->and($queries->filter(fn (string $sql): bool => str_contains($sql, 'mailbox_spam_blocklist'))->all())->toBe([]);
});

it('reads the blocklist with a single query per message', function (): void {
    $mailbox = blocklistMailbox();
    blocklistRule($mailbox, SpamBlocklistType::Sender, 'other@example.com');
    blocklistRule($mailbox, SpamBlocklistType::Subject, 'casino');
    blocklistRule(null, SpamBlocklistType::Subject, 'bonus');
    $message = blocklistMessage($mailbox);
    $queries = collect();

    DB::listen(fn ($query) => $queries->push($query->sql));

    checkBlocklist($message);

    expect($queries->filter(fn (string $sql): bool => str_contains($sql, 'mailbox_spam_blocklist'))->count())->toBe(1);
});

it('stores a rule with a normalised pattern', function (SpamBlocklistType $type, string $pattern, string $stored): void {
    expect(blocklistRule(null, $type, $pattern)->pattern)->toBe($stored);
})->with([
    'domain' => [SpamBlocklistType::Domain, '  .Edu.BR. ', 'edu.br'],
    'sender' => [SpamBlocklistType::Sender, ' Spam@Example.com', 'spam@example.com'],
    'subject' => [SpamBlocklistType::Subject, ' Casino Bonus ', 'casino bonus'],
]);

it('needs a pattern that fits the type of the rule', function (string $type, string $pattern): void {
    $mailbox = mailbox();

    $validator = Validator::make([
        'mailbox_id' => (string) $mailbox->id,
        'pattern' => $pattern,
        'type' => $type,
    ], SpamBlocklistRuleForm::rules('', [(string) $mailbox->id => $mailbox->name]));

    expect($validator->errors()->has('pattern'))->toBeTrue();
})->with([
    'sender without at sign' => ['sender', 'spam.example'],
    'sender with spaces' => ['sender', 'spam @example.com'],
    'domain with at sign' => ['domain', 'spam@example.com'],
    'domain with leading at sign' => ['domain', '@example.com'],
    'domain with spaces' => ['domain', 'spam example.com'],
    'domain with a slash' => ['domain', 'example.com/path'],
    'domain without a dot' => ['domain', 'br'],
    'subject too short' => ['subject', ' ab '],
    'empty' => ['subject', ''],
]);

it('refuses an unknown type and a mailbox that is not among the options', function (): void {
    $mailbox = mailbox();
    $other = mailbox(['email' => 'other@example.com']);

    $validator = Validator::make([
        'mailbox_id' => (string) $other->id,
        'pattern' => 'x-spam',
        'type' => 'header',
    ], SpamBlocklistRuleForm::rules('', [(string) $mailbox->id => $mailbox->name]));

    expect($validator->errors()->keys())->toEqualCanonicalizing([
        'mailbox_id',
        'type',
    ]);
});

it('refuses the same rule twice for the same scope but not the rule itself', function (?string $scope): void {
    $mailbox = mailbox();
    $rule = blocklistRule($scope === 'mailbox' ? $mailbox : null, SpamBlocklistType::Sender, 'spam@example.com');
    $options = [
        MailboxSpamBlocklistRule::ALL_MAILBOXES => 'All mailboxes',
        (string) $mailbox->id => $mailbox->name,
    ];
    $data = [
        'mailbox_id' => $rule->mailboxOption(),
        'pattern' => ' SPAM@example.com',
        'type' => 'sender',
    ];

    expect(Validator::make($data, SpamBlocklistRuleForm::rules('', $options))->errors()->has('pattern'))->toBeTrue()
        ->and(Validator::make($data, SpamBlocklistRuleForm::rules('', $options, $rule))->passes())->toBeTrue();
})->with([
    'mailbox' => ['mailbox'],
    'global' => [null],
]);
