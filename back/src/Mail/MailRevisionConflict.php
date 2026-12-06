<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

final class MailRevisionConflict extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('revision_conflict');
    }
}
