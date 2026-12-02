<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

/** Null inherits the native part; non-null content is stored verbatim, not executed. */
final readonly class MailCustomization
{
    public function __construct(
        public ?string $subject = null,
        public ?string $html = null,
        public ?string $text = null,
    ) {}

    public function isEmpty(): bool
    {
        return $this->subject === null && $this->html === null && $this->text === null;
    }
}
