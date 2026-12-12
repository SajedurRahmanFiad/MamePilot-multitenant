<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Services/LLM/LLMProvider.php';
require_once __DIR__ . '/../src/Services/LLM/GeminiProvider.php';

$provider = new GeminiProvider('test-key');
$request = $provider->batchRequest([
    ['role' => 'user', 'content' => 'somadhan?'],
    ['role' => 'assistant', 'content' => '', 'toolCalls' => [
        ['id' => 'search-call', 'name' => 'search_products', 'arguments' => []],
    ]],
    ['role' => 'tool', 'toolCallId' => 'search-call', 'toolName' => 'search_products', 'content' => '{"ok":true,"data":{"matches":[]}}'],
    ['role' => 'assistant', 'content' => '', 'toolCalls' => [
        ['id' => 'search-call', 'name' => 'search_products', 'arguments' => ['query' => 'soap']],
    ]],
], ['model' => 'gemini-3.5-flash-lite']);
$encoded = json_encode($request['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$roundTrip = json_decode((string) $encoded);
$functionCall = $roundTrip->contents[1]->parts[0]->functionCall ?? null;
if (!is_object($functionCall) || !is_object($functionCall->args ?? null)) {
    throw new RuntimeException('Gemini function-call args must serialize as a JSON object, including for no-argument tools.');
}
if (json_encode($functionCall->args) !== '{}') throw new RuntimeException('An empty Gemini function-call argument object must serialize as {}.');
$searchCall = $roundTrip->contents[3]->parts[0]->functionCall ?? null;
if (!is_object($searchCall) || !is_object($searchCall->args ?? null) || ($searchCall->args->query ?? null) !== 'soap') {
    throw new RuntimeException('Gemini function-call argument objects must preserve named arguments when replaying history.');
}

$invalidRejected = false;
try {
    $provider->batchRequest([
        ['role' => 'assistant', 'toolCalls' => [['id' => 'bad', 'name' => 'bad_tool', 'arguments' => ['unexpected', 'list']]]],
    ], ['model' => 'gemini-3.5-flash-lite']);
} catch (InvalidArgumentException) { $invalidRejected = true; }
if (!$invalidRejected) throw new RuntimeException('Malformed list-shaped Gemini tool arguments must be rejected.');

echo "Gemini provider tool-history checks passed.\n";
