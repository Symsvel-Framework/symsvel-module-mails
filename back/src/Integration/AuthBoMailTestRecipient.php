<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Integration;

use SymSvel\Module\Auth\Identity\ContextPasswordResetIdentity;
use SymSvel\Module\Auth\Token\TokenSubject;
use SymSvel\Module\Mails\Mail\MailTestRecipientProviderInterface;

/** Delegate to the native BO credential owner; no dependency on Admins storage. */
final readonly class AuthBoMailTestRecipient implements MailTestRecipientProviderInterface
{
    public function __construct(private ContextPasswordResetIdentity $identities) {}

    public function verifiedAddress(int $actorId): ?string
    {
        return $actorId > 0 ? $this->identities->recoveryEmail(new TokenSubject('bo', $actorId)) : null;
    }
}
