<?php
declare(strict_types=1);

namespace App {
    final class Config
    {
    }

    final class CentralPlatformSettings
    {
        public function __construct(Config $config)
        {
        }

        public function get(string $key): ?array
        {
            return $GLOBALS['tool_failure_trace_settings'][$key] ?? null;
        }
    }
}

namespace {
    use App\Config;

    require_once __DIR__ . '/../src/Services/AgentTrace.php';
    require_once __DIR__ . '/../src/Services/AgentExecutionEngine.php';
    require_once __DIR__ . '/../src/Services/AgentPlaygroundToolAgent.php';

    final class FakeToolProvider
    {
        public static array $responses = [];
        public static array $seenMessages = [];

        public function name(): string
        {
            return 'fake-provider';
        }

        public function complete(array $messages, array $options = []): array
        {
            self::$seenMessages[] = $messages;
            return array_shift(self::$responses) ?? ['text' => 'No scripted response.', 'provider' => 'fake-provider', 'model' => 'test-model'];
        }
    }

    final class LLMFactory
    {
        public static function forModel(string $modelId, bool $allowMock = true): FakeToolProvider
        {
            return new FakeToolProvider();
        }

        public static function cacheSessionId(string $tenantId, string $conversationId): string
        {
            return 'test-session';
        }
    }

    final class AgentToolExecutor
    {
        public static int $executeCalls = 0;
        public static ?Throwable $failure = null;

        public static function ensureCatalog(string $tenantId): void
        {
        }

        public static function defaultCatalog(): array
        {
            return [[
                'name' => 'place_order',
                'description' => 'Place a customer order.',
                'inputSchema' => ['type' => 'object', 'properties' => ['phone' => ['type' => 'string']]],
            ]];
        }

        public static function isWriteTool(string $name): bool
        {
            return $name === 'place_order';
        }

        public static function attachmentMedia(string $tenantId, string $conversationId, array $attachmentIds): array
        {
            return [];
        }

        public static function execute(string $tenantId, string $conversationId, string $customerId, string $toolName, array $input): array
        {
            self::$executeCalls++;
            if (self::$failure !== null) throw self::$failure;
            return ['ok' => true, 'data' => ['order_id' => 'ord-1', 'created' => true], 'latencyMs' => 0];
        }

        public static function safeInputForTrace(array $input): array
        {
            return $input;
        }
    }

    final class AgentConfigService
    {
        public static function liveConfig(string $tenantId): array
        {
            return ['identity' => [], 'instructions' => [], 'behavior' => [], 'responseRules' => []];
        }

        public static function promptPipelineLayers(string $tenantId, string $layer): array
        {
            return [];
        }

        public static function systemPromptBlock(array $identity, array $instructions, array $behavior, array $responseRules): string
        {
            return 'Test system prompt.';
        }
    }

    final class Database
    {
        public static function fetchOne(string $sql, array $params = []): ?array
        {
            if (str_contains($sql, 'FROM agent_tools')) return ['name' => $params['n'] ?? 'place_order'];
            if (str_contains($sql, 'FROM tenants')) return ['business_name' => 'Test Shop'];
            if (str_contains($sql, 'FROM brand_identity')) return [];
            if (str_contains($sql, 'FROM global_pipeline_layers')) return [];
            return null;
        }

        public static function decodeJson(mixed $value): mixed
        {
            return null;
        }
    }

    final class AgentRegistry
    {
        public static function get(string $agentId): array
        {
            return ['modelId' => 'test-model', 'fallbackModelId' => null, 'maxTokens' => 1024, 'settings' => ['restrictedWriteTools' => []]];
        }
    }

    $GLOBALS['mamepilot_config'] = new Config();
    $GLOBALS['tool_failure_trace_settings'] = ['customerHandlingTools' => [], 'llmSettings' => []];

    $run = static function (array $responses, Throwable $failure): array {
        FakeToolProvider::$responses = $responses;
        FakeToolProvider::$seenMessages = [];
        AgentToolExecutor::$executeCalls = 0;
        AgentToolExecutor::$failure = $failure;
        $events = [];
        $result = AgentPlaygroundToolAgent::run(
            'tenant-1', 'conversation-1', 'run-1', 'customer-1', 'Uttara sector 7, dhaka',
            [], '', [], static function (array $event) use (&$events): void { $events[] = $event; },
            'playground', true,
        );
        return ['result' => $result, 'events' => $events];
    };

    $toolCall = static fn(array $arguments): array => [
        'toolCalls' => [['id' => 'order-call', 'name' => 'place_order', 'arguments' => $arguments]],
        'text' => '', 'provider' => 'fake-provider', 'model' => 'test-model',
    ];
    $finalText = static fn(string $text): array => ['text' => $text, 'provider' => 'fake-provider', 'model' => 'test-model'];

    $validation = $run(
        [$toolCall(['phone' => '01712345678', 'items' => [['product_id' => 'p-1', 'quantity' => 'one']]]), $finalText('Order could not be placed.')],
        new InvalidArgumentException('Each item needs a product ID and quantity from 1 to 1000'),
    );
    $validationEvents = array_values(array_filter($validation['events'], static fn(array $event): bool => ($event['stage'] ?? '') === 'tool_execution'));
    if (count($validationEvents) !== 1) throw new RuntimeException('A rejected tool call produced no tool_execution activity.');
    if (($validationEvents[0]['status'] ?? '') !== 'failed' || ($validationEvents[0]['toolName'] ?? '') !== 'place_order') {
        throw new RuntimeException('The rejected tool call activity was not reported as a failed place_order.');
    }
    if (!str_contains((string) ($validationEvents[0]['error'] ?? ''), 'Each item needs a product ID')) {
        throw new RuntimeException('The rejected tool call activity omitted the validation error.');
    }
    if (($validationEvents[0]['input']['idempotency_key'] ?? '') === '') {
        throw new RuntimeException('The rejected tool call activity omitted the write idempotency scope.');
    }
    $validationCalls = (array) ($validation['result']['toolCalls'] ?? []);
    if (count($validationCalls) !== 1 || !empty($validationCalls[0]['ok']) || ($validationCalls[0]['result']['code'] ?? '') !== 'invalid_tool_arguments') {
        throw new RuntimeException('The rejected tool call was not retained in the saved Playground result.');
    }
    $retryNudge = '';
    foreach (array_reverse(FakeToolProvider::$seenMessages[1] ?? []) as $message) {
        if (($message['role'] ?? '') === 'user') { $retryNudge = (string) ($message['content'] ?? ''); break; }
    }
    if (!str_contains($retryNudge, 'Correct the arguments')) {
        throw new RuntimeException('The model was not asked to correct the rejected tool arguments.');
    }
    if (AgentToolExecutor::$executeCalls !== 1) throw new RuntimeException('The rejected tool was executed more than once.');

    $generic = $run(
        [$toolCall(['phone' => '01712345678', 'items' => [['product_id' => 'p-1', 'quantity' => 1]]]), $finalText('Unable to finish the order.')],
        new RuntimeException('Backend failed at https://internal.test/orders?api_key=super-secret'),
    );
    $genericEvents = array_values(array_filter($generic['events'], static fn(array $event): bool => ($event['stage'] ?? '') === 'tool_execution'));
    if (count($genericEvents) !== 1 || ($genericEvents[0]['status'] ?? '') !== 'failed') {
        throw new RuntimeException('A tool exception produced no failed tool_execution activity.');
    }
    $genericError = (string) ($genericEvents[0]['error'] ?? '');
    if (!str_contains($genericError, 'Backend failed')) throw new RuntimeException('The tool exception activity omitted the failure reason.');
    if (str_contains($genericError, 'internal.test') || str_contains($genericError, 'super-secret')) {
        throw new RuntimeException('The tool exception activity exposed a provider URL or credential.');
    }
    $genericCalls = (array) ($generic['result']['toolCalls'] ?? []);
    if (count($genericCalls) !== 1 || ($genericCalls[0]['result']['code'] ?? '') !== 'tool_execution_failed') {
        throw new RuntimeException('The failed tool call was not retained in the saved Playground result.');
    }

    echo "Playground tool-failure trace checks passed.\n";
}
