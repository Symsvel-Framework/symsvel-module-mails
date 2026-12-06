<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

use Symfony\Contracts\Translation\TranslatorInterface;

/** Shared synthetic appearance preview, independent of persistence or identity. */
final readonly class MailAppearancePreview
{
    public function __construct(
        private MailCustomizationRenderer $restricted,
        private MailAppearanceRenderer $appearanceRenderer,
        private TranslatorInterface $translator,
    ) {}

    public function render(MailAppearance $appearance, string $locale): RenderedMail
    {
        $sampleLocale = str_starts_with($locale, 'fr') ? 'fr' : 'en';
        $subject = $this->translator->trans('preview.subject', [], 'mails', $sampleLocale);
        $text = $this->translator->trans('preview.body', [], 'mails', $sampleLocale);
        $label = $this->translator->trans('preview.link', [], 'mails', $sampleLocale);
        $url = 'https://example.invalid/mail-preview';
        $html = $this->restricted->renderStaticPart(
            '<p>'.htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'</p><p><a href="'.$url.'" data-mail-button="true">'.htmlspecialchars($label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'</a></p>',
            'html',
            $appearance->accentColor,
        );
        return $this->appearanceRenderer->apply(new RenderedMail($subject, $html, $text."\n".$url), $appearance, $locale);
    }
}
