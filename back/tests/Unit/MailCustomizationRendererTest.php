<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use SymSvel\Module\Mails\Mail\MailCustomization;
use SymSvel\Module\Mails\Mail\MailCustomizationManager;
use SymSvel\Module\Mails\Mail\MailCustomizationRenderer;
use SymSvel\Module\Mails\Mail\MailCustomizationRepositoryInterface;
use SymSvel\Module\Mails\Mail\MailCustomizationViolation;
use SymSvel\Module\Mails\Mail\MailTemplate;
use SymSvel\Module\Mails\Mail\MailTemplateProviderInterface;
use SymSvel\Module\Mails\Mail\MailTemplateRegistry;
use SymSvel\Module\Mails\Mail\MailTemplateVariable;
use SymSvel\Module\Mails\Mail\RegisteredMailRenderer;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class MailCustomizationRendererTest extends TestCase
{
    private function template(bool $editable = true): MailTemplate
    {
        return new MailTemplate('auth.bo.password_reset', [
            'en' => ['subject' => 'en/s', 'html' => 'en/h', 'text' => 'en/t'],
            'fr' => ['subject' => 'fr/s', 'html' => 'fr/h', 'text' => 'fr/t'],
        ], ['resetUrl', 'name'], $editable ? [
            new MailTemplateVariable('resetUrl', 'bo.auth.mail.reset_url', ['html', 'text'], 'url'),
            new MailTemplateVariable('name', 'bo.auth.mail.name'),
        ] : null);
    }

    private function registry(bool $editable = true): MailTemplateRegistry
    {
        $provider = new class($this->template($editable)) implements MailTemplateProviderInterface {
            public function __construct(private MailTemplate $template) {}
            public function templates(): iterable { yield $this->template; }
        };

        return new MailTemplateRegistry([$provider]);
    }

    private function values(): array
    {
        return ['resetUrl' => 'https://example.test/reset?a=1&b=2', 'name' => '<b>Été & {{ resetUrl }}</b>'];
    }

    public function testPreviewSamplesUseNativeCatalogueAndEnglishFallback(): void
    {
        $translator = new \Symfony\Component\Translation\Translator('en');
        $translator->addLoader('array', new \Symfony\Component\Translation\Loader\ArrayLoader());
        foreach (['en', 'fr'] as $locale) {
            $translator->addResource('array', require dirname(__DIR__, 2).'/translations/mails.'.$locale.'.php', $locale, 'mails');
        }
        foreach ([new MailCustomizationRenderer(), new MailCustomizationRenderer($translator)] as $renderer) {
            self::assertSame('Exemple', $renderer->sampleVariables($this->template(), 'fr')['name']);
            self::assertSame('Example', $renderer->sampleVariables($this->template(), 'en')['name']);
            self::assertSame('Example', $renderer->sampleVariables($this->template(), 'de')['name']);
            self::assertSame('https://example.invalid/mail-preview', $renderer->sampleVariables($this->template(), 'fr')['resetUrl']);
        }
    }

    public function testRendersAndEscapesValuesWithoutExecutingTwig(): void
    {
        $source = new MailCustomization('Bonjour {{ name }}', '<p>{{ name }}</p><a href="{{ resetUrl }}">Continuer</a>', 'Lien : {{ resetUrl }}');
        $renderer = new MailCustomizationRenderer();
        $renderer->validate($this->template(), $source);
        $result = $renderer->render($this->template(), $source, $this->values());
        self::assertSame('Bonjour <b>Été & {{ resetUrl }}</b>', $result->subject);
        self::assertStringContainsString('&lt;b&gt;Été &amp; {{ resetUrl }}&lt;/b&gt;', $result->html);
        self::assertStringContainsString('href="https://example.test/reset?a=1&amp;b=2"', $result->html);
        self::assertSame('Lien : https://example.test/reset?a=1&b=2', $result->text);
        self::assertNull($renderer->render($this->template(), new MailCustomization('Bonjour'), $this->values())->html);
    }

    #[DataProvider('badSources')]
    public function testRejectsUnsafeOrIncompleteOverrides(MailCustomization $source, string $reason): void
    {
        try {
            (new MailCustomizationRenderer())->validate($this->template(), $source);
            self::fail('Expected customization violation.');
        } catch (MailCustomizationViolation $e) {
            self::assertSame($reason, $e->reason);
        }
    }

    public static function badSources(): iterable
    {
        yield 'Twig expression' => [new MailCustomization('{{ name|raw }}'), 'invalid_placeholder'];
        yield 'Twig function' => [new MailCustomization('{{ source("secret") }}'), 'invalid_placeholder'];
        yield 'Twig tag' => [new MailCustomization('{% include "secret" %}'), 'invalid_placeholder'];
        yield 'unknown' => [new MailCustomization('{{ password }}'), 'unknown_variable'];
        yield 'missing text' => [new MailCustomization(text: 'No link'), 'missing_required_variable'];
        yield 'missing href' => [new MailCustomization(html: '<p>{{ resetUrl }}</p>'), 'missing_required_variable'];
        yield 'comment' => [new MailCustomization(html: '<p>Hello</p><!-- {{ resetUrl }} -->'), 'invalid_html_element'];
        yield 'event' => [new MailCustomization(html: '<a href="{{ resetUrl }}" onclick="alert(1)">Go</a>'), 'invalid_html_attribute'];
        yield 'hidden' => [new MailCustomization(html: '<a href="{{ resetUrl }}" style="display:none">Go</a>'), 'invalid_html_attribute'];
        yield 'script' => [new MailCustomization(html: '<script>alert(1)</script><a href="{{ resetUrl }}">Go</a>'), 'invalid_html_element'];
        yield 'unsafe scheme' => [new MailCustomization(html: '<a href="javascript:alert(1)">Go</a>'), 'invalid_url'];
        yield 'mixed href' => [new MailCustomization(html: '<a href="https://example.test/?x={{ resetUrl }}">Go</a>'), 'invalid_url'];
        yield 'mixed href without spaces' => [new MailCustomization(html: '<a href="https://example.test/?x={{resetUrl}}">Go</a><a href="{{ resetUrl }}">Reset</a>'), 'invalid_url'];
        yield 'encoded mixed href' => [new MailCustomization(html: '<a href="https://example.test/?x=&#123;&#123;resetUrl&#125;&#125;">Go</a><a href="{{ resetUrl }}">Reset</a>'), 'invalid_url'];
        yield 'document body' => [new MailCustomization(html: '<body><a href="{{ resetUrl }}">Go</a></body>'), 'invalid_html_element'];
        yield 'document head' => [new MailCustomization(html: '<head><title>Ignored</title></head><a href="{{ resetUrl }}">Go</a>'), 'invalid_html_element'];
        yield 'document doctype' => [new MailCustomization(html: '<!DOCTYPE html><a href="{{ resetUrl }}">Go</a>'), 'invalid_html_element'];
        yield 'document processing instruction' => [new MailCustomization(html: '<?example?><a href="{{ resetUrl }}">Go</a>'), 'invalid_html_element'];
        yield 'empty link' => [new MailCustomization(html: '<a href="{{ resetUrl }}">&nbsp;</a>'), 'empty_link'];
        yield 'subject newline' => [new MailCustomization("Subject\nBcc: other@example.test"), 'invalid_subject'];
        yield 'empty content' => [new MailCustomization(''), 'invalid_content'];
    }

    public function testEscapedMarkupAndPercentEncodedLiteralUrlRemainValid(): void
    {
        $source = new MailCustomization(html: '<p>&lt;body&gt;</p><a href="https://example.test/?q=%7Btext%7D">Help</a><a href="{{ resetUrl }}">Reset</a>');
        $result = (new MailCustomizationRenderer())->render($this->template(), $source, $this->values());
        self::assertStringContainsString('&lt;body&gt;', $result->html);
        self::assertStringContainsString('https://example.test/?q=%7Btext%7D', $result->html);
    }

    public function testRejectsRuntimeUrlAndSubjectInjection(): void
    {
        $renderer = new MailCustomizationRenderer();
        foreach ([
            [new MailCustomization(html: '<a href="{{ resetUrl }}">Go</a>'), ['resetUrl' => 'javascript:alert(1)', 'name' => 'A'], 'invalid_url'],
            [new MailCustomization('{{ name }}'), ['resetUrl' => 'https://example.test', 'name' => "A\r\nBcc: x"], 'invalid_subject'],
        ] as [$source, $values, $reason]) {
            try {
                $renderer->render($this->template(), $source, $values);
                self::fail('Expected customization violation.');
            } catch (MailCustomizationViolation $e) {
                self::assertSame($reason, $e->reason);
            }
        }
    }

    public function testRegisteredRendererUsesEffectiveLocaleAndFallsBackAtomically(): void
    {
        $store = $this->createMock(MailCustomizationRepositoryInterface::class);
        $store->expects(self::exactly(2))->method('find')->with('auth.bo.password_reset', 'en')
            ->willReturnOnConsecutiveCalls(
                new MailCustomization('Custom', text: '{{ resetUrl }}'),
                new MailCustomization('Must not leak', text: 'Broken after update'),
            );
        $store->expects(self::never())->method('delete');
        $store->expects(self::never())->method('save');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with('mails.customization.invalid', [
            'template_id' => 'auth.bo.password_reset',
            'locale' => 'en',
            'reason' => 'missing_required_variable',
            'part' => 'text',
        ]);
        $twig = new Environment(new ArrayLoader(['en/s' => 'Native', 'en/h' => '<p>Native</p>', 'en/t' => 'Native text']));
        $renderer = new RegisteredMailRenderer($this->registry(), $twig, $store, new MailCustomizationRenderer(), $logger);
        $first = $renderer->render('auth.bo.password_reset', 'de', $this->values());
        self::assertSame('Custom', $first->subject);
        self::assertSame('<p>Native</p>', $first->html);
        self::assertSame($this->values()['resetUrl'], $first->text);
        $second = $renderer->render('auth.bo.password_reset', 'de', $this->values());
        self::assertSame('Native', $second->subject);
        self::assertSame('Native text', $second->text);
    }

    public function testLegacyRendererNeverReadsOverrideStorage(): void
    {
        $store = $this->createMock(MailCustomizationRepositoryInterface::class);
        $store->expects(self::never())->method('find');
        $twig = new Environment(new ArrayLoader(['en/s' => 'Native', 'en/h' => 'HTML', 'en/t' => 'Text']));
        $renderer = new RegisteredMailRenderer($this->registry(false), $twig, $store, new MailCustomizationRenderer());
        self::assertSame('Native', $renderer->render('auth.bo.password_reset', 'en', $this->values())->subject);
    }

    public function testManagerValidatesBeforeWriting(): void
    {
        $store = $this->createMock(MailCustomizationRepositoryInterface::class);
        $store->expects(self::never())->method('save');
        $manager = new MailCustomizationManager($this->registry(), $store, new MailCustomizationRenderer());
        $this->expectException(MailCustomizationViolation::class);
        $manager->save('auth.bo.password_reset', 'en', new MailCustomization(text: 'No link'));
    }
}
