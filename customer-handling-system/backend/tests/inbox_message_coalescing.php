<?php
declare(strict_types=1);

final class Database
{
    public static array $conversation;
    public static array $messages = [];
    public static array $attachments = [];

    public static function transaction(callable $callback): mixed { return $callback(); }
    public static function driver(): string { return 'sqlite'; }

    public static function fetchOne(string $sql, array $params = []): ?array
    {
        if (str_contains($sql, 'FROM conversations')) return self::$conversation;
        if (str_contains($sql, 'FROM messages')) {
            foreach (self::$messages as $message) {
                if (($message['tenant_id'] ?? '') === ($params['t'] ?? '')
                    && ($message['external_message_id'] ?? null) === ($params['e'] ?? null)) {
                    return ['id' => $message['id']];
                }
            }
        }
        return null;
    }

    public static function fetchAll(string $sql, array $params = []): array { return []; }

    public static function insert(string $table, array $data): void
    {
        if ($table === 'messages') self::$messages[] = $data;
        if ($table === 'message_attachments') self::$attachments[] = $data;
    }

    public static function update(string $table, array $data, string $where, array $params = []): void
    {
        if ($table === 'conversations' && ($params['id'] ?? '') === self::$conversation['id']) {
            if (isset($params['token']) && $params['token'] !== self::$conversation['ai_processing_token']) return;
            self::$conversation = array_merge(self::$conversation, $data);
        }
    }

    public static function json(mixed $value): ?string
    {
        return $value === null ? null : json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public static function decodeJson(?string $value): mixed
    {
        return $value === null ? null : json_decode($value, true);
    }
}

final class Util
{
    private static int $id = 0;
    public static function id(string $prefix): string { return $prefix . '-' . (++self::$id); }
}

Database::$conversation = [
    'id' => 'conversation-1',
    'tenant_id' => 'tenant-1',
    'ai_processing_token' => 'processing-1',
    'ai_processing_started_at' => date('Y-m-d H:i:s'),
    'ai_processing_buffer' => null,
    'handoff' => 0,
    'ai_status' => 'active',
];

require_once __DIR__ . '/../src/Services/Orchestrator.php';

$append = new ReflectionMethod(Orchestrator::class, 'appendProcessingMessage');
$append->setAccessible(true);
$payload = [
    'channel' => 'messenger',
    'text' => 'Also, show me the medium blue one.',
    'externalMessageId' => 'external-2',
    'senderName' => 'Customer',
    'attachments' => [['type' => 'image', 'url' => '/uploads/example.webp', 'name' => 'example.webp']],
];
if (!$append->invoke(null, 'tenant-1', 'conversation-1', $payload)) {
    throw new RuntimeException('An active inbox run must accept a new inbound message into its buffer.');
}
if (!$append->invoke(null, 'tenant-1', 'conversation-1', $payload)) {
    throw new RuntimeException('A duplicate buffered message must be treated as already accepted.');
}
$buffer = Database::decodeJson(Database::$conversation['ai_processing_buffer']);
if (count($buffer) !== 1) throw new RuntimeException('A repeated provider delivery must not duplicate a buffered inbound.');

$persist = new ReflectionMethod(Orchestrator::class, 'persistBufferedMessages');
$persist->setAccessible(true);
$customer = ['name' => 'Customer'];
$turns = $persist->invoke(null, 'tenant-1', ['id' => 'conversation-1'], $customer, 'processing-1');
if (count($turns) !== 1 || count(Database::$messages) !== 1 || count(Database::$attachments) !== 1) {
    throw new RuntimeException('Buffered message text and attachments must be persisted exactly once.');
}
$persist->invoke(null, 'tenant-1', ['id' => 'conversation-1'], $customer, 'processing-1');
if (count(Database::$messages) !== 1 || count(Database::$attachments) !== 1) {
    throw new RuntimeException('Retrying a run must reuse its already persisted buffered message and attachment.');
}

$combine = new ReflectionMethod(Orchestrator::class, 'combinedInboundText');
$combine->setAccessible(true);
$combined = $combine->invoke(null, [
    ['id' => 'message-1', 'text' => 'Hello'],
    ['id' => $turns[0]['id'], 'text' => $turns[0]['text']],
]);
if (!str_contains($combined, "Customer message 1:\nHello")
    || !str_contains($combined, "Customer message 2:\nAlso, show me the medium blue one.")) {
    throw new RuntimeException('Messages received during processing must be passed together as one combined agent input.');
}

$hasUnprocessed = new ReflectionMethod(Orchestrator::class, 'bufferContainsUnprocessedMessages');
$hasUnprocessed->setAccessible(true);
$savedId = $turns[0]['id'];
$savedBuffer = Database::decodeJson(Database::$conversation['ai_processing_buffer']);
if (!$hasUnprocessed->invoke(null, $savedBuffer, ['message-1'])
    || $hasUnprocessed->invoke(null, $savedBuffer, ['message-1', $savedId])) {
    throw new RuntimeException('The final reply must wait for newly buffered messages, but may commit once they are included.');
}

Database::$conversation['ai_processing_buffer'] = Database::json([['_finalizing' => true]]);
if ($append->invoke(null, 'tenant-1', 'conversation-1', [
    'text' => 'A later message',
    'externalMessageId' => 'external-finalizing',
])) {
    throw new RuntimeException('A message arriving during atomic reply finalization must be left for the next worker turn.');
}
$release = new ReflectionMethod(Orchestrator::class, 'releaseProcessingLease');
$release->setAccessible(true);
$release->invoke(null, 'tenant-1', 'conversation-1', 'processing-1', false);
if (Database::$conversation['ai_processing_token'] !== null || Database::$conversation['ai_processing_buffer'] !== null) {
    throw new RuntimeException('A stranded finalization marker must be cleared when the processing lease is released.');
}

echo "Inbox message coalescing checks passed.\n";
