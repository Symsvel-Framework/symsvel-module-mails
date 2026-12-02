<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

/** Global appearance shared by registered messages for a given locale. */
final readonly class MailAppearance
{
    public function __construct(
        public ?string $headerHtml = null,
        public ?string $headerText = null,
        public ?string $footerHtml = null,
        public ?string $footerText = null,
        public ?string $logoUrl = null,
        public ?string $logoAlt = null,
        public ?string $accentColor = null,
        public ?string $backgroundColor = null,
    ) {}

    public function isEmpty(): bool
    {
        foreach (get_object_vars($this) as $value) {
            if ($value !== null) {
                return false;
            }
        }

        return true;
    }
}
