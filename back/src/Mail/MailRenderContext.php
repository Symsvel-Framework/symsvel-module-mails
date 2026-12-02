<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

/**
 * An explicit, already authorized snapshot supplied by the calling module.
 * No ambient tenant, global inheritance, persistence or account lookup.
 */
final readonly class MailRenderContext
{
    public function __construct(
        public string $templateId,
        public string $locale,
        public MailCustomization $customization = new MailCustomization(),
        public MailAppearance $appearance = new MailAppearance(),
    ) {
        if (strlen($templateId) > 190 || !preg_match('/^[a-z][a-z0-9_.-]+$/D', $templateId)
            || !preg_match('/^[a-z]{2}(?:_[A-Z]{2})?$/D', $locale)) {
            throw new \InvalidArgumentException('Invalid contextual mail template or locale.');
        }
    }
}
