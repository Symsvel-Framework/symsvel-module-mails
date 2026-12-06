<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

use SymSvel\Module\Mails\Repository\AppMailPreferencesRepository;

/** Self-service facade. Every read, write and preview is bound to the current App Bearer. */
final readonly class AppMailPreferences
{
    public function __construct(
        private AppMailWriteGuard $guard,
        private AppMailTemplateCatalog $catalog,
        private AppMailPreferencesRepository $repository,
        private MailCustomizationRenderer $customizationRenderer,
        private MailAppearanceRenderer $appearanceRenderer,
        private RegisteredMailRenderer $renderer,
        private AppMailSenderProof $senderProof,
    ) {}

    public function catalogue(#[\SensitiveParameter] string $bearer): array
    {
        return $this->guard->writeForBearer($bearer, function (int $ownerId, AppMailCustomizationPolicy $policy): array {
            $templates = $this->catalog->forOwner($ownerId);
            return [
                'templates' => $templates,
                'appearanceLocales' => $templates === [] ? [] : $this->catalog->appearanceLocales($ownerId),
                'customTransportEnabled' => $policy->customTransportEnabled,
            ];
        }, allowTransportOnly: true);
    }

    public function template(#[\SensitiveParameter] string $bearer, string $id, string $locale): array
    {
        return $this->guard->writeForBearer($bearer, function (int $ownerId) use ($id, $locale): array {
            $template = $this->catalog->getForOwner($ownerId, $id, $locale);
            return ['template' => $template, ...$this->repository->template($ownerId, $id, $locale)];
        });
    }

    public function replaceTemplate(#[\SensitiveParameter] string $bearer, string $id, string $locale, ?string $revision, MailCustomization $draft): void
    {
        $this->guard->writeForBearer($bearer, function (int $ownerId) use ($id, $locale, $revision, $draft): void {
            $template = $this->catalog->getForOwner($ownerId, $id, $locale);
            $this->customizationRenderer->validate($template, $draft);
            $this->repository->replaceTemplate($ownerId, $id, $locale, $revision, $draft);
        });
    }

    public function appearance(#[\SensitiveParameter] string $bearer, string $locale): array
    {
        return $this->guard->writeForBearer($bearer, function (int $ownerId) use ($locale): array {
            $this->assertAppearanceLocale($ownerId, $locale);
            $snapshot = $this->repository->appearance($ownerId, $locale);
            $effective = $snapshot['value'] ?? ($locale !== 'en' ? $this->repository->appearance($ownerId, 'en')['value'] : null);
            $violation = null;
            if ($effective !== null) {
                try {
                    $this->appearanceRenderer->validate($effective);
                } catch (MailCustomizationViolation $e) {
                    $violation = ['code' => $e->reason, 'part' => $e->part, 'variable' => $e->variable];
                }
            }
            return [...$snapshot, 'effective' => $effective, 'violation' => $violation];
        });
    }

    public function replaceAppearance(#[\SensitiveParameter] string $bearer, string $locale, ?string $revision, MailAppearance $draft): void
    {
        $this->guard->writeForBearer($bearer, function (int $ownerId) use ($locale, $revision, $draft): void {
            $this->assertAppearanceLocale($ownerId, $locale);
            $this->appearanceRenderer->validate($draft);
            $this->repository->replaceAppearance($ownerId, $locale, $revision, $draft);
        });
    }

    public function sender(#[\SensitiveParameter] string $bearer): array
    {
        return $this->guard->writeForBearer($bearer, function (int $ownerId): array {
            $snapshot = $this->repository->sender($ownerId);
            $email = $snapshot['value']?->email;
            return [...$snapshot, 'verified' => $email !== null && $this->senderProof->isVerified($ownerId, $email)];
        }, allowTransportOnly: true);
    }

    public function replaceSender(#[\SensitiveParameter] string $bearer, ?string $revision, AppMailSenderDraft $draft): void
    {
        $this->guard->writeForBearer($bearer, fn (int $ownerId) =>
            $this->repository->replaceSender($ownerId, $revision, $draft), allowTransportOnly: true);
    }

    public function preview(#[\SensitiveParameter] string $bearer, string $id, string $locale, MailCustomization $draft): RenderedMail
    {
        return $this->guard->writeForBearer($bearer, fn (int $ownerId): RenderedMail =>
            $this->renderTemplateDraft($ownerId, $id, $locale, $draft));
    }

    public function previewAppearance(#[\SensitiveParameter] string $bearer, string $locale, MailAppearance $draft, MailAppearancePreview $preview): RenderedMail
    {
        return $this->guard->writeForBearer($bearer, fn (int $ownerId): RenderedMail =>
            $this->renderAppearanceDraft($ownerId, $locale, $draft, $preview));
    }

    public function testTemplate(#[\SensitiveParameter] string $bearer, string $id, string $locale, MailCustomization $draft, AppMailTestSender $sender): void
    {
        $sender->send($bearer, $locale, fn (int $ownerId): RenderedMail =>
            $this->renderTemplateDraft($ownerId, $id, $locale, $draft));
    }

    public function testAppearance(#[\SensitiveParameter] string $bearer, string $locale, MailAppearance $draft, MailAppearancePreview $preview, AppMailTestSender $sender): void
    {
        $sender->send($bearer, $locale, fn (int $ownerId): RenderedMail =>
            $this->renderAppearanceDraft($ownerId, $locale, $draft, $preview));
    }

    private function renderTemplateDraft(int $ownerId, string $id, string $locale, MailCustomization $draft): RenderedMail
    {
        $this->catalog->getForOwner($ownerId, $id, $locale);
        $appearance = $this->repository->appearance($ownerId, $locale)['value']
            ?? ($locale !== 'en' ? $this->repository->appearance($ownerId, 'en')['value'] : null)
            ?? new MailAppearance();

        return $this->renderer->previewForContext(new MailRenderContext($id, $locale, $draft, $appearance));
    }

    private function renderAppearanceDraft(int $ownerId, string $locale, MailAppearance $draft, MailAppearancePreview $preview): RenderedMail
    {
        $this->assertAppearanceLocale($ownerId, $locale);
        if ($draft->isEmpty() && $locale !== 'en') {
            $draft = $this->repository->appearance($ownerId, 'en')['value'] ?? $draft;
        }
        return $preview->render($draft, $locale);
    }

    private function assertAppearanceLocale(int $ownerId, string $locale): void
    {
        if (!in_array($locale, $this->catalog->appearanceLocales($ownerId), true)) {
            throw new MailCustomizationViolation('unknown_locale');
        }
    }
}
