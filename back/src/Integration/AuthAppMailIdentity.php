<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Integration;

use SymSvel\Module\Auth\Identity\AuthenticatedTokenResolver;
use SymSvel\Module\Auth\Identity\ContextOwnedIdentity;
use SymSvel\Module\Auth\Identity\TransactionalPrincipalStatus;
use SymSvel\Module\Auth\Token\TokenSubject;
use SymSvel\Module\Mails\Mail\AppMailBearerIdentity;

/** Optional native bridge. Do not use the legacy non-locking principal fallback. */
final readonly class AuthAppMailIdentity implements AppMailBearerIdentity
{
    private ?TransactionalPrincipalStatus $owner;

    public function __construct(private AuthenticatedTokenResolver $tokens, iterable $providers)
    {
        $owner = null;
        $found = false;
        foreach ($providers as $provider) {
            if (!$provider instanceof ContextOwnedIdentity || $provider->authContext() !== 'app') {
                continue;
            }
            if ($found) {
                throw new \LogicException('Duplicate App identity owner.');
            }
            $found = true;
            if ($provider instanceof TransactionalPrincipalStatus) {
                $owner = $provider;
            }
        }
        $this->owner = $owner;
    }

    public function resolve(#[\SensitiveParameter] string $rawBearer): ?int
    {
        if ($this->owner === null || !preg_match('/^[A-Za-z0-9_-]{43}$/D', $rawBearer)) {
            return null;
        }
        $subject = $this->tokens->resolve($rawBearer, 'app', new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        return $subject !== null && $subject->context === 'app' ? $subject->id : null;
    }

    public function lockActive(int $ownerId): bool
    {
        return $ownerId > 0 && $this->owner !== null
            && $this->owner->lockActive(new TokenSubject('app', $ownerId));
    }
}
