<?php
declare(strict_types=1);

namespace App;

final class Database
{
    public array $queries = [];

    public function fetchOne(string $query, array $params = []): ?array
    {
        $this->queries[] = ['query' => $query, 'params' => $params];
        return str_contains($query, 'handoff = 1') ? ['matched' => 1] : null;
    }
}

final class Auth {}

final class Config
{
    public function get(string $key, mixed $default = null): mixed
    {
        return $default;
    }
}

final class TenantContext
{
    public static function tenantId(): ?string
    {
        return null;
    }
}

require_once dirname(__DIR__) . '/backend/src/BaseService.php';
require_once dirname(__DIR__) . '/backend/src/MessengerApi.php';
require_once dirname(__DIR__) . '/backend/src/WhatsAppApi.php';

$check = static function (bool $condition, string $message): void {
    if (!$condition) throw new \RuntimeException($message);
};

$database = new Database();
$config = new Config();
$auth = new Auth();
$messenger = new MessengerApi($database, $auth, $config);
$whatsApp = new WhatsAppApi($database, $auth, $config);

$messengerMapper = new \ReflectionMethod(MessengerApi::class, 'mapContact');
$messengerMapper->setAccessible(true);
$messengerContact = $messengerMapper->invoke($messenger, [
    'id' => 'messenger-contact',
    'psid' => 'test-psid',
    'last_user_message_at' => '2026-12-13 12:00:00',
], []);
$check($messengerContact['handoff'] === true, 'Messenger contact mapping must expose the handoff column.');
$check(str_contains($database->queries[0]['query'], 'v.handoff = 1'), 'Messenger handoff lookup must query the handoff column.');
$check(($database->queries[0]['params']['external_id'] ?? '') === 'fb_test-psid', 'Messenger handoff lookup must stay bound to the contact PSID.');

$whatsAppMapper = new \ReflectionMethod(WhatsAppApi::class, 'mapContact');
$whatsAppMapper->setAccessible(true);
$whatsAppContact = $whatsAppMapper->invoke($whatsApp, [
    'id' => 'whatsapp-contact',
    'wa_id' => 'test-wa-id',
], []);
$check($whatsAppContact['handoff'] === true, 'WhatsApp contact mapping must expose the handoff column.');
$check(str_contains($database->queries[1]['query'], 'v.handoff = 1'), 'WhatsApp handoff lookup must query the handoff column.');
$check(($database->queries[1]['params']['external_id'] ?? '') === 'wa_test-wa-id', 'WhatsApp handoff lookup must stay bound to the contact ID.');

$messengerSource = (string) file_get_contents(dirname(__DIR__) . '/backend/src/MessengerApi.php');
$whatsAppSource = (string) file_get_contents(dirname(__DIR__) . '/backend/src/WhatsAppApi.php');
$check(substr_count($messengerSource, 'handoff = 1') >= 2, 'Messenger attention filtering and contact mapping must both use handoff state.');
$check(substr_count($whatsAppSource, 'handoff = 1') >= 2, 'WhatsApp attention filtering and contact mapping must both use handoff state.');

echo "Inbox handoff mapping checks passed.\n";
