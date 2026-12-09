# Forms

The forms in `J87NL\Mailbox\Forms` are TranquilTools FormBuilder forms (`AbstractForm`). They hold the fields and the
validation rules; a renderer shows them. See the FormBuilder documentation for rendering and validating a form.

Labels come from the `mailbox::mailbox` translations. This package registers no routes; the route names in the
examples stand for routes of your own app.

The UI package renders `MailboxForm`, `AccessForm`, `ComposeForm`, `FolderForm` and `ContactForm` on its pages and
handles the submit. See the
[laravel-vue-mailbox docs](https://github.com/J87NL/laravel-vue-mailbox/blob/main/docs/index.md).

## MailboxForm

Create and edit a mailbox.

```php
use J87NL\Mailbox\Forms\MailboxForm;

new MailboxForm(route('mailboxes.store'));                 // POST
new MailboxForm(route('mailboxes.update', $mailbox), $mailbox); // PUT, filled with the mailbox
```

Sections and fields:

- **General**: `name`, `email`, `from_name`, `authentication` (`plain` or `oauth`), `active`, `append_sent`,
  `conversation_view` (off by default, see [Conversations](sync.md#conversations)), `confirm_delete` (off by default:
  "Confirm before deleting", for a UI that asks before deleting messages), `spam_filter_mode` (`off` by default, then
  `measure`, `suggest` or `auto`, see [Spam filter](spam-filter.md#modes); optional on submit, a missing value keeps the
  stored mode), `signature` (the compose editor).
- **IMAP**: `imap_host`, `imap_port` (993), `imap_username`, `imap_password`, `imap_encryption` (`ssl` or `starttls`).
- **SMTP**: `smtp_host`, `smtp_port` (587), `smtp_username`, `smtp_password`.

When creating, the passwords are required unless `authentication` is `oauth`. When editing they are optional, and
empty keeps the stored one. Pass the validated data to [SaveMailbox](message-actions.md#saving-a-mailbox).

`smtp_tls` is not in the form on purpose, see [Security](security.md#smtp-requires-tls).

## AccessForm

Grant a user or group access.

```php
use J87NL\Mailbox\Forms\AccessForm;

new AccessForm(
    action: route('mailboxes.access.store', $mailbox),
    searchUrl: route('mailboxes.accessors', $mailbox),
);
```

Fields: `accessor` and `level` (`read`, `write` or `manage`, default `read`). `accessor` is a select that searches on
the server: from `AccessForm::MIN_SEARCH_LENGTH` (2) characters on it fetches `GET {searchUrl}?q=<term>`, which answers
with JSON `[{"value": "type:id", "label": "User: Jane Doe"}]`. Build that endpoint on
`ResolvesAccessors::search()` and authorize it like the access form itself (`manageMailbox` on the mailbox). The form
sends no option list, so the browser never receives all users and groups.

The `accessor` is validated with `J87NL\Mailbox\Rules\ExistingAccessor`: the key must name an existing model of a
configured accessor source. Split it on the first `:` into type and id, and pass them to
[GrantAccess](access.md#granting-and-revoking). To validate only, pass empty strings:
`(new AccessForm('', ''))->validate($request)`.

## ComposeForm

Write, reply to or forward a message.

```php
use J87NL\Mailbox\Forms\ComposeForm;

new ComposeForm(
    action: route('mail.send', $mailbox),
    defaults: ['to' => ['customer@example.org'], 'subject' => 'Re: Question', 'body' => $quote],
    suggestionsUrl: route('mail.suggestions', $mailbox),
    forwardedAttachments: [
        ['key' => '0', 'name' => 'invoice.pdf', 'size' => 12345],
    ],
);
```

Fields:

| Field                | Type                    | Rules                                       |
|----------------------|-------------------------|---------------------------------------------|
| `reply_to_message`   | `Hidden`                | nullable, integer                           |
| `forward_message`    | `Hidden`                | nullable, integer                           |
| `to`                 | `Tags`                  | required, email addresses, at most 100     |
| `cc`, `bcc`          | `Tags`                  | email addresses, at most 100               |
| `subject`            | `Text`                  | required, at most 250 characters            |
| `body`               | Wysiwyg (compose editor)| required                                    |
| `attachments`        | `Files`                 | nullable, array                             |

The recipient fields ask `suggestionsUrl` for suggestions; answer it with
[SuggestAddresses](contacts.md#recipient-suggestions).

`forwardedAttachments` are shown as current, removable files of the `attachments` field. After submit,
`keptForwardedAttachments()` returns the keys the user kept:

```php
$keys = $form->keptForwardedAttachments($request);
```

Turn those keys into attachments yourself and pass them as `forwarded_attachments` to
[SendMessage](sending.md#forwarding-attachments).

The hidden `reply_to_message` and `forward_message` fields carry ids for your controller; the package does not read
them.

## FolderForm

Create a folder.

```php
use J87NL\Mailbox\Forms\FolderForm;

new FolderForm($mailbox, route('mail.folders.store', $mailbox));
```

Fields: `name` (required, at most 100 characters, no `/`, `\`, `*` or `%`) and `parent_id` (optional, a select of the
mailbox's folders with decoded paths). Pass them to [CreateFolder](message-actions.md#creating-folders).

The `parent_id` rule only accepts a folder of this mailbox; a folder of another mailbox fails validation. Still look
the parent up through `$mailbox->folders()` before using it.

## ContactForm

Create or edit an address book contact.

```php
use J87NL\Mailbox\Forms\ContactForm;

new ContactForm($mailbox, route('mail.contacts.store', $mailbox));                      // POST
new ContactForm($mailbox, route('mail.contacts.update', [$mailbox, $contact]), $contact); // PUT
```

Fields: `name`, `email` (required, RFC address, unique within the mailbox), `organisation` and `notes` (at most 5000
characters).

## TemplateForm

Create or edit a [message template](templates.md).

```php
use J87NL\Mailbox\Forms\TemplateForm;

new TemplateForm(route('mail.templates.store', $mailbox));                       // POST
new TemplateForm(route('mail.templates.update', [$mailbox, $template]), $template); // PUT
```

Fields: `name` (required, at most 100 characters), `subject` (optional, at most 250) and `body` (required, the compose
editor, with the placeholders in its help text). Save the validated data with `SaveTemplate`.

## SpamBlocklistRuleForm

Create or edit a [spam blocklist rule](spam-filter.md#the-blocklist). Pass the mailboxes the user may choose, for
example `SpamBlocklistRules::mailboxOptions($user)`, which only lists the mailboxes the user manages and adds `all` for
a global rule when the user passes `manageMailboxes`.

```php
use J87NL\Mailbox\Forms\SpamBlocklistRuleForm;
use J87NL\Mailbox\Spam\SpamBlocklistRules;

$options = app(SpamBlocklistRules::class)->mailboxOptions($user);

new SpamBlocklistRuleForm(route('mail.blocklist.store'), $options);                // POST
new SpamBlocklistRuleForm(route('mail.blocklist.update', $rule), $options, $rule); // PUT
```

Fields: `mailbox_id` (one of the option keys, `all` for every mailbox), `type` (`sender`, `domain` or `subject`) and
`pattern` (at most 255 characters, it must fit the type and may not exist yet for that mailbox and type). Save the
validated data with `SpamBlocklistRules::save()`.

## EmailEditor

`EmailEditor::make(string $name)` returns a FormBuilder `Wysiwyg` field with the editor from `mailbox.compose.editor`,
the `email` profile and the options from `mailbox.compose.editor_options.<editor>`. The body and signature fields use
it.

```php
use J87NL\Mailbox\Forms\EmailEditor;

EmailEditor::make('reply_template')->label('Reply template');
```
