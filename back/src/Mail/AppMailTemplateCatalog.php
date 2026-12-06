<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

/** No system or legacy template is implicitly available in App. */
final readonly class AppMailTemplateCatalog
{
    /** @param iterable<AppMailTemplateAccessProvider> $providers */
    public function __construct(private MailTemplateRegistry $registry, private iterable $providers = []) {}

    /** @return list<MailTemplate> */
    public function forOwner(int $ownerId): array
    {
        return array_values(array_filter($this->registry->all(), fn (MailTemplate $template): bool =>
            $this->allows($ownerId, $template)));
    }

    public function getForOwner(int $ownerId, string $id, string $locale): MailTemplate
    {
        try {
            $template = $this->registry->get($id);
        } catch (\InvalidArgumentException) {
            throw new MailCustomizationViolation('not_found');
        }
        if (!$this->allows($ownerId, $template)) {
            throw new MailCustomizationViolation('not_found');
        }
        if (!isset($template->locales[$locale])) {
            throw new MailCustomizationViolation('unknown_locale');
        }
        return $template;
    }

    /** @return list<string> */
    public function appearanceLocales(int $ownerId): array
    {
        $locales = ['en', 'fr'];
        foreach ($this->forOwner($ownerId) as $template) {
            $locales = array_merge($locales, array_keys($template->locales));
        }
        $locales = array_values(array_unique($locales));
        sort($locales, SORT_STRING);
        return $locales;
    }

    private function allows(int $ownerId, MailTemplate $template): bool
    {
        if ($ownerId < 1 || !$template->isCustomizable() || $template->appCustomization === 'none') {
            return false;
        }
        if ($template->appCustomization === 'all') {
            return true;
        }

        $decisions = [];
        foreach ($this->providers as $provider) {
            if (!$provider instanceof AppMailTemplateAccessProvider) {
                throw new \LogicException('Invalid App mail template access provider.');
            }
            $decision = $provider->allows($ownerId, $template->id);
            if ($decision !== null) {
                $decisions[] = $decision;
            }
        }
        return $decisions === [true];
    }
}
