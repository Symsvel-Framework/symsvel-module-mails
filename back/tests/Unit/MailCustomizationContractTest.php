<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SymSvel\Module\Mails\Mail\MailTemplate;
use SymSvel\Module\Mails\Mail\MailTemplateVariable;

final class MailCustomizationContractTest extends TestCase
{
    private const LOCALES = [
        'en' => ['subject' => 'en/s', 'html' => 'en/h', 'text' => 'en/t'],
        'fr' => ['subject' => 'fr/s', 'html' => 'fr/h', 'text' => 'fr/t'],
    ];

    public function testLegacyTemplatesRemainNonEditable(): void
    {
        $template = new MailTemplate('auth.bo.password_reset', self::LOCALES, ['resetUrl']);
        self::assertFalse($template->isCustomizable());
        self::assertSame(['resetUrl'], $template->variables);
    }

    public function testOwnerDeclaresRequiredPartsSeparatelyFromRenderArguments(): void
    {
        $required = new MailTemplateVariable('resetUrl', 'bo.auth.mail.reset_url', ['html', 'text']);
        $optional = new MailTemplateVariable('firstname', 'bo.auth.mail.firstname');
        $template = new MailTemplate('auth.bo.password_reset', self::LOCALES, ['resetUrl', 'firstname'], [$optional, $required]);
        self::assertTrue($template->isCustomizable());
        self::assertSame(['resetUrl', 'firstname'], $template->variables);
        self::assertSame(['html', 'text'], $template->customizationVariables[1]->requiredIn);
        self::assertSame([], $template->customizationVariables[0]->requiredIn);
        self::assertSame('bo.auth.mail.reset_url', $required->descriptionKey);
    }

    public function testTemplateWithoutVariablesCanExplicitlyOptIn(): void
    {
        self::assertTrue((new MailTemplate('example.notice', self::LOCALES, [], []))->isCustomizable());
    }

    #[DataProvider('invalidMetadata')]
    public function testRejectsIncompleteDuplicateOrForeignMetadata(array $metadata): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new MailTemplate('auth.bo.password_reset', self::LOCALES, ['resetUrl'], $metadata);
    }

    public static function invalidMetadata(): iterable
    {
        $valid = new MailTemplateVariable('resetUrl', 'bo.auth.mail.reset_url', ['html', 'text']);
        yield 'missing' => [[]];
        yield 'duplicate' => [[$valid, $valid]];
        yield 'foreign' => [[new MailTemplateVariable('other', 'bo.auth.mail.other')]];
        yield 'not a definition' => [['resetUrl']];
        yield 'not a list' => [['resetUrl' => $valid]];
    }

    #[DataProvider('invalidVariables')]
    public function testRejectsInvalidVariableDefinitions(string $name, string $key, array $parts): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new MailTemplateVariable($name, $key, $parts);
    }

    public static function invalidVariables(): iterable
    {
        yield 'name' => ['reset-url', 'bo.auth.mail.reset_url', []];
        yield 'key' => ['resetUrl', 'Reset URL', []];
        yield 'scope' => ['resetUrl', 'app.auth.mail.reset_url', []];
        yield 'part' => ['resetUrl', 'bo.auth.mail.reset_url', ['footer']];
        yield 'duplicate part' => ['resetUrl', 'bo.auth.mail.reset_url', ['html', 'html']];
    }
}
