<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

/** Internal delivery material. Never serialize this object to the browser. */
final readonly class AppMailSenderChallenge
{
    public function __construct(
        public string $email,
        #[\SensitiveParameter] public string $raw,
        public \DateTimeImmutable $expiresAt,
    ) {}
}
