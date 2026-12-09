<?php

declare(strict_types=1);

namespace J87NL\Mailbox\Forms;

use Illuminate\Validation\Rule;
use J87NL\Mailbox\Enums\SpamBlocklistType;
use J87NL\Mailbox\Models\MailboxSpamBlocklistRule;
use J87NL\Mailbox\Rules\SpamBlocklistPattern;
use J87NL\Mailbox\Rules\UniqueSpamBlocklistRule;
use TranquilTools\FormBuilder\AbstractForm;
use TranquilTools\FormBuilder\Fields\Select;
use TranquilTools\FormBuilder\Fields\Submit;
use TranquilTools\FormBuilder\Fields\Text;
use TranquilTools\FormBuilder\FormConfig;

class SpamBlocklistRuleForm extends AbstractForm
{
    /**
     * @param  array<int|string, string>  $mailboxOptions
     */
    public function __construct(
        private readonly string $action,
        private readonly array $mailboxOptions,
        private readonly ?MailboxSpamBlocklistRule $rule = null,
    ) {}

    public function configure(FormConfig $form): void
    {
        $form->action($this->action)
            ->method(is_null($this->rule) ? 'POST' : 'PUT')
            ->class('space-y-4');

        if (is_null($this->rule)) {
            return;
        }

        $form->fill([
            'mailbox_id' => $this->rule->mailboxOption(),
            'pattern' => $this->rule->pattern,
            'type' => $this->rule->type->value,
        ]);
    }

    public function fields(): array
    {
        return [
            Select::make('mailbox_id')
                ->label(__('mailbox::mailbox.spam_blocklist_mailbox'))
                ->options($this->mailboxOptions)
                ->default($this->defaultMailboxOption())
                ->rules(
                    'required',
                    'string',
                    Rule::in(array_map('strval', array_keys($this->mailboxOptions))),
                ),
            Select::make('type')
                ->label(__('mailbox::mailbox.spam_blocklist_type'))
                ->options(SpamBlocklistType::options())
                ->default(SpamBlocklistType::Sender->value)
                ->rules(
                    'required',
                    Rule::enum(SpamBlocklistType::class),
                ),
            Text::make('pattern')
                ->label(__('mailbox::mailbox.spam_blocklist_pattern'))
                ->help(__('mailbox::mailbox.spam_blocklist_pattern_help'))
                ->rules(
                    'required',
                    'string',
                    'max:255',
                    new SpamBlocklistPattern,
                    new UniqueSpamBlocklistRule($this->rule?->id),
                ),
            Submit::make('save'),
        ];
    }

    private function defaultMailboxOption(): string
    {
        $mailboxIds = array_diff(array_map('strval', array_keys($this->mailboxOptions)), [
            MailboxSpamBlocklistRule::ALL_MAILBOXES,
        ]);

        return (string) (reset($mailboxIds) ?: MailboxSpamBlocklistRule::ALL_MAILBOXES);
    }
}
