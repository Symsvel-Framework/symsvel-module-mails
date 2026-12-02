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
        $expected = $template->variables;
        $actual = array_keys($variables);
        sort($expected);
        sort($actual);
        if ($expected !== $actual) {
            throw new \InvalidArgumentException(sprintf('Invalid variables for mail template: %s', $id));
        }
        $override = null;
        if ($template->isCustomizable() && $this->customizations !== null && $this->customizationRenderer !== null) {
            $stored = $this->customizations->find($id, $effectiveLocale);
            if ($stored !== null) {
                try {
                    $override = $this->customizationRenderer->render($template, $stored, $variables);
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
        return new RenderedMail(
            trim($override?->subject ?? $this->twig->render($paths['subject'], $variables)),
            $override?->html ?? $this->twig->render($paths['html'], $variables),
            $override?->text ?? $this->twig->render($paths['text'], $variables),
        );
    }
}
