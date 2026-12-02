<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Entity;

/** Native App identity only; no BO or arbitrary tenant namespace. */
final class AppMailOwner
{
    public static function id(int $id): int
    {
        if ($id < 1) {
            throw new \InvalidArgumentException('Invalid App mail owner.');
        }

        return $id;
    }
}
