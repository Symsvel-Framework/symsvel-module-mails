<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

interface MailAppearanceRepositoryInterface
{
    public function find(string $locale): ?MailAppearance;

    public function save(string $locale, MailAppearance $appearance): void;

    public function delete(string $locale): void;
}
