<?php
declare(strict_types=1);

final class HandoffTestStatement
{
    public function __construct(private int $changedRows) {}
    public function rowCount(): int { return $this->changedRows; }
}

final class UsageService
{
    public static function bumpHandoff(string $tenantId): void {}
}

final class NotificationsService
{
    public static function notifyHandoff(string $tenantId, string $conversationId, string $customerName, string $reason): void {}
}

final class Util
{
    private static int $id = 0;
    public static function id(string $prefix): string { return $prefix . '-' . (++self::$id); }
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
    public static array $messages = [];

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
        if (str_contains($sql, 'SET unread_count = unread_count + :count')) {
            self::$conversation['unread_count'] += (int) ($params['count'] ?? 1);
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
    public static function insert(string $table, array $data): void
    {
        self::$insertCount++;
        if ($table === 'messages') self::$messages[] = $data;
    }
    public static function update(string $table, array $data, string $where, array $params = []): void
    {
        if ($table === 'conversations') self::$conversation = array_merge(self::$conversation, $data);
    }
    public static function now(): string { return '2026-12-12 12:00:00'; }
}

require_once __DIR__ . '/../src/Services/AgentPlaygroundToolAgent.php';
require_once __DIR__ . '/../src/Services/AgentTrace.php';
require_once __DIR__ . '/../src/Services/JobDispatcher.php';
require_once __DIR__ . '/../src/Services/Orchestrator.php';
require_once __DIR__ . '/../src/Services/AgentExecutionEngine.php';

$modelActivityMethod = new ReflectionMethod(AgentPlaygroundToolAgent::class, 'emitModelActivity');
$modelActivityMethod->setAccessible(true);
$modelActivity = null;
$modelActivityMethod->invoke(
    null,
    static function (array $event) use (&$modelActivity): void { $modelActivity = $event; },
    'primary_conversation_agent',
    ['model' => 'primary-model', 'text' => '', 'toolCalls' => [['name' => 'upsert_customer', 'arguments' => ['name' => 'A Customer']]]],
    'fallback-model',
    2,
    [['name' => 'upsert_customer']],
    [['role' => 'system', 'content' => 'Primary system prompt'], ['role' => 'user', 'content' => 'Customer message']],
    ['temperature' => 0.3, 'maxTokens' => 512],
);
if (($modelActivity['input'][1]['content'] ?? '') !== 'Customer message'
    || ($modelActivity['request']['model'] ?? '') !== 'primary-model'
    || ($modelActivity['request']['maxTokens'] ?? 0) !== 512
    || ($modelActivity['systemPrompt'] ?? '') !== 'Primary system prompt'
    || !isset($modelActivity['output']['toolCalls'][0]['name'])) {
    throw new RuntimeException('Live agent model steps must retain their request, prompt, and output details.');
}

$activate = new ReflectionMethod(AgentPlaygroundToolAgent::class, 'activateConversationHandoff');
$activate->setAccessible(true);
$activated = $activate->invoke(null, 'tenant-1', 'conversation-1', 'Customer asked for staff.');
if ($activated !== true || Database::$conversation['handoff'] !== 1 || Database::$conversation['ai_status'] !== 'human_controlled') {
    throw new RuntimeException('A live agent handoff must be persisted and move the conversation under human control.');
}
if ($activate->invoke(null, 'tenant-1', 'conversation-1', 'Repeated request.') !== false) {
    throw new RuntimeException('An already active handoff must not be reported as a second handoff transition.');
}

Database::$conversation['handoff'] = 0;
Database::$conversation['ai_status'] = 'active';
$executeHandover = new ReflectionMethod(AgentPlaygroundToolAgent::class, 'executeHandoverTool');
$executeHandover->setAccessible(true);
$handoverResult = $executeHandover->invoke(null, 'tenant-1', 'conversation-1', ['reason' => 'Customer asked for staff.'], false);
if (empty($handoverResult['ok']) || empty($handoverResult['_handoffActivated']) || Database::$conversation['handoff'] !== 1) {
    throw new RuntimeException('The live handover tool itself must persist the conversation handoff before returning success.');
}
Database::$conversation['handoff'] = 0;
$playgroundHandoverResult = $executeHandover->invoke(null, 'tenant-1', 'conversation-1', ['reason' => 'Playground handover preview.'], true);
if (empty($playgroundHandoverResult['ok']) || !empty($playgroundHandoverResult['_handoffActivated']) || Database::$conversation['handoff'] !== 0) {
    throw new RuntimeException('A Playground handover preview must not alter a live conversation.');
}
Database::$conversation['handoff'] = 1;
Database::$conversation['ai_status'] = 'human_controlled';
Database::$conversation['status'] = 'needs_human';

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
$failureReply = new ReflectionMethod(Orchestrator::class, 'failureReply');
$failureReply->setAccessible(true);
$configuredReply = $failureReply->invoke(
    null,
    ['instructions' => ['failureResponseEnglish' => 'A team member will reply shortly.']],
    ['language' => 'English'],
    [],
    'Please connect me to a person.',
);
if ($configuredReply !== 'A team member will reply shortly.') {
    throw new RuntimeException('Handoff replies must use the configured temporary reply.');
}

$handoffResult = $suppress->invoke(
    null,
    'tenant-1',
    Database::$conversation,
    'message-handoff',
    'Please connect me to a person.',
    null,
    true,
    true,
    'Staff requested.',
    'Customer',
    1,
    $configuredReply,
);
if ($handoffResult['reply'] !== $configuredReply
    || count(Database::$messages) !== 1
    || Database::$messages[0]['text'] !== $configuredReply
    || Database::$conversation['last_message_preview'] !== $configuredReply) {
    throw new RuntimeException('A newly activated handoff must persist the configured temporary reply exactly once.');
}

Database::$conversation['unread_count'] = 0;
Database::$messages = [];
$result = $suppress->invoke(null, 'tenant-1', Database::$conversation, 'message-1', 'New customer message', null, true, false);
if (!array_key_exists('reply', $result) || $result['reply'] !== null || empty($result['preventedBecauseHumanControl']) || Database::$conversation['unread_count'] !== 1 || Database::$messages !== []) {
    throw new RuntimeException('Inbound messages in a handed-off conversation must be saved without an AI reply.');
}

echo "Conversation handoff checks passed.\n";
