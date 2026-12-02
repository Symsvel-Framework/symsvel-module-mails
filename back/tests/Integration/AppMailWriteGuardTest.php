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
        $guard = new AppMailWriteGuard($db, $settings, [$account]);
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
        $this->denied(fn () => (new AppMailWriteGuard($db, $settings, []))->write(7, $write), 'app_account_unavailable');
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
        $guard = new AppMailWriteGuard($db, $settings, [$account]);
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
        $guard = new AppMailWriteGuard($db, $settings, [$identity]);
        $operation = fn (int $id) => $store->replaceSender($id, null, new AppMailSenderDraft('owner@example.test'));
        $this->denied(fn () => $guard->writeForBearer('invalid', $operation), 'app_account_unavailable');
        $this->denied(fn () => (new AppMailWriteGuard($db, $settings, [$account]))->writeForBearer('valid', $operation), 'app_account_unavailable');
        $identity->revokedDuringLock = true;
        $this->denied(fn () => $guard->writeForBearer('valid', $operation), 'app_account_unavailable');
        self::assertNull($store->sender(7)['value']);
        $identity->revokedDuringLock = false;
        $guard->writeForBearer('valid', $operation);
        self::assertSame('owner@example.test', $store->sender(7)['value']->email);
        self::assertNull($store->sender(8)['value']);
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
