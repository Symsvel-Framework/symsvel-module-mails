<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

/** Delegates to the BO identity owner; no independent mailbox lookup or browser input. */
interface MailTestRecipientProviderInterface
{
    /** Return the verified address of this active administrator, or null. */
    public function verifiedAddress(int $actorId): ?string;
}
