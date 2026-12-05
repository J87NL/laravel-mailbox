# Sending mail

`J87NL\Mailbox\Actions\SendMessage` sends a message through the SMTP server of a mailbox.

```php
use J87NL\Mailbox\Actions\SendMessage;

$messageId = app(SendMessage::class)->handle($mailbox, [
    'to' => ['customer@example.org'],
    'cc' => ['colleague@example.org'],
    'bcc' => [],
    'subject' => 'Your order',
    'body' => '<p>Thanks for your order.</p>',
], $request->user());
```

`handle(Mailbox $mailbox, array $data, ?Authenticatable $user, ?MailboxMessage $replyTo = null): string`

It returns the new `Message-ID`, without angle brackets.

## Data keys

| Key                     | Type                                   | Notes                                                        |
|-------------------------|----------------------------------------|--------------------------------------------------------------|
| `to`                    | `array<string>` or `string`            | Required. A string is split on `,` and `;`                   |
| `cc`, `bcc`             | `array<string>` or `string`            | Optional                                                     |
| `subject`               | `string`                               | Required                                                     |
| `body`                  | `string`                               | Required. HTML; the text part is derived from it             |
| `attachments`           | `array<UploadedFile>`                  | Optional. Other values are ignored                           |
| `forwarded_attachments` | `array<DirectoryTree\ImapEngine\Attachment>` | Optional. Attachments of the original, see below       |
| `quote_source`          | `MailboxMessage`                       | Optional. The quoted message, see below                      |

The [ComposeForm](forms.md#composeform) validates `to`, `cc`, `bcc`, `subject`, `body` and `attachments`.

## What happens

1. The message is built: `From` is the mailbox `email` with its `from_name`, the HTML body plus a plain text part, the
   attachments, and its own `Message-ID` on the domain of the mailbox address.
2. It is sent over SMTP. When SMTP refuses it, the exception is thrown and nothing else happens.
3. Unless `append_sent` is off, a copy is appended to the Sent folder (role `Sent`, or a folder at `Sent` that is
   created when needed), flagged `\Seen`, and a sync of that folder is queued.
4. On a reply, the original is flagged `\Answered`.
5. A `sent` audit entry is written with `in_reply_to` and `to` in its meta.
6. The `MessageSent` event fires.

Once SMTP accepted the message, a failure in step 3 or 4 is reported with `report()` but the send still counts as done,
so nobody sends it twice.

Turn `append_sent` off for Gmail and Microsoft 365: they store sent mail themselves.

Step 3 is the action `J87NL\Mailbox\Actions\StoreSentCopy`: `handle(Mailbox $mailbox, string $message): bool` appends
a raw message to the Sent folder as described, and returns `false` without doing anything when `append_sent` is off.

## Copies of mail your app sends

Mail your app sends through Laravel's mailer (mailables, notifications, `Mail::raw()`) can get a copy in the Sent folder
of one mailbox, so the team sees it next to the mail sent from the mailbox. Off by default; name the mailbox by id or
email address:

```dotenv
MAILBOX_COPY_OUTGOING_MAIL=info@example.org
```

On Laravel's `Illuminate\Mail\Events\MessageSent` the listener `CopyOutgoingMail` writes the raw sent message to
`copy_outgoing_mail.disk` and queues `StoreSentCopyJob` on `copy_outgoing_mail.queue`. The job appends it with
`StoreSentCopy`, so the copy is byte for byte what the mailer sent, attachments included, flagged `\Seen`, and a sync of
Sent is queued. The raw file is deleted afterwards. Only the file path travels through the queue, so a large attachment
never hits a queue payload limit; with several servers, pick a disk every queue worker can read.

- The mailbox must exist and be active. Its `append_sent` flag is honoured: with it off (Gmail, Microsoft 365, which
  store mail sent over their SMTP themselves) nothing is stored.
- Storing the copy never fails the send. The send already happened when the listener runs; an error while writing the
  file or queueing the job is reported with `report()`. The job tries 3 times (after 1 and 5 minutes); after the last
  failure it logs a warning and deletes the file. On the `sync` queue a failure is reported and the send still succeeds.
- `SendMessage` sends over its own SMTP transport, not through Laravel's mailer, so its messages never trigger the
  listener and are stored once.
- The listener reads only the config; it runs no query while the mail is sent.

### Skipping mail

Two ways to keep a mail out of Sent:

- List the mailable or notification class in `copy_outgoing_mail.except`. Subclasses match too. Use this for mail you do
  not want stored at all, such as mailing-list sends:

  ```php
  'except' => [
      J87NL\Mailing\Mail\CampaignMail::class,
      J87NL\Mailing\Mail\ConfirmSubscriptionMail::class,
  ],
  ```

- Add the header `X-Mailbox-Skip-Sent-Copy` (any value, `CopyOutgoingMail::SKIP_HEADER`) to a single message:

  ```php
  Mail::to($user)->send(
      (new OrderShipped($order))->withSymfonyMessage(
          fn (Email $email) => $email->getHeaders()->addTextHeader(CopyOutgoingMail::SKIP_HEADER, '1'),
      ),
  );
  ```

  The header is sent along with the message; it carries no information about your app.

## Replies

Pass the original message as `$replyTo`:

```php
$messageId = app(SendMessage::class)->handle($mailbox, $data, $request->user(), $original);
```

When the original has a `Message-ID`, the message gets `In-Reply-To: <original-id>` and a `References` header with the
original `References` followed by the original id. Recipients are not filled in for you; the cached message has
`from_email`, `reply_to`, `to` and `cc` to build them from.

## Forwarding attachments

Fetch the attachments of the original with `FetchMessageBody` and pass them as `forwarded_attachments`:

```php
use J87NL\Mailbox\Actions\FetchMessageBody;

$data['forwarded_attachments'] = app(FetchMessageBody::class)->attachmentsAt($original, [0, 2]);
```

Each is attached with its file name (or `attachment`) and content type. `null` entries are skipped.

## Quoting and inline images

`MessageHtml::quote()` prepares the original for a reply or forward:

```php
use J87NL\Mailbox\Html\MessageHtml;

$quote = app(MessageHtml::class)->quote(
    $original->body_html,
    $original->body_text,
    fn (string $contentId): string => $inlineUrl($original, $contentId),
);
```

- Without an HTML part the text part is quoted, escaped, with line breaks.
- The HTML goes through the reading-pane sanitizer (body content only). Style declarations that load resources
  (`url(...)` and similar) are removed. Remote `https:` and `data:` images are kept; `srcset` is dropped.
- `cid:` images get the URL your closure returns plus a `data-mailbox-cid` attribute, so the editor can show them.

When sending, put the quoted message in `quote_source`. `QuotedImages` then goes over every `<img>` in the body:

- An image marked with `data-mailbox-cid`, or whose `src` is a signed inline URL of that same message (resolved through
  `ResolvesInlineImageUrls`), is fetched from the quoted message (from the raw cache, or over IMAP) and embedded with a fresh Content-ID.
- An image that points at another message, at an unknown part, or at a `cid:` the client made up, is removed.
- Other images, such as `https:` images, are left alone.
- Any remaining occurrence of the inline URL prefix (`ResolvesInlineImageUrls::urlPrefix()`) is removed from attributes
  and text, so an inline route URL never leaves the app.

Without a `ResolvesInlineImageUrls` binding only marked images are embedded. See
[Extension points](extension-points.md#resolvesinlineimageurls).

## Signature

A mailbox can have an HTML `signature`. `SaveMailbox` sanitizes it with `MessageHtml::sanitizeSignature()`:

- the message sanitizer, with `https:` and `data:` images allowed (for logos);
- style declarations that load resources are removed;
- a signature without text or images is stored as `null`.

Every message is sent with an HTML part and a plain-text part made from it. The plain text keeps the line structure
(paragraphs, line breaks, list items, table rows), separates table cells with a space, writes links as
`label (https://...)` (a link whose label is its address, or that has no text such as a linked logo, becomes just the
address) and leaves out `<style>`, `<script>` and `<head>` content. So an HTML signature with links stays readable in
the text part.

The package does not insert the signature into the body. The UI package puts it below an empty first paragraph and
above the quote, wrapped in `<div class="mailbox-signature">`. See its
[compose page](https://github.com/J87NL/laravel-vue-mailbox/blob/main/docs/pages/compose.md#body-and-signature).

## SMTP connection

The transport is a Symfony `EsmtpTransport` built per mailbox, with the timeout from `mailbox.connection.timeout`. TLS
is required unless `smtp_tls` is `false`, see [Security](security.md#smtp-requires-tls). OAuth mailboxes authenticate
with XOAUTH2 and a token from the [token provider](extension-points.md#providesaccesstoken).
