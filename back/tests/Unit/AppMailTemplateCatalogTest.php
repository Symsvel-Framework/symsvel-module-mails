<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SymSvel\Module\Mails\Mail\MailTemplate;

final class AppMailTemplateCatalogTest extends TestCase
{
    #[DataProvider('invalidScopes')]
    public function testInvalidScopeIsRejected(string $id, ?array $metadata, string $scope): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new MailTemplate($id, ['en' => ['subject' => 's', 'html' => 'h', 'text' => 't']], [], $metadata, $scope);
    }

    public static function invalidScopes(): iterable
    {
        yield ['auth.app.password_reset', [], 'all'];
        yield ['gdpr.app.inactivity_notice', [], 'restricted'];
        yield ['orders.confirmation', null, 'all'];
        yield ['orders.confirmation', [], 'unknown'];
    }
}
