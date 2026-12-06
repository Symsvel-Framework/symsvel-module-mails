<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Repository;

use Doctrine\ORM\EntityManagerInterface;
use SymSvel\Module\Mails\Entity\AppMailOwner;
use SymSvel\Module\Mails\Mail\AppSmtpConfiguration;
use SymSvel\Module\Mails\Mail\AppProviderConfiguration;
use SymSvel\Module\Mails\Mail\AppSmtpUnreadable;
use SymSvel\Module\Settings\Service\SettingSecretCipher;

/** Encrypted owner-bound envelope; no plaintext configuration in the database. */
final readonly class AppMailTransportRepository
{
    private const TABLE = 'symsvel_mails_app_transports';

    public function __construct(private EntityManagerInterface $entityManager, private SettingSecretCipher $cipher) {}

    /** @return array{value: AppSmtpConfiguration|AppProviderConfiguration|null, revision: ?string} Internal only. */
    public function configuration(int $ownerId): array
    {
        $row = $this->entityManager->getConnection()->fetchAssociative(
            'SELECT configuration, revision FROM '.self::TABLE.' WHERE owner_id = ?',
            [AppMailOwner::id($ownerId)],
        );
        if ($row === false) {
            return ['value' => null, 'revision' => null];
        }
        try {
            $data = json_decode($this->cipher->decrypt($row['configuration']), true, 8, JSON_THROW_ON_ERROR);
            if (is_array($data) && array_keys($data) === ['purpose', 'owner', 'provider', 'parameters']
                && $data['purpose'] === 'symsvel.mails.app.provider.v1' && $data['owner'] === $ownerId
                && is_string($data['provider']) && is_array($data['parameters'])) {
                $value = new AppProviderConfiguration($data['provider'], $data['parameters']);
                return ['value' => $value, 'revision' => $row['revision']];
            }
            if (!is_array($data) || array_keys($data) !== ['purpose', 'owner', 'host', 'port', 'username', 'password']
                || $data['purpose'] !== 'symsvel.mails.app.smtp.v1' || $data['owner'] !== $ownerId
                || !is_string($data['host']) || !is_int($data['port'])
                || !is_string($data['username']) || !is_string($data['password'])) {
                throw new \RuntimeException('Invalid SMTP envelope.');
            }
            $value = new AppSmtpConfiguration($data['host'], $data['port'], $data['username'], $data['password']);
        } catch (\RuntimeException|\InvalidArgumentException|\JsonException) {
            // Do not expose ciphertext, decrypted data, or the underlying exception.
            throw new AppSmtpUnreadable($row['revision']);
        }
        return ['value' => $value, 'revision' => $row['revision']];
    }

    /** Explicit projection: no password, ciphertext, or arbitrary object serialization. */
    public function summary(int $ownerId): array
    {
        try {
            $snapshot = $this->configuration($ownerId);
        } catch (AppSmtpUnreadable $e) {
            return ['configuration' => null, 'revision' => $e->revision, 'unreadable' => true];
        }
        $value = $snapshot['value'];
        return [
            'configuration' => $value === null ? null : ($value instanceof AppProviderConfiguration
                ? ['provider' => $value->provider]
                : ['host' => $value->host, 'port' => $value->port, 'username' => $value->username, 'hasPassword' => true]),
            'revision' => $snapshot['revision'],
            'unreadable' => false,
        ];
    }

    /** Qualification is tied to both current revisions; not an activation flag. */
    public function testedSenderRevision(int $ownerId): ?string
    {
        $value = $this->entityManager->getConnection()->fetchOne(
            'SELECT tested_sender_revision FROM '.self::TABLE.' WHERE owner_id = ?',
            [AppMailOwner::id($ownerId)],
        );
        return is_string($value) ? $value : null;
    }

    public function activeSenderRevision(int $ownerId): ?string
    {
        $value = $this->entityManager->getConnection()->fetchOne(
            'SELECT active_sender_revision FROM '.self::TABLE.' WHERE owner_id = ?',
            [AppMailOwner::id($ownerId)],
        );
        return is_string($value) ? $value : null;
    }

    /** The caller must validate current sender and qualification under the owner lock. */
    public function select(int $ownerId, string $revision, ?string $senderRevision): string
    {
        $db = $this->entityManager->getConnection();
        if (!$db->isTransactionActive()) {
            throw new \LogicException('SMTP selection requires an active transaction.');
        }
        $next = bin2hex(random_bytes(16));
        $criteria = ['owner_id' => AppMailOwner::id($ownerId), 'revision' => $revision];
        if ($senderRevision !== null) {
            $criteria['tested_sender_revision'] = $senderRevision;
        }
        if ($db->update(self::TABLE, ['active_sender_revision' => $senderRevision, 'revision' => $next], $criteria) !== 1) {
            throw new \SymSvel\Module\Mails\Mail\MailRevisionConflict();
        }
        return $next;
    }

    public function recordTest(int $ownerId, string $revision, string $senderRevision): string
    {
        $db = $this->entityManager->getConnection();
        if (!$db->isTransactionActive()) {
            throw new \LogicException('SMTP qualification requires an active transaction.');
        }
        $next = bin2hex(random_bytes(16));
        if ($db->update(self::TABLE, ['tested_sender_revision' => $senderRevision, 'active_sender_revision' => null, 'revision' => $next],
            ['owner_id' => AppMailOwner::id($ownerId), 'revision' => $revision]) !== 1) {
            throw new \SymSvel\Module\Mails\Mail\MailRevisionConflict();
        }
        return $next;
    }

    public function replace(int $ownerId, ?string $revision, #[\SensitiveParameter] AppSmtpConfiguration|AppProviderConfiguration|null $value): void
    {
        $key = ['owner_id' => AppMailOwner::id($ownerId)];
        $connection = $this->entityManager->getConnection();
        if (!$connection->isTransactionActive()) {
            throw new \LogicException('App transport writes require an active transaction.');
        }
        $values = $value === null ? null : [
            'tested_sender_revision' => null,
            'active_sender_revision' => null,
            'configuration' => $this->cipher->encrypt(json_encode($value instanceof AppProviderConfiguration ? [
                'purpose' => 'symsvel.mails.app.provider.v1',
                'owner' => $ownerId,
                'provider' => $value->provider,
                'parameters' => $value->parameters(),
            ] : [
                'purpose' => 'symsvel.mails.app.smtp.v1',
                'owner' => $ownerId,
                'host' => $value->host,
                'port' => $value->port,
                'username' => $value->username,
                'password' => $value->password(),
            ], JSON_THROW_ON_ERROR)),
        ];
        ConditionalMailWrite::replaceInTransaction($connection, self::TABLE, $key, $revision, $values);
    }
}
