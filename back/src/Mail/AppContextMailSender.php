<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

use SymSvel\Module\Mails\Repository\AppMailPreferencesRepository;

/**
 * Internal business-module entry point. The caller must authorize the business
 * event, owner and recipient before calling; never expose this as a generic HTTP API.
 */
final readonly class AppContextMailSender
{
    public function __construct(
        private AppMailWriteGuard $guard,
        private AppMailTemplateCatalog $catalog,
        private AppMailPreferencesRepository $preferences,
        private RegisteredMailRenderer $renderer,
        private AppMailDeliveryResolver $resolver,
        private AppMailDelivery $delivery,
    ) {}

    /** @param array<string, scalar|null> $variables */
    public function send(int $ownerId, string $templateId, string $locale, array $variables, string $recipient): void
    {
        if (filter_var($recipient, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException('Invalid mail recipient.');
        }
        [$mail, $sender] = $this->guard->write($ownerId, function (AppMailCustomizationPolicy $policy) use ($ownerId, $templateId, $locale, $variables): array {
            try {
                $this->catalog->getForOwner($ownerId, $templateId, $locale);
            } catch (MailCustomizationViolation $e) {
                if ($e->reason !== 'unknown_locale' || $locale === 'en') {
                    throw $e;
                }
                $locale = 'en';
                $this->catalog->getForOwner($ownerId, $templateId, $locale);
            }
            $content = $this->preferences->template($ownerId, $templateId, $locale)['value'] ?? new MailCustomization();
            $appearance = $this->preferences->appearance($ownerId, $locale)['value']
                ?? ($locale !== 'en' ? $this->preferences->appearance($ownerId, 'en')['value'] : null)
                ?? new MailAppearance();
            $mail = $this->renderer->renderForContext(new MailRenderContext($templateId, $locale, $content, $appearance), $variables);
            return [$mail, $this->resolver->resolve($ownerId, $policy)];
        });
        $this->delivery->send($mail, $recipient, $sender);
    }
}
