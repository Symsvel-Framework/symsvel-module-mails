<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

/** Implemented by the BO identity owner, never by Mails or the browser. */
interface MailTestRecipientProviderInterface
{
    /** Return the verified address of this active administrator, or null. */
    public function verifiedAddress(int $actorId): ?string;
}
