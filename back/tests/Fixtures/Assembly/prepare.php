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
$upgrade = ($argv[3] ?? '') === 'upgrade';
$modules = ['mails', 'auth', 'users', 'settings'];
if (is_file($sources.'/brevo/composer.json')) {
    $modules[] = 'brevo';
    $manifest['require']['symsvel-framework/module-brevo'] = 'dev-dev';
}
foreach ($modules as $slug) {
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
        'options' => ['symlink' => !($upgrade && $slug === 'users'), 'versions' => [$package => 'dev-dev']],
    ]);
}
$manifest['config']['allow-plugins'] = ['symfony/runtime' => true, '*' => false];
if ($upgrade) {
    // Flex is deliberately disabled in this fixture. Keep the native
    // precache/sync hooks and use the equivalent cache clear without Flex's
    // symfony-cmd interpreter.
    $manifest['scripts']['post-update-cmd'] = array_map(
        static fn (string $command): string => $command === '@auto-scripts'
            ? '@php bin/console cache:clear --no-interaction' : $command,
        $manifest['scripts']['post-update-cmd'],
    );
    $manifest['config']['bump-after-update'] = false;
}
file_put_contents($target.'/composer.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
