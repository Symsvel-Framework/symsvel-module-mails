<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Tests\Integration;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use SymSvel\Module\Mails\Entity\MailCustomizationRecord;
use SymSvel\Module\Mails\Mail\MailCustomization;
use SymSvel\Module\Mails\Repository\DoctrineMailCustomizationRepository;

final class MailCustomizationPersistenceTest extends TestCase
{
    private function entityManager(): EntityManager
    {
        $config = ORMSetup::createAttributeMetadataConfiguration([dirname(__DIR__, 2).'/src/Entity'], true);
        $config->enableNativeLazyObjects(true);

        return new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]), $config);
    }

    public function testMigrationAndPersistenceAcrossEntityManagerReloads(): void
    {
        $em = $this->entityManager();
        $connection = $em->getConnection();
        $schema = new Schema();
        $migration = $this->migration($em);
        $migration->up($schema);
        $this->addRevisionMigration($em, $schema);
        foreach ($schema->toSql($connection->getDatabasePlatform()) as $sql) {
            $connection->executeStatement($sql);
        }

        $store = new DoctrineMailCustomizationRepository($em);
        $id = 'auth.bo.password_reset';
        self::assertNull($store->find($id, 'fr'));
        $store->save($id, 'fr', new MailCustomization('Bonjour', '<p>Bonjour</p>'));
        $store->save($id, 'en', new MailCustomization('Hello', null, 'Plain text'));
        $store->save('auth.app.password_reset', 'fr', new MailCustomization('Other'));
        $em->clear();

        self::assertEquals(new MailCustomization('Bonjour', '<p>Bonjour</p>'), $store->find($id, 'fr'));
        self::assertEquals(new MailCustomization('Hello', null, 'Plain text'), $store->find($id, 'en'));
        $store->save($id, 'fr', new MailCustomization(null, '', 'Été'));
        $em->clear();
        self::assertEquals(new MailCustomization(null, '', 'Été'), $store->find($id, 'fr'));
        $store->save($id, 'fr', new MailCustomization());
        $em->clear();
        self::assertNull($store->find($id, 'fr'));
        self::assertNotNull($store->find($id, 'en'));
        self::assertNotNull($store->find('auth.app.password_reset', 'fr'));
        $store->delete($id, 'en');
        $store->delete($id, 'en');
        $em->clear();
        self::assertNull($store->find($id, 'en'));
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM symsvel_mails_customizations'));
        $migration->down($schema);
        self::assertFalse($schema->hasTable('symsvel_mails_customizations'));
    }

    public function testMigrationSchemaMatchesOrmAndCompilesForFourPlatforms(): void
    {
        $em = $this->entityManager();
        $schema = new Schema();
        $this->migration($em)->up($schema);
        $this->addRevisionMigration($em, $schema);
        $mapped = (new SchemaTool($em))->getSchemaFromMetadata([$em->getClassMetadata(MailCustomizationRecord::class)]);
        $table = $schema->getTable('symsvel_mails_customizations');
        $orm = $mapped->getTable('symsvel_mails_customizations');
        self::assertSame($table->getPrimaryKey()->getColumns(), $orm->getPrimaryKey()->getColumns());
        foreach ($table->getColumns() as $column) {
            $other = $orm->getColumn($column->getName());
            self::assertSame($column->getType()::class, $other->getType()::class);
            self::assertSame($column->getNotnull(), $other->getNotnull());
            self::assertSame($column->getLength(), $other->getLength());
        }
        foreach ([new PostgreSQLPlatform(), new MySQLPlatform(), new MariaDBPlatform(), new SQLitePlatform()] as $platform) {
            self::assertNotEmpty($schema->toSql($platform));
        }
    }

    public function testRejectsMalformedStorageIdentity(): void
    {
        $store = new DoctrineMailCustomizationRepository($this->entityManager());
        $this->expectException(\InvalidArgumentException::class);
        $store->find('auth.bo.password_reset', '../fr');
    }

    private function addRevisionMigration(EntityManager $em, Schema $schema): void
    {
        require_once dirname(__DIR__, 3).'/Migration/Version20261202081500.php';
        require_once dirname(__DIR__, 3).'/Migration/Version20261202095000.php';
        (new \DoctrineMigrations\Version20261202081500($em->getConnection(), new NullLogger()))->up($schema);
        (new \DoctrineMigrations\Version20261202095000($em->getConnection(), new NullLogger()))->up($schema);
    }

    private function migration(EntityManager $em): AbstractMigration
    {
        require_once dirname(__DIR__, 3).'/Migration/Version20261202072000.php';

        return new \DoctrineMigrations\Version20261202072000($em->getConnection(), new NullLogger());
    }
}
