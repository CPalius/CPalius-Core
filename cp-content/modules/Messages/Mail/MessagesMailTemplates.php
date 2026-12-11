<?php

declare(strict_types=1);

namespace Modules\Messages\Mail;

use App\Core\Mail\Template\MailTemplateDefinition;
use App\Core\Mail\Template\MailTemplateProviderInterface;

final class MessagesMailTemplates implements MailTemplateProviderInterface
{
    public const NEW_MESSAGE = 'messages.new';
    /** The frame around an operator broadcast: greeting, the written body, sign-off. */
    public const BROADCAST = 'messages.broadcast';
    /** The message every new member finds in the inbox. */
    public const WELCOME = 'messages.welcome';

    public function mailTemplates(): array
    {
        return [
            new MailTemplateDefinition(
                key: self::NEW_MESSAGE,
                labelKey: 'messages.mail.new.label',
                descriptionKey: 'messages.mail.new.description',
                subjectKey: 'messages.mail.new.subject',
                htmlKey: 'messages.mail.new.body_html',
                textKey: 'messages.mail.new.body_text',
                parameters: ['actor_name', 'preview', 'url'],
            ),
            new MailTemplateDefinition(
                key: self::BROADCAST,
                labelKey: 'messages.mail.broadcast.label',
                descriptionKey: 'messages.mail.broadcast.description',
                subjectKey: 'messages.mail.broadcast.subject',
                htmlKey: 'messages.mail.broadcast.body_html',
                textKey: 'messages.mail.broadcast.body_text',
                parameters: ['subject', 'body'],
            ),
            new MailTemplateDefinition(
                key: self::WELCOME,
                labelKey: 'messages.mail.welcome.label',
                descriptionKey: 'messages.mail.welcome.description',
                subjectKey: 'messages.mail.welcome.subject',
                htmlKey: 'messages.mail.welcome.body_html',
                textKey: 'messages.mail.welcome.body_text',
            ),
        ];
    }
}
