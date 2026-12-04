<?php

declare(strict_types=1);

use Doctrine\DBAL\DriverManager;
use SymSvel\Module\Auth\Token\DbalTokenStore;
use SymSvel\Module\Auth\Token\TokenFactory;
use SymSvel\Module\Auth\Token\TokenIssuer;
use SymSvel\Module\Auth\Token\TokenSubject;

$backend = realpath($argv[1] ?? '');
if ($backend === false || !is_link($backend.'/vendor/symsvel-framework/module-mails')
    || getenv('DATABASE_URL') !== 'sqlite:///'.$backend.'/var/qualification.sqlite'
    || !is_file($backend.'/var/qualification.sqlite')) {
    throw new RuntimeException('Isolated migrated Mails fixture required.');
}
require $backend.'/vendor/autoload.php';
$db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $backend.'/var/qualification.sqlite']);
function ensure(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}
function request(string $path, int $expected, string $method = 'GET', ?array $payload = null, ?string $token = null): array
{
    $headers = ['Accept: application/json', 'Origin: https://'.(str_starts_with($path, '/apibo/') ? 'bo' : 'app').'.qualification.test'];
    if ($payload !== null) $headers[] = 'Content-Type: application/json';
    if ($token !== null) $headers[] = 'Authorization: Bearer '.$token;
    $curl = curl_init('http://127.0.0.1:18766'.$path);
    curl_setopt_array($curl, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15]);
    if ($payload !== null) curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($payload, JSON_THROW_ON_ERROR));
    $body = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    ensure(is_string($body), $path.' transport failed');
    try {
        $json = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new RuntimeException($path.' returned non-JSON, status '.$status);
    }
    ensure(is_array($json), $path.' invalid response');
    ensure($status === $expected, $method.' '.$path.' status '.$status.' expected '.$expected.' code '.($json['error']['code'] ?? 'none'));
    return $json;
}
/** Real multipart and binary transport, not controller doubles. */
function avatarRequest(string $path, string $method, ?string $token, int $expected, ?string $file = null): array
{
    $headers = ['Accept: '.(str_ends_with($path, '/preview') ? 'image/png' : 'application/json'),
        'Origin: https://'.(str_starts_with($path, '/apibo/') ? 'bo' : 'app').'.qualification.test'];
    if ($token !== null) $headers[] = 'Authorization: Bearer '.$token;
    $curl = curl_init('http://127.0.0.1:18766'.$path);
    curl_setopt_array($curl, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15]);
    if ($file !== null) {
        curl_setopt($curl, CURLOPT_POSTFIELDS, ['file' => new CURLFile($file, 'image/png', 'avatar.png')]);
    }
    $body = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $type = (string) curl_getinfo($curl, CURLINFO_CONTENT_TYPE);
    ensure(is_string($body), 'Avatar HTTP transport failed.');
    ensure($status === $expected, $method.' '.$path.' status '.$status.' expected '.$expected);
    if ($status === 200 && str_ends_with($path, '/preview')) {
        ensure(str_starts_with($type, 'image/png'), 'Private avatar MIME incorrect.');
        return ['bytes' => $body];
    }
    return json_decode($body, true, 32, JSON_THROW_ON_ERROR);
}

try {
    request('/api/health', 200);
    $admin = (int) $db->fetchOne('SELECT id FROM symsvel_admins WHERE email = ?', ['dev@qualification.test']);
    ensure($admin > 0, 'Initial BO account missing.');
    foreach ([7, 8] as $id) {
        $db->insert('symsvel_users', ['id' => $id, 'email' => 'user'.$id.'@qualification.test',
            'password_hash' => password_hash('Qualification-Only-2026!', PASSWORD_ARGON2ID), 'enabled' => 1,
            'created_at' => '2026-12-01 00:00:00', 'email_verified_at' => '2026-12-01 00:00:00']);
    }
    $issuer = new TokenIssuer(new DbalTokenStore($db), new TokenFactory());
    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $bo = $issuer->issue(new TokenSubject('bo', $admin), $now)->access->raw;
    $app = $issuer->issue(new TokenSubject('app', 7), $now)->access->raw;
    $other = $issuer->issue(new TokenSubject('app', 8), $now)->access->raw;
    // The real production registry must reject all development-only values,
    // even if an old database still contains one.
    foreach (['mailpit', 'mailhog', 'smtp4dev', 'mailtrap'] as $developmentTransport) {
        request('/apibo/settings/mails.transport', 400, 'PUT', ['value' => $developmentTransport], $bo);
    }
    request('/apibo/settings/mails.transport', 200, 'PUT', ['value' => 'smtp'], $bo);
    $list = '/apibo/mails/templates';
    request($list, 401);
    request($list, 401, token: $app);
    $catalogue = request($list, 200, token: $bo);
    ensure($catalogue['testSendAvailable'] === true, 'Native BO recipient provider or ACL missing.');
    $templates = array_column($catalogue['data'], null, 'id');
    foreach (['auth.bo.password_reset', 'auth.app.password_reset', 'auth.bo.email_verification',
        'auth.app.email_verification', 'auth.bo.admin_invitation', 'auth.app.user_invitation'] as $id) {
        ensure(($templates[$id]['editable'] ?? false) === true, 'Missing editable Auth template '.$id);
        foreach (['fr', 'en'] as $locale) {
            $detail = request($list.'/'.$id.'/'.$locale, 200, token: $bo)['data'];
            ensure($detail['variables'][0]['kind'] === 'url', 'Action metadata missing.');
            $preview = request($list.'/'.$id.'/'.$locale.'/preview', 200, 'POST', ['subject' => null, 'html' => null, 'text' => null], $bo)['data'];
            ensure(str_contains($preview['html'], 'https://example.invalid/mail-preview'), 'Missing synthetic HTML action.');
            ensure(str_contains($preview['text'], 'https://example.invalid/mail-preview'), 'Missing synthetic text action.');
        }
    }
    ensure(($templates['gdpr.app.inactivity_notice']['editable'] ?? null) === false, 'Legal inactivity text must stay native.');
    $alertPath = '/apibo/mails/alerts';
    request($alertPath, 401);
    request($alertPath, 401, token: $app);
    ensure(request($alertPath, 200, token: $bo)['data'] === [], 'Unexpected initial Mails alert.');
    // Simulate an override invalidated by a later provider contract, not an accepted invalid PUT.
    $db->insert('symsvel_mails_customizations', [
        'template_id' => 'auth.bo.password_reset', 'locale' => 'en', 'subject' => null,
        'html' => null, 'text' => 'Obsolete draft', 'revision' => str_repeat('a', 32),
    ]);
    ensure(request($alertPath, 200, token: $bo)['data'] === [
        ['kind' => 'template', 'id' => 'auth.bo.password_reset', 'locale' => 'en'],
    ], 'Incompatible override missing from native alerts.');
    request($list.'/auth.bo.password_reset/en', 200, 'DELETE', ['revision' => str_repeat('a', 32)], $bo);
    ensure(request($alertPath, 200, token: $bo)['data'] === [], 'Restored override still alerts.');
    $path = $list.'/auth.bo.password_reset/en';
    request($path, 422, 'PUT', ['subject' => 'Test', 'html' => '<p>Missing action</p>', 'text' => null, 'revision' => null], $bo);
    $draft = ['subject' => 'Qualified reset', 'html' => null, 'text' => null, 'revision' => null];
    request($path, 200, 'PUT', $draft, $bo);
    $saved = request($path, 200, token: $bo)['data'];
    ensure($saved['customization']['subject'] === 'Qualified reset', 'BO override not persisted.');
    request($path, 409, 'PUT', $draft, $bo);
    request($path, 200, 'DELETE', ['revision' => $saved['revision']], $bo);
    ensure(request($path, 200, token: $bo)['data']['customization'] === null, 'BO reset failed.');

    $appList = '/api/mails/templates';
    request($appList, 401, token: $bo);
    request($appList, 403, token: $app);
    request('/apibo/settings/mails.app_customization_enabled', 200, 'PUT', ['value' => true], $bo);
    $allowed = request($appList, 200, token: $app);
    ensure(array_column($allowed['data'], 'id') === ['qualification.notice'], 'App catalogue escaped owner authorization.');
    request($appList, 403, token: $other);
    request('/api/mails/sender', 403, token: $other);
    request($appList.'/auth.bo.password_reset/en', 404, token: $app);
    $appPath = $appList.'/qualification.notice/en';
    request($appPath, 200, 'PUT', ['subject' => 'Personal subject', 'html' => null, 'text' => null, 'revision' => null], $app);
    $detail = request($appPath, 200, token: $app)['data'];
    ensure($detail['customization']['subject'] === 'Personal subject', 'App override missing.');
    request($appPath, 403, token: $other);
    request($appPath, 200, 'DELETE', ['revision' => $detail['revision']], $app);
    request('/api/mails/transport', 403, token: $app);
    request('/apibo/settings/mails.app_custom_transport_enabled', 200, 'PUT', ['value' => true], $bo);
    $providers = request('/api/mails/transport/providers?locale=fr', 200, token: $app)['data'];
    foreach (['mailpit', 'mailhog', 'smtp4dev', 'mailtrap'] as $devTransport) {
        ensure(!in_array($devTransport, array_column($providers, 'id'), true), 'Development provider visible in production.');
        request('/api/mails/transport/provider', 409, 'PUT', ['provider' => $devTransport, 'parameters' => [], 'revision' => null], $app);
    }
    $smtp = request('/api/mails/transport', 200, token: $app)['data'];
    ensure($smtp['configuration'] === null && $smtp['active'] === false, 'Unexpected SMTP default.');
    $transportOnly = request($appList, 200, token: $other);
    ensure($transportOnly['data'] === [] && $transportOnly['appearanceLocales'] === []
        && $transportOnly['customTransportEnabled'] === true, 'Transport-only catalogue leaked content access.');
    $otherSender = request('/api/mails/sender', 200, token: $other)['data'];
    ensure($otherSender['customization'] === null, 'Unexpected inherited sender default.');
    $otherSmtp = request('/api/mails/transport', 200, token: $other)['data'];
    ensure($otherSmtp['configuration'] === null && $otherSmtp['active'] === false, 'Unexpected inherited transport default.');
    request($appPath, 403, token: $other);
    request('/api/mails/appearance/en', 403, token: $other);
    request('/apibo/settings/mails.app_custom_transport_enabled', 200, 'PUT', ['value' => false], $bo);
    request($appList, 403, token: $other);
    request('/api/mails/sender', 403, token: $other);
    request('/api/mails/transport', 403, token: $other);
    request('/apibo/settings/mails.app_custom_transport_enabled', 200, 'PUT', ['value' => true], $bo);
    request('/apibo/settings/mails.app_customization_enabled', 200, 'PUT', ['value' => false], $bo);
    request($appList, 403, token: $app);
    request('/api/mails/transport', 403, token: $app);
    // Qualify the actual Users/Documents integration with both account tokens
    // and the real native BO ACL, in the same disposable production kernel.
    $avatarPath = '/api/users/profile/avatar';
    $boAvatar = '/apibo/users/7/avatar';
    $image = tempnam(dirname($backend), 'avatar-');
    if ($image === false) throw new RuntimeException('Avatar fixture file unavailable.');
    $bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScLttAAAAABJRU5ErkJggg==', true);
    try {
        ensure(file_put_contents($image, $bytes) === strlen($bytes), 'Avatar fixture write failed.');
        avatarRequest($avatarPath, 'GET', null, 401);
        avatarRequest($avatarPath, 'GET', $bo, 401);
        ensure(avatarRequest($avatarPath, 'GET', $app, 200)['data'] === null, 'Unexpected initial avatar.');
        $first = avatarRequest($avatarPath, 'POST', $app, 200, $image)['data'];
        ensure($first['visibility'] === 'private' && $first['size'] === strlen($bytes), 'Private avatar metadata incorrect.');
        ensure(avatarRequest($avatarPath.'/preview', 'GET', $app, 200)['bytes'] === $bytes, 'App private preview incorrect.');
        ensure(avatarRequest($avatarPath, 'GET', $other, 200)['data'] === null, 'Other App account saw first avatar.');
        avatarRequest($avatarPath.'/preview', 'GET', $other, 404);
        avatarRequest($boAvatar, 'GET', $other, 401);
        ensure(avatarRequest($boAvatar, 'GET', $bo, 200)['data']['id'] === $first['id'], 'Native BO read ACL or relation incorrect.');
        $second = avatarRequest($avatarPath, 'POST', $other, 200, $image)['data'];
        $replacement = avatarRequest($boAvatar, 'POST', $bo, 200, $image)['data'];
        ensure($replacement['id'] !== $first['id'], 'Avatar replacement reused document.');
        ensure($db->fetchOne('SELECT id FROM symsvel_documents WHERE id = ?', [$first['id']]) === false, 'Old avatar metadata retained.');
        ensure(avatarRequest($avatarPath, 'GET', $other, 200)['data']['id'] === $second['id'], 'Replacement changed another account.');
        ensure(avatarRequest($boAvatar.'/preview', 'GET', $bo, 200)['bytes'] === $bytes, 'BO private preview incorrect.');
        ensure(avatarRequest($avatarPath, 'DELETE', $app, 200)['data'] === null, 'App avatar removal failed.');
        avatarRequest($avatarPath.'/preview', 'GET', $app, 404);
        ensure(avatarRequest($avatarPath, 'GET', $other, 200)['data']['id'] === $second['id'], 'Deletion changed another account.');
        ensure(avatarRequest('/apibo/users/8/avatar', 'DELETE', $bo, 200)['data'] === null, 'BO avatar removal failed.');
        ensure((int) $db->fetchOne('SELECT COUNT(*) FROM symsvel_user_avatars') === 0, 'Avatar relation retained.');
        ensure((int) $db->fetchOne('SELECT COUNT(*) FROM symsvel_user_avatar_operations') === 0, 'Avatar intent retained.');
        ensure((int) $db->fetchOne('SELECT COUNT(*) FROM symsvel_documents') === 0, 'Unexpected leftover document metadata.');
        ensure((int) $db->fetchOne('SELECT COUNT(*) FROM symsvel_document_deletions') === 0, 'Unexpected leftover deletion intent.');
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname($backend).'/storage/private', FilesystemIterator::SKIP_DOTS));
        foreach ($files as $entry) {
            ensure(!$entry->isFile() && !$entry->isLink(), 'Unexpected private avatar bytes after removal.');
        }
    } finally {
        unlink($image);
    }
    echo "Real Back container, native Mails, Users/Documents, migrations, BO and App HTTP qualified.\n";
} finally {
    $db->close();
}
