<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

use SymSvel\Module\Mails\Entity\MailAppearanceRecord;

/** Validated global appearance writes; callers enforce BO permissions. */
final readonly class MailAppearanceManager
{
    public function __construct(
        private MailAppearanceRepositoryInterface $repository,
        private MailAppearanceRenderer $renderer,
    ) {}

    public function save(string $locale, MailAppearance $appearance): void
    {
        MailAppearanceRecord::identity($locale);
        $this->renderer->validate($appearance);
        $this->repository->save($locale, $appearance);
    }

    public function reset(string $locale): void
    {
        $this->repository->delete(MailAppearanceRecord::identity($locale));
    }
}
