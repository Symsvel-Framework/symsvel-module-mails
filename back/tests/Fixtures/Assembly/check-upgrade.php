<?php

declare(strict_types=1);

use Doctrine\DBAL\DriverManager;
use SymSvel\Module\Documents\DocumentService;
use SymSvel\Module\Documents\DocumentVisibility;
use SymSvel\Module\Documents\Persistence\DocumentRepository;
use SymSvel\Module\Documents\Storage\LocalStorageOperator;
use SymSvel\Module\Documents\Storage\StorageUrlResolver;
use SymSvel\Module\Documents\UploadPolicy;
use SymSvel\Tooling\Module\ModuleMigrationRegistry;

$backend = realpath($argv[1] ?? '');
$phase = $argv[2] ?? '';
if (getenv('GITHUB_ACTIONS') !== 'true' || $backend === false
    || basename($backend) !== 'backend' || !in_array($phase, ['before', 'after'], true)
    || getenv('DATABASE_URL') !== 'sqlite:///'.$backend.'/var/qualification.sqlite'
    || !is_file($backend.'/var/qualification.sqlite')
    || is_link($backend.'/vendor/symsvel-framework/module-users')
    || !is_dir(dirname($backend).'/sources/users')) {
    throw new RuntimeException('Isolated mirrored Users upgrade fixture required.');
}
require $backend.'/vendor/autoload.php';
$workspace = dirname($backend);
$state = $workspace.'/upgrade-evidence.json';
$db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $backend.'/var/qualification.sqlite']);
$db->executeStatement('PRAGMA foreign_keys = ON');
$documents = new DocumentService(new DocumentRepository($db), new LocalStorageOperator($workspace.'/storage'), new StorageUrlResolver('https://qualification.test/media'));
$registry = new ModuleMigrationRegistry();
$version = 'users/Version20261203160000.php';
function verify(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}
try {
    $tables = $db->createSchemaManager()->listTableNames();
    $receipts = $registry->read($workspace);
    $bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScLttAAAAABJRU5ErkJggg==', true);
    if ($phase === 'before') {
        verify(!isset($receipts[$version]) && !in_array('symsvel_user_avatars', $tables, true)
            && !in_array('symsvel_user_avatar_operations', $tables, true), 'Baseline already contains avatars.');
        verify(!class_exists(\SymSvel\Module\Users\Controller\UserAvatarController::class), 'Baseline installed new controller.');
        verify(!is_file($state), 'Upgrade evidence already exists.');
        $db->insert('symsvel_users', ['id' => 91, 'email' => 'existing@qualification.test',
            'password_hash' => password_hash('Qualification-Only-2026!', PASSWORD_ARGON2ID), 'enabled' => 1,
            'created_at' => '2026-12-01 00:00:00', 'email_verified_at' => '2026-12-01 00:00:00']);
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, $bytes);
        rewind($stream);
        try {
            $document = $documents->store($stream, 'existing.png', DocumentVisibility::PRIVATE,
                new UploadPolicy(2097152, ['image/png' => 'png']), 'qualification/upgrade');
        } finally {
            fclose($stream);
        }
        $evidence = [
            'receipts' => $receipts,
            'user' => $db->fetchAssociative('SELECT * FROM symsvel_users WHERE id = 91'),
            'document' => $db->fetchAssociative('SELECT * FROM symsvel_documents WHERE id = ?', [$document->id]),
            'id' => $document->id,
        ];
        verify(file_put_contents($state, json_encode($evidence, JSON_THROW_ON_ERROR)) !== false, 'Evidence write failed.');
        echo "Pre-avatar Users baseline, existing account and real private document recorded.\n";
    } else {
        $evidence = json_decode(file_get_contents($state), true, 512, JSON_THROW_ON_ERROR);
        verify(in_array('symsvel_user_avatars', $tables, true) && in_array('symsvel_user_avatar_operations', $tables, true), 'Avatar migration not applied.');
        verify(class_exists(\SymSvel\Module\Users\Controller\UserAvatarController::class), 'New controller not installed.');
        verify(isset($receipts[$version]), 'Avatar migration receipt missing.');
        foreach ($evidence['receipts'] as $key => $receipt) {
            verify(($receipts[$key] ?? null) === $receipt, 'Existing migration receipt changed: '.$key);
        }
        verify(!file_exists($workspace.'/.symsvel/migration-recovery.json'), 'Unexpected pending recovery journal.');
        verify($db->fetchAssociative('SELECT * FROM symsvel_users WHERE id = 91') === $evidence['user'], 'Existing account changed.');
        verify($db->fetchAssociative('SELECT * FROM symsvel_documents WHERE id = ?', [$evidence['id']]) === $evidence['document'], 'Existing document metadata changed.');
        $stream = $documents->openRead($evidence['id']);
        try {
            verify(stream_get_contents($stream) === $bytes, 'Existing private document bytes changed.');
        } finally {
            fclose($stream);
        }
        verify((int) $db->fetchOne('SELECT COUNT(*) FROM symsvel_user_avatars') === 0, 'Unexpected initial avatar relation.');
        verify((int) $db->fetchOne('SELECT COUNT(*) FROM symsvel_user_avatar_operations') === 0, 'Unexpected initial avatar intent.');
        // Remove the independent test document through its owning service
        // before running the existing real HTTP cleanup assertions.
        verify($documents->delete($evidence['id']), 'Independent document cleanup failed.');
        echo "Native Composer update applied avatar migration; existing receipts, account and private document preserved.\n";
    }
} finally {
    $db->close();
}
