<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

/**
 * Explicit sender identity verified and authorized by the caller.
 * Syntax validation is not ownership verification or transport authorization.
 */
final readonly class MailSenderIdentity
{
    public function __construct(public string $email, public string $name = '')
    {
        if (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false
            || !mb_check_encoding($name, 'UTF-8') || mb_strlen($name) > 190
            || preg_match('/[\x00-\x1f\x7f]/', $name)) {
            throw new \InvalidArgumentException('Invalid contextual mail sender identity.');
        }
    }
}
