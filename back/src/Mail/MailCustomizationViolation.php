<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

/** Stable machine codes; presentation layers translate them, never expose source content. */
final class MailCustomizationViolation extends \InvalidArgumentException
{
    public function __construct(
        public readonly string $reason,
        public readonly string $part = '',
        public readonly ?string $variable = null,
    ) {
        parent::__construct($reason);
    }
}
