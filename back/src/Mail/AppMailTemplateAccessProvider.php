<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

/** Optional business eligibility only; all customization remains owned by Mails. */
interface AppMailTemplateAccessProvider
{
    /** Null abstains. A restricted template requires exactly one affirmative owner decision. */
    public function allows(int $ownerId, string $templateId): ?bool;
}
