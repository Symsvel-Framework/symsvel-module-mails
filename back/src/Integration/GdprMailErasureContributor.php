<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Integration;

use SymSvel\Module\Gdpr\Retention\AccountErasureContributor;
use SymSvel\Module\Gdpr\Retention\PurgePolicy;
use SymSvel\Module\Mails\Repository\AppMailPreferencesRepository;

/** Both anonymization and deletion remove personal mail preferences. */
final readonly class GdprMailErasureContributor implements AccountErasureContributor
{
    public function __construct(private AppMailPreferencesRepository $preferences) {}

    public function moduleId(): string
    {
        return 'mails';
    }

    public function treat(int $userId, string $mode, \DateTimeImmutable $now): void
    {
        if (!in_array($mode, [PurgePolicy::ANONYMIZE, PurgePolicy::DELETE], true)) {
            throw new \InvalidArgumentException('Invalid mail account erasure mode.');
        }
        $this->preferences->deleteOwner($userId);
    }
}
