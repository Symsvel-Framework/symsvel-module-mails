<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

/** Internal authorized snapshot of an identity and its named platform transport. */
final readonly class AppMailPlatformSender
{
    public function __construct(public MailSenderIdentity $identity, public string $transport) {}
}
