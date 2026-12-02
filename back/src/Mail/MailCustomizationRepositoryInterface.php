<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

/** Persistence only. Callers must authorize and validate before writing. */
interface MailCustomizationRepositoryInterface
{
    public function find(string $templateId, string $locale): ?MailCustomization;

    public function save(string $templateId, string $locale, MailCustomization $customization): void;

    public function delete(string $templateId, string $locale): void;
}
