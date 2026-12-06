<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

use Twig\Environment;
use Psr\Log\LoggerInterface;

final readonly class RegisteredMailRenderer
{
    public function __construct(
        private MailTemplateRegistry $registry,
        private Environment $twig,
        private ?MailCustomizationRepositoryInterface $customizations = null,
        private ?MailCustomizationRenderer $customizationRenderer = null,
        private ?LoggerInterface $logger = null,
        private ?MailAppearanceRepositoryInterface $appearances = null,
        private ?MailAppearanceRenderer $appearanceRenderer = null,
    ) {
    }

    /** @param array<string, scalar|null> $variables */
    public function render(string $id, string $locale, array $variables, string $fallbackLocale = 'en'): RenderedMail
    {
        $template = $this->registry->get($id);
        $effectiveLocale = isset($template->locales[$locale]) ? $locale : $fallbackLocale;
        $paths = $template->locales[$effectiveLocale] ?? null;
        if ($paths === null) {
            throw new \InvalidArgumentException(sprintf('No locale available for mail template: %s', $id));
        }
        $this->assertVariables($template, $variables);
        $appearance = null;
        if ($this->appearances !== null && $this->appearanceRenderer !== null) {
            $appearance = $this->appearances->find($effectiveLocale)
                ?? ($effectiveLocale !== 'en' ? $this->appearances->find('en') : null);
            if ($appearance !== null) {
                try {
                    $this->appearanceRenderer->validate($appearance);
                } catch (MailCustomizationViolation $violation) {
                    $this->logger?->warning('mails.appearance.invalid', [
                        'template_id' => $id,
                        'locale' => $effectiveLocale,
                        'reason' => $violation->reason,
                        'part' => $violation->part,
                    ]);
                    $appearance = null;
                }
            }
        }
        $override = null;
        if ($template->isCustomizable() && $this->customizations !== null && $this->customizationRenderer !== null) {
            $stored = $this->customizations->find($id, $effectiveLocale);
            if ($stored !== null) {
                try {
                    $override = $this->customizationRenderer->render($template, $stored, $variables, $appearance?->accentColor);
                } catch (MailCustomizationViolation $violation) {
                    // Preserve the override for repair. Never log content or runtime values.
                    $this->logger?->warning('mails.customization.invalid', [
                        'template_id' => $id,
                        'locale' => $effectiveLocale,
                        'reason' => $violation->reason,
                        'part' => $violation->part,
                    ]);
                }
            }
        }
        $mail = $this->compose($paths, $variables, $override);
        if ($appearance !== null && $this->appearanceRenderer !== null) {
            try {
                return $this->appearanceRenderer->apply($mail, $appearance, $effectiveLocale);
            } catch (MailCustomizationViolation $violation) {
                $this->logger?->warning('mails.appearance.invalid', [
                    'template_id' => $id,
                    'locale' => $effectiveLocale,
                    'reason' => $violation->reason,
                    'part' => $violation->part,
                ]);
            }
        }

        return $mail;
    }

    /**
     * Strict draft preview. No persistence writes and no real runtime values.
     * Legacy providers must opt in before a reliable preview is available.
     */
    public function preview(string $id, string $locale, MailCustomization $draft): RenderedMail
    {
        $template = $this->registry->get($id);
        $paths = $template->locales[$locale] ?? throw new MailCustomizationViolation('unknown_locale');
        if (!$template->isCustomizable()) {
            throw new MailCustomizationViolation('template_not_editable');
        }
        $restricted = $this->customizationRenderer ?? new MailCustomizationRenderer();
        $appearanceRenderer = $this->appearanceRenderer ?? new MailAppearanceRenderer($restricted);
        $appearance = $this->appearances?->find($locale)
            ?? ($locale !== 'en' ? $this->appearances?->find('en') : null);
        if ($appearance !== null) {
            $appearanceRenderer->validate($appearance);
        }
        $variables = $restricted->sampleVariables($template, $locale);
        $override = $restricted->render($template, $draft, $variables, $appearance?->accentColor);
        $mail = $this->compose($paths, $variables, $override);

        return $appearance === null ? $mail : $appearanceRenderer->apply($mail, $appearance, $locale);
    }

    /**
     * Business modules resolve and authorize their own context before invoking Mails.
     * An explicit context never reads the installation-wide customization stores.
     * Invalid content fails closed, rather than silently sending another identity.
     *
     * @param array<string, scalar|null> $variables
     */
    public function renderForContext(MailRenderContext $context, array $variables): RenderedMail
    {
        $template = $this->registry->get($context->templateId);
        $paths = $template->locales[$context->locale] ?? throw new MailCustomizationViolation('unknown_locale');
        if (!$template->isCustomizable()) {
            throw new MailCustomizationViolation('template_not_editable');
        }
        $this->assertVariables($template, $variables);
        $restricted = $this->customizationRenderer ?? new MailCustomizationRenderer();
        $appearanceRenderer = $this->appearanceRenderer ?? new MailAppearanceRenderer($restricted);
        $appearanceRenderer->validate($context->appearance);
        $override = $restricted->render($template, $context->customization, $variables, $context->appearance->accentColor);
        $mail = $this->compose($paths, $variables, $override);

        return $appearanceRenderer->apply($mail, $context->appearance, $context->locale);
    }

    /** Preview the same explicit snapshot using synthetic variables. */
    public function previewForContext(MailRenderContext $context): RenderedMail
    {
        $template = $this->registry->get($context->templateId);
        if (!$template->isCustomizable()) {
            throw new MailCustomizationViolation('template_not_editable');
        }
        $restricted = $this->customizationRenderer ?? new MailCustomizationRenderer();

        return $this->renderForContext($context, $restricted->sampleVariables($template, $context->locale));
    }

    private function assertVariables(MailTemplate $template, array $variables): void
    {
        $expected = $template->variables;
        $actual = array_keys($variables);
        sort($expected);
        sort($actual);
        if ($expected !== $actual) {
            throw new \InvalidArgumentException(sprintf('Invalid variables for mail template: %s', $template->id));
        }
    }

    private function compose(array $paths, array $variables, ?MailCustomization $override): RenderedMail
    {
        $mail = new RenderedMail(
            trim($override?->subject ?? $this->twig->render($paths['subject'], $variables)),
            $override?->html ?? $this->twig->render($paths['html'], $variables),
            $override?->text ?? $this->twig->render($paths['text'], $variables),
        );

        return $mail;
    }
}
