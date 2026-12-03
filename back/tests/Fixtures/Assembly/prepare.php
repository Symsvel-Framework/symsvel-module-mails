<?php

declare(strict_types=1);

// All edits are confined to the exported CI workspace, not the repositories.
$target = realpath($argv[1] ?? '');
$sources = realpath($argv[2] ?? '');
if ($target === false || $sources === false || dirname($target) !== dirname($sources)
    || basename($target) !== 'backend' || basename($sources) !== 'sources'
    || is_dir($target.'/vendor') || is_file($target.'/composer.lock')) {
    throw new RuntimeException('Fresh isolated assembly required.');
}
$manifest = json_decode(file_get_contents($target.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
foreach (['mails', 'auth', 'users', 'settings'] as $slug) {
    $package = 'symsvel-framework/module-'.$slug;
    $path = $sources.'/'.$slug;
    $file = $path.'/composer.json';
    $source = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    if ($source['name'] !== $package || ($manifest['require'][$package] ?? null) !== 'dev-dev') {
        throw new RuntimeException('Unexpected native package '.$package);
    }
    // Use exported module manifests unchanged; only the disposable root receives path repositories.
    array_unshift($manifest['repositories'], [
        'type' => 'path', 'url' => $path,
        'options' => ['symlink' => true, 'versions' => [$package => 'dev-dev']],
    ]);
}
$manifest['config']['allow-plugins'] = ['symfony/runtime' => true, '*' => false];
file_put_contents($target.'/composer.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
