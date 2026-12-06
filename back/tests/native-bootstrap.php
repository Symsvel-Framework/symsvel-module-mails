<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);
$loader = require $root.'/vendor/autoload.php';
foreach (['Auth' => 'auth', 'Users' => 'users', 'Gdpr' => 'gdpr', 'Admins' => 'admins'] as $namespace => $directory) {
    $path = $root.'/.native-contracts/'.$directory.'/back/src';
    if (!is_dir($path)) {
        throw new RuntimeException('Missing native contract checkout: '.$directory);
    }
    $loader->addPsr4('SymSvel\\Module\\'.$namespace.'\\', $path, true);
}
