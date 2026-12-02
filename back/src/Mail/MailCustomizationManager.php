<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

/** Validated write facade. The caller must enforce authorization. */
final readonly class MailCustomizationManager
{
    public function __construct(
        private MailTemplateRegistry $registry,
        private MailCustomizationRepositoryInterface $repository,
        private MailCustomizationRenderer $renderer,
    ) {}

    public function save(string $id, string $locale, MailCustomization $customization): void
    {
        $template = $this->registry->get($id);
        $this->assertLocale($template, $locale);
        $this->renderer->validate($template, $customization);
        $this->repository->save($id, $locale, $customization);
    }

    public function saveIfCurrent(string $id, string $locale, ?string $revision, MailCustomization $customization): void
    {
        $template = $this->registry->get($id);
        $this->assertLocale($template, $locale);
        $this->renderer->validate($template, $customization);
        $this->repository->replaceIfCurrent($id, $locale, $revision, $customization);
    }

    public function resetIfCurrent(string $id, string $locale, ?string $revision): void
    {
        $this->assertLocale($this->registry->get($id), $locale);
        $this->repository->replaceIfCurrent($id, $locale, $revision, new MailCustomization());
    }

    public function reset(string $id, string $locale): void
    {
        $template = $this->registry->get($id);
        $this->assertLocale($template, $locale);
        $this->repository->delete($id, $locale);
    }

    private function assertLocale(MailTemplate $template, string $locale): void
    {
        if (!isset($template->locales[$locale])) {
            throw new MailCustomizationViolation('unknown_locale');
        }
    }
}
