<?php
declare(strict_types=1);

final class HandoffTestStatement
{
    public function __construct(private int $changedRows) {}
    public function rowCount(): int { return $this->changedRows; }
}

final class Database
{
    public static array $conversation = [
        'id' => 'conversation-1',
        'tenant_id' => 'tenant-1',
        'handoff' => 0,
        'ai_status' => 'active',
        'handover_reason' => null,
        'unread_count' => 0,
        'status' => 'resolved',
    ];
    public static int $insertCount = 0;

    public static function run(string $sql, array $params = []): HandoffTestStatement
    {
        if (str_contains($sql, 'SET handoff = 1')) {
            if (self::$conversation['handoff']) return new HandoffTestStatement(0);
            self::$conversation['handoff'] = 1;
            self::$conversation['ai_status'] = 'human_controlled';
            self::$conversation['status'] = 'needs_human';
            self::$conversation['handover_reason'] = $params['reason'] ?? null;
            return new HandoffTestStatement(1);
        }
        if (str_contains($sql, 'SET unread_count = unread_count + 1')) {
            self::$conversation['unread_count']++;
            self::$conversation['last_message_preview'] = $params['preview'] ?? '';
            self::$conversation['last_message_at'] = $params['now'] ?? '';
            if (self::$conversation['status'] === 'resolved') self::$conversation['status'] = 'waiting';
            return new HandoffTestStatement(1);
        }
        return new HandoffTestStatement(0);
    }

    public static function fetchOne(string $sql, array $params = []): ?array
    {
        return str_contains($sql, 'FROM conversations') ? self::$conversation : null;
    }

    public static function decodeJson(mixed $value): ?array { return is_array($value) ? $value : []; }
    public static function insert(string $table, array $data): void { self::$insertCount++; }
    public static function now(): string { return '2026-12-12 12:00:00'; }
}

require_once __DIR__ . '/../src/Services/AgentPlaygroundToolAgent.php';
require_once __DIR__ . '/../src/Services/JobDispatcher.php';
require_once __DIR__ . '/../src/Services/Orchestrator.php';
require_once __DIR__ . '/../src/Services/AgentExecutionEngine.php';

$activate = new ReflectionMethod(AgentPlaygroundToolAgent::class, 'activateConversationHandoff');
$activate->setAccessible(true);
$activated = $activate->invoke(null, 'tenant-1', 'conversation-1', 'Customer asked for staff.');
if ($activated !== true || Database::$conversation['handoff'] !== 1 || Database::$conversation['ai_status'] !== 'human_controlled') {
    throw new RuntimeException('A live agent handoff must be persisted and move the conversation under human control.');
}
if ($activate->invoke(null, 'tenant-1', 'conversation-1', 'Repeated request.') !== false) {
    throw new RuntimeException('An already active handoff must not be reported as a second handoff transition.');
}

$modelCalls = 0;
$engineResult = AgentExecutionEngine::run(
    [['role' => 'user', 'content' => 'Please connect me to a person.']],
    [],
    static function () use (&$modelCalls): array {
        $modelCalls++;
        return ['toolCalls' => [['id' => 'handoff-call', 'name' => 'handover_to_human', 'arguments' => ['reason' => 'Staff requested.']]]];
    },
    static fn(): array => ['ok' => true, 'data' => ['reason' => 'Staff requested.'], 'stopAfterTool' => true],
);
if (empty($engineResult['terminated']) || $engineResult['text'] !== '' || $modelCalls !== 1) {
    throw new RuntimeException('A live handoff tool must terminate the agent loop without generating a customer reply.');
}

$followUp = JobDispatcher::execute([
    'kind' => 'follow_up_message',
    'tenant_id' => 'tenant-1',
    'payload' => ['conversationId' => 'conversation-1', 'text' => 'Automatic follow-up'],
]);
if (($followUp['skipped'] ?? '') !== 'human_controlled' || Database::$insertCount !== 0) {
    throw new RuntimeException('Queued AI follow-ups must not send while handoff is active.');
}

$suppress = new ReflectionMethod(Orchestrator::class, 'suppressInboundReply');
$suppress->setAccessible(true);
$result = $suppress->invoke(null, 'tenant-1', Database::$conversation, 'message-1', 'New customer message', null, true, false);
if (!array_key_exists('reply', $result) || $result['reply'] !== null || empty($result['preventedBecauseHumanControl']) || Database::$conversation['unread_count'] !== 1) {
    throw new RuntimeException('Inbound messages in a handed-off conversation must be saved without an AI reply.');
}

echo "Conversation handoff checks passed.\n";
