<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Services/AgentPlaygroundJobService.php';

$historyBuilder = new ReflectionMethod(AgentPlaygroundJobService::class, 'priorTurnHistory');
$historyBuilder->setAccessible(true);
$history = $historyBuilder->invoke(null, [
    ['id' => 'u1', 'role' => 'user', 'text' => 'Price koto?'],
    ['id' => 'a1', 'role' => 'assistant', 'text' => 'Send your mobile number and delivery address.', 'result' => ['orchestration' => ['toolCalls' => [['name' => 'search_products']]]]],
    ['id' => 'u2', 'role' => 'user', 'text' => 'Sajedur Rahman'],
    ['id' => 'a2', 'role' => 'assistant', 'text' => 'The previous model request failed.', 'result' => ['orchestration' => ['engine' => 'shared-tool-loop-v1']]],
    ['id' => 'u3', 'role' => 'user', 'text' => 'try again'],
], 'u3');

if (count($history) !== 4 || ($history[1]['text'] ?? '') !== 'Send your mobile number and delivery address.' || ($history[2]['text'] ?? '') !== 'Sajedur Rahman') {
    throw new RuntimeException('Playground follow-up history must preserve visible assistant replies and customer details without carrying orchestration metadata.');
}
if (isset($history[1]['result'])) throw new RuntimeException('Playground history leaked orchestration metadata.');

echo "Playground history continuity checks passed.\n";
