<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Services/LLM/LLMProvider.php';
require_once __DIR__ . '/../src/Services/LLM/MockProvider.php';
require_once __DIR__ . '/../src/Services/LLM/GeminiProvider.php';
require_once __DIR__ . '/../src/Services/LLM/OpenAICompatibleProvider.php';
require_once __DIR__ . '/../src/Services/AgentTrace.php';
require_once __DIR__ . '/../src/Services/AgentRegistry.php';
require_once __DIR__ . '/../src/Services/AgentPlaygroundJobService.php';

final class SequenceTokenProvider implements LLMProvider
{
    public function __construct(private array $responses) {}
    public function complete(array $messages, array $opts = []): array
    {
        $next = array_shift($this->responses);
        if ($next instanceof Throwable) throw $next;
        return $next;
    }
    public function embed(string $text): array { return []; }
    public function name(): string { return 'Token test provider'; }
}

$check = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

$schema = ['type' => 'object', 'properties' => ['reply' => ['type' => 'string']], 'required' => ['reply']];
$provider = new SequenceTokenProvider([
    ['text' => '{invalid', 'inputTokens' => 10, 'outputTokens' => 2, 'inputTokenSource' => 'reported', 'outputTokenSource' => 'reported', 'provider' => 'Test', 'model' => 'test-model', 'finish' => 'stop'],
    ['text' => '{"reply":"ok"}', 'inputTokens' => 15, 'outputTokens' => 3, 'inputTokenSource' => 'estimated', 'outputTokenSource' => 'estimated', 'provider' => 'Test', 'model' => 'test-model', 'finish' => 'stop'],
]);
$events = [];
$result = AgentRegistry::completeStructuredWithRetry('test_agent', $provider, [['role' => 'user', 'content' => 'hello']], ['model' => 'test-model'], static function (array $event) use (&$events): void { $events[] = $event; }, 2, $schema);
$callEvents = array_values(array_filter($events, static fn(array $event): bool => ($event['stage'] ?? '') === 'model_call' && is_array($event['tokenUsage'] ?? null)));
$check(count($callEvents) === 2, 'A structured retry should record token usage for both provider calls.');
$check($callEvents[0]['tokenUsage']['inputTokens'] === 10 && $callEvents[0]['tokenUsage']['outputTokens'] === 2, 'First attempt should retain its own input/output counts.');
$check($callEvents[1]['tokenUsage']['inputSource'] === 'estimated', 'Estimated usage must remain labeled as estimated.');
$check($result['completion']['inputTokens'] === 25 && $result['completion']['outputTokens'] === 5, 'Completion usage should aggregate retries for existing usage logging.');
$failedProvider = new SequenceTokenProvider([new RuntimeException('provider timeout')]);
$failedEvents = [];
try {
    AgentRegistry::completeStructuredWithRetry('test_agent', $failedProvider, [['role' => 'user', 'content' => 'hello']], ['model' => 'test-model'], static function (array $event) use (&$failedEvents): void { $failedEvents[] = $event; }, 1, $schema);
    throw new RuntimeException('A provider timeout should fail the test call.');
} catch (RuntimeException $error) {
    if ($error->getMessage() === 'A provider timeout should fail the test call.') throw $error;
}
$failedCall = array_values(array_filter($failedEvents, static fn(array $event): bool => ($event['stage'] ?? '') === 'model_call'))[0] ?? null;
$check(($failedCall['tokenUsage']['inputSource'] ?? null) === 'unavailable' && array_key_exists('outputTokens', (array) ($failedCall['tokenUsage'] ?? null)) && $failedCall['tokenUsage']['outputTokens'] === null, 'Provider failures without usage data should be recorded as unavailable.');

$gemini = new GeminiProvider('unused');
$reported = $gemini->parseBatchResponse([
    'candidates' => [['content' => ['parts' => [['text' => '{}']]]]],
    'usageMetadata' => ['promptTokenCount' => 8, 'candidatesTokenCount' => 4],
], [], ['model' => 'gemini-test']);
$estimated = $gemini->parseBatchResponse([
    'candidates' => [['content' => ['parts' => [['text' => '{}']]]]],
], [], ['model' => 'gemini-test']);
$check($reported['inputTokenSource'] === 'reported' && $reported['outputTokenSource'] === 'reported', 'Gemini usage metadata should be marked provider-reported.');
$check($estimated['inputTokenSource'] === 'estimated' && $estimated['outputTokenSource'] === 'estimated', 'Missing Gemini usage metadata should be marked estimated.');

$totalsMethod = new ReflectionMethod(AgentPlaygroundJobService::class, 'emptyTokenTotals');
$accumulateMethod = new ReflectionMethod(AgentPlaygroundJobService::class, 'accumulateTokenUsage');
$summaryMethod = new ReflectionMethod(AgentPlaygroundJobService::class, 'summarizeTokenUsage');
$totals = $totalsMethod->invoke(null);
foreach ([
    ['stage' => 'model_call', 'tokenUsage' => ['inputTokens' => 10, 'outputTokens' => 3, 'inputSource' => 'reported', 'outputSource' => 'estimated']],
    ['stage' => 'model_call', 'tokenUsage' => ['inputTokens' => 2, 'outputTokens' => 1, 'inputSource' => 'estimated', 'outputSource' => 'reported']],
    ['stage' => 'model_call', 'tokenUsage' => ['inputTokens' => null, 'outputTokens' => null, 'inputSource' => 'unavailable', 'outputSource' => 'unavailable']],
    ['stage' => 'tool', 'tokenUsage' => ['inputTokens' => 999, 'outputTokens' => 999, 'inputSource' => 'reported', 'outputSource' => 'reported']],
] as $event) {
    $arguments = [&$totals, $event];
    $accumulateMethod->invokeArgs(null, $arguments);
}
$summary = $summaryMethod->invoke(null, $totals);
$check($summary['inputTokens'] === 12 && $summary['outputTokens'] === 4, 'Run totals should sum reported and estimated model-call tokens only.');
$check($summary['apiCalls'] === 3 && $summary['inputUnknownCalls'] === 1 && $summary['outputUnknownCalls'] === 1, 'Unknown usage should be tracked without counting tool calls.');
$redacted = AgentTrace::redact(['tokenUsageSummary' => $summary]);
$check(($redacted['tokenUsageSummary']['inputTokens'] ?? null) === 12, 'Operational token accounting must survive trace redaction.');

echo "Token usage accounting tests passed.\n";
