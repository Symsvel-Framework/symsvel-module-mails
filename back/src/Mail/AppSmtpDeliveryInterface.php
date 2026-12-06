<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

/** Internal delivery boundary; never accepts untrusted destination options. */
interface AppSmtpDeliveryInterface
{
    public function send(#[\SensitiveParameter] AppSmtpConfiguration $configuration, RenderedMail $mail, string $recipient, MailSenderIdentity $identity): void;
}
