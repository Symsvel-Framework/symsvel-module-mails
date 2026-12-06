<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Repository;

use Doctrine\DBAL\Connection;
use SymSvel\Module\Mails\Entity\AppMailOwner;
use SymSvel\Module\Mails\Mail\AppMailSenderChallenge;
use SymSvel\Module\Mails\Mail\MailRevisionConflict;

/**
 * Address proof, separate from login identity and transport authorization.
 * Issue and consume only inside AppMailWriteGuard, after quota enforcement.
 */
final readonly class AppMailSenderVerification
{
    private const TABLE = 'symsvel_mails_app_senders';

    public function __construct(private Connection $db) {}

    /** One outstanding proof request per owner. The raw secret is never persisted. */
    public function issue(int $ownerId, string $revision, \DateTimeImmutable $now): AppMailSenderChallenge
    {
        $this->requireTransaction();
        AppMailOwner::id($ownerId);
        if (!preg_match('/^[a-f0-9]{32}$/D', $revision)) {
            throw new \InvalidArgumentException('Invalid mail revision.');
        }
        $email = $this->db->fetchOne(
            'SELECT email FROM '.self::TABLE.' WHERE owner_id = ? AND revision = ?',
            [$ownerId, $revision],
        );
        if ($email === false) {
            throw new MailRevisionConflict();
        }
        if (!is_string($email) || filter_var($email, FILTER_VALIDATE_EMAIL) === false
            || str_ends_with(strtolower($email), '@example.invalid')) {
            throw new \InvalidArgumentException('Sender address is unavailable for verification.');
        }
        $raw = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $expires = $now->modify('+30 minutes');
        $changed = $this->db->update(self::TABLE, [
            'verification_token_hash' => hash('sha256', $raw),
            'verification_expires_at' => self::stamp($expires),
            'revision' => bin2hex(random_bytes(16)),
        ], ['owner_id' => $ownerId, 'revision' => $revision, 'email' => $email]);
        if ($changed !== 1) {
            throw new MailRevisionConflict();
        }
        return new AppMailSenderChallenge($email, $raw, $expires);
    }

    /** Consume only for the authenticated owner and still-current sender draft. */
    public function consume(int $ownerId, #[\SensitiveParameter] string $raw, \DateTimeImmutable $now): bool
    {
        $this->requireTransaction();
        AppMailOwner::id($ownerId);
        if (!preg_match('/^[A-Za-z0-9_-]{43}$/D', $raw)) {
            return false;
        }
        $stamp = self::stamp($now);
        return $this->db->executeStatement(
            'UPDATE '.self::TABLE.' SET verified_at = ?, verification_token_hash = NULL, verification_expires_at = NULL, revision = ?'
            .' WHERE owner_id = ? AND email IS NOT NULL AND verification_token_hash = ? AND verification_expires_at > ?',
            [$stamp, bin2hex(random_bytes(16)), $ownerId, hash('sha256', $raw), $stamp],
        ) === 1;
    }

    /** Current exact address proof, not authorization to send. */
    public function isVerified(int $ownerId, string $email): bool
    {
        $row = $this->db->fetchAssociative(
            'SELECT email, verified_at FROM '.self::TABLE.' WHERE owner_id = ?',
            [AppMailOwner::id($ownerId)],
        );
        return $row !== false && $row['verified_at'] !== null && $row['email'] === $email;
    }

    private function requireTransaction(): void
    {
        if (!$this->db->isTransactionActive()) {
            throw new \LogicException('Sender verification requires the guarded App transaction.');
        }
    }

    private static function stamp(\DateTimeImmutable $date): string
    {
        return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }
}
