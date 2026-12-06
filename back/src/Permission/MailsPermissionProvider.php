<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Permission;

use SymSvel\Module\Acls\Permission\PermissionDefinition;
use SymSvel\Module\Acls\Permission\PermissionProviderInterface;

final class MailsPermissionProvider implements PermissionProviderInterface
{
    public const ACTIONS = ['list', 'appearance:edit', 'templates:edit', 'templates:reset', 'test:send'];

    public function permissions(): iterable
    {
        foreach (self::ACTIONS as $action) {
            // The ACL catalogue currently stores a single module-owned label.
            // Use a stable key, resolved by the native translation catalogue at presentation time.
            yield new PermissionDefinition('mails', $action, 'bo.mails.permissions.'.str_replace(':', '_', $action));
        }
    }
}
