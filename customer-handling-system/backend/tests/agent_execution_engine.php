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

$orderRound = 0;
$orderCalls = [];
$orderFlow = AgentExecutionEngine::run(
    [['role' => 'user', 'content' => 'Place the requested order using the provided contact details.']],
    [['name' => 'create_customer'], ['name' => 'upsert_customer'], ['name' => 'create_order']],
    static function () use (&$orderRound): array {
        $orderRound++;
        return match ($orderRound) {
            1 => ['toolCalls' => [['id' => 'create-customer', 'name' => 'create_customer', 'arguments' => ['name' => 'A Customer']]]],
            2 => ['toolCalls' => [['id' => 'upsert-customer', 'name' => 'upsert_customer', 'arguments' => ['name' => 'A Customer', 'phone' => '01712345678']]]],
            3 => ['toolCalls' => [['id' => 'create-order', 'name' => 'create_order', 'arguments' => ['customer_id' => 'cus-1', 'items' => [['product_id' => 'p-1', 'quantity' => 1]]]]]],
            default => ['text' => 'The order was created.'],
        };
    },
    static function (string $name, array $input) use (&$orderCalls): array {
        $orderCalls[] = $name;
        return $name === 'create_customer'
            ? ['ok' => true, 'data' => ['duplicate' => true, 'customer_id' => 'cus-1']]
            : ['ok' => true, 'data' => ['customer_id' => 'cus-1', 'order_id' => 'ord-1', 'created' => true]];
    },
);
if ($orderFlow['text'] !== 'The order was created.' || $orderCalls !== ['create_customer', 'upsert_customer', 'create_order']) {
    throw new RuntimeException('The execution engine failed to continue from an existing customer through the requested order operation.');
}

$inputRound = 0;
$inputAttempts = [];
$inputRecovery = AgentExecutionEngine::run(
    [['role' => 'user', 'content' => 'Find a product matching the attached item.']],
    [['name' => 'search_products']],
    static function (array $messages, array $availableTools) use (&$inputRound): array {
        $inputRound++;
        if ($inputRound === 1) return ['toolCalls' => [['id' => 'empty-search', 'name' => 'search_products', 'arguments' => []]]];
        if ($inputRound === 2) {
            if (array_column($availableTools, 'name') !== ['search_products']) throw new RuntimeException('Recoverable input errors must keep the tool available.');
            return ['toolCalls' => [['id' => 'described-search', 'name' => 'search_products', 'arguments' => ['query' => 'mesh nebulizer']]]];
        }
        return ['text' => 'I found a matching catalog item.'];
    },
    static function (string $name, array $input) use (&$inputAttempts): array {
        $inputAttempts[] = $input;
        return isset($input['query'])
            ? ['ok' => true, 'data' => ['matches' => [['name' => 'Mesh nebulizer']]]]
            : ['ok' => false, 'data' => ['code' => 'invalid_tool_arguments', 'error' => 'query must be a non-empty string']];
    },
);
if ($inputRecovery['text'] !== 'I found a matching catalog item.' || count($inputAttempts) !== 2 || ($inputAttempts[1]['query'] ?? '') !== 'mesh nebulizer') {
    throw new RuntimeException('The execution engine failed to recover from missing tool input with a corrected search.');
}

$thrownRound = 0;
$thrownAvailable = [];
$thrownMessages = [];
$thrownRecovery = AgentExecutionEngine::run(
    [['role' => 'user', 'content' => 'Place the requested order.']],
    [['name' => 'place_order']],
    static function (array $messages, array $availableTools) use (&$thrownRound, &$thrownAvailable, &$thrownMessages): array {
        $thrownRound++;
        $thrownMessages[] = $messages;
        $thrownAvailable[] = array_column($availableTools, 'name');
        if ($thrownRound === 1) return ['toolCalls' => [['id' => 'bad-order', 'name' => 'place_order', 'arguments' => []]]];
        if ($thrownRound === 2) return ['toolCalls' => [['id' => 'fixed-order', 'name' => 'place_order', 'arguments' => ['phone' => '01712345678', 'items' => [['product_id' => 'p-1', 'quantity' => 1]]]]]];
        return ['text' => 'The order was created after correcting the input.'];
    },
    static function () use (&$thrownRound): array {
        if ($thrownRound === 1) throw new InvalidArgumentException('Each item needs a product ID and quantity from 1 to 1000');
        return ['ok' => true, 'data' => ['order_id' => 'ord-2', 'created' => true]];
    },
);
if ($thrownRecovery['text'] !== 'The order was created after correcting the input.' || $thrownRound !== 3 || !in_array('place_order', $thrownAvailable[1] ?? [], true)) {
    throw new RuntimeException('The execution engine dropped a tool that threw a recoverable input error.');
}
$thrownNudge = '';
foreach (array_reverse($thrownMessages[1] ?? []) as $message) {
    if (($message['role'] ?? '') === 'user') { $thrownNudge = (string) ($message['content'] ?? ''); break; }
}
if (!str_contains($thrownNudge, 'Correct the arguments')) {
    throw new RuntimeException('The execution engine did not ask the model to correct rejected tool arguments.');
}

$parseRound = 0;
$parseAvailable = [];
$parseMessages = [];
$parseRecovery = AgentExecutionEngine::run(
    [['role' => 'user', 'content' => 'Place the requested order.']],
    [['name' => 'place_order']],
    static function (array $messages, array $availableTools) use (&$parseRound, &$parseAvailable, &$parseMessages): array {
        $parseRound++;
        $parseMessages[] = $messages;
        $parseAvailable[] = array_column($availableTools, 'name');
        if ($parseRound === 1) return ['toolCalls' => [['id' => 'unparseable-order', 'name' => 'place_order', 'arguments' => [], 'argumentsError' => 'malformed tool arguments JSON']]];
        return ['text' => 'I could not construct the order request.'];
    },
    static fn(): array => ['ok' => true, 'data' => []],
);
$parseNudge = '';
foreach (array_reverse($parseMessages[1] ?? []) as $message) {
    if (($message['role'] ?? '') === 'user') { $parseNudge = (string) ($message['content'] ?? ''); break; }
}
if (!in_array('place_order', $parseAvailable[1] ?? [], true) || !str_contains($parseNudge, 'Correct the arguments')) {
    throw new RuntimeException('Unparseable tool arguments were treated as permanent failures instead of recoverable input errors.');
}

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

$profileRound = 0;
$profileAttempts = 0;
$profileAvailableOnSecondRound = null;
$profileResult = AgentExecutionEngine::run(
    [['role' => 'user', 'content' => 'What is saved for this customer?']],
    [['name' => 'get_conversation_profile'], ['name' => 'update_conversation_profile'], ['name' => 'search_products']],
    static function (array $messages, array $availableTools) use (&$profileRound, &$profileAvailableOnSecondRound): array {
        $profileRound++;
        if ($profileRound === 1) return ['toolCalls' => [['id' => 'profile-1', 'name' => 'get_conversation_profile', 'arguments' => []]]];
        $profileAvailableOnSecondRound = array_column($availableTools, 'name');
        return ['text' => 'I could not load the profile, so I will ask only for the needed details.'];
    },
    static function () use (&$profileAttempts): array {
        $profileAttempts++;
        return ['ok' => false, 'data' => ['error' => 'profile unavailable', 'code' => 'profile_context_unavailable']];
    },
);
if ($profileResult['text'] === '' || $profileAttempts !== 1 || array_intersect(['get_conversation_profile', 'update_conversation_profile'], $profileAvailableOnSecondRound) !== []) {
    throw new RuntimeException('Unavailable conversation-profile tools were retried or remained available in the same run.');
}
echo "Agent execution engine checks passed.\n";
