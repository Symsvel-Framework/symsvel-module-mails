<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

use SymSvel\Module\Mails\Repository\AppMailTransportRepository;

/** Self-service configuration only. A stored draft is NOT an authorized or active transport. */
final readonly class AppMailTransportPreferences
{
    public function __construct(private AppMailWriteGuard $guard, private AppMailTransportRepository $repository) {}

    public function read(#[\SensitiveParameter] string $bearer): array
    {
        return $this->guard->writeForBearer($bearer, fn (int $ownerId): array =>
            $this->repository->summary($ownerId), true);
    }

    public function replace(#[\SensitiveParameter] string $bearer, ?string $revision, #[\SensitiveParameter] ?AppSmtpConfiguration $value): void
    {
        $this->guard->writeForBearer($bearer, fn (int $ownerId) =>
            $this->repository->replace($ownerId, $revision, $value), true);
    }
}
