<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

final class AppMailVerificationException extends \RuntimeException
{
    public function __construct(public readonly string $reason, public readonly int $status)
    {
        parent::__construct($reason);
    }
}
