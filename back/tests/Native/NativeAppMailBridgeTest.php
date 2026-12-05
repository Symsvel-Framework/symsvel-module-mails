<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Tests\Native;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use SymSvel\Module\Auth\Identity\AuthenticatedTokenResolver;
use SymSvel\Module\Auth\Identity\ContextIdentityProvider;
use SymSvel\Module\Auth\Token\AccessTokenLookup;
use SymSvel\Module\Auth\Token\AccessTokenRecord;
use SymSvel\Module\Auth\Token\AccessTokenVerifier;
use SymSvel\Module\Auth\Token\TokenSubject;
use SymSvel\Module\Gdpr\Retention\AccountErasureContributorRegistry;
use SymSvel\Module\Gdpr\Retention\PurgePolicy;
use SymSvel\Module\Mails\Integration\AuthAppMailIdentity;
use SymSvel\Module\Mails\Integration\GdprMailErasureContributor;
use SymSvel\Module\Mails\Mail\AppMailSenderDraft;
use SymSvel\Module\Mails\Mail\MailAppearance;
use SymSvel\Module\Mails\Mail\MailCustomization;
use SymSvel\Module\Mails\Repository\AppMailPreferencesRepository;
use SymSvel\Module\Users\Auth\UserIdentityProvider;
use SymSvel\Module\Users\Entity\User;

final class NativeAppMailBridgeTest extends TestCase
{
    private function entityManager(): EntityManager
    {
        $config = ORMSetup::createAttributeMetadataConfiguration([
            dirname(__DIR__, 2).'/src/Entity',
            dirname((new \ReflectionClass(User::class))->getFileName()),
            dirname((new \ReflectionClass(\SymSvel\Module\Admins\Entity\Admin::class))->getFileName()),
        ], true);
        $config->enableNativeLazyObjects(true);
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $em = new EntityManager($db, $config);
        (new SchemaTool($em))->createSchema([$em->getClassMetadata(User::class), $em->getClassMetadata(\SymSvel\Module\Admins\Entity\Admin::class)]);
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
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) $db->executeStatement($sql);

        return $em;
    }

    public function testNativeAppBearerAndCurrentOwnerLock(): void
    {
        $em = $this->entityManager();
        $db = $em->getConnection();
        $db->insert('symsvel_users', [
            'id' => 7, 'email' => 'owner@example.test', 'password_hash' => 'unused',
            'enabled' => 1, 'created_at' => '2026-01-01 00:00:00',
            'email_verified_at' => '2026-01-01 00:00:00',
        ]);
        $provider = new UserIdentityProvider($em);
        $principals = new ContextIdentityProvider([$provider]);
        $raw = str_repeat('A', 43);
        $bo = str_repeat('B', 43);
        $lookup = $this->createMock(AccessTokenLookup::class);
        $lookup->method('findAccessByHash')->willReturnCallback(static function (string $hash) use ($raw, $bo): ?AccessTokenRecord {
            $subject = match ($hash) {
                hash('sha256', $raw) => new TokenSubject('app', 7),
                hash('sha256', $bo) => new TokenSubject('bo', 7),
                default => null,
            };
            return $subject === null ? null : new AccessTokenRecord($subject, new \DateTimeImmutable('+1 hour'), null);
        });
        $resolver = new AuthenticatedTokenResolver(new AccessTokenVerifier($lookup), $principals);
        $bridge = new AuthAppMailIdentity($resolver, [$provider]);
        $mailboxes = new \SymSvel\Module\Auth\Identity\ContextPasswordResetIdentity([
            new \SymSvel\Module\Users\Auth\UserPasswordResetIdentity($db),
        ]);
        $mailbox = new \SymSvel\Module\Mails\Integration\AuthAppVerifiedMailbox($mailboxes);
        self::assertSame('owner@example.test', $mailbox->verifiedAddress(7));
        self::assertNull($mailbox->verifiedAddress(8));
        self::assertSame(7, $bridge->resolve($raw));
        self::assertNull($bridge->resolve($bo));
        self::assertNull($bridge->resolve('invalid'));
        self::assertNull((new AuthAppMailIdentity($resolver, []))->resolve($raw));
        self::assertTrue($db->transactional(fn () => $bridge->lockActive(7)));
        $db->update('symsvel_users', ['enabled' => 0], ['id' => 7]);
        // The native locking read must ignore the already loaded ORM identity.
        self::assertFalse($db->transactional(fn () => $bridge->lockActive(7)));
    }

    public function testNativeBoRecipientUsesOnlyCurrentVerifiedActiveAdministrator(): void
    {
        $db = $this->entityManager()->getConnection();
        $db->insert('symsvel_users', [
            'id' => 7, 'email' => 'app@example.test', 'password_hash' => 'unused',
            'enabled' => 1, 'created_at' => '2026-01-01 00:00:00',
            'email_verified_at' => '2026-01-01 00:00:00',
        ]);
        $db->insert('symsvel_admins', [
            'id' => 7, 'email' => 'bo@example.test', 'password_hash' => 'unused', 'role_code' => 'ROLE_DEV',
            'enabled' => 1, 'invitation_pending' => 0, 'created_at' => '2026-01-01 00:00:00',
            'email_verified_at' => '2026-01-01 00:00:00',
        ]);
        $identities = new \SymSvel\Module\Auth\Identity\ContextPasswordResetIdentity([
            new \SymSvel\Module\Admins\Auth\AdminPasswordResetIdentity($db),
            new \SymSvel\Module\Users\Auth\UserPasswordResetIdentity($db),
        ]);
        $recipient = new \SymSvel\Module\Mails\Integration\AuthBoMailTestRecipient($identities);
        self::assertSame('bo@example.test', $recipient->verifiedAddress(7));
        self::assertNull($recipient->verifiedAddress(8));
        self::assertNull($recipient->verifiedAddress(0));
        foreach (['enabled' => 0, 'invitation_pending' => 1, 'email_verified_at' => null] as $column => $value) {
            $db->update('symsvel_admins', [$column => $value], ['id' => 7]);
            self::assertNull($recipient->verifiedAddress(7));
            $db->update('symsvel_admins', [$column => match ($column) {
                'enabled' => 1, 'invitation_pending' => 0, default => '2026-01-01 00:00:00',
            }], ['id' => 7]);
        }
        $db->delete('symsvel_admins', ['id' => 7]);
        self::assertNull($recipient->verifiedAddress(7));
        self::assertSame('app@example.test', (new \SymSvel\Module\Mails\Integration\AuthAppVerifiedMailbox($identities))->verifiedAddress(7));
    }

    public function testNativeGdprRegistryCleansBothModesWithoutTouchingOtherAccounts(): void
    {
        $em = $this->entityManager();
        $db = $em->getConnection();
        $repo = new AppMailPreferencesRepository($em);
        $transport = new \SymSvel\Module\Mails\Repository\AppMailTransportRepository($em, new \SymSvel\Module\Settings\Service\SettingSecretCipher('native-test-secret'));
        $contributor = new GdprMailErasureContributor($repo);
        $registry = new AccountErasureContributorRegistry($db, [$contributor]);
        self::assertSame('mails', $contributor->moduleId());
        foreach ([7, 8, 9] as $id) {
            $db->transactional(function () use ($repo, $transport, $id): void {
                $transport->replace($id, null, $id === 9
                    ? new \SymSvel\Module\Mails\Mail\AppSmtpConfiguration('smtp.example.com', 465, 'login', 'password')
                    : new \SymSvel\Module\Mails\Mail\AppProviderConfiguration('brevo', ['api_key' => 'fixture-'.$id]));
                $repo->replaceSender($id, null, new AppMailSenderDraft('owner'.$id.'@example.test'));
                $repo->replaceAppearance($id, 'en', null, new MailAppearance(accentColor: '#112233'));
                $repo->replaceTemplate($id, 'orders.confirmation', 'en', null, new MailCustomization('Subject'));
            });
        }
        $now = new \DateTimeImmutable();
        $db->beginTransaction();
        $registry->treat(7, PurgePolicy::ANONYMIZE, $now);
        $db->rollBack();
        self::assertNotNull($repo->sender(7)['value']);
        self::assertNotNull($transport->configuration(7)['value']);
        $db->transactional(fn () => $registry->treat(7, PurgePolicy::ANONYMIZE, $now));
        $db->transactional(fn () => $registry->treat(8, PurgePolicy::DELETE, $now));
        foreach ([7, 8] as $id) {
            self::assertNull($repo->sender($id)['value']);
            self::assertNull($transport->configuration($id)['value']);
            self::assertNull($repo->appearance($id, 'en')['value']);
            self::assertNull($repo->template($id, 'orders.confirmation', 'en')['value']);
        }
        self::assertNotNull($repo->sender(9)['value']);
        self::assertNotNull($transport->configuration(9)['value']);
        self::assertNotNull($repo->appearance(9, 'en')['value']);
        self::assertNotNull($repo->template(9, 'orders.confirmation', 'en')['value']);
    }
}
