<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

use Symfony\Component\Mailer\Transport\Smtp\Auth\AuthenticatorInterface;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;

/** Track successful native authentication, not merely an advertised AUTH capability. */
final class AppSmtpAuthentication
{
    private bool $authenticated = false;

    public function wrap(AuthenticatorInterface $delegate): AuthenticatorInterface
    {
        return new class($delegate, $this) implements AuthenticatorInterface {
            public function __construct(private AuthenticatorInterface $delegate, private AppSmtpAuthentication $state) {}

            public function getAuthKeyword(): string
            {
                return $this->delegate->getAuthKeyword();
            }

            public function authenticate(EsmtpTransport $client): void
            {
                $this->delegate->authenticate($client);
                $this->state->markAuthenticated();
            }
        };
    }

    public function markAuthenticated(): void
    {
        $this->authenticated = true;
    }

    public function authenticated(): bool
    {
        return $this->authenticated;
    }

    public function reset(): void
    {
        $this->authenticated = false;
    }
}
