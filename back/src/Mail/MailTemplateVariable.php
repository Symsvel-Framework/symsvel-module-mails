<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

/** Owner-declared metadata for a variable exposed to the customization editor. */
final readonly class MailTemplateVariable
{
    /** @param list<'subject'|'html'|'text'> $requiredIn */
    public function __construct(
        public string $name,
        public string $descriptionKey,
        public array $requiredIn = [],
    ) {
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $name)) {
            throw new \InvalidArgumentException('Invalid mail customization variable name.');
        }
        if (!preg_match('/^bo\.[a-z][a-z0-9_-]*\.[a-zA-Z0-9_.-]+$/D', $descriptionKey)) {
            throw new \InvalidArgumentException('Invalid mail customization variable translation key.');
        }
        if (!array_is_list($requiredIn) || count(array_unique($requiredIn)) !== count($requiredIn)
            || array_diff($requiredIn, ['subject', 'html', 'text']) !== []) {
            throw new \InvalidArgumentException('Invalid required mail customization parts.');
        }
    }
}
