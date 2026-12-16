# Configuration

Publish the config file:

```bash
php artisan vendor:publish --tag=mailbox-config
```

This creates `config/mailbox.php`. Every key is listed below with its default.

## User model

```php
'user_model' => env('MAILBOX_USER_MODEL', 'App\\Models\\User'),
```

The model of your app users. It is used for the `user` relation of audit entries and message links, and as the "user"
source in the access form and `mailbox:grant`.

## Access

```php
'access' => [
    'mode' => env('MAILBOX_ACCESS_MODE', 'restricted'),
    'admins' => array_filter(explode(',', (string) env('MAILBOX_ADMINS', ''))),
    'resolver' => RelationAccessorResolver::class,
    'user_label' => 'name',
    'user_search' => [
        'name',
        'email',
    ],
    'user_query' => null,
    'groups' => [],
],
```

| Key          | Env                   | Default                    | Description                                                                 |
|--------------|-----------------------|----------------------------|-----------------------------------------------------------------------------|
| `mode`       | `MAILBOX_ACCESS_MODE` | `restricted`               | `open` gives every logged-in user write access to every active mailbox      |
| `admins`     | `MAILBOX_ADMINS`      | empty                      | Comma-separated emails that get manage access everywhere, unless `user_query` filters them out |
| `resolver`   |                       | `RelationAccessorResolver` | Class implementing `ResolvesAccessors`                                      |
| `user_label` |                       | `name`                     | User attribute shown in the access form                                     |
| `user_search`|                       | `user_label`, `email`      | User columns the access form searches (optional key)                        |
| `user_query` |                       | `null`                     | Narrows which users can be granted access and which users get any access, see below (optional key) |
| `groups`     |                       | `[]`                       | Group models (for example roles) that can be granted access                 |

A group entry looks like this:

```php
'groups' => [
    [
        'model' => Spatie\Permission\Models\Role::class,
        'relation' => 'roles',
        'label' => 'name',
        'prefix' => 'Role',
    ],
],
```

`model` and `relation` are required. `label` defaults to `name` and `prefix` to the class basename of the model.
`prefix` is a plain string or a translation key such as `mailbox.role`: it is translated when a translation exists for
the current locale (also through a JSON translation, as with `__()`) and shown as it is otherwise, so the config stays
cacheable. An
optional `search` lists the columns the access form searches, by default only `label`. An empty `user_search` or
`search` falls back to the default. Matching ignores case; on SQLite only for ASCII letters. The published config
lists `name` and `email` for `user_search`: change it along with `user_label`.

`user_query` and an optional `query` per group narrow the users and groups that can be granted access, for example to
keep a `client` role out of the access form. Each takes an invokable class name or a callable that receives the Eloquent
`Builder` of the model and adds constraints to it. Use a class name or an `[Class::class, 'method']` array, not a
closure, so `config:cache` keeps working. A user that `user_query` filters out gets no access at all, also when their
email is in `admins` and in open mode. See [Access control](access.md#keeping-users-and-groups-out).

## Body cache

```php
'cache' => [
    'body_days' => env('MAILBOX_BODY_CACHE_DAYS', 30),
    'raw_disk' => env('MAILBOX_RAW_CACHE_DISK', 'local'),
    'raw_hours' => env('MAILBOX_RAW_CACHE_HOURS', 24),
],
```

`body_days` is how many days a fetched body and attachment list stay cached. `mailbox:prune-bodies` forgets older ones;
a message fetches its body again when it is opened. `null` switches pruning off. See
[Artisan commands](artisan-commands.md#mailboxprune-bodies).

The first fetch of a message also stores the raw message on the `raw_disk` disk (`mailbox/raw/{mailbox id}/{message id}.eml`)
for `raw_hours` hours. Inline images, attachment downloads, forwarded attachments and quoted images are served from that
file instead of fetching the whole message from the server again. Use a private disk: the file holds the complete mail.
Files are written with private visibility. Moving, deleting or forgetting a message, a sync that finds it gone from the
server or a changed UIDVALIDITY, and deleting its mailbox remove the file. `mailbox:prune-bodies` removes expired files
and those of pruned bodies, so schedule it: it also catches files of folders the sync removed. `null` or `0` switches the raw cache off. A published config without these keys uses
the defaults.

## Compose editor

```php
'compose' => [
    'editor' => env('MAILBOX_COMPOSE_EDITOR', 'hugerte'),
    'editor_options' => [
        'hugerte' => [
            'menubar' => false,
            'statusbar' => false,
            'convert_urls' => false,
            'entity_encoding' => 'raw',
            'paste_data_images' => false,
            'min_height' => 320,
            'extended_valid_elements' => 'img[src|alt|title|width|height|style|class|data-mailbox-cid]',
        ],
    ],
],
```

`editor` is the FormBuilder Wysiwyg adapter for the message body and the mailbox signature. It is independent of the
FormBuilder's own `default-editor`. Both editors use the FormBuilder `email` profile for their toolbar.

`editor_options.<editor>` is laid over that profile. Use it for settings other than the toolbar. Keep
`data-mailbox-cid` in `extended_valid_elements` for HugeRTE: quoted inline images need that attribute, see
[Sending mail](sending.md#quoting-and-inline-images). A config published before 0.3.0 lacks this line; add it.

This package only names the editor. The frontend has to install and register it; for the UI package see its
[installation guide](https://github.com/J87NL/laravel-vue-mailbox/blob/main/docs/installation.md#4-install-the-compose-editor).

## Copying outgoing mail

```php
'copy_outgoing_mail' => [
    'mailbox' => env('MAILBOX_COPY_OUTGOING_MAIL'),
    'except' => [],
    'disk' => env('MAILBOX_COPY_OUTGOING_MAIL_DISK', 'local'),
    'queue' => env('MAILBOX_COPY_OUTGOING_MAIL_QUEUE'),
],
```

| Key       | Default         | Description                                                                                  |
|-----------|-----------------|----------------------------------------------------------------------------------------------|
| `mailbox` | `null` (off)    | Id or email address of the active mailbox that gets a copy of mail sent through Laravel's mailer in its Sent folder |
| `except`  | `[]`            | Mailable or notification classes (and their subclasses) that get no copy                    |
| `disk`    | `local`         | Disk that holds the raw message until the queued job stored it; every queue worker must reach it |
| `queue`   | default queue   | Queue for `StoreSentCopyJob`                                                                 |

Off while `mailbox` is empty. A published config without this block uses the package's block, so the env values still work; add the block to set `except`. See
[Sending mail](sending.md#copies-of-mail-your-app-sends).

## Contacts

```php
'contacts' => [
    'providers' => [],
    'scanned_messages' => 500,
],
```

| Key                | Default | Description                                                                 |
|--------------------|---------|-----------------------------------------------------------------------------|
| `providers`        | `[]`    | Classes implementing `ProvidesContactSuggestions`, asked for recipient suggestions |
| `scanned_messages` | `500`   | How many recent messages are scanned for addresses seen in the mailbox      |

See [Address book & suggestions](contacts.md).

## Connection

```php
'connection' => [
    'read_timeout' => (int) env('MAILBOX_CONNECTION_READ_TIMEOUT', 15),
    'timeout' => (int) env('MAILBOX_CONNECTION_TIMEOUT', 10),
],
```

`timeout` is the number of seconds before an IMAP or SMTP connection attempt gives up. `read_timeout` is the number of
seconds an IMAP read waits for the server to send anything; after that the command fails with a timeout instead of
waiting until the queue worker kills the job. It applies to every IMAP command, also when a message is opened, and
counts silence, not the total time of a command: a large fetch that keeps sending data is not cut off. Keep it well
below `sync.job_timeout_seconds` minus `sync.time_budget_seconds`. In a budgeted sync job a read also never waits past
5 seconds before `sync.job_timeout_seconds`. A sync lists such a timeout, and a connection the server closed, in the
mailbox's `last_error` and only reports it after `sync.report_connection_failures_after_minutes` without a successful sync, see [Synchronization](sync.md#what-a-mailbox-sync-does). Values below 1
are raised to 1. A published config without `read_timeout` uses 15.

## Display timezone

```php
'display_timezone' => env('MAILBOX_DISPLAY_TIMEZONE'),
```

The timezone for dates the server formats for display, such as the date in a reply quote. `null`, or a value that is not
a valid timezone identifier, falls back to `app.timezone`.

The `J87NL\Mailbox\Support\DisplayTime` helper applies it:

```php
use J87NL\Mailbox\Support\DisplayTime;

DisplayTime::timezone();                          // 'Europe/Amsterdam'
DisplayTime::format($message->sent_at, 'd-m-Y H:i'); // '' for null
DisplayTime::local($message->sent_at);            // a copy in the display timezone
DisplayTime::isToday($message->sent_at);          // "today" in the display timezone
```

## Sync

```php
'sync' => [
    'chunk_size' => 50,
    'flag_chunk_size' => 100,
    'flag_window' => 500,
    'initial_days' => 90,
    'job_timeout_seconds' => (int) env('MAILBOX_SYNC_JOB_TIMEOUT', 55),
    'older_batch_size' => 100,
    'queue' => env('MAILBOX_SYNC_QUEUE'),
    'report_connection_failures_after_minutes' => (int) env('MAILBOX_SYNC_REPORT_CONNECTION_FAILURES_AFTER', 30),
    'skip_special_use' => [
        '\\Important',
        '\\Flagged',
    ],
    'step_reserve_seconds' => (int) env('MAILBOX_SYNC_STEP_RESERVE', 5),
    'time_budget_seconds' => (int) env('MAILBOX_SYNC_TIME_BUDGET', 40),
],
```

| Key                   | Env                        | Default       | Description                                                                 |
|-----------------------|----------------------------|---------------|-----------------------------------------------------------------------------|
| `chunk_size`          |                            | `50`          | Messages fetched and stored per chunk                                       |
| `flag_chunk_size`     |                            | `100`         | Messages of the flag window refreshed per step; a deferred refresh resumes there |
| `flag_window`         |                            | `500`         | The newest known messages per folder whose flags are refreshed              |
| `initial_days`        |                            | `90`          | How far back the first sync of a folder goes; older mail is fetched on request, see [Older messages](sync.md#older-messages) |
| `job_timeout_seconds` | `MAILBOX_SYNC_JOB_TIMEOUT` | `55`          | `$timeout` of `SyncMailboxJob`, `SyncFolderJob` and `FetchOlderMessagesJob` |
| `older_batch_size`    |                            | `100`         | Messages `FetchOlderMessages` fetches per call                              |
| `queue`               | `MAILBOX_SYNC_QUEUE`       | default queue | Queue for `SyncMailboxJob`, `SyncFolderJob` and `FetchOlderMessagesJob`     |
| `report_connection_failures_after_minutes` | `MAILBOX_SYNC_REPORT_CONNECTION_FAILURES_AFTER` | `30` | Minutes without a successful sync before `SyncMailboxJob` reports a lost, closed or failed IMAP connection or a refused login; shorter outages only land in `last_error` |
| `skip_special_use`    |                            | `\Important`, `\Flagged` | Folders with one of these special-use attributes are not synced, see [Skipped folders](sync.md#skipped-folders); `[]` syncs them, adding `\All` skips Gmail's All Mail again |
| `step_reserve_seconds` | `MAILBOX_SYNC_STEP_RESERVE` | `5`          | Seconds a sync step needs at least before it starts, when it took less the last time |
| `time_budget_seconds` | `MAILBOX_SYNC_TIME_BUDGET` | `40`          | Seconds a sync job spends on folders before it stops and leaves the rest to the next run |

A published config without `flag_chunk_size`, `job_timeout_seconds`, `older_batch_size`, `report_connection_failures_after_minutes`, `skip_special_use`,
`step_reserve_seconds` or `time_budget_seconds` uses the defaults. Keep
`time_budget_seconds` < `job_timeout_seconds` < the `retry_after` of the queue connection (Laravel's default is `90`),
with room for a step that takes longer than before between the first two: a job that runs longer than its timeout is killed and
marked failed, and a job that is still running at `retry_after` is handed to a second worker. See
[Time budget](sync.md#time-budget).

See [Synchronization](sync.md).

## Spam filter

```php
'spam' => [
    'max_moves_per_hour' => env('MAILBOX_SPAM_MAX_MOVES_PER_HOUR', 20),
    'move_threshold' => (float) env('MAILBOX_SPAM_MOVE_THRESHOLD', 0.95),
    'queue' => env('MAILBOX_SPAM_QUEUE'),
    'server_headers' => [
        'flag' => env('MAILBOX_SPAM_FLAG_HEADER', 'X-Spam-Flag'),
        'score' => env('MAILBOX_SPAM_SCORE_HEADER', 'X-Spam-Score'),
    ],
    'suggest_threshold' => (float) env('MAILBOX_SPAM_SUGGEST_THRESHOLD', 0.80),
    'trusted_authserv_ids' => [],
],
```

| Key                 | Env                              | Default       | Description                                                            |
|---------------------|----------------------------------|---------------|------------------------------------------------------------------------|
| `max_moves_per_hour` | `MAILBOX_SPAM_MAX_MOVES_PER_HOUR` | `20`         | At most this many `auto` moves per mailbox per hour; above it a message is only `suggested`. `null` has no limit, `0` never moves |
| `move_threshold`    | `MAILBOX_SPAM_MOVE_THRESHOLD`    | `0.95`        | From this score on, a mailbox in `auto` mode moves the message to the junk folder |
| `queue`             | `MAILBOX_SPAM_QUEUE`             | default queue | Queue for `CheckSpamJob`                                               |
| `server_headers.flag` | `MAILBOX_SPAM_FLAG_HEADER`     | `X-Spam-Flag` | Header with the mail server's spam flag (`YES`/`NO`), stored as `server_spam_flag` on every synced message. `null` or empty stops reading it, see [The mail server's verdict](spam-filter.md#the-mail-servers-verdict) |
| `server_headers.score` | `MAILBOX_SPAM_SCORE_HEADER`  | `X-Spam-Score` | Header with the mail server's spam score, stored as `server_spam_score`. `null` or empty stops reading it |
| `suggest_threshold` | `MAILBOX_SPAM_SUGGEST_THRESHOLD` | `0.80`        | From this score on, a mailbox in `suggest` or `auto` mode sets `spam_status` to `suggested` |
| `trusted_authserv_ids` |                               | `[]`          | The authserv-ids of your own mail server; mail is only released from the junk folder on an `Authentication-Results` header of one of these. Empty releases nothing, see [Mail in the junk folder](spam-filter.md#mail-in-the-junk-folder) |

A published config without `spam` uses the defaults. A missing `server_headers.flag` or `server_headers.score` key
(for example in a `spam` block published before 0.14.0) uses `X-Spam-Flag` and `X-Spam-Score`; only an explicit `null`
or empty name stops reading the header. A threshold that is missing, empty (an empty env value casts to `0`)
or outside `0` (exclusive) to `1` falls back to its default, and when `move_threshold` is below `suggest_threshold` both
fall back to their defaults; each case logs a warning. The mode is set per mailbox, see [Spam filter](spam-filter.md).

## Threading

```php
'threading' => [
    'subject_days' => 90,
],
```

| Key | Default | Description |
|---|---|---|
| `subject_days` | `90` | How far back a reply without reply headers looks for a message with the same subject, see [Conversations](sync.md#conversations). A published config without this key uses the default |

## Folders

```php
'folders' => [
    'archive_fallback' => 'Archive',
    'junk_fallback' => 'Junk',
    'trash_fallback' => 'Trash',
],
```

The folder paths used when a mailbox has no folder with the archive, junk or trash role. A published config without
`junk_fallback` uses `Junk`. The folder is created on the server
when it does not exist. On a server that keeps every folder below `INBOX` the path gets that prefix, so `Junk` becomes
`INBOX.Junk`; a path that already starts with it is used as it is. See
[Message actions](message-actions.md#creating-folders).

## HTML

```php
'html' => [
    'block_remote_images' => true,
],
```

Remote images and resource-loading styles are removed from rendered mail unless the user asks for them. `false` always
shows them. See [HTML rendering](html.md).

## OAuth token provider

```php
'oauth_token_provider' => null,
```

A class implementing `J87NL\Mailbox\Contracts\ProvidesAccessToken`. Required for mailboxes with `authentication` set to
`oauth`; without it connecting such a mailbox throws a `MailboxException`. See
[Extension points](extension-points.md#providesaccesstoken).

## Environment variables

| Env                          | Key                     | Default             |
|------------------------------|-------------------------|---------------------|
| `MAILBOX_USER_MODEL`         | `user_model`            | `App\Models\User`   |
| `MAILBOX_ACCESS_MODE`        | `access.mode`           | `restricted`        |
| `MAILBOX_ADMINS`             | `access.admins`         | empty               |
| `MAILBOX_BODY_CACHE_DAYS`    | `cache.body_days`       | `30`                |
| `MAILBOX_RAW_CACHE_DISK`     | `cache.raw_disk`        | `local`             |
| `MAILBOX_RAW_CACHE_HOURS`    | `cache.raw_hours`       | `24`                |
| `MAILBOX_COMPOSE_EDITOR`     | `compose.editor`        | `hugerte`           |
| `MAILBOX_COPY_OUTGOING_MAIL` | `copy_outgoing_mail.mailbox` | empty (off) |
| `MAILBOX_COPY_OUTGOING_MAIL_DISK` | `copy_outgoing_mail.disk` | `local`   |
| `MAILBOX_COPY_OUTGOING_MAIL_QUEUE` | `copy_outgoing_mail.queue` | default queue |
| `MAILBOX_CONNECTION_READ_TIMEOUT` | `connection.read_timeout` | `15`        |
| `MAILBOX_CONNECTION_TIMEOUT` | `connection.timeout`    | `10`                |
| `MAILBOX_DISPLAY_TIMEZONE`   | `display_timezone`      | `app.timezone`      |
| `MAILBOX_SPAM_FLAG_HEADER`   | `spam.server_headers.flag` | `X-Spam-Flag`    |
| `MAILBOX_SPAM_MAX_MOVES_PER_HOUR` | `spam.max_moves_per_hour` | `20`         |
| `MAILBOX_SPAM_MOVE_THRESHOLD` | `spam.move_threshold`  | `0.95`              |
| `MAILBOX_SPAM_QUEUE`         | `spam.queue`            | default queue       |
| `MAILBOX_SPAM_SCORE_HEADER`  | `spam.server_headers.score` | `X-Spam-Score`  |
| `MAILBOX_SPAM_SUGGEST_THRESHOLD` | `spam.suggest_threshold` | `0.80`         |
| `MAILBOX_SYNC_JOB_TIMEOUT`   | `sync.job_timeout_seconds` | `55`             |
| `MAILBOX_SYNC_QUEUE`         | `sync.queue`            | default queue       |
| `MAILBOX_SYNC_REPORT_CONNECTION_FAILURES_AFTER` | `sync.report_connection_failures_after_minutes` | `30` |
| `MAILBOX_SYNC_STEP_RESERVE`  | `sync.step_reserve_seconds` | `5`             |
| `MAILBOX_SYNC_TIME_BUDGET`   | `sync.time_budget_seconds` | `40`             |
