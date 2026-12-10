<?php

declare(strict_types=1);

require_once __DIR__ . '/../customer-handling-system/backend/src/Core/Util.php';
require_once __DIR__ . '/../customer-handling-system/backend/src/Services/LLM/LLMProvider.php';
require_once __DIR__ . '/../customer-handling-system/backend/src/Services/AgentTrace.php';
require_once __DIR__ . '/../customer-handling-system/backend/src/Services/LLM/MockProvider.php';
require_once __DIR__ . '/../customer-handling-system/backend/src/Services/LLM/OpenAICompatibleProvider.php';
require_once __DIR__ . '/../customer-handling-system/backend/src/Services/LLM/GeminiProvider.php';
require_once __DIR__ . '/../customer-handling-system/backend/src/Services/LLM/AnthropicProvider.php';
require_once __DIR__ . '/../customer-handling-system/backend/src/Services/AgentToolExecutor.php';

$checks = 0;
$assert = static function (bool $condition, string $message) use (&$checks): void {
    $checks++;
    if (!$condition) throw new RuntimeException($message);
};

$messages = [
    ['role' => 'user', 'content' => 'Find the order.'],
    ['role' => 'assistant', 'content' => 'Checking.', 'toolCalls' => [
        ['id' => 'call-a', 'providerCallId' => 'call-a', 'name' => 'find_order', 'arguments' => ['number' => 'A-1']],
        ['id' => 'call-b', 'providerCallId' => 'call-b', 'name' => 'find_customer', 'arguments' => ['phone' => '12345678']],
    ]],
    ['role' => 'tool', 'toolCallId' => 'call-a', 'toolName' => 'find_order', 'content' => '{"ok":false}', 'isError' => true],
    ['role' => 'tool', 'toolCallId' => 'call-b', 'toolName' => 'find_customer', 'content' => '{"ok":true}'],
];
$tools = [[
    'name' => 'find_order',
    'description' => 'Find an order.',
    'parameters' => ['type' => 'object', 'properties' => ['number' => ['type' => 'string']]],
]];

$openAi = new OpenAICompatibleProvider('test-key');
$openAiRequest = $openAi->batchRequest($messages, ['model' => 'test-model', 'tools' => $tools]);
$assert(($openAiRequest['body']['tools'][0]['type'] ?? '') === 'function', 'OpenAI-compatible requests should receive the standard native function-tool format.');
$assert(($openAiRequest['body']['tools'][0]['function']['name'] ?? '') === 'find_order', 'OpenAI-compatible requests should expose the registered tool name.');
$assert(($openAiRequest['body']['tool_choice'] ?? '') === 'auto', 'OpenAI-compatible requests should let the model choose whether to call tools.');
$openAiMessages = $openAiRequest['body']['messages'];
$assert(($openAiMessages[1]['tool_calls'][0]['id'] ?? '') === 'call-a', 'OpenAI assistant tool calls should preserve call IDs.');
$assert(($openAiMessages[2]['tool_call_id'] ?? '') === 'call-a', 'OpenAI tool results should preserve call IDs.');
$openAiResult = $openAi->parseBatchResponse(['choices' => [['message' => ['tool_calls' => [[
    'id' => 'call-c',
    'function' => ['name' => 'find_order', 'arguments' => '{"number":"A-2"}'],
]]]]], 'usage' => ['prompt_tokens' => 3, 'completion_tokens' => 2]], [], ['model' => 'test-model']);
$assert(($openAiResult['toolCalls'][0]['arguments']['number'] ?? '') === 'A-2', 'OpenAI tool arguments should decode to a canonical object.');

$gemini = new GeminiProvider('test-key');
$geminiRequest = $gemini->batchRequest($messages, ['model' => 'test-model', 'tools' => $tools]);
$assert(($geminiRequest['body']['tools'][0]['functionDeclarations'][0]['name'] ?? '') === 'find_order', 'Gemini requests should receive native function declarations.');
$assert(($geminiRequest['body']['contents'][1]['role'] ?? '') === 'model', 'Gemini should serialize assistant tool calls as model content.');
$assert(count($geminiRequest['body']['contents'][2]['parts'] ?? []) === 2, 'Gemini should group parallel tool responses into one user message.');
$assert(($geminiRequest['body']['contents'][2]['parts'][0]['functionResponse']['id'] ?? '') === 'call-a', 'Gemini should preserve provider call IDs in tool responses.');
$geminiPlainRequest = $gemini->batchRequest([['role' => 'user', 'content' => 'Reply naturally.']], ['model' => 'test-model']);
$assert(!isset($geminiPlainRequest['body']['generationConfig']['responseMimeType']), 'Gemini plain-text replies should not be forced into JSON mode.');
$geminiResult = $gemini->parseBatchResponse(['candidates' => [['content' => ['parts' => [
    ['functionCall' => ['id' => 'gemini-call-1', 'name' => 'find_order', 'args' => ['number' => 'A-3']], 'thoughtSignature' => 'signed-call'],
]]]], 'usageMetadata' => []], [], ['model' => 'test-model']);
$assert(($geminiResult['toolCalls'][0]['arguments']['number'] ?? '') === 'A-3', 'Gemini function calls should normalize to canonical arguments.');
$assert(($geminiResult['toolCalls'][0]['id'] ?? '') === 'gemini-call-1', 'Gemini should preserve provider call IDs.');
$assert(($geminiResult['toolCalls'][0]['providerCallId'] ?? '') === 'gemini-call-1', 'Gemini should distinguish provider IDs from synthetic internal IDs.');
$assert(($geminiResult['toolCalls'][0]['thoughtSignature'] ?? '') === 'signed-call', 'Gemini should preserve thought signatures for function-call replay.');
$geminiReplay = $gemini->batchRequest([['role' => 'assistant', 'content' => '', 'toolCalls' => $geminiResult['toolCalls']]], ['model' => 'test-model']);
$assert(($geminiReplay['body']['contents'][0]['parts'][0]['thoughtSignature'] ?? '') === 'signed-call', 'Gemini assistant messages should replay thought signatures.');
$assert(($geminiReplay['body']['contents'][0]['parts'][0]['functionCall']['id'] ?? '') === 'gemini-call-1', 'Gemini assistant messages should replay provider call IDs.');

$anthropic = new AnthropicProvider('test-key');
$anthropicRequest = $anthropic->batchRequest($messages, ['model' => 'test-model', 'tools' => $tools]);
$assert(($anthropicRequest['body']['tools'][0]['name'] ?? '') === 'find_order', 'Anthropic requests should receive native tool definitions.');
$anthropicResults = $anthropicRequest['body']['messages'][2]['content'] ?? [];
$assert(count($anthropicResults) === 2, 'Anthropic should group results for multiple tool calls into one user message.');
$assert(($anthropicResults[0]['is_error'] ?? false) === true, 'Anthropic should identify failed tool results.');
$anthropicResult = $anthropic->parseBatchResponse(['content' => [
    ['type' => 'tool_use', 'id' => 'call-d', 'name' => 'find_order', 'input' => ['number' => 'A-4']],
]], [], ['model' => 'test-model']);
$assert(($anthropicResult['toolCalls'][0]['id'] ?? '') === 'call-d', 'Anthropic tool calls should preserve call IDs.');

$assert(AgentToolExecutor::isCatalogBrowseQuery('What products do you have?'), 'General product-list questions should trigger a catalog browse.');
$assert(AgentToolExecutor::isCatalogBrowseQuery('Customer message 1: What products does your business offer?'), 'Queued Playground messages should still trigger catalog browsing.');
$assert(AgentToolExecutor::isCatalogBrowseQuery('What do you sell?'), 'General sales questions should trigger a catalog browse.');
$assert(!AgentToolExecutor::isCatalogBrowseQuery('What products help with asthma?'), 'Product questions with a specific need should use relevance search instead of catalog browsing.');
$assert(!AgentToolExecutor::isCatalogBrowseQuery('What is your return policy?'), 'Non-product questions must not trigger catalog browsing.');
$catalog = AgentToolExecutor::defaultCatalog();
$productTool = array_values(array_filter($catalog, static fn($tool) => $tool['name'] === 'search_products'))[0] ?? [];
$customerSearchTool = array_values(array_filter($catalog, static fn($tool) => $tool['name'] === 'search_customers'))[0] ?? [];
$createCustomerTool = array_values(array_filter($catalog, static fn($tool) => $tool['name'] === 'create_customer'))[0] ?? [];
$knowledgeTool = array_values(array_filter($catalog, static fn($tool) => $tool['name'] === 'search_business_knowledge'))[0] ?? [];
$assert(!in_array('query', $productTool['inputSchema']['required'] ?? [], true), 'Product search should support a general catalog browse without a query.');
$assert(!empty($productTool['requiresModel']), 'Product discovery must expose an independently assignable shared model.');
$assert(!empty($customerSearchTool['requiresModel']), 'Customer search must expose an independently assignable shared model.');
$assert(in_array('query', $customerSearchTool['inputSchema']['required'] ?? [], true), 'Customer search must require an explicit search request.');
$assert(($createCustomerTool['classification'] ?? '') === 'write', 'Customer creation must be a write-classified tool.');
$assert(($createCustomerTool['inputSchema']['required'] ?? []) === ['name', 'phone'], 'Customer creation must require a name and phone number.');
$assert(in_array('query', $knowledgeTool['inputSchema']['required'] ?? [], true), 'Business knowledge search must still require a query.');

echo "Customer Handling LLM tool-call checks passed ({$checks}).\n";
