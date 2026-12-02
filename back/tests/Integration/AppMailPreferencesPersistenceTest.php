<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Tests\Integration;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use SymSvel\Module\Mails\Entity\AppMailAppearanceRecord;
use SymSvel\Module\Mails\Entity\AppMailCustomizationRecord;
use SymSvel\Module\Mails\Entity\AppMailSenderRecord;
use SymSvel\Module\Mails\Mail\AppMailSenderDraft;
use SymSvel\Module\Mails\Mail\MailAppearance;
use SymSvel\Module\Mails\Mail\MailCustomization;
use SymSvel\Module\Mails\Mail\MailRevisionConflict;
use SymSvel\Module\Mails\Repository\AppMailPreferencesRepository;

final class AppMailPreferencesPersistenceTest extends TestCase
{
    public function testOwnerLocaleAndRevisionIsolationAndTransactionalCleanup(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'app-mails-');
        self::assertIsString($file);
        $a = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $file]);
        $b = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $file]);
        try {
            $config = ORMSetup::createAttributeMetadataConfiguration([dirname(__DIR__, 2).'/src/Entity'], true);
            $config->enableNativeLazyObjects(true);
            $emA = new EntityManager($a, $config);
            $emB = new EntityManager($b, $config);
            require_once dirname(__DIR__, 3).'/Migration/Version20261202104500.php';
            $migration = new \DoctrineMigrations\Version20261202104500($a, new NullLogger());
            $schema = new Schema();
            $migration->up($schema);
            require_once dirname(__DIR__, 3).'/Migration/Version20261202113000.php';
            (new \DoctrineMigrations\Version20261202113000($a, new NullLogger()))->up($schema);
            require_once dirname(__DIR__, 3).'/Migration/Version20261202162000.php';
            (new \DoctrineMigrations\Version20261202162000($a, new NullLogger()))->up($schema);
            require_once dirname(__DIR__, 3).'/Migration/Version20261202182000.php';
            (new \DoctrineMigrations\Version20261202182000($a, new NullLogger()))->up($schema);
            require_once dirname(__DIR__, 3).'/Migration/Version20261202184000.php';
            (new \DoctrineMigrations\Version20261202184000($a, new NullLogger()))->up($schema);
            $mapped = (new SchemaTool($emA))->getSchemaFromMetadata(array_map(
                fn (string $class) => $emA->getClassMetadata($class),
                [AppMailCustomizationRecord::class, AppMailAppearanceRecord::class, AppMailSenderRecord::class, \SymSvel\Module\Mails\Entity\AppMailTransportRecord::class],
            ));
            foreach ($schema->getTables() as $table) {
                $orm = $mapped->getTable($table->getName());
                self::assertSame($table->getPrimaryKey()->getColumns(), $orm->getPrimaryKey()->getColumns());
                foreach ($table->getColumns() as $column) {
                    $other = $orm->getColumn($column->getName());
                    self::assertSame($column->getType()::class, $other->getType()::class);
                    self::assertSame($column->getNotnull(), $other->getNotnull());
                    self::assertSame($column->getLength(), $other->getLength());
                    self::assertSame($column->getDefault(), $other->getDefault());
                }
            }
            foreach ([new PostgreSQLPlatform(), new MySQLPlatform(), new MariaDBPlatform(), new SQLitePlatform()] as $platform) {
                self::assertNotEmpty($schema->toSql($platform));
            }
            foreach ($schema->toSql($a->getDatabasePlatform()) as $sql) {
                $a->executeStatement($sql);
            }

            $one = new AppMailPreferencesRepository($emA);
            $two = new AppMailPreferencesRepository($emB);
            $id = 'orders.confirmation';
            try {
                $one->replaceSender(1, null, new AppMailSenderDraft('unfenced@example.test'));
                self::fail('Unfenced write must fail.');
            } catch (\LogicException $e) {
                self::assertStringContainsString('active transaction', $e->getMessage());
            }
            self::assertNull($one->template(1, $id, 'en')['value']);
            $a->transactional(fn () => $one->replaceTemplate(1, $id, 'en', null, new MailCustomization('One')));
            $b->transactional(fn () => $two->replaceTemplate(2, $id, 'en', null, new MailCustomization('Two')));
            $a->transactional(fn () => $one->replaceTemplate(1, $id, 'fr', null, new MailCustomization('Un')));
            $a->transactional(fn () => $one->replaceTemplate(1, 'orders.shipped', 'en', null, new MailCustomization('Shipped')));
            $a->transactional(fn () => $one->replaceAppearance(1, 'en', null, new MailAppearance(accentColor: '#112233')));
            $b->transactional(fn () => $two->replaceAppearance(2, 'en', null, new MailAppearance(accentColor: '#445566')));
            $a->transactional(fn () => $one->replaceAppearance(1, 'fr', null, new MailAppearance(accentColor: '#778899')));
            $a->transactional(fn () => $one->replaceSender(1, null, new AppMailSenderDraft('one@example.test', 'One')));
            $b->transactional(fn () => $two->replaceSender(2, null, new AppMailSenderDraft('two@example.test', 'Two')));

            $template = $two->template(1, $id, 'en')['revision'];
            $appearance = $two->appearance(1, 'en')['revision'];
            $sender = $two->sender(1)['revision'];
            self::assertNotSame($template, $two->template(2, $id, 'en')['revision']);
            $a->transactional(fn () => $one->replaceTemplate(1, $id, 'en', $template, new MailCustomization('Updated')));
            $a->transactional(fn () => $one->replaceAppearance(1, 'en', $appearance, new MailAppearance(accentColor: '#AABBCC')));
            $a->transactional(fn () => $one->replaceSender(1, $sender, new AppMailSenderDraft('new@example.test', 'New')));
            $this->conflict(fn () => $b->transactional(fn () => $two->replaceTemplate(1, $id, 'en', $template, new MailCustomization())));
            $this->conflict(fn () => $b->transactional(fn () => $two->replaceAppearance(1, 'en', $appearance, new MailAppearance())));
            $this->conflict(fn () => $b->transactional(fn () => $two->replaceSender(1, $sender, new AppMailSenderDraft())));
            $this->conflict(fn () => $b->transactional(fn () => $two->replaceSender(1, null, new AppMailSenderDraft('other@example.test'))));
            $this->conflict(fn () => $b->transactional(fn () => $two->replaceTemplate(2, $id, 'en', $template, new MailCustomization('Wrong owner'))));
            self::assertSame('Updated', $two->template(1, $id, 'en')['value']->subject);
            self::assertSame('Un', $two->template(1, $id, 'fr')['value']->subject);
            self::assertSame('Two', $two->template(2, $id, 'en')['value']->subject);
            self::assertSame('#AABBCC', $two->appearance(1, 'en')['value']->accentColor);
            self::assertSame('#445566', $two->appearance(2, 'en')['value']->accentColor);
            self::assertSame('new@example.test', $two->sender(1)['value']->email);
            self::assertSame('two@example.test', $two->sender(2)['value']->email);

            $a->beginTransaction();
            $one->deleteOwner(1);
            $a->rollBack();
            self::assertNotNull($two->sender(1)['value']);
            $a->beginTransaction();
            $one->deleteOwner(1);
            $a->commit();
            foreach (['symsvel_mails_app_customizations', 'symsvel_mails_app_appearance', 'symsvel_mails_app_senders'] as $table) {
                self::assertSame(0, (int) $b->fetchOne('SELECT COUNT(*) FROM '.$table.' WHERE owner_id = 1'));
                self::assertSame(1, (int) $b->fetchOne('SELECT COUNT(*) FROM '.$table.' WHERE owner_id = 2'));
            }
            (new \DoctrineMigrations\Version20261202184000($a, new NullLogger()))->down($schema);
            (new \DoctrineMigrations\Version20261202182000($a, new NullLogger()))->down($schema);
            (new \DoctrineMigrations\Version20261202162000($a, new NullLogger()))->down($schema);
            $migration->down($schema);
            self::assertSame([], $schema->getTables());
        } finally {
            $a->close();
            $b->close();
            unlink($file);
        }
    }

    private function conflict(callable $write): void
    {
        try {
            $write();
            self::fail('Expected stale revision rejection.');
        } catch (MailRevisionConflict $e) {
            self::assertSame('revision_conflict', $e->getMessage());
        }
    }

    public function testDraftCannotContainInvalidSenderSyntax(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new AppMailSenderDraft('valid@example.test', "Name\r\nBcc: other@example.test");
    }

    public function testOwnerMustBePositive(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        \SymSvel\Module\Mails\Entity\AppMailOwner::id(0);
    }
}
