<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use SymSvel\Module\Settings\Entity\Setting;
use SymSvel\Module\Settings\Repository\SettingRepository;
use SymSvel\Module\Settings\Service\SettingRegistry;
use SymSvel\Module\Settings\Service\SettingKeyQualifier;
use SymSvel\Module\Settings\Service\SettingSecretCipher;
use SymSvel\Module\Mails\Service\MailsSettingDefinitionProvider;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\RawMessage;
use Symfony\Component\Mime\Email;
use SymSvel\Module\Mails\Mail\ConfiguredMailSender;
use SymSvel\Module\Mails\Mail\MailSender;
use SymSvel\Module\Mails\Mail\RenderedMail;
use SymSvel\Module\Settings\Service\SettingManager;
use SymSvel\Module\Mails\Mail\MailTestSender;
use SymSvel\Module\Mails\Mail\MailSenderIdentity;
use SymSvel\Module\Mails\Mail\MailTestRecipientProviderInterface;
use SymSvel\Module\Mails\Mail\MailTestSendException;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Translation\Translator;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Mailer\Exception\TransportException;

final class ConfiguredMailSenderTest extends TestCase
{
    public function testUsesConfiguredSenderAndName(): void
    {
        $settings = $this->settings('sender@example.test', 'SymSvel', 'mailpit');
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::once())->method('send')->with(self::callback(static function (RawMessage $message): bool {
            return $message instanceof Email
                && $message->getFrom()[0]->getAddress() === 'sender@example.test'
                && $message->getFrom()[0]->getName() === 'SymSvel'
                && $message->getTo()[0]->getAddress() === 'recipient@example.test'
                && $message->getHeaders()->get('X-Transport')?->getBodyAsString() === 'mailpit';
        }));
        (new ConfiguredMailSender(new MailSender($mailer), $settings))->send(
            new RenderedMail('Reset', '<p>Reset</p>', 'Reset'),
            'recipient@example.test',
        );
    }

    public function testMissingSenderFailsWithoutSending(): void
    {
        $settings = $this->settings(null, null);
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::never())->method('send');
        $this->expectException(\LogicException::class);
        (new ConfiguredMailSender(new MailSender($mailer), $settings))->send(
            new RenderedMail('Reset', '<p>Reset</p>', 'Reset'),
            'recipient@example.test',
        );
    }
    public function testMissingTransportFailsWithoutSending(): void
    {
        $settings = $this->settings('sender@example.test', 'SymSvel', null);
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::never())->method('send');
        $this->expectException(\LogicException::class);
        (new ConfiguredMailSender(new MailSender($mailer), $settings))->send(
            new RenderedMail('Test', '<p>Test</p>', 'Test'), 'recipient@example.test',
        );
    }

    public function testProductionRejectsPreviouslySavedSandboxTransportWithoutSending(): void
    {
        $settings = $this->settings('sender@example.test', 'SymSvel', 'mailpit');
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::never())->method('send');
        $sender = new ConfiguredMailSender(new MailSender($mailer), $settings,
            new \SymSvel\Module\Mails\Mail\MailTransportCatalog(environment: 'prod'));
        $this->expectException(\LogicException::class);
        $sender->send(new RenderedMail('Test', '<p>Test</p>', 'Test'), 'recipient@example.test');
    }

    public function testSelectedTransportDoesNotProbeLocalServices(): void
    {
        $settings = $this->settings('sender@example.test', 'SymSvel', 'smtp4dev');
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::once())->method('send')->with(self::callback(
            static fn (RawMessage $message): bool => $message instanceof Email
                && $message->getHeaders()->get('X-Transport')?->getBodyAsString() === 'smtp4dev'
        ));
        (new ConfiguredMailSender(new MailSender($mailer), $settings))->send(
            new RenderedMail('Test', '<p>Test</p>', 'Test'), 'recipient@example.test',
        );
    }

    public function testTestSenderUsesVerifiedOwnerAndConfiguredTransportWithQuota(): void
    {
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::exactly(3))->method('send')->with(self::callback(static function (RawMessage $message): bool {
            return $message instanceof Email
                && $message->getTo()[0]->getAddress() === 'owner@example.test'
                && $message->getSubject() === '[TEST] Draft'
                && $message->getHtmlBody() === '<p>Draft</p>'
                && $message->getTextBody() === 'Draft'
                && $message->getHeaders()->get('X-Transport')?->getBodyAsString() === 'mailpit';
        }));
        $provider = $this->createMock(MailTestRecipientProviderInterface::class);
        $provider->method('verifiedAddress')->willReturnCallback(static fn (int $id): ?string => $id === 7 ? 'owner@example.test' : null);
        $sender = $this->testSender($mailer, [$provider]);
        self::assertTrue($sender->available());
        $draft = new RenderedMail('Draft', '<p>Draft</p>', 'Draft');
        for ($i = 0; $i < 3; ++$i) {
            $sender->send(7, 'en', $draft);
        }
        try {
            $sender->send(7, 'en', $draft);
            self::fail('Expected quota rejection.');
        } catch (MailTestSendException $e) {
            self::assertSame('test_rate_limited', $e->reason);
            self::assertSame(429, $e->status);
        }
        try {
            $sender->send(8, 'en', $draft);
            self::fail('Expected unverified address rejection.');
        } catch (MailTestSendException $e) {
            self::assertSame('test_recipient_unavailable', $e->reason);
        }
    }

    public function testTestSenderFailsClosedWithoutOwner(): void
    {
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::never())->method('send');
        $sender = $this->testSender($mailer, []);
        self::assertFalse($sender->available());
        try {
            $sender->send(7, 'en', new RenderedMail('Draft', '<p>Draft</p>', 'Draft'));
            self::fail('Expected missing provider rejection.');
        } catch (MailTestSendException $e) {
            self::assertSame('test_recipient_unavailable', $e->reason);
            self::assertSame(409, $e->status);
        }
    }

    public function testTransportFailureDoesNotExposeDetailsAndConsumesQuota(): void
    {
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::exactly(3))->method('send')->willThrowException(new TransportException('secret diagnostic'));
        $provider = $this->createMock(MailTestRecipientProviderInterface::class);
        $provider->method('verifiedAddress')->willReturn('owner@example.test');
        $sender = $this->testSender($mailer, [$provider]);
        for ($i = 0; $i < 4; ++$i) {
            try {
                $sender->send(7, 'fr', new RenderedMail('Brouillon', '<p>Texte</p>', 'Texte'));
                self::fail('Expected rejected send.');
            } catch (MailTestSendException $e) {
                self::assertSame($i < 3 ? 'test_transport_failed' : 'test_rate_limited', $e->reason);
                self::assertStringNotContainsString('secret', $e->getMessage());
            }
        }
    }

    private function testSender(MailerInterface $mailer, array $providers): MailTestSender
    {
        $translator = new Translator('en');
        $translator->addLoader('array', new ArrayLoader());
        foreach (['en', 'fr'] as $locale) {
            $translator->addResource('array', require dirname(__DIR__, 2).'/translations/mails.'.$locale.'.php', $locale, 'mails');
        }
        $factory = new RateLimiterFactory(['id' => 'test', 'policy' => 'sliding_window', 'limit' => 3, 'interval' => '1 minute'], new InMemoryStorage());

        return new MailTestSender($providers, $factory, new ConfiguredMailSender(new MailSender($mailer), $this->settings('sender@example.test', 'SymSvel', 'mailpit')), $translator);
    }

    public function testContextualSenderUsesExplicitIdentityAndConfiguredTransport(): void
    {
        // A contextual sender must not depend on, or replace, the global identity.
        $settings = $this->settings(null, null, 'mailpit');
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::exactly(2))->method('send')->with(self::callback(static function (RawMessage $message): bool {
            return $message instanceof Email
                && in_array($message->getFrom()[0]->getAddress(), ['centre-a@example.test', 'centre-b@example.test'], true)
                && $message->getTo()[0]->getAddress() === 'student@example.test'
                && $message->getHeaders()->get('X-Transport')?->getBodyAsString() === 'mailpit';
        }));
        $sender = new ConfiguredMailSender(new MailSender($mailer), $settings);
        $mail = new RenderedMail('Course', '<p>Course</p>', 'Course');
        $sender->sendForContext($mail, 'student@example.test', new MailSenderIdentity('centre-a@example.test', 'Centre A'));
        $sender->sendForContext($mail, 'student@example.test', new MailSenderIdentity('centre-b@example.test', 'Centre B'));
    }

    public function testContextualSenderRejectsUnconfiguredTransport(): void
    {
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::never())->method('send');
        $sender = new ConfiguredMailSender(new MailSender($mailer), $this->settings(null, null));
        $this->expectException(\LogicException::class);
        $sender->sendForContext(new RenderedMail('Course', '<p>Course</p>', 'Course'), 'student@example.test', new MailSenderIdentity('centre@example.test'));
    }

    public function testContextualSenderIdentityRejectsHeaderInjection(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new MailSenderIdentity('centre@example.test', "Centre\r\nBcc: other@example.test");
    }

    private function settings(?string $email, ?string $name, ?string $transport = null): SettingManager
    {
        $registry = new SettingRegistry([]);
        $registry->registerOwned(new MailsSettingDefinitionProvider(), 'mails', new SettingKeyQualifier());
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('pdo_sqlite is required for the configured mail sender test.');
        }
        $config = ORMSetup::createAttributeMetadataConfiguration(
            paths: [dirname((new \ReflectionClass(Setting::class))->getFileName())],
            isDevMode: true,
        );
        $config->enableNativeLazyObjects(true);
        $entityManager = new EntityManager(
            DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]),
            $config,
        );
        (new SchemaTool($entityManager))->createSchema([$entityManager->getClassMetadata(Setting::class)]);
        $doctrineRegistry = $this->createMock(ManagerRegistry::class);
        $doctrineRegistry->method('getManagerForClass')->with(Setting::class)->willReturn($entityManager);
        $repository = new SettingRepository($doctrineRegistry);
        $values = [];
        foreach (['mails.sender_email' => $email, 'mails.sender_name' => $name, 'mails.transport' => $transport] as $key => $value) {
            if ($value !== null) {
                $setting = new Setting($key);
                $setting->setValue($value);
                $values[$key] = $setting;
            }
        }
        foreach ($values as $setting) {
            $entityManager->persist($setting);
        }
        $entityManager->flush();
        $entityManager->clear();
        return new SettingManager(
            $registry,
            $repository,
            $entityManager,
            new SettingSecretCipher('unit-test-secret'),
        );
    }

}
