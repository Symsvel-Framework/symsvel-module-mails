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
     * @param array<string, string> $key
     * @param array<string, string|null>|null $values Null removes the override.
     */
    public static function replace(Connection $connection, string $table, array $key, ?string $revision, ?array $values): void
    {
        if ($revision !== null && !preg_match('/^[a-f0-9]{32}$/D', $revision)) {
            throw new \InvalidArgumentException('Invalid mail revision.');
        }
        // PostgreSQL would invalidate an outer transaction after a duplicate insert.
        // Own the write boundary rather than swallowing that failure inside a caller transaction.
        if ($connection->isTransactionActive()) {
            throw new \LogicException('Mail conditional writes require an independent transaction boundary.');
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
