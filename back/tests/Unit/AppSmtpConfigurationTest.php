<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SymSvel\Module\Mails\Mail\AppSmtpConfiguration;

final class AppSmtpConfigurationTest extends TestCase
{
    #[DataProvider('invalidConfigurations')]
    public function testRejectsInvalidConfiguration(string $host, int $port, string $username, string $password): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new AppSmtpConfiguration($host, $port, $username, $password);
    }

    public static function invalidConfigurations(): iterable
    {
        foreach (['localhost', '127.0.0.1', '::1', 'smtp.local', 'smtp.internal', 'https://smtp.example.com', 'smtp.example.com.', 'smtp.example.com:587', 'smtp.example.com/path', 'smtp.example.com@evil.com', '1.2.3.4'] as $host) {
            yield [$host, 587, 'login', 'password'];
        }
        yield ['smtp.example.com', 25, 'login', 'password'];
        yield ['smtp.example.com', 587, '', 'password'];
        yield ['smtp.example.com', 587, '0', 'password'];
        yield ['smtp.example.com', 465, 'login', ''];
        yield ['smtp.example.com', 465, "login\r\n", 'password'];
    }

    public function testCredentialsAreExcludedFromPublicObjectAndSerialization(): void
    {
        $draft = new AppSmtpConfiguration('SMTP.EXAMPLE.COM', 465, 'login', 'private-password');
        self::assertSame('smtp.example.com', $draft->host);
        self::assertArrayNotHasKey('password', get_object_vars($draft));
        self::assertStringNotContainsString('private-password', json_encode($draft, JSON_THROW_ON_ERROR));
        self::assertSame('[redacted]', $draft->__debugInfo()['password']);
        $this->expectException(\LogicException::class);
        serialize($draft);
    }
}
