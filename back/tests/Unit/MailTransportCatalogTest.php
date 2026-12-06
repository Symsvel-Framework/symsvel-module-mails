<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SymSvel\Module\Mails\Mail\MailTransportCatalog;
use SymSvel\Module\Mails\Mail\MailTransportProviderInterface;

final class MailTransportCatalogTest extends TestCase
{
    public function testBuiltinChoicesAreDeclarationsWithoutSystemDiscovery(): void
    {
        // No Mailpit, MailHog or smtp4dev server is installed or started.
        // Constructing the catalog must not perform any environment probe.
        $catalog = new MailTransportCatalog();
        self::assertSame(['smtp', 'mailpit', 'mailhog', 'smtp4dev', 'mailtrap'],
            array_keys($catalog->choices()));
        self::assertTrue($catalog->has('mailpit'));
        self::assertFalse($catalog->has('brevo'));
    }

    public function testExtraInstalledTransportProviderExtendsTheDropdown(): void
    {
        $provider = new class implements MailTransportProviderInterface {
            public function transports(): iterable
            {
                yield 'brevo' => 'Brevo';
            }
        };
        $catalog = new MailTransportCatalog([$provider]);
        self::assertSame('Brevo', $catalog->choices()['brevo']);
        self::assertTrue($catalog->has('mailpit'));
    }

    public function testOnlyDevAdmitsSandboxTransportsAndDeclaredDevelopmentProviders(): void
    {
        $provider = new class implements \SymSvel\Module\Mails\Mail\DevelopmentMailTransportProviderInterface {
            public function transports(): iterable
            {
                yield 'real_provider' => 'Real provider';
                yield 'test_provider' => 'Test provider';
            }

            public function developmentOnlyTransports(): iterable
            {
                yield 'test_provider';
            }
        };
        $dev = new MailTransportCatalog([$provider], 'dev');
        self::assertSame(['smtp', 'mailpit', 'mailhog', 'smtp4dev', 'mailtrap', 'real_provider', 'test_provider'], array_keys($dev->choices()));
        foreach (['prod', 'test', 'staging'] as $environment) {
            $catalog = new MailTransportCatalog([$provider], $environment);
            self::assertSame(['smtp', 'real_provider'], array_keys($catalog->choices()));
            foreach (['mailpit', 'mailhog', 'smtp4dev', 'mailtrap', 'test_provider'] as $id) {
                self::assertFalse($catalog->has($id));
                self::assertTrue($catalog->isRegistered($id));
            }
            self::assertTrue($catalog->has('smtp'));
            self::assertTrue($catalog->has('real_provider'));
            $definitions = iterator_to_array((new \SymSvel\Module\Mails\Service\MailsSettingDefinitionProvider($catalog))->definitions());
            self::assertSame($catalog->choices(), $definitions[2]->choices);
        }
    }

    public function testProviderCannotHideAnotherProvidersTransport(): void
    {
        $provider = new class implements \SymSvel\Module\Mails\Mail\DevelopmentMailTransportProviderInterface {
            public function transports(): iterable { yield 'own_transport' => 'Own transport'; }
            public function developmentOnlyTransports(): iterable { yield 'smtp'; }
        };
        $this->expectException(\LogicException::class);
        new MailTransportCatalog([$provider], 'prod');
    }

    public function testDuplicateTransportIsRejectedInsteadOfOverwritingBuiltin(): void
    {
        $provider = new class implements MailTransportProviderInterface {
            public function transports(): iterable
            {
                yield 'mailpit' => 'My other server';
            }
        };
        $this->expectException(\LogicException::class);
        new MailTransportCatalog([$provider]);
    }

    public function testTransportProviderCannotDeclareUntrustedNames(): void
    {
        $provider = new class implements MailTransportProviderInterface {
            public function transports(): iterable
            {
                yield 'smtp://127.0.0.1' => 'URL, not a transport name';
            }
        };
        $this->expectException(\LogicException::class);
        new MailTransportCatalog([$provider]);
    }
}
