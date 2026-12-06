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
use SymSvel\Module\Mails\Entity\MailAppearanceRecord;
use SymSvel\Module\Mails\Mail\MailAppearance;
use SymSvel\Module\Mails\Repository\DoctrineMailAppearanceRepository;

final class MailAppearancePersistenceTest extends TestCase
{
    public function testMigrationMappingAndLocaleIsolation(): void
    {
        $config = ORMSetup::createAttributeMetadataConfiguration([dirname(__DIR__, 2).'/src/Entity'], true);
        $config->enableNativeLazyObjects(true);
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $em = new EntityManager($connection, $config);
        require_once dirname(__DIR__, 3).'/Migration/Version20261202081500.php';
        $migration = new \DoctrineMigrations\Version20261202081500($connection, new NullLogger());
        $schema = new Schema();
        $migration->up($schema);
        require_once dirname(__DIR__, 3).'/Migration/Version20261202072000.php';
        require_once dirname(__DIR__, 3).'/Migration/Version20261202095000.php';
        (new \DoctrineMigrations\Version20261202072000($connection, new NullLogger()))->up($schema);
        (new \DoctrineMigrations\Version20261202095000($connection, new NullLogger()))->up($schema);
        $table = $schema->getTable('symsvel_mails_appearance');
        $orm = (new SchemaTool($em))->getSchemaFromMetadata([$em->getClassMetadata(MailAppearanceRecord::class)])->getTable('symsvel_mails_appearance');
        self::assertSame($table->getPrimaryKey()->getColumns(), $orm->getPrimaryKey()->getColumns());
        foreach ($table->getColumns() as $column) {
            $mapped = $orm->getColumn($column->getName());
            self::assertSame($column->getType()::class, $mapped->getType()::class);
            self::assertSame($column->getLength(), $mapped->getLength());
            self::assertSame($column->getNotnull(), $mapped->getNotnull());
        }
        foreach ([new PostgreSQLPlatform(), new MySQLPlatform(), new MariaDBPlatform(), new SQLitePlatform()] as $platform) {
            self::assertNotEmpty($schema->toSql($platform));
        }
        foreach ($schema->toSql($connection->getDatabasePlatform()) as $sql) {
            $connection->executeStatement($sql);
        }

        $store = new DoctrineMailAppearanceRepository($em);
        $fr = new MailAppearance('<p>Été</p>', 'Été', '<p>Fin</p>', 'Fin', 'https://example.test/logo.png', 'Logo', '#123456', '#FFFFFF');
        $en = new MailAppearance(headerHtml: '<p>Brand</p>', headerText: 'Brand');
        $store->save('fr', $fr);
        $store->save('en', $en);
        $em->clear();
        self::assertEquals($fr, $store->find('fr'));
        self::assertEquals($en, $store->find('en'));
        $store->save('fr', new MailAppearance(accentColor: '#AABBCC'));
        $em->clear();
        self::assertEquals(new MailAppearance(accentColor: '#AABBCC'), $store->find('fr'));
        $store->save('fr', new MailAppearance());
        $store->delete('fr');
        $em->clear();
        self::assertNull($store->find('fr'));
        self::assertEquals($en, $store->find('en'));
        $migration->down($schema);
        self::assertFalse($schema->hasTable('symsvel_mails_appearance'));
    }
}
