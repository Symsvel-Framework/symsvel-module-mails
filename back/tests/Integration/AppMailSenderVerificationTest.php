<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Tests\Integration;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use SymSvel\Module\Mails\Mail\AppMailSenderDraft;
use SymSvel\Module\Mails\Mail\MailRevisionConflict;
use SymSvel\Module\Mails\Repository\AppMailPreferencesRepository;
use SymSvel\Module\Mails\Repository\AppMailSenderVerification;

final class AppMailSenderVerificationTest extends TestCase
{
    private function fixture(): array
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $config = ORMSetup::createAttributeMetadataConfiguration([dirname(__DIR__, 2).'/src/Entity'], true);
        $config->enableNativeLazyObjects(true);
        $em = new EntityManager($db, $config);
        $schema = new Schema();
        foreach (['20261202104500', '20261202113000', '20261202162000', '20261202182000', '20261202184000'] as $version) {
            require_once dirname(__DIR__, 3).'/Migration/Version'.$version.'.php';
            $class = 'DoctrineMigrations\\Version'.$version;
            (new $class($db, new NullLogger()))->up($schema);
        }
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) $db->executeStatement($sql);
        return [$db, new AppMailPreferencesRepository($em), new AppMailSenderVerification($db)];
    }

    public function testOneTimeProofIsScopedToCurrentOwnerAndAddress(): void
    {
        [$db, $repo, $proof] = $this->fixture();
        $now = new \DateTimeImmutable('2026-12-02T10:00:00Z');
        $email = 'owner@example.test';
        foreach ([7, 8] as $id) {
            $db->transactional(fn () => $repo->replaceSender($id, null, new AppMailSenderDraft($email)));
        }
        $rev = $repo->sender(7)['revision'];
        $first = $db->transactional(fn () => $proof->issue(7, $rev, $now));
        $row = $db->fetchAssociative('SELECT * FROM symsvel_mails_app_senders WHERE owner_id = 7');
        self::assertSame(hash('sha256', $first->raw), $row['verification_token_hash']);
        self::assertNotContains($first->raw, array_values($row));
        self::assertSame($email, $first->email);
        self::assertFalse($proof->isVerified(7, $email));
        self::assertFalse($db->transactional(fn () => $proof->consume(8, $first->raw, $now)));
        try {
            $db->transactional(fn () => $proof->issue(7, $rev, $now));
            self::fail('Expected stale revision rejection.');
        } catch (MailRevisionConflict $e) {
            self::assertSame('revision_conflict', $e->getMessage());
        }
        $second = $db->transactional(fn () => $proof->issue(7, $repo->sender(7)['revision'], $now));
        self::assertFalse($db->transactional(fn () => $proof->consume(7, $first->raw, $now)));
        self::assertFalse($db->transactional(fn () => $proof->consume(7, $second->raw, $second->expiresAt)));
        $third = $db->transactional(fn () => $proof->issue(7, $repo->sender(7)['revision'], $now));
        self::assertTrue($db->transactional(fn () => $proof->consume(7, $third->raw, $now)));
        self::assertFalse($db->transactional(fn () => $proof->consume(7, $third->raw, $now)));
        self::assertTrue($proof->isVerified(7, $email));
        self::assertFalse($proof->isVerified(8, $email));
        self::assertFalse($proof->isVerified(7, 'other@example.test'));
        $db->transactional(fn () => $repo->replaceSender(7, $repo->sender(7)['revision'], new AppMailSenderDraft($email, 'New name')));
        self::assertTrue($proof->isVerified(7, $email));
        $pending = $db->transactional(fn () => $proof->issue(7, $repo->sender(7)['revision'], $now));
        $db->transactional(fn () => $repo->replaceSender(7, $repo->sender(7)['revision'], new AppMailSenderDraft('other@example.test')));
        self::assertFalse($proof->isVerified(7, $email));
        self::assertFalse($proof->isVerified(7, 'other@example.test'));
        $db->transactional(fn () => $repo->replaceSender(7, $repo->sender(7)['revision'], new AppMailSenderDraft($email)));
        self::assertFalse($db->transactional(fn () => $proof->consume(7, $pending->raw, $now)));
        self::assertFalse($proof->isVerified(7, $email));
        $final = $db->transactional(fn () => $proof->issue(7, $repo->sender(7)['revision'], $now));
        $db->transactional(fn () => $repo->deleteOwner(7));
        self::assertFalse($db->transactional(fn () => $proof->consume(7, $final->raw, $now)));
        self::assertNotNull($repo->sender(8)['value']);
    }

    public function testVerificationCannotStartOutsideTransaction(): void
    {
        [, , $proof] = $this->fixture();
        $this->expectException(\LogicException::class);
        $proof->issue(7, str_repeat('a', 32), new \DateTimeImmutable());
    }

    public function testProofIsRolledBackWithTheOwningTransaction(): void
    {
        [$db, $repo, $proof] = $this->fixture();
        $now = new \DateTimeImmutable();
        $db->transactional(fn () => $repo->replaceSender(7, null, new AppMailSenderDraft('owner@example.test')));
        $rev = $repo->sender(7)['revision'];
        $db->beginTransaction();
        $challenge = $proof->issue(7, $rev, $now);
        $db->rollBack();
        self::assertSame($rev, $repo->sender(7)['revision']);
        self::assertFalse($db->transactional(fn () => $proof->consume(7, $challenge->raw, $now)));
    }
}
