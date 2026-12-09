# Spam filter

A hook that lets your app judge incoming mail and move clear spam to the junk folder. The package brings the plumbing:
the per-mailbox mode, the stored verdicts, the allowlist, the blocklist and the moves. The judging itself is up to your
app.

The filter errs on the safe side. One spam mail too many in the inbox is better than one real mail in the junk folder:

- it never deletes mail, it only moves it to the junk folder with [`MarkJunk`](message-actions.md#spam);
- "Not spam" always brings a message back and keeps its sender out of the filter from then on;
- without a verdict, or when the classifier fails, nothing moves.

## Modes

Every mailbox has a `spam_filter_mode` (`J87NL\Mailbox\Enums\SpamFilterMode`), `off` by default:

| Mode      | What happens to new mail                                                                          |
|-----------|---------------------------------------------------------------------------------------------------|
| `off`     | Nothing. No job is queued and the sync does no extra work                                         |
| `measure` | The score and reason are stored, nothing else                                                     |
| `suggest` | As `measure`, and a score from `spam.suggest_threshold` on sets `spam_status` to `suggested`      |
| `auto`    | As `suggest`, and a score from `spam.move_threshold` on moves the message to the junk folder      |

Start with `measure` to see what the classifier would do, then move on to `suggest` and `auto`.

Set it in the "Spam filter" select of [`MailboxForm`](forms.md#mailboxform), through `SaveMailbox`, or on the model.
`SpamFilterMode::label()` gives the translated label (`mailbox::mailbox.spam_filter_mode_<value>`).

## How a message is checked

The package listens to [`MessageReceived`](events.md#messagereceived). For a mailbox whose mode is not `off` and a
message without `spam_checked_at`, it queues a `J87NL\Mailbox\Jobs\CheckSpamJob` on `spam.queue`. The job is unique
per message for an hour (`ShouldBeUnique`), so a message is never classified or moved twice at the same time. The job runs
`J87NL\Mailbox\Spam\CheckSpam`:

1. A sender on the [allowlist](#the-allowlist) is not classified: `spam_checked_at` is set, nothing else.
2. A message that matches a [blocklist rule](#the-blocklist) gets score `1.0` and the rule as reason, without asking
   the classifier. Step 5 decides the rest.
3. Otherwise your [classifier](#writing-a-classifier) is asked for a verdict.
4. No verdict, or the classifier throws: the exception is reported, `spam_checked_at` is set and nothing else happens.
   The job does not fail and is not retried, so a broken classifier never moves mail and never loops.
5. With a score, `spam_score` and `spam_reason` are stored and the mode decides the rest:

| Score                                   | `measure` | `suggest`   | `auto`                         |
|-----------------------------------------|-----------|-------------|--------------------------------|
| below `spam.suggest_threshold` (`0.80`) | `null`    | `null`      | `null`                         |
| from `spam.suggest_threshold`           | `null`    | `suggested` | `suggested`                    |
| from `spam.move_threshold` (`0.95`)     | `null`    | `suggested` | moved to the junk folder       |

The job runs later than the sync. A message a user has read, flagged or answered by then (`is_seen`, `is_flagged`,
`is_answered` on the cached row) is never moved in `auto` mode: it gets `suggested` instead.

A threshold that is empty or outside `0` (exclusive) to `1` uses its default, and a `move_threshold` below the
`suggest_threshold` makes both use their defaults, with a warning in the log. An empty env value therefore never moves
every scored mail.

A mailbox gets at most `spam.max_moves_per_hour` (default `20`) moves per hour, counted from its `spam_moved` audit
entries. Above that a message is only `suggested` and a warning is logged, so a classifier that goes wrong cannot empty
the inbox.

A move goes through `MarkJunk::junk()` without a user and writes the audit action `spam_moved` with the `score` and
`reason` as meta. When the move throws, the error is reported and the message stays in the inbox as `suggested`.

The check runs after `MessageReceived`. Your own listeners on that event, for example one that creates a ticket from a
mail, have already run when the filter moves a message, so a mail that ends up in the junk folder has had those side
effects. Read `spam_status` later, or check the mail in your own queued job after the spam check, when that matters.

Mail the sync announces nothing for, such as mail in the junk folder, a first sync or `FetchOlderMessages`, is never
checked. The job runs once per message: a message with `spam_checked_at` is skipped.

## Kept across moves

A move gives a message a new row in the target folder (see [Data model](data-model.md#mailboxmessage)): the app deletes
the old row right away, and a move in another mail client makes the sync drop it. To keep the verdict, `CheckSpam` also
writes it to `mailbox_spam_verdicts` (model `MailboxSpamVerdict`), one row per mailbox, `Message-ID` and sender
address (with its ASCII letters lowercased), every time it sets `spam_checked_at`: with a score, without a verdict and
for an allowlisted sender.

When the sync (or `FetchOlderMessages`) stores a new row in any folder, also `Trash`, `Junk` and `Archive`, and that row
has no `spam_checked_at`, it copies `spam_score`, `spam_reason` and `checked_at` (as `spam_checked_at`) from the
verdict with the same mailbox, `Message-ID` and sender (compared without regard to case), with one query per chunk.
`spam_status` is not copied: it belongs to the action on the original row, and [After the sync](#after-the-sync)
restores it where it applies. A copied row has `spam_checked_at`, so it is never classified again.

The copy runs in every mode. With the filter `off` no new verdicts are written, but verdicts from an earlier mode are
still copied. Mail without a `Message-ID` or a `From` address keeps nothing. Verdicts from before 0.15.0 are not in the
table.

Because the sender is part of the key, a new mail that reuses the `Message-ID` of a checked mail but comes from another
address gets no verdict and is checked as usual. A sender who reuses his own `Message-ID` still gets his earlier
verdict. A failed check (no verdict, `spam_checked_at` only) is kept across a move as well, so the moved mail is not
checked again either.

## After the sync

A move gives a message a new row in the target folder (see [Data model](data-model.md#mailboxmessage)). The score is
[kept across the move](#kept-across-moves), the status is not. For a mailbox whose mode is not `off`, the folder sync hands the messages it stored to
`J87NL\Mailbox\Spam\FilterSyncedMessages`, which reads their audit history in one query and:

- **restores the verdict**: when the last of `spam_moved`, `marked_junk`, `marked_not_junk`, `moved` and `archived` is
  `spam_moved`, the new row gets `spam_status` `moved` with the score and reason from the audit meta. A later
  `marked_not_junk` by a user, or a later `moved` or `archived` by a user of mail the filter moved (dragged out of the
  junk folder), gives `released` (with the score and reason of the `spam_moved`). Anything else after it, including a
  move without a user, leaves the status empty. Without a `spam_moved` entry the score and reason
  [kept across the move](#kept-across-moves) stay. `spam_checked_at` is set, so the message is not classified again;
- **announces returned mail**: a message whose last junk action is `marked_not_junk` and that was never announced,
  because the server put it straight in the junk folder, fires `MessageReceived` once in the watched folder it lands
  in, with a `received` audit entry;
- **moves allowlisted mail out of the junk folder**, see below.

The history is keyed on the `Message-ID` within the mailbox, like the rest of the audit trail. A sender that reuses a
`Message-ID` for a new mail gets the status of the earlier one, and a new mail with the `Message-ID` of a released
message is not announced.

Only folders that synced before are handled, like `MessageReceived`, and never `Sent`, `Drafts` or `Trash`. The
messages are handled in batches of 500, so every query stays bounded. Messages without a `Message-ID` are skipped.

### Mail in the junk folder

New mail in the folder with the `Junk` role whose sender is on the [allowlist](#the-allowlist) can be moved back to the
inbox with `MarkJunk::notJunk()` without a user. The server's own filter put it there; the allowlist says it is wanted.
Because a `From` header is easy to forge, and phishing with a forged `From` is exactly what lands in the junk folder,
every condition below has to hold:

1. The mail has no audit history other than `received`: mail a user marked as spam or moved to the junk folder in the
   app stays there.
2. The mail does not carry the `$Junk` keyword: mail a user marked as spam in another client (Apple Mail, Thunderbird)
   stays there. A server whose filter sets `$Junk` itself therefore never gets mail released.
3. The sender is authenticated. For these few candidates the headers are fetched once more, and the first (topmost)
   `Authentication-Results` header, the one the receiving server added, must hold `dmarc=pass` (with a `header.from`
   equal to the `From` domain, when given) or `dkim=pass` with a `header.d` equal to the `From` domain or a parent
   domain of it. SPF alone does not count. Without the header, or when it cannot be read, the mail stays.

The header must also come from a server in `spam.trusted_authserv_ids`: its first word (the authserv-id, for example
`mx.example.com`) has to be in that list. With the default `[]` nothing is ever moved out of the junk folder. Set it to
the name your own mail server writes in that header, and only when that server adds the header to every incoming
mail: otherwise a sender's forged header is the topmost one.

```php
'spam' => [
    'trusted_authserv_ids' => ['mx.example.com'],
],
```

Comments in parentheses and quoted values (such as `reason="..."`) are ignored, the first `header.d` or `header.from`
of a result counts, and a `header.d` without a dot (a bare suffix such as `org`) never passes.

When fetching or moving throws, the error is reported, the mail stays and the sync goes on.

Limits to know:

- The package only sees its own audit trail and the `$Junk` keyword. Mail a user moved to the junk folder in a client
  that sets no keyword has no history here, so authenticated mail of an allowlisted sender moved that way comes back.
  Remove the sender from the allowlist to stop that.
- In the inbox the allowlist trusts the `From` address without these checks: a forged `From` of an allowlisted address
  or domain skips the classifier there. Keep global domain entries for domains you trust.
- Mail without a `Message-ID` is never restored or moved out of the junk folder.

## Stored on the message

| Column            | Notes                                                                                   |
|-------------------|-----------------------------------------------------------------------------------------|
| `spam_score`      | The score from `0` to `1` with three decimals, `null` without a verdict                                   |
| `spam_reason`     | The reason the classifier gave, cut to 255 characters (also in the `spam_moved` meta)   |
| `spam_status`     | A `SpamStatus` enum: `suggested`, `moved` or `released`, or `null`                      |
| `spam_checked_at` | When the filter looked at the message; also set when it skipped or found no verdict. After a move the score, reason and this time are [kept](#kept-across-moves), the status is not |
| `server_spam_flag`  | The mail server's verdict from the `X-Spam-Flag` header: `true` for `YES`, `false` for `NO`, `null` otherwise. See [The mail server's verdict](#the-mail-servers-verdict) |
| `server_spam_score` | The mail server's score from the `X-Spam-Score` header, two decimals, `null` when missing or not a number |

### The mail server's verdict

Many mail hosts already score incoming mail but leave it in the inbox. TransIP, for example, adds `X-Spam-Flag: YES`
or `NO` and `X-Spam-Score: 6.95` to every message. The sync stores that verdict on every message it fetches, in every
mode (also `off`), so you can measure it before you rely on it. It is read from the headers the sync fetches anyway
(`BODY.PEEK[HEADER]`), so it costs no extra request and never marks mail as read.

- When a header occurs more than once, the last occurrence counts: that is the one the receiving server adds, below
  the headers the sender wrote (a milter such as ClueGetter at TransIP appends its headers at the end of the header
  block; where a host puts them differs per scanner and setup). A sender who writes his own `X-Spam-Flag: NO` at the top therefore cannot overrule the server. When the
  occurrences disagree, an info line with the `Message-ID`, the header and the count is logged.
- The flag is matched without regard to case and surrounding spaces; any other value than `YES` or `NO` gives `null`.
- The score is any number (also negative), rounded to two decimals; anything else, or a value beyond `9999.99`, gives
  `null`.
- The header names come from `spam.server_headers.flag` and `spam.server_headers.score` (env
  `MAILBOX_SPAM_FLAG_HEADER`, `MAILBOX_SPAM_SCORE_HEADER`). A missing key uses the default name, `null` or an empty name
  stops reading that header and stores `null`. See [Configuration](configuration.md#spam-filter).
- Mail synced before 0.14.0 has `null` in both columns; the sync does not fetch it again. A row that is stored again
  keeps its first verdict.
- Anyone can write these headers into a mail. They are only worth something when your mail server adds its own below
  them (or replaces them) on incoming mail; check that for your host. A server that puts its headers at the top
  instead would let the sender's last copy win.

The package does nothing with the verdict by itself: `CheckSpam` and its thresholds only look at your classifier. Use
it in your [classifier](#writing-a-classifier), for example as a floor:

```php
public function classify(MailboxMessage $message): SpamVerdict
{
    $verdict = $this->ownVerdict($message);

    if ($message->server_spam_flag !== true) {
        return $verdict;
    }

    return new SpamVerdict(max($verdict->score ?? 0.0, 0.85), $verdict->reason ?? 'Flagged by the mail server');
}
```

With the default `spam.suggest_threshold` of `0.80`, mail the server flags is then at least `suggested` in `suggest` and
`auto` mode, while your own classifier still decides what moves.

## Not spam

The filter learns from the users through [`MarkJunk`](message-actions.md#spam), for a mailbox whose mode is not `off`
and only when a user is passed:

- `notJunk()` adds the address of every sender to the allowlist of that mailbox (source `not_junk`) and sets
  `spam_status` to `released`. From then on their mail skips the classifier, and their mail in the junk folder is moved
  back (see [Mail in the junk folder](#mail-in-the-junk-folder)).
- `junk()` clears a `suggested` status. The sender stays on the allowlist when it was there; remove it with
  `SpamAllowlist::remove()` when that is what your UI offers.

This happens after the move succeeded: when the move throws, nothing is learned. Calls without a user, such as the
filter's own moves, teach nothing.

## The allowlist

Senders on the allowlist are never classified, and their mail is moved out of the junk folder (see
[Mail in the junk folder](#mail-in-the-junk-folder)). An entry is a lowercased email address or a domain, for one
mailbox or, with a `null` `mailbox_id`, for every mailbox. A domain matches only that domain, not its subdomains.

`J87NL\Mailbox\Spam\SpamAllowlist` manages it:

```php
use J87NL\Mailbox\Enums\SpamAllowlistSource;
use J87NL\Mailbox\Spam\SpamAllowlist;

$allowlist = app(SpamAllowlist::class);

$allowlist->add($mailbox, 'boss@example.org');                          // source manual
$allowlist->add(null, 'example.org', SpamAllowlistSource::Default);     // every mailbox, the whole domain
$allowlist->remove($mailbox, 'boss@example.org');                       // true when an entry was removed

$allowlist->matches($mailbox, 'Boss@Example.org');                      // true
$allowlist->allowedSenders($mailbox, collect(['a@example.org', 'b@spam.example'])); // the allowed ones, one query
```

Patterns are trimmed, lowercased and lose a leading `@`, so `@Example.org` and `example.org` are the same entry.
`add()` keeps an existing entry and its source, and throws an `InvalidArgumentException` for an empty pattern or one
that is only `@`. A sender without `@` matches only an entry with exactly that text, never a domain. The `source` tells where an entry came from:

| Source     | Added by                                                                                   |
|------------|--------------------------------------------------------------------------------------------|
| `manual`   | your app, the default of `add()`                                                           |
| `not_junk` | the package, when a user marks a message as not spam (see [Not spam](#not-spam))           |
| `default`  | your app, for entries it ships itself, for example a seeder with partner domains           |

## The blocklist

New mail that matches a blocklist rule is clear spam: `CheckSpam` stores score `1.0` and the reason
`mailbox::mailbox.spam_blocklist_reason` (in Dutch "Blokkeerregel: afzender spam@example.com", in English
"Blocklist rule: sender spam@example.com") without asking your classifier. Then the [mode](#modes) decides as for any
other score: `measure` stores it, `suggest` marks it `suggested`, `auto` moves it to the junk folder within
`spam.max_moves_per_hour`, and mail a user already read, flagged or answered is only `suggested`.

The [allowlist](#the-allowlist) always wins: an allowlisted sender is never checked against the blocklist. A mailbox
with the filter `off` never reads the blocklist. The rules of a message are read with one query. When that query fails,
the error is reported and the classifier is asked as if no rule matched. Only new mail is checked, existing mail is not
checked again when a rule is added.

A rule (`J87NL\Mailbox\Models\MailboxSpamBlocklistRule`, table `mailbox_spam_blocklist`) applies to one mailbox or,
with a `null` `mailbox_id`, to every mailbox. Its `type` (`J87NL\Mailbox\Enums\SpamBlocklistType`) decides what its
`pattern` matches:

| Type      | Pattern                                    | Matches                                                                                  |
|-----------|--------------------------------------------|------------------------------------------------------------------------------------------|
| `sender`  | an email address                           | exactly that sender address                                                              |
| `domain`  | a domain or suffix with at least one dot   | that domain and every subdomain: `edu.br` matches `edu.br` and `sou.unaerp.edu.br`, never `fooedu.br` |
| `subject` | text of at least 3 characters              | every subject that contains the text, case-insensitive; `%` and `_` are taken literally |

Patterns are trimmed and lowercased when the rule is saved, and a domain loses dots at both ends. A rule is unique per
mailbox, type and pattern.

`J87NL\Mailbox\Spam\SpamBlocklist::matchFor($message)` returns the first matching rule or `null`.
`J87NL\Mailbox\Spam\SpamBlocklistRules` holds what a management screen needs:

```php
use J87NL\Mailbox\Spam\SpamBlocklistRules;

$rules = app(SpamBlocklistRules::class);

$rules->mailboxOptions($user);          // the mailboxes the user manages, plus 'all' with manageMailboxes
$rules->visibleTo($user)->get();        // rules of those mailboxes and the global rules
$rules->mayManage($user, $rule);        // the manageSpamBlocklistRule ability
$rules->save(new MailboxSpamBlocklistRule, $validated, $user); // validated by SpamBlocklistRuleForm
```

Editing or deleting a rule is gated with the `manageSpamBlocklistRule` ability: `manageMailbox` on the rule's mailbox,
`manageMailboxes` for a global rule (see [Access control](access.md#abilities)). Validate the input with
[`SpamBlocklistRuleForm`](forms.md#spamblocklistruleform). The UI package has a management page for it.

## Writing a classifier

Bind your own `J87NL\Mailbox\Contracts\ClassifiesSpam` in a service provider. It gets the cached message row; the
body is not fetched yet, so call `FetchMessageBody` when you need it.

```php
<?php

declare(strict_types=1);

namespace App\Mailbox;

use App\Services\SpamService;
use J87NL\Mailbox\Contracts\ClassifiesSpam;
use J87NL\Mailbox\Models\MailboxMessage;
use J87NL\Mailbox\Spam\SpamVerdict;

class SpamClassifier implements ClassifiesSpam
{
    public function __construct(
        private readonly SpamService $spam,
    ) {}

    public function classify(MailboxMessage $message): SpamVerdict
    {
        $result = $this->spam->check((string) $message->from_email, (string) $message->subject);

        if (is_null($result)) {
            return SpamVerdict::none();
        }

        return new SpamVerdict($result->probability, $result->explanation);
    }
}
```

```php
use J87NL\Mailbox\Contracts\ClassifiesSpam;

$this->app->bind(ClassifiesSpam::class, App\Mailbox\SpamClassifier::class);
```

- The score runs from `0` (surely not spam) to `1` (surely spam). A score outside that range throws an
  `InvalidArgumentException`, which the filter handles like any other failure.
- Return `SpamVerdict::none()` when you have no opinion. The message is then only marked as checked.
- Without a binding the default `NullSpamClassifier` returns `SpamVerdict::none()` for every message, so the filter
  does nothing in any mode.
- The text of a mail is written by its sender. When the classifier is an AI model, treat the mail as data and give the
  model no tools.

## Testing

`J87NL\Mailbox\Testing\FakeSpamClassifier` replaces your classifier in tests, see
[Testing](testing.md#spam-classifier). `RecordingFolder::addScoredMessage()` adds a remote message with the mail
server's spam headers, see [Testing](testing.md#remote-folders-and-messages).
