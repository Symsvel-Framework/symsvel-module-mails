<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Repository;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use SymSvel\Module\Mails\Mail\MailRevisionConflict;

/** Internal DBAL compare-and-swap; table and column names are repository constants. */
final class ConditionalMailWrite
{
    /**
     * @param array<string, int|string> $key
     * @param array<string, string|null>|null $values Null removes the override.
     */
    public static function replace(Connection $connection, string $table, array $key, ?string $revision, ?array $values): void
    {
        if ($connection->isTransactionActive()) {
            throw new \LogicException('Mail conditional writes require an independent transaction boundary.');
        }
        self::write($connection, $table, $key, $revision, $values);
    }

    /**
     * App owner/settings locks are held by the caller. A failed CAS must escape
     * the callback so that the enclosing transaction is rolled back, including
     * PostgreSQL duplicate-key failures. Never continue a failed transaction.
     */
    public static function replaceInTransaction(Connection $connection, string $table, array $key, ?string $revision, ?array $values): void
    {
        if (!$connection->isTransactionActive()) {
            throw new \LogicException('App mail conditional writes require an active transaction.');
        }
        self::write($connection, $table, $key, $revision, $values);
    }

    private static function write(Connection $connection, string $table, array $key, ?string $revision, ?array $values): void
    {
        if ($revision !== null && !preg_match('/^[a-f0-9]{32}$/D', $revision)) {
            throw new \InvalidArgumentException('Invalid mail revision.');
        }
        if ($revision === null) {
            if ($values === null) {
                // An absent-to-absent operation never deletes a concurrently created row.
                $where = implode(' AND ', array_map(static fn (string $column): string => $column.' = ?', array_keys($key)));
                if ($connection->fetchOne('SELECT 1 FROM '.$table.' WHERE '.$where, array_values($key)) !== false) {
                    throw new MailRevisionConflict();
                }

                return;
            }
            try {
                $connection->insert($table, $key + $values + ['revision' => bin2hex(random_bytes(16))]);
            } catch (UniqueConstraintViolationException) {
                throw new MailRevisionConflict();
            }

            return;
        }

        $criteria = $key + ['revision' => $revision];
        $changed = $values === null
            ? $connection->delete($table, $criteria)
            : $connection->update($table, $values + ['revision' => bin2hex(random_bytes(16))], $criteria);
        if ((int) $changed !== 1) {
            throw new MailRevisionConflict();
        }
    }
}
