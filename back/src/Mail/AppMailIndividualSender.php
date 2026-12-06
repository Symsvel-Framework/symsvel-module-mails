<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

/** Internal immutable admission snapshot; never serialized or queued. */
final readonly class AppMailIndividualSender
{
    public function __construct(public MailSenderIdentity $identity, #[\SensitiveParameter] public AppSmtpConfiguration|AppProviderConfiguration $configuration) {}
}
