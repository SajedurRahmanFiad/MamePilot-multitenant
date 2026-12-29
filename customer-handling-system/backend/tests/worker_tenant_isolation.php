<?php
declare(strict_types=1);

final class Database
{
    public static string $query = '';
    public static array $params = [];
    public static ?array $fetchOneResult = null;

    public static function fetchOne(string $query, array $params = []): ?array
    {
        self::$query = $query;
        self::$params = $params;
        return self::$fetchOneResult;
    }

    public static function run(string $query, array $params = []): void
    {
        self::$query = $query;
        self::$params = $params;
    }

    public static function now(): string
    {
        return '2026-12-12 12:00:00';
    }

    public static function decodeJson(?string $raw): mixed
    {
        return $raw === null ? null : json_decode($raw, true);
    }
}

final class MamePilotTenantContext
{
    public static function tenantId(): string
    {
        return 'tenant-a';
    }
}

require_once __DIR__ . '/../src/Services/JobDispatcher.php';
require_once __DIR__ . '/../src/Services/MamePilotChannelSyncService.php';

$check = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

JobDispatcher::claimNext('worker-1', 'process_message', false, 'tenant-a');
$check(str_contains(Database::$query, 'tenant_id = :tenant_id'), 'Tenant worker queue claims must be tenant-scoped.');
$check((Database::$params['tenant_id'] ?? '') === 'tenant-a', 'Tenant worker queue claims must use the worker tenant ID.');

$supervisor = (string) file_get_contents(__DIR__ . '/../playground-worker-supervisor.php');
$check(str_contains($supervisor, "'--daemon', '--tenant-host='"), 'Each tenant supervisor child must run the complete worker.');
$check(!str_contains($supervisor, "'--playground'"), 'Tenant workers must not be Playground-only.');

$webhook = (string) file_get_contents(__DIR__ . '/../src/Controllers/WebhookController.php');
$check(!str_contains($webhook, 'Orchestrator::processInbound($tenantId, $payload)'), 'Incoming webhook messages must be worker-first, not processed inline.');

$orchestrator = (string) file_get_contents(__DIR__ . '/../src/Services/Orchestrator.php');
$check(str_contains($orchestrator, "AND channel = :channel"), 'Conversation lookup must remain channel-isolated.');

$channelSync = (string) file_get_contents(__DIR__ . '/../src/Services/MamePilotChannelSyncService.php');
$check(!str_contains($channelSync, "mamepilot_database']->scalar"), 'Channel sync must use the available root database fetch API.');
$check(str_contains($channelSync, 'markMessengerConversationRead') && str_contains($channelSync, "senderAction' => 'typing_on"), 'Messenger processing must send seen and typing actions.');
$check(str_contains($channelSync, "private const CHANNELS = ['messenger', 'instagram', 'whatsapp']"), 'Instagram must have its own channel-sync cursor.');
$check(str_contains($channelSync, 'c.channel = :channel'), 'Messenger-table sync must isolate Messenger and Instagram contacts.');
$check(str_contains($channelSync, 'markWhatsAppConversationRead') && str_contains($channelSync, 'sendWhatsAppTypingIndicator'), 'WhatsApp processing must send seen and typing actions.');
$check(str_contains($channelSync, 'refreshAgentTypingIndicator'), 'Long-running channel replies must be able to refresh typing indicators.');
$check(str_contains($channelSync, "senderAction' => 'typing_off"), 'Messenger typing must stop after reply delivery.');
$check(str_contains($channelSync, 'SET unread_count = 0'), 'A delivered reply must clear the Inbox unread count.');
$check(str_contains($channelSync, "'external_id' => self::externalMessageId(\$channel, \$sourceId)"), 'Inbox read updates must match the persisted inbound message ID.');
$check(str_contains($orchestrator, 'notifyAgentProcessingStarted'), 'Channel presence must start when the AI begins processing.');
$check(str_contains($orchestrator, 'notifyAgentProcessingFinished'), 'Channel presence must stop when no reply will be delivered.');
$check(str_contains($orchestrator, 'refreshAgentTypingIndicator'), 'Long-running AI calls must refresh channel typing presence.');

$payloadMethod = new ReflectionMethod(MamePilotChannelSyncService::class, 'orchestratorPayload');
$payloadMethod->setAccessible(true);
$payload = $payloadMethod->invoke(null, 'messenger', [
    'source_message_id' => 'mid-1',
    'contact_id' => 'contact-1',
    'external_contact_id' => 'psid-1',
    'message_text' => '',
    'message_type' => 'image',
    'attachment_url' => '/uploads/tenants/test/messenger/image.webp',
    'attachments_json' => null,
    'media_mime_type' => 'image/webp',
    'file_name' => 'image.webp',
]);
$check(($payload['channelContactId'] ?? '') === 'contact-1', 'The channel contact ID must reach processing lifecycle callbacks.');
$check(count($payload['attachments'] ?? []) === 1, 'Inbound image attachments must reach the worker payload.');
$check(($payload['attachments'][0]['url'] ?? '') === '/uploads/tenants/test/messenger/image.webp', 'Inbound image attachment URLs must reach the worker payload.');
$instagramPayload = $payloadMethod->invoke(null, 'instagram', [
    'source_message_id' => 'ig-mid-1',
    'contact_id' => 'ig-contact-1',
    'external_contact_id' => 'ig-psid-1',
    'message_text' => 'Hi',
    'message_type' => 'text',
    'attachment_url' => null,
    'attachments_json' => null,
    'media_mime_type' => null,
    'file_name' => null,
]);
$check(($instagramPayload['channel'] ?? '') === 'instagram', 'Instagram messages must retain their channel through orchestration.');
$check(($instagramPayload['customerExternalId'] ?? '') === 'ig_ig-psid-1', 'Instagram contacts must use channel-specific AI customer identities.');

$agentSource = (string) file_get_contents(__DIR__ . '/../src/Services/AgentPlaygroundToolAgent.php');
$check(str_contains($agentSource, 'hash(\'sha256\', $text), false,'), 'Live inbox workers must pass isPlaygroundConversation=false so profile tools remain available.');
$check(str_contains($agentSource, 'if ($onProgress !== null) $onProgress();'), 'Agent activity must drive bounded channel typing refreshes.');

$externalMessageId = new ReflectionMethod(MamePilotChannelSyncService::class, 'externalMessageId');
$externalMessageId->setAccessible(true);
$messageId = $externalMessageId->invoke(null, 'messenger', str_repeat('m', 150));
$check(strlen($messageId) <= 64, 'Channel external message IDs must fit the database column.');
$check($messageId === $externalMessageId->invoke(null, 'messenger', str_repeat('m', 150)), 'Channel external message IDs must be deterministic.');
$instagramMessageId = $externalMessageId->invoke(null, 'instagram', str_repeat('m', 150));
$check(str_starts_with($instagramMessageId, 'i:'), 'Instagram message IDs must not collide with Messenger message IDs.');

$inboxController = (string) file_get_contents(__DIR__ . '/../src/Controllers/InboxController.php');
$controlController = (string) file_get_contents(__DIR__ . '/../src/Controllers/InboxControlStateController.php');
$check(str_contains($inboxController, "instagram' ? 'ig_' : 'wa_')"), 'Inbox profile/debug lookup must resolve Instagram customer IDs.');
$check(str_contains($controlController, "instagram' ? 'ig_' : 'wa_')"), 'Instagram takeover/release lookup must use the Instagram customer identity.');
$inboxUi = (string) file_get_contents(dirname(__DIR__, 3) . '/pages/Inbox.tsx');
$check(!str_contains($inboxUi, 'AI automation and customer profile controls are not available for Instagram'), 'The Inbox must not block Instagram AI/profile controls.');

$finishDelivery = new ReflectionMethod(MamePilotChannelSyncService::class, 'finishReplyDelivery');
$finishDelivery->setAccessible(true);
$finishDelivery->invoke(null, 'whatsapp', ['contact_id' => 'contact-1'], 'mid-1');
$check(str_contains(Database::$query, 'UPDATE conversations'), 'A delivered reply must update the tenant Inbox conversation.');
$check((Database::$params['tenant_id'] ?? '') === 'tenant-a', 'Inbox read updates must remain tenant-scoped.');
$check((Database::$params['external_id'] ?? '') === 'w:' . substr(hash('sha256', 'mid-1'), 0, 62), 'Inbox read updates must match the persisted channel message ID.');

$handleMessage = new ReflectionMethod(MamePilotChannelSyncService::class, 'handleMessage');
$handleMessage->setAccessible(true);
Database::$fetchOneResult = ['status' => 'sent'];
$handleMessage->invoke(null, 'whatsapp', [
    'source_message_id' => 'mid-1',
    'contact_id' => 'contact-1',
]);
$check(str_contains(Database::$query, 'UPDATE conversations'), 'A retry for an already-sent reply must still complete the Inbox seen update.');

echo "Worker tenant isolation and inbox routing checks passed.\n";
