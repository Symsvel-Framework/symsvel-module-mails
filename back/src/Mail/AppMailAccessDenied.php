<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

final class AppMailAccessDenied extends \RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
