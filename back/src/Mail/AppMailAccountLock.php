<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

/** Implemented by the native App identity owner, never by a browser payload. */
interface AppMailAccountLock
{
    /** Lock and recheck a currently active verified account using the shared DBAL transaction. */
    public function lockActive(int $ownerId): bool;
}
