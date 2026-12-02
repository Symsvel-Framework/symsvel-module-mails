<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Integration;

use SymSvel\Module\Auth\Identity\ContextPasswordResetIdentity;
use SymSvel\Module\Auth\Token\TokenSubject;
use SymSvel\Module\Mails\Mail\AppVerifiedMailbox;

final readonly class AuthAppVerifiedMailbox implements AppVerifiedMailbox
{
    public function __construct(private ContextPasswordResetIdentity $identities) {}

    public function verifiedAddress(int $ownerId): ?string
    {
        return $ownerId > 0 ? $this->identities->recoveryEmail(new TokenSubject('app', $ownerId)) : null;
    }
}
