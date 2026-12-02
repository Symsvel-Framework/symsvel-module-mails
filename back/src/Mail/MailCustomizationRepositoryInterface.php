<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

/** Persistence only. Callers must authorize and validate before writing. */
interface MailCustomizationRepositoryInterface
{
    public function find(string $templateId, string $locale): ?MailCustomization;

    /** @return array{value: ?MailCustomization, revision: ?string} */
    public function snapshot(string $templateId, string $locale): array;

    /** Atomically replace/delete the exact revision read by the caller; null means absent. */
    public function replaceIfCurrent(string $templateId, string $locale, ?string $revision, MailCustomization $customization): void;

    public function save(string $templateId, string $locale, MailCustomization $customization): void;

    public function delete(string $templateId, string $locale): void;
}
