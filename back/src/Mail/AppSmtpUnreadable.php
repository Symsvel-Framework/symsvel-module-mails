<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

/** Only the opaque revision may be disclosed for explicit reset. */
final class AppSmtpUnreadable extends \RuntimeException
{
    public function __construct(public readonly string $revision)
    {
        parent::__construct('smtp_configuration_unreadable');
    }
}
