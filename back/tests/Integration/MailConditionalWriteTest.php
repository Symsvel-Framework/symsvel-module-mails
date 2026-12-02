<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Tests\Integration;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use SymSvel\Module\Mails\Mail\MailAppearance;
use SymSvel\Module\Mails\Mail\MailCustomization;
use SymSvel\Module\Mails\Mail\MailRevisionConflict;
use SymSvel\Module\Mails\Repository\DoctrineMailAppearanceRepository;
use SymSvel\Module\Mails\Repository\DoctrineMailCustomizationRepository;

final class MailConditionalWriteTest extends TestCase
{
    public function testTwoConnectionsRejectStaleCreateUpdateAndReset(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'mails-cas-');
        self::assertIsString($file);
        $a = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $file]);
        $b = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $file]);
        try {
            $schema = new Schema();
            foreach (['20261202072000', '20261202081500', '20261202095000'] as $version) {
                require_once dirname(__DIR__, 3).'/Migration/Version'.$version.'.php';
                $class = 'DoctrineMigrations\\Version'.$version;
                (new $class($a, new NullLogger()))->up($schema);
            }
            foreach ($schema->toSql($a->getDatabasePlatform()) as $sql) {
                $a->executeStatement($sql);
            }
            $config = ORMSetup::createAttributeMetadataConfiguration([dirname(__DIR__, 2).'/src/Entity'], true);
            $config->enableNativeLazyObjects(true);
            $emA = new EntityManager($a, $config);
            $emB = new EntityManager($b, $config);
            $one = new DoctrineMailCustomizationRepository($emA);
            $two = new DoctrineMailCustomizationRepository($emB);
            $id = 'auth.bo.password_reset';
            self::assertNull($one->snapshot($id, 'en')['revision']);
            self::assertNull($two->snapshot($id, 'en')['revision']);
            $one->replaceIfCurrent($id, 'en', null, new MailCustomization('First'));
            $this->conflict(fn () => $two->replaceIfCurrent($id, 'en', null, new MailCustomization('Stale create')));
            $stale = $two->snapshot($id, 'en')['revision'];
            self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/D', $stale);
            $one->replaceIfCurrent($id, 'en', $stale, new MailCustomization('Second', text: 'Keep'));
            $this->conflict(fn () => $two->replaceIfCurrent($id, 'en', $stale, new MailCustomization('Stale update')));
            $this->conflict(fn () => $two->replaceIfCurrent($id, 'en', $stale, new MailCustomization()));
            self::assertEquals(new MailCustomization('Second', text: 'Keep'), $two->find($id, 'en'));
            $revision = $two->snapshot($id, 'en')['revision'];
            $two->replaceIfCurrent($id, 'en', $revision, new MailCustomization());
            $this->conflict(fn () => $one->replaceIfCurrent($id, 'en', $revision, new MailCustomization('Stale restore')));
            self::assertNull($one->find($id, 'en'));

            $lookA = new DoctrineMailAppearanceRepository($emA);
            $lookB = new DoctrineMailAppearanceRepository($emB);
            $lookA->replaceIfCurrent('fr', null, new MailAppearance(accentColor: '#112233'));
            $this->conflict(fn () => $lookB->replaceIfCurrent('fr', null, new MailAppearance(accentColor: '#223344')));
            $revision = $lookB->snapshot('fr')['revision'];
            $lookA->replaceIfCurrent('fr', $revision, new MailAppearance(accentColor: '#334455'));
            $this->conflict(fn () => $lookB->replaceIfCurrent('fr', $revision, new MailAppearance()));
            self::assertSame('#334455', $lookB->find('fr')?->accentColor);
            $lookB->replaceIfCurrent('fr', $lookB->snapshot('fr')['revision'], new MailAppearance());
            self::assertNull($lookA->find('fr'));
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
}
