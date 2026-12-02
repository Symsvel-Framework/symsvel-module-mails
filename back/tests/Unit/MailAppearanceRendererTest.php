<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use SymSvel\Module\Mails\Mail\MailAppearance;
use SymSvel\Module\Mails\Mail\MailAppearanceManager;
use SymSvel\Module\Mails\Mail\MailAppearanceRenderer;
use SymSvel\Module\Mails\Mail\MailAppearanceRepositoryInterface;
use SymSvel\Module\Mails\Mail\MailCustomizationRenderer;
use SymSvel\Module\Mails\Mail\MailCustomizationViolation;
use SymSvel\Module\Mails\Mail\MailTemplate;
use SymSvel\Module\Mails\Mail\MailTemplateProviderInterface;
use SymSvel\Module\Mails\Mail\MailTemplateRegistry;
use SymSvel\Module\Mails\Mail\RegisteredMailRenderer;
use SymSvel\Module\Mails\Mail\RenderedMail;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class MailAppearanceRendererTest extends TestCase
{
    private function renderer(): MailAppearanceRenderer
    {
        return new MailAppearanceRenderer(new MailCustomizationRenderer());
    }

    public function testLayoutPreservesSubjectNativeContentAndBothFormats(): void
    {
        $native = new RenderedMail('Subject', '<a href="https://example.test/reset?a=1&amp;b=2">Reset</a>', 'Reset: https://example.test/reset?a=1&b=2');
        $appearance = new MailAppearance('<p>En-tête</p>', 'En-tête', '<p>Pied de page</p>', 'Pied de page',
            'https://example.test/logo.png', 'Logo "Été"', '#123ABC', '#EEEEEE');
        $mail = $this->renderer()->apply($native, $appearance, 'fr_FR');
        self::assertSame($native->subject, $mail->subject);
        self::assertStringContainsString('lang="fr-FR"', $mail->html);
        self::assertStringContainsString($native->html, $mail->html);
        self::assertStringContainsString('alt="Logo &quot;Été&quot;"', $mail->html);
        self::assertStringContainsString('#123ABC', $mail->html);
        self::assertStringContainsString('#EEEEEE', $mail->html);
        self::assertStringContainsString('<p>En-tête</p>', $mail->html);
        self::assertStringContainsString('<p>Pied de page</p>', $mail->html);
        self::assertSame("Logo \"Été\"\n\nEn-tête\n\n".$native->text."\n\nPied de page", $mail->text);
        self::assertSame($native, $this->renderer()->apply($native, new MailAppearance(), 'fr'));
    }

    #[DataProvider('unsafeAppearances')]
    public function testRejectsUnsafeAppearance(MailAppearance $appearance, string $reason): void
    {
        try {
            $this->renderer()->validate($appearance);
            self::fail('Expected customization violation.');
        } catch (MailCustomizationViolation $e) {
            self::assertSame($reason, $e->reason);
        }
    }

    public static function unsafeAppearances(): iterable
    {
        yield 'CSS injection' => [new MailAppearance(accentColor: '#FFF;display:none'), 'invalid_color'];
        yield 'logo scheme' => [new MailAppearance(logoUrl: 'javascript:alert(1)', logoAlt: 'Logo'), 'invalid_logo_url'];
        yield 'remote logo over HTTP' => [new MailAppearance(logoUrl: 'http://example.test/logo.png', logoAlt: 'Logo'), 'invalid_logo_url'];
        yield 'missing alt' => [new MailAppearance(logoUrl: 'https://example.test/logo.png'), 'logo_requires_alt'];
        yield 'no text version' => [new MailAppearance(headerHtml: '<p>Hello</p>'), 'appearance_requires_both_formats'];
        yield 'variable' => [new MailAppearance(headerHtml: '<p>{{ resetUrl }}</p>', headerText: 'Hello'), 'unknown_variable'];
        yield 'Twig' => [new MailAppearance(footerHtml: '<p>Bye</p>', footerText: '{% include "secret" %}'), 'invalid_placeholder'];
        yield 'active content' => [new MailAppearance(footerHtml: '<p onclick="alert(1)">Bye</p>', footerText: 'Bye'), 'invalid_html_attribute'];
    }

    public function testManagerDoesNotWriteInvalidAppearance(): void
    {
        $store = $this->createMock(MailAppearanceRepositoryInterface::class);
        $store->expects(self::never())->method('save');
        $manager = new MailAppearanceManager($store, $this->renderer());
        $this->expectException(MailCustomizationViolation::class);
        $manager->save('en', new MailAppearance(backgroundColor: 'red'));
    }

    public function testRegisteredRendererUsesGlobalEnglishFallbackEvenForLegacyTemplate(): void
    {
        $store = $this->createMock(MailAppearanceRepositoryInterface::class);
        $store->expects(self::exactly(2))->method('find')->willReturnCallback(static fn (string $locale) => $locale === 'en'
            ? new MailAppearance(headerHtml: '<p>Brand</p>', headerText: 'Brand') : null);
        $renderer = $this->registered($store, '<p>Native body</p>');
        $mail = $renderer->render('example.notice', 'fr', []);
        self::assertStringContainsString('<p>Brand</p>', $mail->html);
        self::assertStringContainsString('<p>Native body</p>', $mail->html);
        self::assertSame("Brand\n\nNative text", $mail->text);
    }

    public function testFullDocumentRemainsUnchangedAndLogsNoContent(): void
    {
        $store = $this->createMock(MailAppearanceRepositoryInterface::class);
        $store->method('find')->willReturn(new MailAppearance(accentColor: '#AABBCC'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with('mails.appearance.invalid', [
            'template_id' => 'example.notice', 'locale' => 'fr', 'reason' => 'native_document_layout', 'part' => 'appearance',
        ]);
        $html = '<html><body>Native body</body></html>';
        $mail = $this->registered($store, $html, $logger)->render('example.notice', 'fr', []);
        self::assertSame($html, $mail->html);
        self::assertSame('Native text', $mail->text);
    }

    private function registered(MailAppearanceRepositoryInterface $store, string $html, ?LoggerInterface $logger = null): RegisteredMailRenderer
    {
        $provider = new class implements MailTemplateProviderInterface {
            public function templates(): iterable
            {
                yield new MailTemplate('example.notice', ['fr' => ['subject' => 's', 'html' => 'h', 'text' => 't']]);
            }
        };

        return new RegisteredMailRenderer(new MailTemplateRegistry([$provider]), new Environment(new ArrayLoader([
            's' => 'Native subject', 'h' => $html, 't' => 'Native text',
        ])), logger: $logger, appearances: $store, appearanceRenderer: $this->renderer());
    }
}
