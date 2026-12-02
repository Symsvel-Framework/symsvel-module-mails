<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

/** Fixed, email-client-friendly layout; user content is never executed as Twig. */
final readonly class MailAppearanceRenderer
{
    public function __construct(private MailCustomizationRenderer $restricted) {}

    public function validate(MailAppearance $appearance): void
    {
        $this->normalized($appearance);
    }

    public function apply(RenderedMail $mail, MailAppearance $appearance, string $locale): RenderedMail
    {
        if ($appearance->isEmpty()) {
            return $mail;
        }
        $appearance = $this->normalized($appearance);
        // Existing full-document templates own their layout. Never nest another document.
        if (preg_match('/<!doctype\b|<\s*(?:html|head|body)\b/i', $mail->html)) {
            throw new MailCustomizationViolation('native_document_layout', 'appearance');
        }

        $accent = $appearance->accentColor ?? '#333333';
        $background = $appearance->backgroundColor ?? '#F5F5F5';
        $header = $appearance->headerHtml ?? '';
        if ($appearance->logoUrl !== null) {
            $header = '<p><img src="'.$this->escape($appearance->logoUrl).'" alt="'.$this->escape($appearance->logoAlt ?? '').'" width="160" style="max-width:100%;height:auto"></p>'.$header;
        }
        $footer = $appearance->footerHtml ?? '';
        $html = '<!doctype html><html lang="'.$this->escape(str_replace('_', '-', $locale)).'"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"></head>'
            .'<body style="margin:0;padding:0;background-color:'.$background.'">'
            .'<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background-color:'.$background.'"><tr><td align="center" style="padding:24px">'
            .'<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:640px;background-color:#FFFFFF;color:#222222;font-family:Arial,sans-serif;border-top:4px solid '.$accent.'">'
            .($header === '' ? '' : '<tr><td style="padding:24px 24px 0">'.$header.'</td></tr>')
            .'<tr><td style="padding:24px">'.$mail->html.'</td></tr>'
            .($footer === '' ? '' : '<tr><td style="padding:0 24px 24px;border-top:1px solid '.$accent.'">'.$footer.'</td></tr>')
            .'</table></td></tr></table></body></html>';

        $text = implode("\n\n", array_filter([
            $appearance->logoAlt,
            $appearance->headerText,
            $mail->text,
            $appearance->footerText,
        ], static fn (?string $value): bool => $value !== null && $value !== ''));

        return new RenderedMail($mail->subject, $html, $text);
    }

    private function normalized(MailAppearance $appearance): MailAppearance
    {
        foreach (['accentColor', 'backgroundColor'] as $field) {
            $value = $appearance->{$field};
            if ($value !== null && !preg_match('/^#[0-9a-fA-F]{6}$/D', $value)) {
                throw new MailCustomizationViolation('invalid_color', $field);
            }
        }
        if (($appearance->logoUrl === null) !== ($appearance->logoAlt === null)) {
            throw new MailCustomizationViolation('logo_requires_alt', 'logo');
        }
        if ($appearance->logoUrl !== null) {
            $url = $appearance->logoUrl;
            $parts = parse_url($url);
            if (strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]/', $url)
                || filter_var($url, FILTER_VALIDATE_URL) === false
                || $parts === false || strtolower($parts['scheme'] ?? '') !== 'https'
                || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
                throw new MailCustomizationViolation('invalid_logo_url', 'logo');
            }
            $alt = $appearance->logoAlt ?? '';
            if (!mb_check_encoding($alt, 'UTF-8') || mb_strlen($alt) > 190
                || trim($alt) === '' || preg_match('/[\x00-\x1f\x7f]/', $alt)) {
                throw new MailCustomizationViolation('invalid_logo_alt', 'logo');
            }
        }

        $fragments = [];
        foreach (['header', 'footer'] as $part) {
            $html = $appearance->{$part.'Html'};
            $text = $appearance->{$part.'Text'};
            if (($html === null) !== ($text === null)) {
                throw new MailCustomizationViolation('appearance_requires_both_formats', $part);
            }
            $fragments[$part.'Html'] = $html === null ? null : $this->restricted->renderStaticPart($html, 'html', $appearance->accentColor);
            $fragments[$part.'Text'] = $text === null ? null : $this->restricted->renderStaticPart($text, 'text');
        }

        return new MailAppearance($fragments['headerHtml'], $fragments['headerText'], $fragments['footerHtml'],
            $fragments['footerText'], $appearance->logoUrl, $appearance->logoAlt, $appearance->accentColor, $appearance->backgroundColor);
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
