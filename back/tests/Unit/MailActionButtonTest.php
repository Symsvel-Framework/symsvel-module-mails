<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SymSvel\Module\Mails\Mail\MailActionButton;
use SymSvel\Module\Mails\Mail\MailAppearance;
use SymSvel\Module\Mails\Mail\MailAppearanceRenderer;
use SymSvel\Module\Mails\Mail\MailAppearanceRepositoryInterface;
use SymSvel\Module\Mails\Mail\MailCustomization;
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

final class MailActionButtonTest extends TestCase
{
    private function template(): MailTemplate
    {
        return new MailTemplate('auth.bo.password_reset', ['en' => ['subject' => 's', 'html' => 'h', 'text' => 't']], ['url'], [
            new MailTemplateVariable('url', 'bo.auth.mail.url', ['html', 'text'], 'url'),
        ]);
    }

    public function testButtonIsStillAValidatedLinkAndTextIsUnchanged(): void
    {
        $renderer = new MailCustomizationRenderer();
        $source = new MailCustomization(html: '<a href="{{ url }}" data-mail-button="true">Reset</a>', text: '{{ url }}');
        $renderer->validate($this->template(), $source);
        $url = 'https://example.test/reset?a=1&b=2';
        $mail = $renderer->render($this->template(), $source, ['url' => $url], '#FFFFFF');
        self::assertStringContainsString('href="https://example.test/reset?a=1&amp;b=2"', $mail->html);
        self::assertStringContainsString('background-color:#FFFFFF;color:#000000', $mail->html);
        self::assertStringNotContainsString('data-mail-button', $mail->html);
        self::assertSame($url, $mail->text);
        $normal = $renderer->render($this->template(), new MailCustomization(html: '<a href="{{ url }}">Reset</a>'), ['url' => $url]);
        self::assertStringNotContainsString('style=', $normal->html);
    }

    #[DataProvider('invalidButtons')]
    public function testRejectsUntrustedButtonMarkup(string $html, string $reason): void
    {
        try {
            (new MailCustomizationRenderer())->validate($this->template(), new MailCustomization(html: $html));
            self::fail('Expected customization violation.');
        } catch (MailCustomizationViolation $e) {
            self::assertSame($reason, $e->reason);
        }
    }

    public static function invalidButtons(): iterable
    {
        yield ['<a href="{{ url }}" data-mail-button="false">Reset</a>', 'invalid_html_attribute'];
        yield ['<a href="{{ url }}" data-mail-button="true" style="color:red">Reset</a>', 'invalid_html_attribute'];
        yield ['<a href="{{ url }}" data-mail-button="true" onclick="alert(1)">Reset</a>', 'invalid_html_attribute'];
        yield ['<p data-mail-button="true">{{ url }}</p>', 'invalid_html_attribute'];
        yield ['<a href="javascript:alert(1)" data-mail-button="true">Reset</a>', 'invalid_url'];
        yield ['<a href="{{ url }}" data-mail-button="true">&nbsp;</a>', 'empty_link'];
        yield ['<a href="https://example.test" data-mail-button="true">Reset</a>', 'missing_required_variable'];
    }

    public function testContrastAndInvalidAccentFallback(): void
    {
        self::assertStringContainsString('background-color:#333333;color:#FFFFFF', MailActionButton::style(null));
        self::assertSame(MailActionButton::style(null), MailActionButton::style('#123456;display:none'));
        self::assertStringContainsString('background-color:#777777;color:#000000', MailActionButton::style('#777777'));
        self::assertStringContainsString('background-color:#000000;color:#FFFFFF', MailActionButton::style('#000000'));
    }

    public function testRegisteredRendererUsesEffectiveAccentForBodyAndFooter(): void
    {
        $template = $this->template();
        $provider = new class($template) implements MailTemplateProviderInterface {
            public function __construct(private MailTemplate $template) {}
            public function templates(): iterable { yield $this->template; }
        };
        $customizations = $this->createMock(MailCustomizationRepositoryInterface::class);
        $customizations->method('find')->with($template->id, 'en')->willReturn(new MailCustomization(
            html: '<a href="{{ url }}" data-mail-button="true">Reset</a>',
        ));
        $appearances = $this->createMock(MailAppearanceRepositoryInterface::class);
        $appearances->method('find')->with('en')->willReturn(new MailAppearance(
            footerHtml: '<a href="https://example.test" data-mail-button="true">Help</a>',
            footerText: 'Help: https://example.test',
            accentColor: '#112233',
        ));
        $restricted = new MailCustomizationRenderer();
        $renderer = new RegisteredMailRenderer(new MailTemplateRegistry([$provider]), new Environment(new ArrayLoader([
            's' => 'Subject', 'h' => 'Native HTML', 't' => '{{ url }}',
        ])), $customizations, $restricted, null, $appearances, new MailAppearanceRenderer($restricted));
        $mail = $renderer->render($template->id, 'de', ['url' => 'https://example.test/reset']);
        self::assertSame(2, substr_count($mail->html, 'background-color:#112233;color:#FFFFFF'));
        self::assertStringContainsString('https://example.test/reset', $mail->text);
        self::assertStringContainsString('Help: https://example.test', $mail->text);
    }
}
