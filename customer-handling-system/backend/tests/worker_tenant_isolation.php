<?php
declare(strict_types=1);

final class Database
{
    public static string $query = '';
    public static array $params = [];

    public static function fetchOne(string $query, array $params = []): ?array
    {
        self::$query = $query;
        self::$params = $params;
        return null;
    }

    public static function now(): string
    {
        return '2026-12-12 12:00:00';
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

$externalMessageId = new ReflectionMethod(MamePilotChannelSyncService::class, 'externalMessageId');
$externalMessageId->setAccessible(true);
$messageId = $externalMessageId->invoke(null, 'messenger', str_repeat('m', 150));
$check(strlen($messageId) <= 64, 'Channel external message IDs must fit the database column.');
$check($messageId === $externalMessageId->invoke(null, 'messenger', str_repeat('m', 150)), 'Channel external message IDs must be deterministic.');

echo "Worker tenant isolation and inbox routing checks passed.\n";
