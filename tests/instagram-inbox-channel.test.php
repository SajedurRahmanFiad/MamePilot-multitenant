<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/backend/bootstrap.php';

use App\Auth;
use App\Config;
use App\Database;
use App\MessengerApi;

function instagramInboxAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$config = Config::load(dirname(__DIR__));
$database = new Database($config);
$auth = new Auth($config, $database);
$actor = $database->fetchOne("SELECT id FROM users WHERE role IN ('Admin', 'Developer') AND deleted_at IS NULL ORDER BY CASE WHEN role = 'Admin' THEN 0 ELSE 1 END, created_at ASC LIMIT 1");
if ($actor === null) throw new RuntimeException('Local Admin or Developer test actor is unavailable.');
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $auth->issueToken($actor);

$messenger = new MessengerApi($database, $auth, $config);
$messenger->fetchMessengerContacts(['page' => 1, 'pageSize' => 1, 'search' => '__instagram_channel_preflight__']);
$reflection = new ReflectionClass($messenger);
$findOrCreate = $reflection->getMethod('findOrCreateContact');
$findOrCreate->setAccessible(true);
$settingsForChannel = $reflection->getMethod('settingsForChannel');
$settingsForChannel->setAccessible(true);
$graphBase = $reflection->getMethod('graphBase');
$graphBase->setAccessible(true);
$separateTokens = [
    'page_access_token' => 'messenger-page-token',
    'instagram_access_token' => 'instagram-page-token',
];
$instagramSettings = $settingsForChannel->invoke($messenger, $separateTokens, 'instagram');
$messengerSettings = $settingsForChannel->invoke($messenger, $separateTokens, 'messenger');
instagramInboxAssert(($instagramSettings['page_access_token'] ?? '') === 'instagram-page-token', 'Instagram requests did not use the Instagram connection token.');
instagramInboxAssert(($messengerSettings['page_access_token'] ?? '') === 'messenger-page-token', 'Connecting Instagram changed the Messenger request token.');
$instagramUnifiedSettings = $settingsForChannel->invoke($messenger, [
    'instagram_access_token' => 'instagram-business-token',
    'instagram_auth_type' => 'unified_login',
    'graph_version' => 'v27.0',
], 'instagram');
instagramInboxAssert(($graphBase->invoke($messenger, $instagramUnifiedSettings)) === 'https://graph.facebook.com/v27.0', 'Instagram Unified Login did not use the Facebook Graph API host.');
$instagramLoginSettings = $settingsForChannel->invoke($messenger, [
    'instagram_access_token' => 'instagram-user-token',
    'instagram_auth_type' => 'instagram_login',
    'graph_version' => 'v27.0',
], 'instagram');
instagramInboxAssert(($graphBase->invoke($messenger, $instagramLoginSettings)) === 'https://graph.instagram.com/v27.0', 'Instagram Business Login did not use the Instagram Graph API host.');
$facebookLoginSettings = $settingsForChannel->invoke($messenger, [
    'instagram_access_token' => 'facebook-page-token',
    'instagram_auth_type' => 'facebook',
    'graph_version' => 'v27.0',
], 'instagram');
instagramInboxAssert(($graphBase->invoke($messenger, $facebookLoginSettings)) === 'https://graph.facebook.com/v27.0', 'Page-linked Instagram connections no longer use the Facebook Graph API host.');
$pdo = $database->connect();
$pdo->beginTransaction();
try {
    $psid = 'instagram-channel-test-' . substr(hash('sha256', uniqid('', true)), 0, 24);
    $messengerContact = $findOrCreate->invoke($messenger, $psid, null, false, 'messenger');
    $instagramContact = $findOrCreate->invoke($messenger, $psid, null, false, 'instagram');
    instagramInboxAssert(($messengerContact['channel'] ?? '') === 'messenger', 'Messenger contact channel was not preserved.');
    instagramInboxAssert(($instagramContact['channel'] ?? '') === 'instagram', 'Instagram contact channel was not preserved.');
    instagramInboxAssert(($messengerContact['id'] ?? '') !== ($instagramContact['id'] ?? ''), 'The same platform-scoped ID collided across channels.');

    $rows = $database->fetchAll('SELECT channel FROM messenger_contacts WHERE psid = :psid', [':psid' => $psid]);
    $channels = array_column($rows, 'channel');
    sort($channels, SORT_STRING);
    instagramInboxAssert($channels === ['instagram', 'messenger'], 'Messenger and Instagram contacts were not stored as separate conversations.');

    $accountId = 'instagram-account-' . substr(hash('sha256', uniqid('', true)), 0, 20);
    $mid = 'instagram-message-' . substr(hash('sha256', uniqid('', true)), 0, 24);
    $database->execute(
        'INSERT INTO messenger_settings (id, instagram_business_account_id, app_secret, graph_version)
         VALUES (:id, :account_id, :app_secret, :graph_version)
         ON DUPLICATE KEY UPDATE instagram_business_account_id = VALUES(instagram_business_account_id), app_secret = VALUES(app_secret)',
        [':id' => 'messenger-default', ':account_id' => $accountId, ':app_secret' => 'instagram-test-secret', ':graph_version' => 'v25.0']
    );
    $instagramList = $messenger->fetchMessengerContacts(['page' => 1, 'pageSize' => 10, 'search' => $psid, 'channel' => 'instagram']);
    $messengerList = $messenger->fetchMessengerContacts(['page' => 1, 'pageSize' => 10, 'search' => $psid, 'channel' => 'messenger']);
    instagramInboxAssert(count($instagramList['data'] ?? []) === 1 && ($instagramList['data'][0]['channel'] ?? '') === 'instagram', 'Instagram Inbox filter returned the wrong contact channel.');
    instagramInboxAssert(count($messengerList['data'] ?? []) === 1 && ($messengerList['data'][0]['channel'] ?? '') === 'messenger', 'Messenger Inbox filter returned the wrong contact channel.');
    $profileId = 'instagram-profile-' . substr(hash('sha256', uniqid('', true)), 0, 20);
    $profilePsid = 'instagram-profile-user-' . substr(hash('sha256', uniqid('', true)), 0, 20);
    $profileUsername = 'ig_user_' . substr(hash('sha256', uniqid('', true)), 0, 12);
    $database->execute(
        'INSERT INTO messenger_contacts (id, psid, channel, name, username, first_name, last_name, created_at, updated_at)
         VALUES (:id, :psid, :channel, :name, :username, :first_name, :last_name, :created, :updated)',
        [
            ':id' => $profileId,
            ':psid' => $profilePsid,
            ':channel' => 'instagram',
            ':name' => $profileUsername,
            ':username' => $profileUsername,
            ':first_name' => 'Instagram',
            ':last_name' => 'Customer Name',
            ':created' => gmdate('Y-m-d H:i:s'),
            ':updated' => gmdate('Y-m-d H:i:s'),
        ]
    );
    $mapContact = $reflection->getMethod('mapContact');
    $mapContact->setAccessible(true);
    $mappedProfile = $mapContact->invoke($messenger, $database->fetchOne('SELECT * FROM messenger_contacts WHERE id = :id', [':id' => $profileId]), null);
    instagramInboxAssert(($mappedProfile['name'] ?? '') === 'Instagram Customer Name', 'Instagram display name was replaced by the username.');
    instagramInboxAssert(($mappedProfile['username'] ?? '') === $profileUsername, 'Instagram username was not exposed separately.');
    $usernameSearch = $messenger->fetchMessengerContacts(['page' => 1, 'pageSize' => 10, 'search' => $profileUsername, 'channel' => 'instagram']);
    instagramInboxAssert(count($usernameSearch['data'] ?? []) === 1 && ($usernameSearch['data'][0]['id'] ?? '') === $profileId, 'Instagram contacts cannot be searched by username.');
    $fallbackId = 'instagram-profile-fallback-' . substr(hash('sha256', uniqid('', true)), 0, 16);
    $fallbackPsid = 'instagram-profile-fallback-user-' . substr(hash('sha256', uniqid('', true)), 0, 16);
    $database->execute(
        'INSERT INTO messenger_contacts (id, psid, channel, name, username, created_at, updated_at)
         VALUES (:id, :psid, :channel, :name, :username, :created, :updated)',
        [
            ':id' => $fallbackId,
            ':psid' => $fallbackPsid,
            ':channel' => 'instagram',
            ':name' => $profileUsername,
            ':username' => $profileUsername,
            ':created' => gmdate('Y-m-d H:i:s'),
            ':updated' => gmdate('Y-m-d H:i:s'),
        ]
    );
    $mappedFallback = $mapContact->invoke($messenger, $database->fetchOne('SELECT * FROM messenger_contacts WHERE id = :id', [':id' => $fallbackId]), null);
    instagramInboxAssert(($mappedFallback['name'] ?? '') === 'Instagram customer', 'Instagram username was used as the display name when no name was available.');
    $payload = [
        'object' => 'instagram',
        'entry' => [[
            'id' => $accountId,
            'messaging' => [[
                'sender' => ['id' => $accountId],
                'recipient' => ['id' => $psid],
                'timestamp' => (int) floor(microtime(true) * 1000),
                'message' => ['mid' => $mid, 'is_echo' => true, 'text' => 'Instagram channel test'],
            ]],
        ]],
    ];
    $raw = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if (!is_string($raw)) throw new RuntimeException('Could not encode Instagram test payload.');
    $signature = 'sha256=' . hash_hmac('sha256', $raw, 'instagram-test-secret');
    $result = $messenger->handleWebhook($raw, $signature);
    instagramInboxAssert((int) ($result['processed'] ?? 0) === 1, 'Instagram webhook event was not processed.');
    $messageRows = $database->fetchAll('SELECT m.contact_id, c.channel FROM messenger_messages m JOIN messenger_contacts c ON c.id = m.contact_id WHERE m.mid = :mid', [':mid' => $mid]);
    instagramInboxAssert(count($messageRows) === 1 && ($messageRows[0]['channel'] ?? '') === 'instagram', 'Instagram webhook message was not stored on an Instagram conversation.');

    $pdo->rollBack();
    echo "PASS Instagram and Messenger contacts remain channel-separated; Instagram webhooks are ingested\n";
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    throw $exception;
}
