<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SymSvel\Module\Mails\Mail\MailAppearance;
use SymSvel\Module\Mails\Mail\MailCustomization;
use SymSvel\Module\Mails\Mail\MailCustomizationViolation;
use SymSvel\Module\Mails\Mail\MailRenderContext;
use SymSvel\Module\Mails\Mail\MailTemplate;
use SymSvel\Module\Mails\Mail\MailTemplateProviderInterface;
use SymSvel\Module\Mails\Mail\MailTemplateRegistry;
use SymSvel\Module\Mails\Mail\MailTemplateVariable;
use SymSvel\Module\Mails\Mail\MailAppearanceRepositoryInterface;
use SymSvel\Module\Mails\Mail\MailCustomizationRepositoryInterface;
use SymSvel\Module\Mails\Mail\MailCustomizationRenderer;
use SymSvel\Module\Mails\Mail\MailAppearanceRenderer;
use SymSvel\Module\Mails\Mail\RegisteredMailRenderer;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class MailRenderContextTest extends TestCase
{
    private function renderer(): RegisteredMailRenderer
    {
        $provider = new class implements MailTemplateProviderInterface {
            public function templates(): iterable
            {
                $paths = ['en' => ['subject' => 's', 'html' => 'h', 'text' => 't']];
                yield new MailTemplate('courses.invitation', $paths, ['url'], [
                    new MailTemplateVariable('url', 'bo.courses.mail.url', ['html', 'text'], 'url'),
                ]);
                yield new MailTemplate('legacy.notice', $paths, ['url']);
            }
        };
        $globalContent = $this->createMock(MailCustomizationRepositoryInterface::class);
        $globalAppearance = $this->createMock(MailAppearanceRepositoryInterface::class);
        foreach ([$globalContent, $globalAppearance] as $repo) {
            foreach (['find', 'save', 'delete'] as $method) {
                $repo->expects(self::never())->method($method);
            }
        }
        $restricted = new MailCustomizationRenderer();

        return new RegisteredMailRenderer(new MailTemplateRegistry([$provider]), new Environment(new ArrayLoader([
            's' => 'Native invitation', 'h' => '<a href="{{ url }}">Open</a>', 't' => '{{ url }}',
        ])), $globalContent, $restricted, appearances: $globalAppearance, appearanceRenderer: new MailAppearanceRenderer($restricted));
    }

    public function testSequentialContextsAndNativeDefaultsNeverShareBranding(): void
    {
        $renderer = $this->renderer();
        $a = new MailRenderContext('courses.invitation', 'en',
            new MailCustomization('Centre A', '<a href="{{ url }}" data-mail-button="true">Course A</a>'),
            new MailAppearance(headerHtml: '<p>Brand A</p>', headerText: 'Brand A', accentColor: '#112233'));
        $b = new MailRenderContext('courses.invitation', 'en',
            new MailCustomization('Centre B'),
            new MailAppearance(headerHtml: '<p>Brand B</p>', headerText: 'Brand B', accentColor: '#AABBCC'));
        $url = ['url' => 'https://example.test/course'];
        $first = $renderer->renderForContext($a, $url);
        $second = $renderer->renderForContext($b, $url);
        $native = $renderer->renderForContext(new MailRenderContext('courses.invitation', 'en'), $url);
        self::assertSame('Centre A', $first->subject);
        self::assertStringContainsString('Brand A', $first->html);
        self::assertStringContainsString('background-color:#112233', $first->html);
        self::assertStringNotContainsString('Brand B', $first->html);
        self::assertSame('Centre B', $second->subject);
        self::assertStringContainsString('Brand B', $second->html);
        self::assertStringNotContainsString('Brand A', $second->html);
        self::assertStringNotContainsString('Course A', $second->html);
        self::assertSame('Native invitation', $native->subject);
        self::assertSame('<a href="https://example.test/course">Open</a>', $native->html);
        self::assertSame($url['url'], $native->text);
        self::assertEquals($first, $renderer->renderForContext($a, $url));
        self::assertStringContainsString('https://example.invalid/mail-preview', $renderer->previewForContext($a)->html);
    }

    public function testInvalidContextFailsClosedWithoutGlobalFallback(): void
    {
        $renderer = $this->renderer();
        foreach ([
            [new MailRenderContext('courses.invitation', 'en', new MailCustomization(html: '<p>Missing</p>')), 'missing_required_variable'],
            [new MailRenderContext('courses.invitation', 'en', appearance: new MailAppearance(accentColor: 'red')), 'invalid_color'],
            [new MailRenderContext('courses.invitation', 'fr'), 'unknown_locale'],
            [new MailRenderContext('legacy.notice', 'en'), 'template_not_editable'],
        ] as [$context, $reason]) {
            try {
                $renderer->renderForContext($context, ['url' => 'https://example.test/course']);
                self::fail('Expected contextual validation failure.');
            } catch (MailCustomizationViolation $e) {
                self::assertSame($reason, $e->reason);
            }
        }
    }

    public function testContextStillRequiresExactRuntimeVariables(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->renderer()->renderForContext(new MailRenderContext('courses.invitation', 'en'), ['wrong' => 'value']);
    }

    public function testContextRejectsInvalidTemplateAndLocale(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new MailRenderContext('courses.invitation', 'en/other');
    }
}
