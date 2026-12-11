# Testing

The package ships fakes for IMAP and SMTP in `J87NL\Mailbox\Testing`. With them, your tests never reach a mail server.

## Installing the fake

```php
use J87NL\Mailbox\Testing\FakeConnector;

$connector = FakeConnector::install();
```

`install()` binds a `FakeConnector` as the `MailboxConnector` in the container and returns it. Every action, sync class
and job then uses the fake. Call it before resolving any action, for example in `setUp()` or a `beforeEach()`.

## Factories

`Mailbox`, `MailboxFolder` and `MailboxMessage` have model factories, so your tests can create rows without listing
every column:

```php
use J87NL\Mailbox\Enums\FolderRole;
use J87NL\Mailbox\Models\Mailbox;
use J87NL\Mailbox\Models\MailboxFolder;
use J87NL\Mailbox\Models\MailboxMessage;

$mailbox = Mailbox::factory()->withInbox()->create();
$archive = MailboxFolder::factory()->for($mailbox)->role(FolderRole::Archive)->create();
$messages = MailboxMessage::factory()->count(3)->for($archive, 'folder')->seen()->create();
```

| Factory                 | Defaults                                                                    | States                                    |
|-------------------------|-----------------------------------------------------------------------------|-------------------------------------------|
| `MailboxFactory`        | Active mailbox `team@example.com` on `imap.example.com` / `smtp.example.com` | `inactive()`, `withInbox()`               |
| `MailboxFolderFactory`  | `INBOX` with role `Inbox`, in a new mailbox                                  | `role(FolderRole $role, ?string $path)`   |
| `MailboxMessageFactory` | Unseen message with a unique `uid` and `message_id`, in a new inbox          | `seen()`                                  |

A message takes the `mailbox_id` of its folder. `role()` names the folder after the role (`Archive`) unless you pass a
path. The factories live in `J87NL\Mailbox\Database\Factories` and need no Faker. Give users access with
[`GrantAccess`](access.md#granting-and-revoking) or by setting `MAILBOX_ADMINS` in the test config.

## Remote folders and messages

Each mailbox gets a fake remote mailbox with an `INBOX` folder. Fill it with imapengine's `FakeMessage`:

```php
use DirectoryTree\ImapEngine\Enums\ImapFlag;
use DirectoryTree\ImapEngine\Testing\FakeMessage;
use J87NL\Mailbox\Testing\RecordingFolder;

$remote = $connector->remote($mailbox);

$remote->folder('INBOX')->setMessages([
    new FakeMessage(1, [ImapFlag::Seen->value], $email->toString()),
]);
$remote->folder('INBOX')->status = ['UIDVALIDITY' => 1, 'UNSEEN' => 0];

$remote->addFolder(new RecordingFolder('Archive', ['\\Archive']));
```

`status` is what the folder reports to the sync: `UIDVALIDITY`, `UNSEEN` and `MESSAGES`. A query with `limit()` returns
that many messages in its fetch order (`newest()` or `oldest()`), as on a real server.

The third argument of `FakeMessage` is the raw message; a Symfony `Email` with `toString()` is an easy way to build one.

`RecordingFolder::addScoredMessage()` adds a message with the mail server's spam headers, so a test can check what your
classifier does with [the mail server's verdict](spam-filter.md#the-mail-servers-verdict):

```php
$remote->folder('INBOX')->addScoredMessage(1, $email->toString(), 'YES', '6.95');
$remote->folder('INBOX')->addScoredMessage(2, $email->toString(), 'NO', flags: [ImapFlag::Seen->value]);
$remote->folder('INBOX')->addScoredMessage(3, $email->toString(), 'YES', prepend: true);
```

It takes the UID, the raw message, the flag value, an optional score, optional IMAP flags and `prepend`, adds the
headers named in `spam.server_headers` (`X-Spam-Flag` and `X-Spam-Score` when not set) at the end of the header block,
as a receiving server does, adds the message to the folder and returns the `FakeMessage`. With `prepend: true` the
headers go on top instead, for example to test a sender's forged header that comes after them. A `null` flag or score leaves that header out. After a sync the values are on
`server_spam_flag` and `server_spam_score`.

Then run the code under test, for example the sync:

```php
use J87NL\Mailbox\Sync\SyncMailbox;

app(SyncMailbox::class)->handle($mailbox);
```

## Asserting IMAP operations

`RecordingFolder::$operations` records every flag change, move and destroy on that folder, and deleting the folder itself:

```php
app(MoveMessages::class)->handle($messages, $archive, $user);

expect($connector->remote($mailbox)->folder('INBOX')->operations)->toBe([
    ['target' => 'Archive', 'type' => 'move', 'uids' => [1]],
]);
```

| Type      | Keys                                    |
|-----------|-----------------------------------------|
| `flag`    | `flag`, `operation` (`+` or `-`), `uids` |
| `move`    | `target`, `uids`                        |
| `destroy` | `expunge`, `uids`                       |
| `delete_folder` | none, the folder was deleted with `DeleteFolder` |

`RecordingFolder::message(int $uid)` returns one fake message, for example to check its flags.
`RecordingFolder::$messageFetches` counts single-message fetches (`find()` and `findOrFail()`), for example to check
that inline images are served from the raw cache. Fake the raw cache disk with `Storage::fake('local')`.
`RecordingFolder::$chunkFetches` counts the chunks the sync fetched and `$fetches` the other message fetches (such as
the flag refresh). `$secondsPerChunk`, `$secondsPerSearch`, `$secondsPerFetch` and `$secondsPerStatus` move the test
clock (`Carbon::setTestNow()`) that many seconds per chunk, per search before the chunks, per other fetch and per
`status()` call, so a test can make a step slow and use up a sync's time budget. The fake
message query honours UID ranges like a server does. `RecordingFolder::$searches` lists the search criteria of every
chunked fetch as IMAP text, such as `SINCE 06-Aug-2026` on a first sync or `UID 2:4294967295` after it.
`RecordingFolder::$fetchItems` lists the `FETCH` items of every chunked fetch as a real server would get them, such as
`['FLAGS', 'RFC822.SIZE', 'BODY.PEEK[HEADER]', 'BODYSTRUCTURE']`; `BODY.PEEK` means the fetch leaves `\Seen` alone.

The connector records more:

| Property                      | Holds                                                                |
|-------------------------------|----------------------------------------------------------------------|
| `$connector->appended`        | Messages appended to a folder: `folder`, `message`, `flags`          |
| `$connector->expunged`        | `UID EXPUNGE` calls: `folder`, `uids`                                |
| `storeKeywords()`             | Keyword changes of `MarkJunk`, recorded as `flag` operations on the folder |
| `$connector->readDeadlines`   | Read deadline per mailbox id set by a sync (`null` without a budget) |
| `$connector->transport->sent` | Sent messages (Symfony `Email` objects)                              |

`$connector->remote($mailbox)->setCapabilities(['X-GM-EXT-1'])` makes the fake mailbox announce capabilities.

A move from a folder can be made to fail:

```php
$remote->folder('INBOX')->moveFailure = new RuntimeException('NO');
```

## Sent mail

```php
use Symfony\Component\Mime\Email;

app(SendMessage::class)->handle($mailbox, $data, $user);

/** @var Email $sent */
$sent = $connector->transport->sent[0];

expect($sent->getSubject())->toBe('Your order');
```

A [copy of mail your app sends](sending.md#copies-of-mail-your-app-sends) lands in `$connector->appended` as well. Use
the `array` mailer and the `sync` queue, fake the disk and set `mailbox.copy_outgoing_mail.mailbox`:

```php
Storage::fake('local');
config([
    'mail.default' => 'array',
    'mailbox.copy_outgoing_mail.mailbox' => 'team@example.com',
]);

Mail::to('customer@example.org')->send(new InvoiceMail);

expect($connector->appended[0]['folder'])->toBe('Sent');
```

## Simulating failures

```php
$connector->failImap('Connection refused');             // every IMAP connection throws
$connector->appendFailure = new RuntimeException('NO'); // storing in Sent fails
$connector->transport->failure = new RuntimeException('550 rejected'); // SMTP fails
$connector->supportsUidPlus = false;                    // purge flags \Deleted but does not expunge
$connector->remote($mailbox)->requiredPrefix = 'INBOX.'; // creating a folder outside INBOX. is refused, like Dovecot
```

`imapFailure` can also be set to any `Throwable` directly.

## Spam classifier

`FakeSpamClassifier` replaces your [spam classifier](spam-filter.md#writing-a-classifier) in tests:

```php
use J87NL\Mailbox\Spam\SpamVerdict;
use J87NL\Mailbox\Testing\FakeSpamClassifier;

$classifier = FakeSpamClassifier::install();                  // no verdict for any message
$classifier = FakeSpamClassifier::install(new SpamVerdict(0.97, 'Phishing'));

$classifier->score(0.85, 'Bulk mail');                        // every message
$classifier->scoreSender('promo@example.org', 0.99);          // only this sender, case-insensitive
$classifier->failure = new RuntimeException('Service down');  // classify() throws

$classifier->classified;                                      // ids of the messages it was asked about
```

`install()` binds it as `ClassifiesSpam` in the container and returns it. A sender score wins over the general one.

## Queues and events

The actions queue sync jobs and dispatch events. Fake them as usual:

```php
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use J87NL\Mailbox\Events\MessageReceived;
use J87NL\Mailbox\Jobs\SyncFolderJob;

Bus::fake([SyncFolderJob::class]);
Event::fake([MessageReceived::class]);
```

## Developing the package

```bash
composer install
composer test
composer analyse
composer format
```

The tests use Pest on Orchestra Testbench with an in-memory SQLite database. `UID EXPUNGE` is also checked at protocol
level with imapengine's `FakeStream`.
