<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Services/LLM/LLMProvider.php';
require_once __DIR__ . '/../src/Services/LLM/ConfiguredModelProvider.php';
require_once __DIR__ . '/../src/Services/LLM/LLMFactory.php';
require_once __DIR__ . '/../src/Services/AgentToolExecutor.php';
require_once __DIR__ . '/../src/Services/AgentConfigService.php';
require_once __DIR__ . '/../src/Services/AgentRegistry.php';
require_once __DIR__ . '/../src/Services/AgentPlaygroundToolAgent.php';
require_once __DIR__ . '/../src/Services/Orchestrator.php';

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

final class SharedToolsRecordingProvider implements ConcurrentLLMProvider
{
    public function complete(array $messages, array $opts = []): array { return ['model' => $opts['model'] ?? null]; }
    public function embed(string $text): array { return []; }
    public function name(): string { return 'test'; }
    public function batchRequest(array $messages, array $opts = []): array { return ['model' => $opts['model'] ?? null]; }
    public function parseBatchResponse(array $response, array $messages, array $opts = []): array { return ['model' => $opts['model'] ?? null]; }
}

$catalog = AgentToolExecutor::defaultCatalog();
$catalogNames = array_column($catalog, 'name');
check(count($catalogNames) === 14, 'The platform catalog must include every registered tool.');
check(count(array_unique($catalogNames)) === count($catalogNames), 'Tool names must be unique.');
check(AgentToolExecutor::isWriteTool('place_order'), 'place_order must be write-classified.');
check(AgentPlaygroundToolAgent::writeIdempotencyKey('tenant-a', 'conversation-a', 'inbound-123', 'place_order') === AgentPlaygroundToolAgent::writeIdempotencyKey('tenant-a', 'conversation-a', 'inbound-123', 'place_order'), 'Webhook retries for the same inbound message must reuse the same write idempotency key.');
check(AgentPlaygroundToolAgent::writeIdempotencyKey('tenant-a', 'conversation-a', 'inbound-123', 'place_order') !== AgentPlaygroundToolAgent::writeIdempotencyKey('tenant-a', 'conversation-a', 'inbound-124', 'place_order'), 'Distinct inbound requests must receive distinct write idempotency keys.');
check(AgentPlaygroundToolAgent::normalizeFinalReply('{"reply":"We are currently unable to check inventory."}') === 'We are currently unable to check inventory.', 'Legacy structured reply wrappers must be unwrapped before returning customer text.');
check(AgentPlaygroundToolAgent::normalizeFinalReply('{"reply":"ok","debug":"x"}') === '{"reply":"ok","debug":"x"}', 'Unrecognized JSON must not be rewritten as customer text.');
$primaryToolGuidance = AgentPlaygroundToolAgent::primaryToolGuidance();
check(str_contains($primaryToolGuidance, 'call search_products'), 'The Primary Agent must be directed to search the catalog for unresolved product requests.');
check(str_contains($primaryToolGuidance, 'neither means the business has no inventory access') && str_contains($primaryToolGuidance, 'get_product_details'), 'The Primary Agent must not claim inventory access is unavailable without failed details-tool evidence.');
check(stripos($primaryToolGuidance, 'Never expose internal planning, task graphs') !== false && str_contains($primaryToolGuidance, "provider's native tool interface"), 'The shared Primary Agent instructions must require native tools and prohibit exposing planner output.');
$toolGuidanceMessages = AgentPlaygroundToolAgent::appendPrimaryToolGuidance([
    ['role' => 'system', 'content' => 'Primary instructions.'], ['role' => 'user', 'content' => 'Do you have a grinder?'],
], $primaryToolGuidance);
check(str_contains((string) ($toolGuidanceMessages[0]['content'] ?? ''), 'call search_products'), 'Primary product-search guidance must be present in the model system message.');
check(($toolGuidanceMessages[1]['content'] ?? '') === 'Do you have a grinder?', 'Adding tool guidance must preserve the customer request.');
$primaryTenantInstructions = AgentPlaygroundToolAgent::primaryTenantInstructions([
    'primaryObjective' => 'Answer accurately.', 'plannerRoleGuidance' => 'Plan specialist work only.',
    'plannerTaskSelectionGuidance' => 'Return tasks.', 'enableLiveTools' => false,
    'liveTools' => ['inventoryCheck' => false], 'answeringGuidance' => 'Answer directly.',
]);
check(!isset($primaryTenantInstructions['plannerRoleGuidance'], $primaryTenantInstructions['plannerTaskSelectionGuidance'], $primaryTenantInstructions['enableLiveTools'], $primaryTenantInstructions['liveTools']), 'Legacy planner and live-tools switches must not conflict with the Primary Agent tool runtime.');
check(($primaryTenantInstructions['primaryObjective'] ?? '') === 'Answer accurately.' && ($primaryTenantInstructions['answeringGuidance'] ?? '') === 'Answer directly.', 'Tenant-owned customer-facing instructions must remain available to the Primary Agent.');
$modernInstructions = AgentConfigService::normalizeInstructions([
    'workflowRules' => "Select specialists and build a task graph.\n\nTenant policy: use verified business records.",
    'primaryResponseRules' => "Use specialist results as evidence.\n\nKeep private data confidential.",
]);
check(!preg_match('/specialist|planner|task graph/i', $modernInstructions['workflowRules']), 'Legacy specialist and planner language must be removed from migrated workflow rules.');
check(str_contains($modernInstructions['workflowRules'], 'Bangladesh phone number') && str_contains($modernInstructions['workflowRules'], 'Tenant policy: use verified business records.'), 'Modern order and phone guidance must be present while compatible tenant rules are retained.');
check(!preg_match('/specialist|planner/i', $modernInstructions['primaryResponseRules']) && str_contains($modernInstructions['primaryResponseRules'], 'Keep private data confidential.'), 'Legacy response instructions must be removed while compatible response rules are retained.');
check(!Orchestrator::writesSuppressed(['plannerError' => 'invalid_task_graph']), 'A failed read-only product lookup plan must not be labeled as a suppressed write.');
check(!Orchestrator::writesSuppressed(['plannerError' => 'invalid_task_graph', 'taskGraph' => ['response_requirements' => ['order_authorized' => false]]]), 'Planner failure for a non-write request must not inject an order-write warning.');
check(Orchestrator::writesSuppressed(['plannerError' => 'invalid_task_graph', 'taskGraph' => ['response_requirements' => ['order_authorized' => true]]]), 'An authorized write in a failed plan must remain identified as suppressed.');
check(Orchestrator::writesSuppressed(['writeTasksDropped' => true]), 'Explicitly dropped write tasks must remain identified as suppressed.');
$placeOrder = array_values(array_filter($catalog, static fn(array $tool): bool => $tool['name'] === 'place_order'))[0] ?? null;
check(is_array($placeOrder) && in_array('delivery_location', $placeOrder['inputSchema']['required'] ?? [], true), 'place_order must require a delivery location.');
check(!in_array('total_amount', array_keys($placeOrder['inputSchema']['properties'] ?? []), true), 'The model must not submit order totals to place_order.');
$createCustomer = array_values(array_filter($catalog, static fn(array $tool): bool => $tool['name'] === 'create_customer'))[0] ?? null;
check(($createCustomer['inputSchema']['required'] ?? []) === ['name', 'phone', 'address'], 'Customer creation requires only name, Bangladesh phone, and delivery address.');
check(array_keys($createCustomer['inputSchema']['properties'] ?? []) === ['name', 'phone', 'address'], 'Create-customer schema must not ask for email, city, channel, language, or tags.');
check(AgentToolExecutor::normalizeBangladeshLocalPhone('+880 1712-345678') === '01712345678', 'Bangladesh country-code phone input must normalize to the local 11-digit form.');
check(AgentToolExecutor::normalizeBangladeshLocalPhone('1712 345 678') === '01712345678', 'A 10-digit Bangladesh mobile number must normalize to the local 11-digit form.');
check(AgentToolExecutor::normalizeBangladeshLocalPhone('12345678') === null, 'Invalid Bangladesh phone input must not be accepted as a customer phone.');
$createOrder = array_values(array_filter($catalog, static fn(array $tool): bool => $tool['name'] === 'create_order'))[0] ?? null;
check(($createOrder['inputSchema']['required'] ?? []) === ['customer_id', 'items'], 'MamePilot order creation requires an existing customer and order items.');
check(!array_intersect(['subtotal', 'shipping_cost', 'total_amount', 'ordered_at', 'timezone'], array_keys($createOrder['inputSchema']['properties'] ?? [])), 'The model must not supply server-derived order totals or timestamps.');
$amounts = AgentToolExecutor::calculatePlaceOrderAmounts([
    'p1' => ['is_active' => true, 'stock_count' => 5, 'price' => 20, 'discounted_price' => 15, 'currency' => 'BDT'],
    'p2' => ['is_active' => true, 'stock_count' => 3, 'price' => 10, 'discounted_price' => 0, 'currency' => 'BDT'],
], ['p1' => 2, 'p2' => 1]);
check($amounts === ['subtotal' => 40.0, 'currency_code' => 'BDT'], 'Place-order totals must use current discounted prices and one currency.');
$zone = AgentToolExecutor::selectPlaceOrderDeliveryZone('Uttara, Dhaka', [
    ['zone' => 'Dhaka', 'standard_fee' => 70], ['zone' => 'Uttara', 'standard_fee' => 50],
]);
check(($zone['status'] ?? '') === 'matched' && ($zone['zone']['zone'] ?? '') === 'Uttara', 'Delivery matching must prefer the most specific configured zone.');
check((AgentToolExecutor::selectPlaceOrderDeliveryZone('Sylhet', [['zone' => 'Dhaka', 'standard_fee' => 70]])['status'] ?? '') === 'unmatched', 'Unconfigured delivery locations must not receive an invented fee.');
$invalidCurrencyRejected = false;
try {
    AgentToolExecutor::calculatePlaceOrderAmounts([
        'p1' => ['is_active' => true, 'stock_count' => 5, 'price' => 20, 'currency' => 'BDT'],
        'p2' => ['is_active' => true, 'stock_count' => 5, 'price' => 10, 'currency' => 'USD'],
    ], ['p1' => 1, 'p2' => 1]);
} catch (RuntimeException) { $invalidCurrencyRejected = true; }
check($invalidCurrencyRejected, 'Place-order amounts must reject mixed currencies.');
$insufficientStockRejected = false;
try { AgentToolExecutor::calculatePlaceOrderAmounts(['p1' => ['is_active' => true, 'stock_count' => 1, 'price' => 20, 'currency' => 'BDT']], ['p1' => 2]); }
catch (RuntimeException) { $insufficientStockRejected = true; }
check($insufficientStockRejected, 'Place-order amounts must reject insufficient stock.');
check(AgentToolExecutor::isSharedToolEnabled('search_products', true, ['enabledTools' => ['search_products']]), 'Tenant-enabled tools must remain enabled regardless of shared settings.');
check(AgentToolExecutor::isSharedToolEnabled('search_products', true, ['enabledTools' => []]), 'Shared settings must not disable a tenant tool.');
check(!AgentToolExecutor::isSharedToolEnabled('search_customers', false, ['enabledTools' => ['search_customers']]), 'Shared settings must not enable a tenant-disabled tool.');
check(AgentToolExecutor::isSharedToolEnabled('search_products', false, null) === false, 'Unset shared settings must preserve standalone tenant behavior.');
check(AgentToolExecutor::isEnabled('search_products', true), 'Standalone tool checks must preserve the tenant enabled state.');
check(!AgentToolExecutor::isEnabled('search_products', false), 'Standalone tool checks must preserve the tenant disabled state.');

check(!method_exists(AgentRegistry::class, 'applySharedModelAssignment'), 'Tenant agent model settings must not be overwritten by shared platform assignments.');

$provider = new ConfiguredModelProvider(new SharedToolsRecordingProvider(), 'vendor-model-name');
check($provider->batchRequest([], ['model' => 'platform:profile-id'])['model'] === 'vendor-model-name', 'Shared profiles must bind the configured vendor model.');
check($provider->parseBatchResponse([], [], ['model' => 'platform:profile-id'])['model'] === 'vendor-model-name', 'Batch parsing must use the configured vendor model.');

echo "Shared tools settings checks passed.\n";
