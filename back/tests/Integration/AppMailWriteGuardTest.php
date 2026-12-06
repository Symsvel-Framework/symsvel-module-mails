<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Tests\Integration;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use SymSvel\Module\Mails\Mail\AppMailAccessDenied;
use SymSvel\Module\Mails\Mail\AppMailAccountLock;
use SymSvel\Module\Mails\Mail\AppMailCustomizationPolicy;
use SymSvel\Module\Mails\Mail\AppMailSenderDraft;
use SymSvel\Module\Mails\Mail\AppMailWriteGuard;
use SymSvel\Module\Mails\Mail\MailRevisionConflict;
use SymSvel\Module\Mails\Repository\AppMailPreferencesRepository;
use SymSvel\Module\Mails\Service\MailsSettingDefinitionProvider;
use SymSvel\Module\Settings\Entity\Setting;
use SymSvel\Module\Settings\Repository\SettingRepository;
use SymSvel\Module\Settings\Service\SettingKeyQualifier;
use SymSvel\Module\Settings\Service\SettingManager;
use SymSvel\Module\Settings\Service\SettingRegistry;
use SymSvel\Module\Settings\Service\SettingSecretCipher;

final class AppMailWriteGuardTest extends TestCase
{
    /** Generic guard fixtures opt in explicitly; actual restricted catalogues are tested below. */
    private function eligibleCatalog(): \SymSvel\Module\Mails\Mail\AppMailTemplateCatalog
    {
        $provider = new class implements \SymSvel\Module\Mails\Mail\MailTemplateProviderInterface {
            public function templates(): iterable
            {
                yield new \SymSvel\Module\Mails\Mail\MailTemplate('fixture.message',
                    ['en' => ['subject' => 's', 'html' => 'h', 'text' => 't']], [], [], 'all');
            }
        };
        return new \SymSvel\Module\Mails\Mail\AppMailTemplateCatalog(new \SymSvel\Module\Mails\Mail\MailTemplateRegistry([$provider]));
    }

    private function fixture(): array
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $config = ORMSetup::createAttributeMetadataConfiguration([
            dirname(__DIR__, 2).'/src/Entity',
            dirname((new \ReflectionClass(Setting::class))->getFileName()),
        ], true);
        $config->enableNativeLazyObjects(true);
        $em = new EntityManager($db, $config);
        (new SchemaTool($em))->createSchema([$em->getClassMetadata(Setting::class)]);
        require_once dirname(__DIR__, 3).'/Migration/Version20261202104500.php';
        $schema = new Schema();
        (new \DoctrineMigrations\Version20261202104500($db, new NullLogger()))->up($schema);
        require_once dirname(__DIR__, 3).'/Migration/Version20261202113000.php';
        (new \DoctrineMigrations\Version20261202113000($db, new NullLogger()))->up($schema);
        require_once dirname(__DIR__, 3).'/Migration/Version20261202162000.php';
        (new \DoctrineMigrations\Version20261202162000($db, new NullLogger()))->up($schema);
        require_once dirname(__DIR__, 3).'/Migration/Version20261202182000.php';
        (new \DoctrineMigrations\Version20261202182000($db, new NullLogger()))->up($schema);
        require_once dirname(__DIR__, 3).'/Migration/Version20261202184000.php';
        (new \DoctrineMigrations\Version20261202184000($db, new NullLogger()))->up($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) {
            $db->executeStatement($sql);
        }
        $registry = new SettingRegistry([]);
        $registry->registerOwned(new MailsSettingDefinitionProvider(), 'mails', new SettingKeyQualifier());
        $doctrine = $this->createMock(ManagerRegistry::class);
        $doctrine->method('getManagerForClass')->with(Setting::class)->willReturn($em);
        $settings = new SettingManager($registry, new SettingRepository($doctrine), $em, new SettingSecretCipher('unit-test-secret'));
        foreach (AppMailCustomizationPolicy::KEYS as $key) {
            $settings->set($key, '0');
        }
        $settings->flush();
        $account = new class($db) implements AppMailAccountLock {
            public bool $active = true;
            public function __construct(private Connection $db) {}
            public function lockActive(int $ownerId): bool
            {
                if (!$this->db->isTransactionActive()) throw new \LogicException('Missing owner transaction.');
                return $ownerId === 7 && $this->active;
            }
        };
        return [$db, $settings, $account, new AppMailPreferencesRepository($em)];
    }

    public function testFreshSettingsAndAccountAreRequiredBeforeAnyMutation(): void
    {
        [$db, $settings, $account, $store] = $this->fixture();
        $guard = new AppMailWriteGuard($db, $settings, [$account], $this->eligibleCatalog());
        $write = fn () => $store->replaceSender(7, null, new AppMailSenderDraft('owner@example.test'));
        $this->denied(fn () => $guard->write(7, $write), 'app_customization_disabled');
        $settings->set(AppMailCustomizationPolicy::TRANSPORT_KEY, '1');
        $settings->flush();
        $this->denied(fn () => $guard->write(7, $write, true), 'app_customization_disabled');
        $settings->set(AppMailCustomizationPolicy::CUSTOMIZATION_KEY, '1');
        $settings->set(AppMailCustomizationPolicy::TRANSPORT_KEY, '0');
        $settings->flush();
        $this->denied(fn () => $guard->write(7, $write, true), 'app_custom_transport_disabled');
        $this->denied(fn () => $guard->write(8, $write), 'app_account_unavailable');
        $this->denied(fn () => (new AppMailWriteGuard($db, $settings, [], $this->eligibleCatalog()))->write(7, $write), 'app_account_unavailable');
        $account->active = false;
        $this->denied(fn () => $guard->write(7, $write), 'app_account_unavailable');
        self::assertNull($store->sender(7)['value']);
        self::assertFalse($db->isTransactionActive());
        $account->active = true;
        $guard->write(7, $write);
        self::assertSame('owner@example.test', $store->sender(7)['value']->email);

        // Update the database directly, leaving the ORM's prior setting loaded.
        $db->update('symsvel_settings', ['value' => '0'], ['setting_key' => AppMailCustomizationPolicy::CUSTOMIZATION_KEY]);
        $this->denied(fn () => $guard->write(7, $write), 'app_customization_disabled');
        self::assertSame('owner@example.test', $store->sender(7)['value']->email);
    }

    public function testCasFailureRollsBackAllEarlierWritesInTheGuard(): void
    {
        [$db, $settings, $account, $store] = $this->fixture();
        $settings->set(AppMailCustomizationPolicy::CUSTOMIZATION_KEY, '1');
        $settings->flush();
        $guard = new AppMailWriteGuard($db, $settings, [$account], $this->eligibleCatalog());
        $guard->write(7, fn () => $store->replaceSender(7, null, new AppMailSenderDraft('owner@example.test')));
        try {
            $guard->write(7, function () use ($store): void {
                $store->replaceAppearance(7, 'en', null, new \SymSvel\Module\Mails\Mail\MailAppearance(accentColor: '#112233'));
                $store->replaceSender(7, null, new AppMailSenderDraft('stale@example.test'));
            });
            self::fail('Expected stale create rejection.');
        } catch (MailRevisionConflict $e) {
            self::assertSame('revision_conflict', $e->getMessage());
        }
        self::assertNull($store->appearance(7, 'en')['value']);
        self::assertSame('owner@example.test', $store->sender(7)['value']->email);
        self::assertFalse($db->isTransactionActive());
    }

    public function testBearerSelectsOwnerAndIsRecheckedBeforeCallback(): void
    {
        [$db, $settings, $account, $store] = $this->fixture();
        $settings->set(AppMailCustomizationPolicy::CUSTOMIZATION_KEY, '1');
        $settings->flush();
        $identity = new class implements \SymSvel\Module\Mails\Mail\AppMailBearerIdentity {
            public bool $revokedDuringLock = false;
            private bool $locked = false;
            public function resolve(string $rawBearer): ?int
            {
                return $rawBearer === 'valid' && !($this->locked && $this->revokedDuringLock) ? 7 : null;
            }
            public function lockActive(int $ownerId): bool
            {
                $this->locked = true;
                return $ownerId === 7;
            }
        };
        $guard = new AppMailWriteGuard($db, $settings, [$identity], $this->eligibleCatalog());
        $operation = fn (int $id) => $store->replaceSender($id, null, new AppMailSenderDraft('owner@example.test'));
        $this->denied(fn () => $guard->writeForBearer('invalid', $operation), 'app_account_unavailable');
        $this->denied(fn () => (new AppMailWriteGuard($db, $settings, [$account], $this->eligibleCatalog()))->writeForBearer('valid', $operation), 'app_account_unavailable');
        $identity->revokedDuringLock = true;
        $this->denied(fn () => $guard->writeForBearer('valid', $operation), 'app_account_unavailable');
        self::assertNull($store->sender(7)['value']);
        $identity->revokedDuringLock = false;
        $guard->writeForBearer('valid', $operation);
        self::assertSame('owner@example.test', $store->sender(7)['value']->email);
        self::assertNull($store->sender(8)['value']);
    }

    public function testVerificationServiceUsesOnlyGlobalTransportAndCurrentDraft(): void
    {
        [$db, $settings, $account, $store] = $this->fixture();
        foreach ([
            AppMailCustomizationPolicy::CUSTOMIZATION_KEY => '1',
            'mails.sender_email' => 'platform@example.test',
            'mails.sender_name' => 'Platform',
            'mails.transport' => 'mailpit',
        ] as $key => $value) {
            $settings->set($key, $value);
        }
        $settings->flush();
        $identity = new class implements \SymSvel\Module\Mails\Mail\AppMailBearerIdentity {
            public function resolve(string $rawBearer): ?int { return $rawBearer === 'valid' ? 7 : null; }
            public function lockActive(int $ownerId): bool { return $ownerId === 7; }
        };
        $guard = new AppMailWriteGuard($db, $settings, [$identity], $this->eligibleCatalog());
        $verification = new \SymSvel\Module\Mails\Repository\AppMailSenderVerification($db);
        $mailbox = new class implements \SymSvel\Module\Mails\Mail\AppVerifiedMailbox {
            public ?string $email = 'login@example.test';
            public function verifiedAddress(int $ownerId): ?string { return $ownerId === 7 ? $this->email : null; }
        };
        $proof = new \SymSvel\Module\Mails\Mail\AppMailSenderProof($verification, $mailbox);
        $mailer = $this->createMock(\Symfony\Component\Mailer\MailerInterface::class);
        $messages = [];
        $mailer->expects(self::exactly(3))->method('send')->willReturnCallback(function ($message) use (&$messages, $db): void {
            self::assertFalse($db->isTransactionActive());
            self::assertSame('platform@example.test', $message->getFrom()[0]->getAddress());
            self::assertSame('candidate@example.test', $message->getTo()[0]->getAddress());
            self::assertSame('mailpit', $message->getHeaders()->get('X-Transport')->getBodyAsString());
            $messages[] = $message;
        });
        $translator = new \Symfony\Component\Translation\Translator('en');
        $translator->addLoader('array', new \Symfony\Component\Translation\Loader\ArrayLoader());
        foreach (['en', 'fr'] as $locale) {
            $translator->addResource('array', require dirname(__DIR__, 2).'/translations/mails.'.$locale.'.php', $locale, 'mails');
        }
        $limiter = static fn (string $id, int $limit) => new \Symfony\Component\RateLimiter\RateLimiterFactory(
            ['id' => $id, 'policy' => 'sliding_window', 'limit' => $limit, 'interval' => '1 hour'],
            new \Symfony\Component\RateLimiter\Storage\InMemoryStorage(),
        );
        $service = new \SymSvel\Module\Mails\Mail\AppMailVerificationService(
            $guard, $store, $verification, $proof,
            $limiter('account', 3), $limiter('address', 3), $limiter('platform', 100),
            new \SymSvel\Module\Mails\Mail\ConfiguredMailSender(new \SymSvel\Module\Mails\Mail\MailSender($mailer), $settings),
            $translator,
        );
        $guard->write(7, fn () => $store->replaceSender(7, null, new AppMailSenderDraft('login@example.test')));
        self::assertSame('already_verified', $service->request('valid', $store->sender(7)['revision'], 'fr'));
        self::assertTrue($proof->isVerified(7, 'login@example.test'));
        $mailbox->email = 'changed@example.test';
        self::assertFalse($proof->isVerified(7, 'login@example.test'));
        $guard->write(7, fn () => $store->replaceSender(7, $store->sender(7)['revision'], new AppMailSenderDraft('candidate@example.test')));
        $this->denied(fn () => $service->request('invalid', $store->sender(7)['revision'], 'fr'), 'app_account_unavailable');
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame('accepted', $service->request('valid', $store->sender(7)['revision'], $i === 0 ? 'fr' : 'de'));
        }
        self::assertSame('Confirmez votre adresse e-mail expéditrice', $messages[0]->getSubject());
        self::assertSame('Confirm your sender email address', $messages[2]->getSubject());
        try {
            $service->request('valid', $store->sender(7)['revision'], 'en');
            self::fail('Expected verification quota.');
        } catch (\SymSvel\Module\Mails\Mail\AppMailVerificationException $e) {
            self::assertSame(429, $e->status);
            self::assertSame('sender_verification_rate_limited', $e->reason);
        }
        $extract = static function ($message): string {
            preg_match('/^[A-Za-z0-9_-]{43}$/m', $message->getTextBody(), $found);
            return $found[0];
        };
        self::assertFalse($service->confirm('valid', $extract($messages[0])));
        self::assertTrue($service->confirm('valid', $extract($messages[2])));
        self::assertFalse($service->confirm('valid', $extract($messages[2])));
        self::assertTrue($proof->isVerified(7, 'candidate@example.test'));
        self::assertFalse($proof->isVerified(8, 'candidate@example.test'));
    }

    public function testPlatformSenderRequiresProofAndExplicitTransportDomainAuthorization(): void
    {
        [$db, $settings, $account, $store] = $this->fixture();
        foreach ([
            AppMailCustomizationPolicy::CUSTOMIZATION_KEY => '1',
            'mails.sender_email' => 'platform@example.test',
            'mails.sender_name' => 'Platform',
            'mails.transport' => 'mailpit',
            'mails.app_sender_domains' => null,
        ] as $key => $value) {
            $settings->set($key, $value);
        }
        $settings->flush();
        $guard = new AppMailWriteGuard($db, $settings, [$account], $this->eligibleCatalog());
        $proof = new \SymSvel\Module\Mails\Repository\AppMailSenderVerification($db);
        $resolver = new \SymSvel\Module\Mails\Mail\AppMailPlatformSenderResolver(
            $settings, new \SymSvel\Module\Mails\Mail\MailTransportCatalog(),
            $store, new \SymSvel\Module\Mails\Mail\AppMailSenderProof($proof),
        );
        $resolve = fn () => $guard->write(7, fn () => $resolver->resolve(7));
        $replace = fn ($draft) => $guard->write(7, fn () => $store->replaceSender(7, $store->sender(7)['revision'], $draft));
        self::assertSame('platform@example.test', $resolve()->identity->email);
        self::assertSame('Platform', $resolve()->identity->name);
        $replace(new AppMailSenderDraft(name: 'Store'));
        self::assertSame('Store', $resolve()->identity->name);
        self::assertSame('mailpit', $resolve()->transport);
        $replace(new AppMailSenderDraft('store@example.test', 'Store'));
        $this->denied($resolve, 'sender_not_authorized');
        $now = new \DateTimeImmutable();
        $challenge = $guard->write(7, fn () => $proof->issue(7, $store->sender(7)['revision'], $now));
        $guard->write(7, fn () => $proof->consume(7, $challenge->raw, $now));
        $this->denied($resolve, 'sender_domain_not_authorized');
        foreach (['smtp:example.test', 'mailpit:sub.example.test', 'mailpit:*.example.test', 'mailpit:example.test,invalid', 'mailpit:example.test.'] as $rules) {
            $settings->set('mails.app_sender_domains', $rules);
            $settings->flush();
            $this->denied($resolve, 'sender_domain_not_authorized');
        }
        $settings->set('mails.app_sender_domains', 'mailpit:EXAMPLE.test, smtp:other.test');
        $settings->flush();
        self::assertSame('store@example.test', $resolve()->identity->email);
        self::assertSame('Store', $resolve()->identity->name);
        $db->update('symsvel_settings', ['value' => 'smtp'], ['setting_key' => 'mails.transport']);
        $this->denied($resolve, 'sender_domain_not_authorized');
        $db->update('symsvel_settings', ['value' => 'mailpit'], ['setting_key' => 'mails.transport']);
        $replace(new AppMailSenderDraft('platform@example.test'));
        $this->denied($resolve, 'sender_not_authorized');
        $replace(new AppMailSenderDraft());
        self::assertSame('platform@example.test', $resolve()->identity->email);
    }

    public function testAppPreferenceFacadeRejectsSystemAndUnauthorizedTemplatesAndIsolatesPreview(): void
    {
        [$db, $settings, $account, $store] = $this->fixture();
        $settings->set(AppMailCustomizationPolicy::CUSTOMIZATION_KEY, '1');
        $settings->flush();
        $identity = new class implements \SymSvel\Module\Mails\Mail\AppMailBearerIdentity {
            public function resolve(string $rawBearer): ?int { return match ($rawBearer) { 'one', str_repeat('A', 43) => 7, 'two', str_repeat('B', 43) => 8, default => null }; }
            public function lockActive(int $ownerId): bool { return in_array($ownerId, [7, 8], true); }
        };
        $provider = new class implements \SymSvel\Module\Mails\Mail\MailTemplateProviderInterface {
            public function templates(): iterable
            {
                $locales = ['en' => ['subject' => 'subject', 'html' => 'html', 'text' => 'text']];
                foreach (['orders.confirmation' => 'all', 'courses.notice' => 'restricted', 'auth.app.reset' => 'none', 'legacy.message' => 'none'] as $id => $scope) {
                    yield new \SymSvel\Module\Mails\Mail\MailTemplate($id, $locales, [], [], $scope);
                }
            }
        };
        $access = new class implements \SymSvel\Module\Mails\Mail\AppMailTemplateAccessProvider {
            public function allows(int $ownerId, string $templateId): ?bool
            {
                return $templateId === 'courses.notice' ? $ownerId === 7 : null;
            }
        };
        $registry = new \SymSvel\Module\Mails\Mail\MailTemplateRegistry([$provider]);
        $catalog = new \SymSvel\Module\Mails\Mail\AppMailTemplateCatalog($registry, [$access]);
        $guard = new AppMailWriteGuard($db, $settings, [$identity], $catalog);
        $restricted = new \SymSvel\Module\Mails\Mail\MailCustomizationRenderer();
        $appearance = new \SymSvel\Module\Mails\Mail\MailAppearanceRenderer($restricted);
        $twig = new \Twig\Environment(new \Twig\Loader\ArrayLoader(['subject' => 'Native', 'html' => '<p>Native</p>', 'text' => 'Native']));
        $renderer = new \SymSvel\Module\Mails\Mail\RegisteredMailRenderer($registry, $twig);
        $facade = new \SymSvel\Module\Mails\Mail\AppMailPreferences(
            $guard, $catalog, $store, $restricted, $appearance, $renderer,
            new \SymSvel\Module\Mails\Mail\AppMailSenderProof(new \SymSvel\Module\Mails\Repository\AppMailSenderVerification($db)),
        );
        self::assertSame(['courses.notice', 'orders.confirmation'], array_column($facade->catalogue('one')['templates'], 'id'));
        self::assertSame(['orders.confirmation'], array_column($facade->catalogue('two')['templates'], 'id'));
        $this->denied(fn () => $facade->catalogue('invalid'), 'app_account_unavailable');
        foreach (['auth.app.reset', 'courses.notice', 'legacy.message', 'unknown.message'] as $id) {
            try {
                $facade->replaceTemplate('two', $id, 'en', null, new \SymSvel\Module\Mails\Mail\MailCustomization('Denied'));
                self::fail('Expected restricted template denial.');
            } catch (\SymSvel\Module\Mails\Mail\MailCustomizationViolation $e) {
                self::assertSame('not_found', $e->reason);
            }
        }
        $facade->replaceTemplate('one', 'orders.confirmation', 'en', null, new \SymSvel\Module\Mails\Mail\MailCustomization('One'));
        $facade->replaceTemplate('two', 'orders.confirmation', 'en', null, new \SymSvel\Module\Mails\Mail\MailCustomization('Two'));
        self::assertSame('One', $facade->template('one', 'orders.confirmation', 'en')['value']->subject);
        self::assertSame('Two', $facade->template('two', 'orders.confirmation', 'en')['value']->subject);
        $facade->replaceAppearance('one', 'en', null, new \SymSvel\Module\Mails\Mail\MailAppearance(accentColor: '#112233'));
        $facade->replaceAppearance('two', 'en', null, new \SymSvel\Module\Mails\Mail\MailAppearance(accentColor: '#445566'));
        $draft = new \SymSvel\Module\Mails\Mail\MailCustomization('Preview');
        $one = $facade->preview('one', 'orders.confirmation', 'en', $draft);
        $two = $facade->preview('two', 'orders.confirmation', 'en', $draft);
        self::assertStringContainsString('#112233', $one->html);
        self::assertStringNotContainsString('#445566', $one->html);
        self::assertStringContainsString('#445566', $two->html);
        self::assertSame('One', $facade->template('one', 'orders.confirmation', 'en')['value']->subject);
        $facade->replaceSender('one', null, new AppMailSenderDraft('one@example.test'));
        self::assertFalse($facade->sender('one')['verified']);
        self::assertNull($facade->sender('two')['value']);
        $limiter = static fn (string $id) => new \Symfony\Component\RateLimiter\RateLimiterFactory(
            ['id' => $id, 'policy' => 'sliding_window', 'limit' => 3, 'interval' => '1 hour'],
            new \Symfony\Component\RateLimiter\Storage\InMemoryStorage(),
        );
        $verification = new \SymSvel\Module\Mails\Repository\AppMailSenderVerification($db);
        $mailer = $this->createMock(\Symfony\Component\Mailer\MailerInterface::class);
        $mailer->expects(self::never())->method('send');
        $verificationService = new \SymSvel\Module\Mails\Mail\AppMailVerificationService(
            $guard, $store, $verification, new \SymSvel\Module\Mails\Mail\AppMailSenderProof($verification),
            $limiter('account'), $limiter('address'), $limiter('platform'),
            new \SymSvel\Module\Mails\Mail\ConfiguredMailSender(new \SymSvel\Module\Mails\Mail\MailSender($mailer), $settings),
            new \Symfony\Component\Translation\Translator('en'),
        );
        $settings->set('mails.sender_email', 'platform@example.test');
        $settings->set('mails.sender_name', 'Platform');
        $settings->set('mails.transport', 'mailpit');
        $settings->set('mails.app_sender_domains', 'mailpit:example.test');
        $settings->flush();
        $testMailer = $this->createMock(\Symfony\Component\Mailer\MailerInterface::class);
        $deliveries = [];
        $testMailer->expects(self::exactly(3))->method('send')->willReturnCallback(function ($message) use (&$deliveries, $db): void {
            self::assertFalse($db->isTransactionActive());
            self::assertSame('owner-two@example.test', $message->getTo()[0]->getAddress());
            self::assertSame('platform@example.test', $message->getFrom()[0]->getAddress());
            self::assertSame('mailpit', $message->getHeaders()->get('X-Transport')->getBodyAsString());
            $deliveries[] = $message;
        });
        $mailbox = new class implements \SymSvel\Module\Mails\Mail\AppVerifiedMailbox {
            public function verifiedAddress(int $ownerId): ?string { return $ownerId === 8 ? 'owner-two@example.test' : 'owner-one@example.test'; }
        };
        $testTranslator = new \Symfony\Component\Translation\Translator('en');
        $testTranslator->addLoader('array', new \Symfony\Component\Translation\Loader\ArrayLoader());
        $testTranslator->addResource('array', require dirname(__DIR__, 2).'/translations/mails.en.php', 'en', 'mails');
        $testTranslator->addResource('array', require dirname(__DIR__, 2).'/translations/mails.fr.php', 'fr', 'mails');
        $config = ORMSetup::createAttributeMetadataConfiguration([dirname(__DIR__, 2).'/src/Entity'], true);
        $config->enableNativeLazyObjects(true);
        $smtpStore = new \SymSvel\Module\Mails\Repository\AppMailTransportRepository(new EntityManager($db, $config), new SettingSecretCipher('unit-test-secret'));
        $proof = new \SymSvel\Module\Mails\Mail\AppMailSenderProof($verification, $mailbox);
        $deliveryResolver = new \SymSvel\Module\Mails\Mail\AppMailDeliveryResolver(
            new \SymSvel\Module\Mails\Mail\AppMailPlatformSenderResolver($settings, new \SymSvel\Module\Mails\Mail\MailTransportCatalog(), $store, $proof),
            new \SymSvel\Module\Mails\Mail\AppMailIndividualSenderResolver($store, $proof, $settings), $smtpStore,
        );
        $smtp = $this->createMock(\SymSvel\Module\Mails\Mail\AppSmtpDeliveryInterface::class);
        $smtp->expects(self::never())->method('send');
        $businessMailer = $this->createMock(\Symfony\Component\Mailer\MailerInterface::class);
        $businessMailer->expects(self::once())->method('send')->willReturnCallback(function ($message) use ($db): void {
            self::assertFalse($db->isTransactionActive());
            self::assertSame('Two', $message->getSubject());
            self::assertSame('platform@example.test', $message->getFrom()[0]->getAddress());
            self::assertSame('customer@example.test', $message->getTo()[0]->getAddress());
            self::assertStringContainsString('#445566', $message->getHtmlBody());
        });
        $business = new \SymSvel\Module\Mails\Mail\AppContextMailSender($guard, $catalog, $store, $renderer, $deliveryResolver,
            new \SymSvel\Module\Mails\Mail\AppMailDelivery(new \SymSvel\Module\Mails\Mail\MailSender($businessMailer), $smtp));
        $business->send(8, 'orders.confirmation', 'de', [], 'customer@example.test');
        foreach (['auth.app.reset', 'courses.notice'] as $forbidden) {
            try {
                $business->send(8, $forbidden, 'en', [], 'customer@example.test');
                self::fail('Business context must reject unauthorized templates.');
            } catch (\SymSvel\Module\Mails\Mail\MailCustomizationViolation $e) {
                self::assertSame('not_found', $e->reason);
            }
        }
        $testSender = new \SymSvel\Module\Mails\Mail\AppMailTestSender(
            $guard, $deliveryResolver,
            new \SymSvel\Module\Mails\Mail\AppMailDelivery(new \SymSvel\Module\Mails\Mail\MailSender($testMailer), $smtp),
            $limiter('app-test-account'), $limiter('app-test-platform'), $testTranslator, $mailbox,
        );
        $controller = new \SymSvel\Module\Mails\Controller\AppMailsController(
            $facade, $verificationService, $restricted, $twig,
            new \SymSvel\Module\Mails\Mail\MailAppearancePreview($restricted, $appearance, $testTranslator),
            $testSender,
        );
        $request = static fn (string $method, ?string $token = null, ?array $payload = null) =>
            \Symfony\Component\HttpFoundation\Request::create('/api/mails', $method, [], [], [], [
                'HTTP_AUTHORIZATION' => $token === null ? '' : 'Bearer '.$token,
                'CONTENT_TYPE' => 'application/json',
            ], $payload === null ? null : json_encode($payload, JSON_THROW_ON_ERROR));
        $a = str_repeat('A', 43);
        $b = str_repeat('B', 43);
        self::assertSame(401, $controller->list($request('GET'))->getStatusCode());
        self::assertSame(401, $controller->list($request('GET', str_repeat('C', 43)))->getStatusCode());
        $response = $controller->list($request('GET', $b));
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        self::assertSame(['orders.confirmation'], array_column(json_decode($response->getContent(), true)['data'], 'id'));
        self::assertSame(404, $controller->show($request('GET', $b), 'courses.notice', 'en')->getStatusCode());
        self::assertSame(404, $controller->show($request('GET', $a), 'auth.app.reset', 'en')->getStatusCode());
        $data = json_decode($controller->show($request('GET', $a), 'orders.confirmation', 'en')->getContent(), true)['data'];
        self::assertSame('One', $data['customization']['subject']);
        self::assertSame('Native', $data['native']['subject']);
        $payload = ['subject' => 'Changed', 'html' => null, 'text' => null, 'revision' => $data['revision']];
        self::assertSame(400, $controller->update($request('PUT', $a, $payload + ['owner_id' => 8]), 'orders.confirmation', 'en')->getStatusCode());
        self::assertSame(409, $controller->update($request('PUT', $b, $payload), 'orders.confirmation', 'en')->getStatusCode());
        self::assertSame(200, $controller->update($request('PUT', $a, $payload), 'orders.confirmation', 'en')->getStatusCode());
        self::assertSame(409, $controller->update($request('PUT', $a, $payload), 'orders.confirmation', 'en')->getStatusCode());
        self::assertSame('Two', $facade->template('two', 'orders.confirmation', 'en')['value']->subject);
        $appearanceData = json_decode($controller->showAppearance($request('GET', $a), 'fr')->getContent(), true)['data'];
        self::assertTrue($appearanceData['inherited']);
        self::assertSame('#112233', $appearanceData['effective']['accentColor']);
        $emptyAppearance = get_object_vars(new \SymSvel\Module\Mails\Mail\MailAppearance());
        $sample = $controller->previewAppearance($request('POST', $a, $emptyAppearance), 'fr');
        self::assertSame(200, $sample->getStatusCode());
        self::assertStringContainsString('#112233', json_decode($sample->getContent(), true)['data']['html']);
        $sample = $controller->previewAppearance($request('POST', $b, $emptyAppearance), 'fr');
        self::assertStringContainsString('#445566', json_decode($sample->getContent(), true)['data']['html']);
        $sample = $controller->previewAppearance($request('POST', $a, array_replace($emptyAppearance, ['accentColor' => '#ABCDEF'])), 'en');
        self::assertSame(200, $sample->getStatusCode());
        self::assertStringContainsString('#ABCDEF', json_decode($sample->getContent(), true)['data']['html']);
        self::assertSame('#112233', $store->appearance(7, 'en')['value']->accentColor);
        self::assertNull($store->appearance(7, 'fr')['value']);
        self::assertSame(422, $controller->previewAppearance($request('POST', $a, array_replace($emptyAppearance, ['accentColor' => 'red'])), 'en')->getStatusCode());
        self::assertSame(404, $controller->previewAppearance($request('POST', $a, $emptyAppearance), 'de')->getStatusCode());
        self::assertSame(400, $controller->updateSender($request('PUT', $a, ['email' => null, 'name' => 'Shop', 'revision' => null, 'verified' => true]))->getStatusCode());
        self::assertSame(422, $controller->updateSender($request('PUT', $b, ['email' => 'invalid', 'name' => null, 'revision' => null]))->getStatusCode());
        self::assertSame(400, $controller->requestVerification($request('POST', $a, ['revision' => null, 'locale' => 'en']))->getStatusCode());
        self::assertSame(409, $controller->confirmVerification($request('POST', $a, ['code' => str_repeat('Z', 43)]))->getStatusCode());
        $response = $controller->preview($request('POST', $a, ['subject' => 'Preview', 'html' => null, 'text' => null]), 'orders.confirmation', 'en');
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('Preview', json_decode($response->getContent(), true)['data']['subject']);
        $testDraft = ['subject' => 'Test draft', 'html' => null, 'text' => null];
        self::assertSame(400, $controller->testSend($request('POST', $b, $testDraft + ['recipient' => 'victim@example.test']), 'orders.confirmation', 'en')->getStatusCode());
        self::assertSame(403, $controller->testSend($request('POST', $a, $testDraft), 'orders.confirmation', 'en')->getStatusCode());
        self::assertSame(404, $controller->testSend($request('POST', $b, $testDraft), 'courses.notice', 'en')->getStatusCode());
        self::assertSame(202, $controller->testSend($request('POST', $b, $testDraft), 'orders.confirmation', 'en')->getStatusCode());
        self::assertSame(202, $controller->testSendAppearance($request('POST', $b, $emptyAppearance), 'fr')->getStatusCode());
        self::assertSame(202, $controller->testSend($request('POST', $b, $testDraft), 'orders.confirmation', 'en')->getStatusCode());
        self::assertSame(429, $controller->testSend($request('POST', $b, $testDraft), 'orders.confirmation', 'en')->getStatusCode());
        self::assertSame('[TEST] Test draft', $deliveries[0]->getSubject());
        self::assertStringContainsString('#445566', $deliveries[1]->getHtmlBody());
        self::assertSame('Two', $store->template(8, 'orders.confirmation', 'en')['value']->subject);
        $settings->set(AppMailCustomizationPolicy::CUSTOMIZATION_KEY, '0');
        $settings->flush();
        self::assertSame(403, $controller->list($request('GET', $a))->getStatusCode());
        self::assertSame(403, $controller->testSend($request('POST', $b, $testDraft), 'orders.confirmation', 'en')->getStatusCode());
        $this->denied(fn () => $facade->sender('one'), 'app_customization_disabled');
        $this->denied(fn () => $facade->preview('one', 'orders.confirmation', 'en', $draft), 'app_customization_disabled');
        self::assertSame('Changed', $store->template(7, 'orders.confirmation', 'en')['value']->subject);
    }

    public function testIndividualSmtpDraftIsEncryptedOwnerBoundAndRequiresBothFlags(): void
    {
        [$db, $settings, $account] = $this->fixture();
        // Reuse the native Settings cipher; this fixture obtains the same ORM
        // connection without accessing the Settings object's private properties.
        $config = ORMSetup::createAttributeMetadataConfiguration([dirname(__DIR__, 2).'/src/Entity'], true);
        $config->enableNativeLazyObjects(true);
        $em = new EntityManager($db, $config);
        $cipher = new SettingSecretCipher('unit-test-secret');
        $repository = new \SymSvel\Module\Mails\Repository\AppMailTransportRepository($em, $cipher);
        $identity = new class implements \SymSvel\Module\Mails\Mail\AppMailBearerIdentity {
            public function resolve(string $rawBearer): ?int { return match ($rawBearer) { 'one' => 7, 'two' => 8, default => null }; }
            public function lockActive(int $ownerId): bool { return in_array($ownerId, [7, 8], true); }
        };
        $guard = new AppMailWriteGuard($db, $settings, [$identity], $this->eligibleCatalog());
        $service = new \SymSvel\Module\Mails\Mail\AppMailTransportPreferences($guard, $repository,
            new \SymSvel\Module\Mails\Mail\AppMailIndividualSenderResolver(
                new AppMailPreferencesRepository($em),
                new \SymSvel\Module\Mails\Mail\AppMailSenderProof(new \SymSvel\Module\Mails\Repository\AppMailSenderVerification($db)),
                $settings,
            ),
        );
        $draft = new \SymSvel\Module\Mails\Mail\AppSmtpConfiguration('SMTP.EXAMPLE.COM', 587, 'owner-login', 'secret-test-password');
        $this->denied(fn () => $service->replace('one', null, $draft), 'app_customization_disabled');
        $settings->set(AppMailCustomizationPolicy::CUSTOMIZATION_KEY, '1');
        $settings->flush();
        $this->denied(fn () => $service->replace('one', null, $draft), 'app_custom_transport_disabled');
        $settings->set(AppMailCustomizationPolicy::TRANSPORT_KEY, '1');
        $settings->flush();
        $service->replace('one', null, $draft);
        self::assertSame(['host' => 'smtp.example.com', 'port' => 587, 'username' => 'owner-login', 'hasPassword' => true], $service->read('one')['configuration']);
        self::assertNull($service->read('two')['configuration']);
        $revision = $service->read('one')['revision'];
        $ciphertext = $db->fetchOne('SELECT configuration FROM symsvel_mails_app_transports WHERE owner_id = 7');
        self::assertStringNotContainsString('secret-test-password', $ciphertext);
        self::assertStringNotContainsString('owner-login', $ciphertext);
        self::assertStringNotContainsString('secret-test-password', json_encode($service->read('one'), JSON_THROW_ON_ERROR));
        self::assertSame('secret-test-password', $repository->configuration(7)['value']->password());
        try {
            $service->replace('one', null, $draft);
            self::fail('Expected stale revision rejection.');
        } catch (MailRevisionConflict) {}
        $service->replace('two', null, $draft);
        self::assertNotSame($ciphertext, $db->fetchOne('SELECT configuration FROM symsvel_mails_app_transports WHERE owner_id = 8'));
        $db->update('symsvel_mails_app_transports', ['configuration' => $ciphertext], ['owner_id' => 8]);
        try {
            $repository->configuration(8);
            self::fail('Copied ciphertext must fail closed.');
        } catch (\RuntimeException $e) {
            self::assertSame('smtp_configuration_unreadable', $e->getMessage());
        }
        $unreadable = $service->read('two');
        self::assertTrue($unreadable['unreadable']);
        self::assertNull($unreadable['configuration']);
        self::assertNotNull($unreadable['revision']);
        $service->replace('two', $unreadable['revision'], null);
        self::assertNull($service->read('two')['revision']);
        $settings->set(AppMailCustomizationPolicy::TRANSPORT_KEY, '0');
        $settings->flush();
        $this->denied(fn () => $service->read('one'), 'app_custom_transport_disabled');
        self::assertSame($ciphertext, $db->fetchOne('SELECT configuration FROM symsvel_mails_app_transports WHERE owner_id = 7'));
        $settings->set(AppMailCustomizationPolicy::TRANSPORT_KEY, '1');
        $settings->flush();
        $service->replace('one', $revision, null);
        self::assertNull($service->read('one')['configuration']);
    }

    public function testTransportHttpContractDoesNotRevealOrActivateCredentials(): void
    {
        [$db, $settings, , $store] = $this->fixture();
        $config = ORMSetup::createAttributeMetadataConfiguration([dirname(__DIR__, 2).'/src/Entity'], true);
        $config->enableNativeLazyObjects(true);
        $em = new EntityManager($db, $config);
        $repository = new \SymSvel\Module\Mails\Repository\AppMailTransportRepository($em, new SettingSecretCipher('unit-test-secret'));
        $identity = new class implements \SymSvel\Module\Mails\Mail\AppMailBearerIdentity {
            public function resolve(string $rawBearer): ?int { return match ($rawBearer) { str_repeat('A', 43) => 7, str_repeat('B', 43) => 8, default => null }; }
            public function lockActive(int $ownerId): bool { return in_array($ownerId, [7, 8], true); }
        };
        $guard = new AppMailWriteGuard($db, $settings, [$identity], $this->eligibleCatalog());
        $mailbox = new class implements \SymSvel\Module\Mails\Mail\AppVerifiedMailbox {
            public function verifiedAddress(int $ownerId): ?string { return $ownerId === 7 ? 'owner@example.test' : 'other@example.test'; }
        };
        $delivery = new class($db) implements \SymSvel\Module\Mails\Mail\AppSmtpDeliveryInterface {
            public int $calls = 0;
            public ?\Closure $afterSend = null;
            public function __construct(private Connection $db) {}
            public function send(\SymSvel\Module\Mails\Mail\AppSmtpConfiguration $configuration, \SymSvel\Module\Mails\Mail\RenderedMail $mail, string $recipient, \SymSvel\Module\Mails\Mail\MailSenderIdentity $identity): void
            {
                if ($this->db->isTransactionActive() || $recipient !== 'owner@example.test' || $identity->email !== 'owner@example.test'
                    || $configuration->host !== 'smtp.example.com' || $configuration->password() !== 'fixture-only-secret') {
                    throw new \LogicException('Unexpected SMTP test snapshot.');
                }
                ++$this->calls;
                ($this->afterSend ?? static fn () => null)();
            }
        };
        $limiter = static fn (string $id) => new \Symfony\Component\RateLimiter\RateLimiterFactory(
            ['id' => $id, 'policy' => 'sliding_window', 'limit' => 3, 'interval' => '1 minute'],
            new \Symfony\Component\RateLimiter\Storage\InMemoryStorage(),
        );
        $translator = new \Symfony\Component\Translation\Translator('en');
        $senders = new \SymSvel\Module\Mails\Mail\AppMailIndividualSenderResolver(
            $store, new \SymSvel\Module\Mails\Mail\AppMailSenderProof(new \SymSvel\Module\Mails\Repository\AppMailSenderVerification($db), $mailbox), $settings,
        );
        $tester = new \SymSvel\Module\Mails\Mail\AppMailTransportTest(
            $guard, $repository, $senders, $delivery, $limiter('smtp-test-owner'), $limiter('smtp-test-platform'), $translator, $mailbox,
        );
        $controller = new \SymSvel\Module\Mails\Controller\AppMailTransportController(
            new \SymSvel\Module\Mails\Mail\AppMailTransportPreferences($guard, $repository, $senders),
            $tester,
        );
        $request = static fn (string $method, ?string $bearer, ?array $payload = null) =>
            \Symfony\Component\HttpFoundation\Request::create('/api/mails/transport', $method, [], [], [], [
                'HTTP_AUTHORIZATION' => $bearer === null ? '' : 'Bearer '.$bearer,
                'CONTENT_TYPE' => 'application/json',
            ], $payload === null ? null : json_encode($payload, JSON_THROW_ON_ERROR));
        $a = str_repeat('A', 43);
        $b = str_repeat('B', 43);
        $payload = ['host' => 'smtp.example.com', 'port' => '587', 'username' => 'login', 'password' => 'fixture-only-secret', 'revision' => null];
        self::assertSame(401, $controller->show($request('GET', null))->getStatusCode());
        self::assertSame(401, $controller->show($request('GET', str_repeat('C', 43)))->getStatusCode());
        self::assertSame(403, $controller->replace($request('PUT', $a, $payload))->getStatusCode());
        $settings->set(AppMailCustomizationPolicy::CUSTOMIZATION_KEY, '1');
        $settings->flush();
        self::assertSame(403, $controller->show($request('GET', $a))->getStatusCode());
        $settings->set(AppMailCustomizationPolicy::TRANSPORT_KEY, '1');
        $settings->flush();
        self::assertSame(400, $controller->replace($request('PUT', $a, $payload + ['owner_id' => 8]))->getStatusCode());
        self::assertSame(400, $controller->replace($request('PUT', $a, $payload + ['active' => '1']))->getStatusCode());
        self::assertSame(422, $controller->replace($request('PUT', $a, array_replace($payload, ['password' => null])))->getStatusCode());
        self::assertSame(422, $controller->replace($request('PUT', $a, array_replace($payload, ['host' => '127.0.0.1'])))->getStatusCode());
        self::assertSame(422, $controller->replace($request('PUT', $a, array_replace($payload, ['port' => '25'])))->getStatusCode());
        $response = $controller->replace($request('PUT', $a, $payload));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['status' => 'updated'], json_decode($response->getContent(), true));
        $response = $controller->show($request('GET', $a));
        self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        self::assertStringNotContainsString('fixture-only-secret', $response->getContent());
        $data = json_decode($response->getContent(), true)['data'];
        self::assertSame(['host' => 'smtp.example.com', 'port' => 587, 'username' => 'login', 'hasPassword' => true], $data['configuration']);
        self::assertFalse($data['unreadable']);
        self::assertNull(json_decode($controller->show($request('GET', $b))->getContent(), true)['data']['configuration']);
        self::assertSame(409, $controller->replace($request('PUT', $a, $payload))->getStatusCode());
        self::assertSame(409, $controller->reset($request('DELETE', $b, ['revision' => $data['revision']]))->getStatusCode());
        $settings->set('mails.sender_email', 'platform@example.test');
        $settings->flush();
        $testPayload = ['revision' => $data['revision'], 'locale' => 'en'];
        self::assertSame(409, $controller->testSend($request('POST', $a, $testPayload))->getStatusCode());
        self::assertSame(0, $delivery->calls);
        $db->transactional(fn () => $store->replaceSender(7, null, new AppMailSenderDraft('owner@example.test')));
        self::assertSame(409, $controller->activate($request('POST', $a, ['revision' => $data['revision']]))->getStatusCode());
        self::assertFalse(json_decode($controller->show($request('GET', $a))->getContent(), true)['data']['active']);
        self::assertSame(400, $controller->testSend($request('POST', $a, $testPayload + ['recipient' => 'other@example.test']))->getStatusCode());
        self::assertSame(409, $controller->testSend($request('POST', $b, $testPayload))->getStatusCode());
        $response = $controller->testSend($request('POST', $a, $testPayload));
        self::assertSame(202, $response->getStatusCode());
        $data['revision'] = json_decode($response->getContent(), true)['revision'];
        self::assertSame($store->sender(7)['revision'], $repository->testedSenderRevision(7));
        self::assertSame(1, $delivery->calls);
        $state = json_decode($controller->show($request('GET', $a))->getContent(), true)['data'];
        self::assertTrue($state['qualified']);
        self::assertFalse($state['active']);
        self::assertFalse($state['selected']);
        self::assertSame(409, $controller->activate($request('POST', $b, ['revision' => $data['revision']]))->getStatusCode());
        $activated = $controller->activate($request('POST', $a, ['revision' => $data['revision']]));
        self::assertSame(200, $activated->getStatusCode());
        $data['revision'] = json_decode($activated->getContent(), true)['revision'];
        $state = json_decode($controller->show($request('GET', $a))->getContent(), true)['data'];
        self::assertTrue($state['active']);
        self::assertTrue($state['selected']);
        self::assertSame(409, $controller->testSend($request('POST', $a, $testPayload))->getStatusCode());
        // Actual contextual test sends use the same selected individual transport.
        $platformMailer = $this->createMock(\Symfony\Component\Mailer\MailerInterface::class);
        $platformMailer->expects(self::once())->method('send')->willReturnCallback(function ($message) use ($db): void {
            self::assertFalse($db->isTransactionActive());
            self::assertSame('mailpit', $message->getHeaders()->get('X-Transport')->getBodyAsString());
        });
        $settings->set('mails.sender_name', 'Platform');
        $settings->set('mails.transport', 'mailpit');
        $settings->set('mails.app_sender_domains', 'mailpit:example.test');
        $settings->flush();
        $proof = new \SymSvel\Module\Mails\Mail\AppMailSenderProof(new \SymSvel\Module\Mails\Repository\AppMailSenderVerification($db), $mailbox);
        $deliveryResolver = new \SymSvel\Module\Mails\Mail\AppMailDeliveryResolver(
            new \SymSvel\Module\Mails\Mail\AppMailPlatformSenderResolver($settings, new \SymSvel\Module\Mails\Mail\MailTransportCatalog(), $store, $proof),
            $senders, $repository,
        );
        $contextTests = new \SymSvel\Module\Mails\Mail\AppMailTestSender(
            $guard, $deliveryResolver,
            new \SymSvel\Module\Mails\Mail\AppMailDelivery(new \SymSvel\Module\Mails\Mail\MailSender($platformMailer), $delivery),
            $limiter('context-owner'), $limiter('context-platform'), $translator, $mailbox,
        );
        $render = static fn () => new \SymSvel\Module\Mails\Mail\RenderedMail('Sample', '<p>Sample</p>', 'Sample');
        $contextTests->send($a, 'en', $render);
        self::assertSame(2, $delivery->calls);
        // BO can force platform transport; explicit domain authorization still applies.
        $settings->set(AppMailCustomizationPolicy::TRANSPORT_KEY, '0');
        $settings->flush();
        $contextTests->send($a, 'en', $render);
        self::assertSame(2, $delivery->calls);
        $settings->set(AppMailCustomizationPolicy::TRANSPORT_KEY, '1');
        $settings->flush();
        // A concurrent sender change cannot qualify the new sender.
        $delivery->afterSend = fn () => $db->transactional(fn () => $store->replaceSender(7, $store->sender(7)['revision'], new AppMailSenderDraft('owner@example.test', 'Changed')));
        self::assertSame(409, $controller->testSend($request('POST', $a, ['revision' => $data['revision'], 'locale' => 'en']))->getStatusCode());
        self::assertNotSame($store->sender(7)['revision'], $repository->testedSenderRevision(7));
        self::assertSame(3, $delivery->calls);
        try {
            $contextTests->send($a, 'en', $render);
            self::fail('Stale selected SMTP transport must not fall back.');
        } catch (\SymSvel\Module\Mails\Mail\MailTestSendException $e) {
            self::assertSame('smtp_test_required', $e->reason);
        }
        self::assertSame(3, $delivery->calls);
        $state = json_decode($controller->show($request('GET', $a))->getContent(), true)['data'];
        self::assertFalse($state['qualified']);
        self::assertFalse($state['active']);
        self::assertTrue($state['selected']);
        self::assertSame(409, $controller->activate($request('POST', $a, ['revision' => $data['revision']]))->getStatusCode());
        $deactivated = $controller->deactivate($request('POST', $a, ['revision' => $data['revision']]));
        self::assertSame(200, $deactivated->getStatusCode());
        $data['revision'] = json_decode($deactivated->getContent(), true)['revision'];
        self::assertFalse(json_decode($controller->show($request('GET', $a))->getContent(), true)['data']['selected']);
        // A damaged or undecryptable envelope can be removed with its own revision.
        $db->update('symsvel_mails_app_transports', ['configuration' => 'invalid'], ['owner_id' => 7]);
        $damaged = json_decode($controller->show($request('GET', $a))->getContent(), true)['data'];
        self::assertSame(['configuration' => null, 'revision' => $data['revision'], 'unreadable' => true, 'qualified' => false, 'selected' => false, 'active' => false], $damaged);
        self::assertSame(200, $controller->reset($request('DELETE', $a, ['revision' => $damaged['revision']]))->getStatusCode());
        self::assertNull($repository->configuration(7)['value']);
    }

    public function testIndividualProviderLifecycleAndDevelopmentRestrictionWithoutBusinessTemplates(): void
    {
        [$db, $settings, , $store] = $this->fixture();
        foreach (AppMailCustomizationPolicy::KEYS as $key) $settings->set($key, '1');
        $settings->set('mails.sender_email', 'platform@example.test');
        $settings->set('mails.sender_name', 'Platform');
        $settings->set('mails.transport', 'smtp');
        $settings->flush();
        $config = ORMSetup::createAttributeMetadataConfiguration([dirname(__DIR__, 2).'/src/Entity'], true);
        $config->enableNativeLazyObjects(true);
        $repository = new \SymSvel\Module\Mails\Repository\AppMailTransportRepository(
            new EntityManager($db, $config), new SettingSecretCipher('unit-test-secret'));
        $identity = new class implements \SymSvel\Module\Mails\Mail\AppMailBearerIdentity {
            public function resolve(string $rawBearer): ?int { return match ($rawBearer) { str_repeat('A', 43) => 7, str_repeat('B', 43) => 8, default => null }; }
            public function lockActive(int $ownerId): bool { return in_array($ownerId, [7, 8], true); }
        };
        $guard = new AppMailWriteGuard($db, $settings, [$identity], new \SymSvel\Module\Mails\Mail\AppMailTemplateCatalog(new \SymSvel\Module\Mails\Mail\MailTemplateRegistry([])));
        $mailbox = new class implements \SymSvel\Module\Mails\Mail\AppVerifiedMailbox {
            public function verifiedAddress(int $ownerId): ?string { return $ownerId === 7 ? 'owner@example.test' : 'other@example.test'; }
        };
        $proof = new \SymSvel\Module\Mails\Mail\AppMailSenderProof(new \SymSvel\Module\Mails\Repository\AppMailSenderVerification($db), $mailbox);
        $senders = new \SymSvel\Module\Mails\Mail\AppMailIndividualSenderResolver($store, $proof, $settings);
        $provider = new class($db) implements \SymSvel\Module\Mails\Mail\AppIndividualTransportProviderInterface, \SymSvel\Module\Mails\Mail\MailTransportProviderInterface {
            public int $calls = 0;
            public function __construct(private Connection $db) {}
            public function transports(): iterable { yield 'fixture_api' => 'Fixture'; }
            public function id(): string { return 'fixture_api'; }
            public function labelKey(): string { return 'fixture.name'; }
            public function fields(): array { return ['api_key' => ['label' => 'fixture.key', 'type' => 'password']]; }
            public function validate(#[\SensitiveParameter] array $parameters): void {
                if (($parameters['api_key'] ?? '') !== 'fixture-owner-secret') throw new \InvalidArgumentException('Never expose this diagnostic.');
            }
            public function send(#[\SensitiveParameter] array $parameters, \SymSvel\Module\Mails\Mail\RenderedMail $mail, string $recipient, \SymSvel\Module\Mails\Mail\MailSenderIdentity $identity): void {
                $this->validate($parameters);
                if ($this->db->isTransactionActive() || $recipient !== 'owner@example.test' || $identity->email !== 'owner@example.test') throw new \LogicException('Invalid admission.');
                ++$this->calls;
            }
        };
        $mailer = $this->createMock(\Symfony\Component\Mailer\MailerInterface::class);
        $mailer->expects(self::once())->method('send')->willReturnCallback(function ($message) use ($db): void {
            self::assertFalse($db->isTransactionActive());
            self::assertSame('mailpit', $message->getHeaders()->get('X-Transport')->getBodyAsString());
        });
        $nativeSender = new \SymSvel\Module\Mails\Mail\MailSender($mailer);
        $translator = new \Symfony\Component\Translation\Translator('en');
        $translator->addLoader('array', new \Symfony\Component\Translation\Loader\ArrayLoader());
        foreach (['en', 'fr'] as $locale) {
            $translator->addResource('array', require dirname(__DIR__, 2).'/translations/mails.'.$locale.'.php', $locale, 'mails');
            $translator->addResource('array', ['fixture.name' => $locale === 'fr' ? 'Fournisseur' : 'Provider', 'fixture.key' => $locale === 'fr' ? 'Clé' : 'Key'], $locale, 'mails');
        }
        $dev = new \SymSvel\Module\Mails\Mail\AppIndividualTransportCatalog(new \SymSvel\Module\Mails\Mail\MailTransportCatalog([$provider], 'dev'), $nativeSender, $translator, [$provider]);
        $prod = new \SymSvel\Module\Mails\Mail\AppIndividualTransportCatalog(new \SymSvel\Module\Mails\Mail\MailTransportCatalog([$provider], 'prod'), $nativeSender, $translator, [$provider]);
        $smtp = $this->createMock(\SymSvel\Module\Mails\Mail\AppSmtpDeliveryInterface::class);
        $smtp->expects(self::never())->method('send');
        $limiter = static fn (string $id) => new \Symfony\Component\RateLimiter\RateLimiterFactory(
            ['id' => $id, 'policy' => 'sliding_window', 'limit' => 10, 'interval' => '1 minute'],
            new \Symfony\Component\RateLimiter\Storage\InMemoryStorage());
        $controller = static function ($catalog) use ($guard, $repository, $senders, $smtp, $limiter, $translator, $mailbox): \SymSvel\Module\Mails\Controller\AppMailTransportController {
            return new \SymSvel\Module\Mails\Controller\AppMailTransportController(
                new \SymSvel\Module\Mails\Mail\AppMailTransportPreferences($guard, $repository, $senders, $catalog),
                new \SymSvel\Module\Mails\Mail\AppMailTransportTest($guard, $repository, $senders, $smtp, $limiter('owner'), $limiter('platform'), $translator, $mailbox, $catalog));
        };
        $a = str_repeat('A', 43);
        $b = str_repeat('B', 43);
        $request = static fn (string $method, string $bearer, ?array $payload = null, string $query = '') =>
            \Symfony\Component\HttpFoundation\Request::create('/api/mails/transport'.$query, $method, [], [], [], [
                'HTTP_AUTHORIZATION' => 'Bearer '.$bearer, 'CONTENT_TYPE' => 'application/json',
            ], $payload === null ? null : json_encode($payload, JSON_THROW_ON_ERROR));
        $data = static fn ($response) => json_decode($response->getContent(), true, 16, JSON_THROW_ON_ERROR);
        $devApi = $controller($dev);
        $prodApi = $controller($prod);
        $choices = $data($devApi->providers($request('GET', $a, null, '?locale=fr')))['data'];
        self::assertSame(['mailpit', 'mailhog', 'smtp4dev', 'mailtrap', 'fixture_api'], array_column($choices, 'id'));
        self::assertSame('Fournisseur', $choices[4]['label']);
        self::assertSame('Clé', $choices[4]['fields'][0]['label']);
        self::assertSame(['fixture_api'], array_column($data($prodApi->providers($request('GET', $a)))['data'], 'id'));
        $draft = ['provider' => 'fixture_api', 'parameters' => ['api_key' => 'fixture-owner-secret'], 'revision' => null];
        self::assertSame(422, $devApi->replaceProvider($request('PUT', $a, array_replace($draft, ['parameters' => ['api_key' => 'invalid']])))->getStatusCode());
        self::assertSame(422, $devApi->replaceProvider($request('PUT', $a, array_replace($draft, ['parameters' => ['api_key' => 'fixture-owner-secret', 'host' => 'localhost']])))->getStatusCode());
        self::assertSame(409, $prodApi->replaceProvider($request('PUT', $a, ['provider' => 'mailpit', 'parameters' => [], 'revision' => null]))->getStatusCode());
        self::assertSame(200, $devApi->replaceProvider($request('PUT', $a, $draft))->getStatusCode());
        $response = $devApi->show($request('GET', $a));
        self::assertStringNotContainsString('fixture-owner-secret', $response->getContent());
        $state = $data($response)['data'];
        self::assertSame(['provider' => 'fixture_api'], $state['configuration']);
        self::assertFalse($state['active']);
        self::assertNull($data($devApi->show($request('GET', $b)))['data']['configuration']);
        $ciphertext = $db->fetchOne('SELECT configuration FROM symsvel_mails_app_transports WHERE owner_id = 7');
        self::assertStringNotContainsString('fixture-owner-secret', $ciphertext);
        self::assertSame(409, $devApi->replaceProvider($request('PUT', $a, $draft))->getStatusCode());
        self::assertSame(409, $devApi->testSend($request('POST', $a, ['revision' => $state['revision'], 'locale' => 'fr']))->getStatusCode());
        $db->transactional(fn () => $store->replaceSender(7, null, new AppMailSenderDraft('owner@example.test')));
        $tested = $devApi->testSend($request('POST', $a, ['revision' => $state['revision'], 'locale' => 'fr']));
        self::assertSame(202, $tested->getStatusCode());
        self::assertSame(1, $provider->calls);
        $activated = $devApi->activate($request('POST', $a, ['revision' => $data($tested)['revision']]));
        self::assertSame(200, $activated->getStatusCode());
        $resolver = new \SymSvel\Module\Mails\Mail\AppMailDeliveryResolver(
            new \SymSvel\Module\Mails\Mail\AppMailPlatformSenderResolver($settings, new \SymSvel\Module\Mails\Mail\MailTransportCatalog([$provider], 'prod'), $store, $proof),
            $senders, $repository, $prod);
        $admitted = $guard->writeForBearer($a, fn (int $id, AppMailCustomizationPolicy $policy) => $resolver->resolve($id, $policy), true);
        (new \SymSvel\Module\Mails\Mail\AppMailDelivery($nativeSender, $smtp, $prod))->send(new \SymSvel\Module\Mails\Mail\RenderedMail('Sample', '<p>Sample</p>', 'Sample'), 'owner@example.test', $admitted);
        self::assertSame(2, $provider->calls);
        self::assertSame(200, $devApi->replaceProvider($request('PUT', $a, ['provider' => 'mailpit', 'parameters' => [], 'revision' => $data($activated)['revision']]))->getStatusCode());
        $state = $data($devApi->show($request('GET', $a)))['data'];
        self::assertFalse($state['active']);
        $tested = $devApi->testSend($request('POST', $a, ['revision' => $state['revision'], 'locale' => 'en']));
        self::assertSame(202, $tested->getStatusCode());
        $activated = $devApi->activate($request('POST', $a, ['revision' => $data($tested)['revision']]));
        self::assertSame(200, $activated->getStatusCode());
        $revision = $data($activated)['revision'];
        $state = $data($prodApi->show($request('GET', $a)))['data'];
        self::assertTrue($state['selected']);
        self::assertFalse($state['qualified']);
        self::assertFalse($state['active']);
        self::assertSame(409, $prodApi->testSend($request('POST', $a, ['revision' => $revision, 'locale' => 'en']))->getStatusCode());
        self::assertSame(409, $prodApi->activate($request('POST', $a, ['revision' => $revision]))->getStatusCode());
        try {
            $guard->writeForBearer($a, fn (int $id, AppMailCustomizationPolicy $policy) => $resolver->resolve($id, $policy), true);
            self::fail('Production must not send through a stored dev transport.');
        } catch (\SymSvel\Module\Mails\Mail\MailTestSendException $e) {
            self::assertSame('individual_transport_unavailable', $e->reason);
        }
        $disabled = $prodApi->deactivate($request('POST', $a, ['revision' => $revision]));
        self::assertSame(200, $disabled->getStatusCode());
        self::assertSame(200, $prodApi->reset($request('DELETE', $a, ['revision' => $data($disabled)['revision']]))->getStatusCode());
        self::assertNull($repository->configuration(7)['value']);
        $settings->set(AppMailCustomizationPolicy::TRANSPORT_KEY, '0');
        $settings->flush();
        self::assertSame(403, $devApi->providers($request('GET', $a))->getStatusCode());
    }

    public function testNoEligibleTemplateOnlyAllowsExplicitTransportOperations(): void
    {
        [$db, $settings, , $store] = $this->fixture();
        foreach (AppMailCustomizationPolicy::KEYS as $key) $settings->set($key, '1');
        $settings->flush();
        $identity = new class implements \SymSvel\Module\Mails\Mail\AppMailBearerIdentity {
            public function resolve(string $rawBearer): ?int { return match ($rawBearer) { 'trainer' => 7, 'student' => 8, default => null }; }
            public function lockActive(int $ownerId): bool { return in_array($ownerId, [7, 8], true); }
        };
        $provider = new class implements \SymSvel\Module\Mails\Mail\MailTemplateProviderInterface {
            public function templates(): iterable
            {
                yield new \SymSvel\Module\Mails\Mail\MailTemplate('courses.notice', ['en' => ['subject' => 's', 'html' => 'h', 'text' => 't']], [], [], 'restricted');
            }
        };
        $access = new class implements \SymSvel\Module\Mails\Mail\AppMailTemplateAccessProvider {
            public bool $allowed = true;
            public function allows(int $ownerId, string $templateId): ?bool { return $ownerId === 7 && $this->allowed; }
        };
        $catalog = new \SymSvel\Module\Mails\Mail\AppMailTemplateCatalog(new \SymSvel\Module\Mails\Mail\MailTemplateRegistry([$provider]), [$access]);
        $guard = new AppMailWriteGuard($db, $settings, [$identity], $catalog);
        $operation = fn (int $id) => $store->replaceSender($id, null, new AppMailSenderDraft('trainer@example.test'));
        $this->denied(fn () => $guard->writeForBearer('student', $operation), 'app_mail_owner_ineligible');
        self::assertSame(8, $guard->writeForBearer('student', fn (int $id) => $id, true));
        self::assertSame(8, $guard->writeForBearer('student', fn (int $id) => $id, allowTransportOnly: true));
        $settings->set(AppMailCustomizationPolicy::TRANSPORT_KEY, '0');
        $settings->flush();
        $this->denied(fn () => $guard->writeForBearer('student', $operation, true), 'app_custom_transport_disabled');
        $this->denied(fn () => $guard->writeForBearer('student', $operation, allowTransportOnly: true), 'app_mail_owner_ineligible');
        $settings->set(AppMailCustomizationPolicy::TRANSPORT_KEY, '1');
        $settings->flush();
        $this->denied(fn () => $guard->writeForBearer('invalid', $operation, allowTransportOnly: true), 'app_account_unavailable');
        $this->denied(fn () => $guard->write(8, fn () => self::fail('Ineligible business owner admitted.')), 'app_mail_owner_ineligible');
        self::assertNull($store->sender(8)['value']);
        $guard->writeForBearer('student', $operation, allowTransportOnly: true);
        self::assertSame('trainer@example.test', $store->sender(8)['value']->email);
        self::assertNull($store->sender(7)['value']);
        $guard->writeForBearer('trainer', $operation);
        $access->allowed = false;
        $this->denied(fn () => $guard->writeForBearer('trainer', fn () => self::fail('Revoked permission admitted.')), 'app_mail_owner_ineligible');
        self::assertSame('trainer@example.test', $store->sender(7)['value']->email);
        $access->allowed = true;
        self::assertSame('trainer@example.test', $guard->writeForBearer('trainer', fn (int $id) => $store->sender($id)['value']->email));
    }

    private function denied(callable $operation, string $reason): void
    {
        try {
            $operation();
            self::fail('Expected App access rejection.');
        } catch (AppMailAccessDenied $e) {
            self::assertSame($reason, $e->reason);
        }
    }
}
