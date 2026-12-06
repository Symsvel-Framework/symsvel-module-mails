<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Tests\Integration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use SymSvel\Module\Mails\Mail\AppMailSenderDraft;
use SymSvel\Module\Mails\Mail\AppSmtpConfiguration;
use SymSvel\Module\Mails\Mail\MailAppearance;
use SymSvel\Module\Mails\Mail\MailCustomization;
use SymSvel\Module\Mails\Mail\MailRevisionConflict;
use SymSvel\Module\Mails\Repository\AppMailPreferencesRepository;
use SymSvel\Module\Mails\Repository\AppMailSenderVerification;
use SymSvel\Module\Mails\Repository\AppMailTransportRepository;
use SymSvel\Module\Mails\Repository\DoctrineMailAppearanceRepository;
use SymSvel\Module\Mails\Repository\DoctrineMailCustomizationRepository;
use SymSvel\Module\Settings\Service\SettingSecretCipher;

/** Real incremental DDL and data tests; only a dedicated empty CI database may be used. */
final class MailDatabaseMatrixTest extends TestCase
{
    public function testIncrementalMigrationsAndOwnerStateAcrossConnections(): void
    {
        $engine = getenv('SYMSVEL_MAILS_TEST_ENGINE') ?: 'sqlite';
        $file = null;
        if ($engine === 'sqlite') {
            $file = tempnam(sys_get_temp_dir(), 'mails-matrix-');
            self::assertIsString($file);
            $params = ['driver' => 'pdo_sqlite', 'path' => $file];
        } else {
            self::assertContains($engine, ['postgres', 'mysql', 'mariadb']);
            $password = getenv('SYMSVEL_MAILS_TEST_PASSWORD');
            self::assertIsString($password);
            self::assertNotSame('', $password);
            // No configurable URL, host or database name; never point this at a project.
            $params = [
                'driver' => $engine === 'postgres' ? 'pdo_pgsql' : 'pdo_mysql',
                'host' => '127.0.0.1', 'port' => match ($engine) { 'postgres' => 5432, 'mysql' => 3306, 'mariadb' => 3307 },
                'dbname' => 'symsvel_mails_ci', 'user' => 'symsvel_ci', 'password' => $password,
            ];
        }
        $a = DriverManager::getConnection($params);
        $b = DriverManager::getConnection($params);
        try {
            $manager = $a->createSchemaManager();
            self::assertSame([], $manager->listTableNames(), 'Matrix database must be empty.');
            $schema = new Schema();
            $versions = ['20261202072000', '20261202081500', '20261202095000', '20261202104500',
                '20261202113000', '20261202162000', '20261202182000', '20261202184000'];
            foreach ($versions as $version) {
                $before = clone $schema;
                require_once dirname(__DIR__, 3).'/Migration/Version'.$version.'.php';
                $class = 'DoctrineMigrations\\Version'.$version;
                (new $class($a, new NullLogger()))->up($schema);
                $manager->alterSchema($manager->createComparator()->compareSchemas($before, $schema));
                if ($version === '20261202072000') {
                    $a->insert('symsvel_mails_customizations', ['template_id' => 'auth.bo.password_reset', 'locale' => 'fr', 'subject' => 'Été']);
                }
                if ($version === '20261202081500') {
                    $a->insert('symsvel_mails_appearance', ['locale' => 'fr', 'accent_color' => '#112233']);
                }
                if ($version === '20261202104500') {
                    $a->insert('symsvel_mails_app_senders', ['owner_id' => 3, 'email' => 'existing@example.test', 'revision' => str_repeat('a', 32)]);
                }
                if ($version === '20261202162000') {
                    $a->insert('symsvel_mails_app_transports', ['owner_id' => 3, 'configuration' => 'legacy-fixture', 'revision' => str_repeat('b', 32)]);
                }
            }
            self::assertCount(6, $manager->listTableNames());
            self::assertSame('Été', $b->fetchOne("SELECT subject FROM symsvel_mails_customizations WHERE locale = 'fr'"));
            self::assertSame(str_repeat('0', 32), $b->fetchOne("SELECT revision FROM symsvel_mails_customizations WHERE locale = 'fr'"));
            self::assertSame(str_repeat('0', 32), $b->fetchOne("SELECT revision FROM symsvel_mails_appearance WHERE locale = 'fr'"));
            $oldSender = $b->fetchAssociative('SELECT * FROM symsvel_mails_app_senders WHERE owner_id = 3');
            self::assertSame('existing@example.test', $oldSender['email']);
            self::assertNull($oldSender['verified_at']);
            $oldTransport = $b->fetchAssociative('SELECT * FROM symsvel_mails_app_transports WHERE owner_id = 3');
            self::assertSame('legacy-fixture', $oldTransport['configuration']);
            self::assertNull($oldTransport['tested_sender_revision']);
            self::assertNull($oldTransport['active_sender_revision']);

            $config = ORMSetup::createAttributeMetadataConfiguration([dirname(__DIR__, 2).'/src/Entity'], true);
            $config->enableNativeLazyObjects(true);
            $emA = new EntityManager($a, $config);
            $emB = new EntityManager($b, $config);
            $one = new AppMailPreferencesRepository($emA);
            $two = new AppMailPreferencesRepository($emB);
            $globalA = new DoctrineMailCustomizationRepository($emA);
            $globalB = new DoctrineMailCustomizationRepository($emB);
            $appearance = new DoctrineMailAppearanceRepository($emB);
            $id = 'auth.bo.password_reset';
            $globalA->replaceIfCurrent($id, 'fr', str_repeat('0', 32), new MailCustomization('Nouveau'));
            $this->conflict(fn () => $globalB->replaceIfCurrent($id, 'fr', str_repeat('0', 32), new MailCustomization('Stale')));
            self::assertSame('Nouveau', $globalB->find($id, 'fr')->subject);
            self::assertSame('#112233', $appearance->find('fr')->accentColor);
            foreach ([7, 8] as $owner) {
                $a->transactional(function () use ($one, $owner): void {
                    $one->replaceSender($owner, null, new AppMailSenderDraft('owner'.$owner.'@example.test'));
                    $one->replaceTemplate($owner, 'orders.confirmation', 'en', null, new MailCustomization('Owner '.$owner));
                    $one->replaceAppearance($owner, 'en', null, new MailAppearance(accentColor: '#112233'));
                });
            }
            $this->conflict(fn () => $b->transactional(fn () => $two->replaceSender(7, null, new AppMailSenderDraft('wrong@example.test'))));
            // PostgreSQL duplicate-key failure must roll back, not poison the next operation.
            $sender = $two->sender(7)['revision'];
            $proof = new AppMailSenderVerification($a);
            $now = new \DateTimeImmutable('2026-12-03T08:00:00Z');
            $challenge = $a->transactional(fn () => $proof->issue(7, $sender, $now));
            self::assertFalse($b->transactional(fn () => (new AppMailSenderVerification($b))->consume(8, $challenge->raw, $now)));
            self::assertTrue($a->transactional(fn () => $proof->consume(7, $challenge->raw, $now)));
            self::assertFalse($a->transactional(fn () => $proof->consume(7, $challenge->raw, $now)));
            self::assertTrue($proof->isVerified(7, 'owner7@example.test'));

            $cipher = new SettingSecretCipher('matrix-fixture-secret');
            $smtpA = new AppMailTransportRepository($emA, $cipher);
            $smtpB = new AppMailTransportRepository($emB, $cipher);
            $draft = new AppSmtpConfiguration('smtp.example.com', 587, 'fixture-login', 'fixture-secret');
            $a->transactional(fn () => $smtpA->replace(7, null, $draft));
            $a->transactional(fn () => $smtpA->replace(8, null, $draft));
            $revision = $smtpB->summary(7)['revision'];
            self::assertStringNotContainsString('fixture-secret', $b->fetchOne('SELECT configuration FROM symsvel_mails_app_transports WHERE owner_id = 7'));
            self::assertSame('fixture-secret', $smtpB->configuration(7)['value']->password());
            $senderRevision = $two->sender(7)['revision'];
            $tested = $a->transactional(fn () => $smtpA->recordTest(7, $revision, $senderRevision));
            $this->conflict(fn () => $b->transactional(fn () => $smtpB->select(7, $revision, $senderRevision)));
            $active = $a->transactional(fn () => $smtpA->select(7, $tested, $senderRevision));
            self::assertSame($senderRevision, $smtpB->activeSenderRevision(7));
            $a->transactional(fn () => $smtpA->replace(7, $active, $draft));
            self::assertNull($smtpB->activeSenderRevision(7));
            self::assertNull($smtpB->testedSenderRevision(7));

            $a->beginTransaction();
            $one->deleteOwner(7);
            $a->rollBack();
            self::assertNotNull($smtpB->configuration(7)['value']);
            $a->transactional(fn () => $one->deleteOwner(7));
            foreach (['symsvel_mails_app_customizations', 'symsvel_mails_app_appearance', 'symsvel_mails_app_senders', 'symsvel_mails_app_transports'] as $table) {
                self::assertSame(0, (int) $b->fetchOne('SELECT COUNT(*) FROM '.$table.' WHERE owner_id = 7'));
                self::assertSame(1, (int) $b->fetchOne('SELECT COUNT(*) FROM '.$table.' WHERE owner_id = 8'));
            }
            self::assertSame('Nouveau', $globalB->find($id, 'fr')->subject);
            self::assertSame('Owner 8', $two->template(8, 'orders.confirmation', 'en')['value']->subject);
        } finally {
            $a->close();
            $b->close();
            if ($file !== null) unlink($file);
        }
    }

    private function conflict(callable $operation): void
    {
        try {
            $operation();
            self::fail('Expected stale revision rejection.');
        } catch (MailRevisionConflict $e) {
            self::assertSame('revision_conflict', $e->getMessage());
        }
    }
}
