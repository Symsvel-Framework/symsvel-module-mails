<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

/** Current verified login mailbox, queried through its native identity owner. */
interface AppVerifiedMailbox
{
    public function verifiedAddress(int $ownerId): ?string;
}
