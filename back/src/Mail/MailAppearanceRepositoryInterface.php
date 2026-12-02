<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

interface MailAppearanceRepositoryInterface
{
    public function find(string $locale): ?MailAppearance;

    /** @return array{value: ?MailAppearance, revision: ?string} */
    public function snapshot(string $locale): array;

    /** Atomically replace/delete the exact revision read by the caller; null means absent. */
    public function replaceIfCurrent(string $locale, ?string $revision, MailAppearance $appearance): void;

    public function save(string $locale, MailAppearance $appearance): void;

    public function delete(string $locale): void;
}
