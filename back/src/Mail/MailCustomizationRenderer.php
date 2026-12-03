<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * An intentionally limited editable format, not a Twig environment.
 * HTML is parsed with DOM and reconstructed from an explicit allowlist.
 */
final class MailCustomizationRenderer
{
    private const TOKEN = '/\{\{\s*([a-zA-Z_][a-zA-Z0-9_]*)\s*\}\}/u';
    private const TAGS = ['p', 'br', 'strong', 'b', 'em', 'i', 'u', 'ul', 'ol', 'li', 'blockquote', 'h1', 'h2', 'h3', 'div', 'span', 'a'];

    public function __construct(private readonly ?TranslatorInterface $translator = null) {}

    /** Render a static appearance fragment with no access to message variables. */
    public function renderStaticPart(string $source, string $part, ?string $accent = null): string
    {
        if (!in_array($part, ['html', 'text'], true)) {
            throw new \InvalidArgumentException('Invalid static mail part.');
        }
        if (strlen($source) > 65536 || !mb_check_encoding($source, 'UTF-8')
            || str_contains($source, "\0") || trim($source) === '') {
            throw new MailCustomizationViolation('invalid_content', $part);
        }
        $this->assertSyntax($source, $part);
        $seen = [];

        return $part === 'html'
            ? $this->html($source, [], [], $seen, $accent)
            : $this->substitute($source, $part, [], [], $seen);
    }

    /** Synthetic values only; no account, token or business service is invoked. */
    public function sampleVariables(MailTemplate $template, string $locale = 'en'): array
    {
        $language = str_starts_with(strtolower($locale), 'fr') ? 'fr' : 'en';
        // Standalone validators use the same shipped catalogue; production
        // resolves it through Symfony's translator.
        $catalogue = require dirname(__DIR__, 2).'/translations/mails.'.$language.'.php';
        $example = $this->translator?->trans('preview.variable', [], 'mails', $language) ?? $catalogue['preview.variable'];
        if ($example === 'preview.variable') {
            $example = $catalogue['preview.variable'];
        }
        $samples = [];
        foreach ($template->customizationVariables ?? [] as $variable) {
            $samples[$variable->name] = $variable->kind === 'url'
                ? 'https://example.invalid/mail-preview'
                : $example;
        }

        return $samples;
    }

    public function validate(MailTemplate $template, MailCustomization $customization): void
    {
        $this->render($template, $customization, $this->sampleVariables($template));
    }

    /** @param array<string, scalar|null> $variables */
    public function render(MailTemplate $template, MailCustomization $customization, array $variables, ?string $accent = null): MailCustomization
    {
        if (!$template->isCustomizable()) {
            throw new MailCustomizationViolation('template_not_editable');
        }
        $definitions = [];
        foreach ($template->customizationVariables ?? [] as $definition) {
            $definitions[$definition->name] = $definition;
        }
        $parts = [];
        foreach (['subject', 'html', 'text'] as $part) {
            $source = $customization->{$part};
            if ($source === null) {
                $parts[$part] = null;
                continue;
            }
            if (strlen($source) > 65536 || !mb_check_encoding($source, 'UTF-8')
                || str_contains($source, "\0") || trim($source) === '') {
                throw new MailCustomizationViolation('invalid_content', $part);
            }
            $seen = [];
            $this->assertSyntax($source, $part);
            $result = $part === 'html'
                ? $this->html($source, $definitions, $variables, $seen, $accent)
                : $this->substitute($source, $part, $definitions, $variables, $seen);
            if ($part === 'subject' && preg_match('/[\x00-\x1f\x7f]/', $result)) {
                throw new MailCustomizationViolation('invalid_subject', $part);
            }
            if (trim($result) === '') {
                throw new MailCustomizationViolation('invalid_content', $part);
            }
            foreach ($definitions as $definition) {
                if (in_array($part, $definition->requiredIn, true) && !isset($seen[$definition->name])) {
                    throw new MailCustomizationViolation('missing_required_variable', $part, $definition->name);
                }
            }
            $parts[$part] = $result;
        }

        return new MailCustomization($parts['subject'], $parts['html'], $parts['text']);
    }

    private function assertSyntax(string $source, string $part): void
    {
        $remaining = preg_replace(self::TOKEN, '', $source);
        if ($remaining === null || preg_match('/\{\{|\}\}|\{%|%\}|\{#|#\}/', $remaining)) {
            throw new MailCustomizationViolation('invalid_placeholder', $part);
        }
    }

    private function substitute(string $source, string $part, array $definitions, array $variables, array &$seen): string
    {
        $this->assertSyntax($source, $part);
        return preg_replace_callback(self::TOKEN, function (array $match) use ($part, $definitions, $variables, &$seen): string {
            $definition = $definitions[$match[1]] ?? throw new MailCustomizationViolation('unknown_variable', $part, $match[1]);
            $value = $this->value($definition, $variables, $part);
            // A URL displayed as HTML text is not a functional link.
            if ($part !== 'html' || $definition->kind !== 'url') {
                $seen[$definition->name] = true;
            }

            return $value;
        }, $source) ?? throw new MailCustomizationViolation('invalid_placeholder', $part);
    }

    private function value(MailTemplateVariable $definition, array $variables, string $part): string
    {
        if (!array_key_exists($definition->name, $variables)
            || ($variables[$definition->name] !== null && !is_scalar($variables[$definition->name]))) {
            throw new MailCustomizationViolation('invalid_variable_value', $part, $definition->name);
        }
        $value = (string) $variables[$definition->name];
        if (!mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0")
            || (in_array($part, $definition->requiredIn, true) && trim($value) === '')) {
            throw new MailCustomizationViolation('invalid_variable_value', $part, $definition->name);
        }
        if ($definition->kind === 'url') {
            $this->assertUrl($value, $definition->name);
        }

        return $value;
    }

    private function assertUrl(string $url, ?string $variable = null): void
    {
        $parts = parse_url($url);
        if (preg_match('/[\x00-\x20\x7f\\\\]/', $url)
            || filter_var($url, FILTER_VALIDATE_URL) === false
            || $parts === false || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            throw new MailCustomizationViolation('invalid_url', 'html', $variable);
        }
    }

    private function html(string $source, array $definitions, array $variables, array &$seen, ?string $accent): string
    {
        // Reject document boundaries before libxml can relocate or silently discard them.
        // Escaped literal examples (&lt;body&gt;) remain ordinary text.
        if (preg_match('/<\s*\/?\s*(?:html|head|body)\b|<!|<\?/i', $source)) {
            throw new MailCustomizationViolation('invalid_html_element', 'html');
        }
        $doc = new \DOMDocument('1.0', 'UTF-8');
        $loaded = $doc->loadHTML('<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>'.$source.'</body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $body = $doc->getElementsByTagName('body')->item(0);
        if (!$loaded || !$body instanceof \DOMElement) {
            throw new MailCustomizationViolation('invalid_html', 'html');
        }
        $head = $doc->getElementsByTagName('head')->item(0);
        // Only our own encoding marker may exist outside the editable body.
        if (!$head instanceof \DOMElement || $head->childNodes->length !== 1
            || !$head->firstChild instanceof \DOMElement || $head->firstChild->tagName !== 'meta'
            || $head->firstChild->getAttribute('charset') !== 'UTF-8'
            || $head->firstChild->attributes->length !== 1
            || $head->attributes->length !== 0 || $body->attributes->length !== 0
            || $doc->documentElement?->attributes->length !== 0) {
            throw new MailCustomizationViolation('invalid_html_element', 'html');
        }
        $result = '';
        foreach ($body->childNodes as $node) {
            $result .= $this->node($node, $definitions, $variables, $seen, $accent);
        }
        if (trim(strip_tags($result)) === '') {
            throw new MailCustomizationViolation('invalid_content', 'html');
        }

        return $result;
    }

    private function node(\DOMNode $node, array $definitions, array $variables, array &$seen, ?string $accent): string
    {
        if ($node instanceof \DOMText) {
            return $this->escape($this->substitute($node->nodeValue ?? '', 'html', $definitions, $variables, $seen));
        }
        if (!$node instanceof \DOMElement || !in_array($node->tagName, self::TAGS, true)) {
            throw new MailCustomizationViolation('invalid_html_element', 'html');
        }
        $tag = $node->tagName;
        foreach ($node->attributes as $attribute) {
            if ($tag !== 'a' || ($attribute->name !== 'href'
                && !($attribute->name === 'data-mail-button' && $attribute->value === 'true'))) {
                throw new MailCustomizationViolation('invalid_html_attribute', 'html');
            }
        }
        $attributes = '';
        $linkVariable = null;
        if ($tag === 'a') {
            if (!$node->hasAttribute('href')) {
                throw new MailCustomizationViolation('invalid_url', 'html');
            }
            $href = $node->getAttribute('href');
            if (preg_match('/^\{\{\s*([a-zA-Z_][a-zA-Z0-9_]*)\s*\}\}$/D', $href, $match)) {
                $definition = $definitions[$match[1]] ?? throw new MailCustomizationViolation('unknown_variable', 'html', $match[1]);
                if ($definition->kind !== 'url') {
                    throw new MailCustomizationViolation('invalid_url', 'html', $definition->name);
                }
                $href = $this->value($definition, $variables, 'html');
                $linkVariable = $definition->name;
            }
            // The complete href may be a declared URL token, never a partial expression.
            // Check before accepting a literal URL (FILTER_VALIDATE_URL may accept braces).
            if ($linkVariable === null && preg_match('/[{}]/', $href)) {
                throw new MailCustomizationViolation('invalid_url', 'html');
            }
            $this->assertUrl($href, $linkVariable);
            $attributes = ' href="'.$this->escape($href).'"';
            if ($node->hasAttribute('data-mail-button')) {
                $attributes .= ' style="'.MailActionButton::style($accent).'"';
            }
        }
        $content = '';
        foreach ($node->childNodes as $child) {
            $content .= $this->node($child, $definitions, $variables, $seen, $accent);
        }
        if ($tag === 'a') {
            $label = html_entity_decode(strip_tags($content), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (preg_match('/^[\s\p{Z}\p{C}]*$/u', $label)) {
                throw new MailCustomizationViolation('empty_link', 'html', $linkVariable);
            }
            if ($linkVariable !== null) {
                $seen[$linkVariable] = true;
            }
        }

        return $tag === 'br' ? '<br>' : '<'.$tag.$attributes.'>'.$content.'</'.$tag.'>';
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
