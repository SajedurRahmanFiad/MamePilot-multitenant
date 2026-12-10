<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/Services/AgentExecutionEngine.php';

$round = 0;
$seen = [];
$result = AgentExecutionEngine::run(
    [['role' => 'user', 'content' => 'Check both facts.']],
    [],
    static function (array $messages) use (&$round, &$seen): array {
        $seen[] = $messages;
        $round++;
        if ($round === 1) return ['toolCalls' => [
            ['id' => 'a', 'name' => 'read_a', 'arguments' => ['key' => 'a']],
            ['id' => 'b', 'name' => 'read_b', 'arguments' => ['key' => 'b']],
        ]];
        return ['text' => 'Both checks completed.'];
    },
    static fn(string $name, array $input): array => ['ok' => true, 'data' => ['tool' => $name, 'value' => $input['key']]],
);

if ($result['text'] !== 'Both checks completed.' || $result['iterations'] !== 2 || $result['toolCalls'] !== 2) throw new RuntimeException('The execution engine did not complete the iterative tool cycle.');
if (count($seen[1]) !== 4 || $seen[1][1]['toolCalls'][1]['id'] !== 'b') throw new RuntimeException('The execution engine did not preserve assistant tool-call history and both tool results.');

$graphRound = 0;
$graphHistory = [];
$graphResult = AgentExecutionEngine::run(
    [['role' => 'user', 'content' => 'Do you have grinder?']],
    [['name' => 'search_products']],
    static function (array $messages) use (&$graphRound, &$graphHistory): array {
        $graphHistory[] = $messages;
        $graphRound++;
        if ($graphRound === 1) return ['text' => "```json\n{\"tasks\":[{\"id\":\"search_grinder\",\"type\":\"search_products\",\"inputs\":{\"query\":\"grinder\"}}],\"missing_info\":[],\"handover\":false,\"handover_reason\":null}\n```"];
        if ($graphRound === 2) return ['toolCalls' => [['id' => 'search-1', 'name' => 'search_products', 'arguments' => ['query' => 'grinder']]]];
        return ['text' => 'I found the matching catalogue item.'];
    },
    static fn(string $name, array $input): array => ['ok' => true, 'data' => ['products' => [['id' => 'p1']]]],
);
if ($graphResult['text'] !== 'I found the matching catalogue item.' || $graphResult['iterations'] !== 3 || $graphResult['toolCalls'] !== 1) throw new RuntimeException('The execution engine exposed a leaked task graph or failed to continue through the native tool loop.');
if (($graphHistory[1][2]['content'] ?? '') === '' || !str_contains($graphHistory[1][2]['content'], 'internal task graph')) throw new RuntimeException('The leaked task graph correction was not retained in model history.');

$limited = false;
try {
    AgentExecutionEngine::run([], [], static fn(): array => ['toolCalls' => [['id' => 'x', 'name' => 'again', 'arguments' => []]]], static fn(): array => ['ok' => true], ['maxIterations' => 1]);
} catch (RuntimeException $error) {
    $limited = str_contains($error->getMessage(), 'iteration limit');
}
if (!$limited) throw new RuntimeException('The execution engine did not stop at its iteration limit.');

$toolTokenLimited = false;
$tokenRound = 0;
try {
    AgentExecutionEngine::run(
        [['role' => 'user', 'content' => 'Find a product.']],
        [],
        static function () use (&$tokenRound): array {
            $tokenRound++;
            return $tokenRound === 1 ? ['toolCalls' => [['id' => 'rank', 'name' => 'search_products', 'arguments' => []]]] : ['text' => 'Done.'];
        },
        static function (string $name, array $arguments, string $id, int $iteration, int $index, callable $recordUsage): array {
            $recordUsage(['modelId' => 'ranking-model', 'tokenUsage' => ['inputTokens' => 200, 'outputTokens' => 100]]);
            return ['ok' => true, 'data' => []];
        },
        ['maxTotalTokens' => 256],
    );
} catch (RuntimeException $error) {
    $toolTokenLimited = str_contains($error->getMessage(), 'token limit');
}
if (!$toolTokenLimited) throw new RuntimeException('Specialized intelligent-tool model tokens were not included in the run limit.');
echo "Agent execution engine checks passed.\n";
