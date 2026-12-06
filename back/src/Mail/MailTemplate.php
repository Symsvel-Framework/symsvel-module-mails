<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

/** A module-owned, localized transactional mail template. */
final readonly class MailTemplate
{
    /** @param array<string, array{subject: string, html: string, text: string}> $locales
     *  @param list<string> $variables
     *  @param list<MailTemplateVariable>|null $customizationVariables Null keeps a legacy template non-editable.
     */
    public function __construct(
        public string $id,
        public array $locales,
        public array $variables = [],
        public ?array $customizationVariables = null,
        public string $appCustomization = 'none',
    ) {
        if (strlen($id) > 190 || !preg_match('/^[a-z][a-z0-9_.-]+$/D', $id) || $locales === []) {
            throw new \InvalidArgumentException('Invalid mail template identifier or empty locales.');
        }
        foreach ($locales as $locale => $paths) {
            if (!preg_match('/^[a-z]{2}(?:_[A-Z]{2})?$/D', $locale)
                || array_keys($paths) !== ['subject', 'html', 'text']
                || in_array('', $paths, true)) {
                throw new \InvalidArgumentException('Invalid mail template locale definition.');
            }
        }
        if (!in_array($appCustomization, ['none', 'all', 'restricted'], true)
            || ($appCustomization !== 'none' && ($customizationVariables === null
                || str_starts_with($id, 'auth.') || str_starts_with($id, 'gdpr.')))) {
            throw new \InvalidArgumentException('Invalid App mail customization scope.');
        }
        if (count(array_unique($variables)) !== count($variables)) {
            throw new \InvalidArgumentException('Duplicate mail template variables.');
        }
        if ($customizationVariables !== null) {
            if (!array_is_list($customizationVariables)) {
                throw new \InvalidArgumentException('Expected a list of mail customization variables.');
            }
            $names = [];
            foreach ($customizationVariables as $variable) {
                if (!$variable instanceof MailTemplateVariable) {
                    throw new \InvalidArgumentException('Invalid mail customization variable.');
                }
                $names[] = $variable->name;
            }
            $expected = $variables;
            sort($expected);
            sort($names);
            if ($names !== $expected) {
                throw new \InvalidArgumentException('Mail customization metadata must cover every declared variable exactly once.');
            }
        }
    }

    public function isCustomizable(): bool
    {
        return $this->customizationVariables !== null;
    }
}
