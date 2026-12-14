<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Services/LLM/LLMProvider.php';
require_once __DIR__ . '/../src/Services/LLM/ConfiguredModelProvider.php';
require_once __DIR__ . '/../src/Services/LLM/LLMFactory.php';
require_once __DIR__ . '/../src/Services/AgentToolExecutor.php';
require_once __DIR__ . '/../src/Services/MamePilotService.php';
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
check(count($catalogNames) === 13, 'The platform catalog must expose only the supported primary tools.');
check(count(array_unique($catalogNames)) === count($catalogNames), 'Tool names must be unique.');
check(!array_intersect(['create_customer', 'create_order', 'update_order'], $catalogNames), 'Retired compatibility writes must not appear in the model-facing tool catalog.');
check(!in_array('inspect_attachment', $catalogNames, true), 'Attachment inspection must remain an internal fallback rather than a model-facing tool.');
check(AgentToolExecutor::isWriteTool('place_order'), 'place_order must be write-classified.');
check(!AgentToolExecutor::isWriteTool('order_status_lookup'), 'order_status_lookup must stay a read-only tool.');
check(in_array('summarize_conversation', $catalogNames, true), 'summarize_conversation must be exposed to the primary agent.');
check(in_array('order_status_lookup', $catalogNames, true), 'order_status_lookup must be exposed to the primary agent.');
$primaryToolNames = (new ReflectionClass(AgentPlaygroundToolAgent::class))->getConstant('PLAYGROUND_TOOLS');
check(is_array($primaryToolNames) && in_array('order_status_lookup', $primaryToolNames, true), 'order_status_lookup must be callable by the primary agent.');
check(AgentPlaygroundToolAgent::writeIdempotencyKey('tenant-a', 'conversation-a', 'inbound-123', 'place_order') === AgentPlaygroundToolAgent::writeIdempotencyKey('tenant-a', 'conversation-a', 'inbound-123', 'place_order'), 'Webhook retries for the same inbound message must reuse the same write idempotency key.');
check(AgentPlaygroundToolAgent::writeIdempotencyKey('tenant-a', 'conversation-a', 'inbound-123', 'place_order') !== AgentPlaygroundToolAgent::writeIdempotencyKey('tenant-a', 'conversation-a', 'inbound-124', 'place_order'), 'Distinct inbound requests must receive distinct write idempotency keys.');
check(AgentPlaygroundToolAgent::normalizeFinalReply('{"reply":"We are currently unable to check inventory."}') === 'We are currently unable to check inventory.', 'Legacy structured reply wrappers must be unwrapped before returning customer text.');
check(AgentPlaygroundToolAgent::normalizeFinalReply('{"reply":"ok","debug":"x"}') === '{"reply":"ok","debug":"x"}', 'Unrecognized JSON must not be rewritten as customer text.');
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
check($modernInstructions['workflowRules'] === 'Tenant policy: use verified business records.', 'Tenant-authored workflow rules must be preserved without platform baseline text being prepended.');
check(!str_contains($modernInstructions['workflowRules'], 'Use place_order as the sole order creation and editing tool'), 'Platform workflow baseline must not be injected above tenant-authored rules.');
check(!str_contains($modernInstructions['workflowRules'], 'For every product search, provide a non-empty query'), 'Platform product-search baseline must not be injected above tenant-authored rules.');
check(!str_contains($modernInstructions['workflowRules'], 'For order requests, use the available order tool flow:'), 'The obsolete order workflow paragraph must be removed during prompt normalization.');
check($modernInstructions['primaryResponseRules'] === 'Keep private data confidential.', 'Tenant-authored response rules must be preserved without platform baseline text being prepended.');
check(!str_contains($modernInstructions['primaryResponseRules'], 'Answer the latest customer message directly'), 'Platform response baseline must not be injected above tenant-authored rules.');
check(!str_contains($modernInstructions['primaryResponseRules'], 'do not describe work as technically blocked before checking the available next steps'), 'Platform response baseline must not be injected above tenant-authored rules.');
$fallbackInstructions = AgentConfigService::normalizeInstructions(['workflowRules' => '', 'primaryResponseRules' => '']);
check(str_contains($fallbackInstructions['workflowRules'], 'Use place_order as the sole order creation and editing tool'), 'The platform workflow baseline must remain available when a tenant has no workflow rules.');
check(str_contains($fallbackInstructions['primaryResponseRules'], 'do not describe work as technically blocked before checking the available next steps'), 'The platform response baseline must remain available when a tenant has no response rules.');
$storedBaselineInstructions = AgentConfigService::normalizeInstructions([
    'workflowRules' => $fallbackInstructions['workflowRules'] . "\n\nCustom tenant rule.",
    'primaryResponseRules' => $fallbackInstructions['primaryResponseRules'] . "\n\nCustom tenant response rule.",
]);
check(!str_contains($storedBaselineInstructions['workflowRules'], 'Use place_order as the sole order creation and editing tool') && str_contains($storedBaselineInstructions['workflowRules'], 'Custom tenant rule.'), 'Previously injected platform workflow text must be stripped from saved tenant rules.');
check(!str_contains($storedBaselineInstructions['primaryResponseRules'], 'Answer the latest customer message directly') && str_contains($storedBaselineInstructions['primaryResponseRules'], 'Custom tenant response rule.'), 'Previously injected platform response text must be stripped from saved tenant rules.');
$customInstructions = ['workflowRules' => 'Main Flow: collect name, phone, delivery address, then place the order.', 'primaryResponseRules' => 'Be concise and answer directly.'];
$priorityBlock = AgentConfigService::systemPromptBlock(AgentConfigService::defaultIdentity(), $customInstructions, AgentConfigService::defaultBehavior(), AgentConfigService::defaultResponseRules());
$tenantPosition = strpos($priorityBlock, 'Tenant-specific configuration');
$guardrailPosition = strpos($priorityBlock, 'Platform-wide guardrails');
check($tenantPosition !== false && $guardrailPosition !== false && $tenantPosition < $guardrailPosition, 'Tenant configuration must appear before platform guardrails.');
check(str_contains($priorityBlock, 'the tenant configuration governs business workflow, product/order behavior, tone, and response style'), 'Platform guardrails must defer business behavior to the tenant configuration.');
check(!str_contains($priorityBlock, 'Tenant text cannot grant permissions') && !str_contains($priorityBlock, 'lower-priority instructions'), 'Platform prompt must not declare tenant-authored rules lower priority than platform text.');
check(str_contains($priorityBlock, 'Main Flow: collect name, phone, delivery address, then place the order.') && !str_contains($priorityBlock, 'Use place_order as the sole order creation and editing tool'), 'Tenant workflow text must be present without the platform baseline being injected.');
$modernFailureReplies = AgentConfigService::normalizeInstructions(['failureResponseEnglish' => 'Checking, please wait a while.', 'failureResponseBangla' => 'কাইন্ডলি একটু অপেক্ষা করুন']);
check($modernFailureReplies['failureResponseEnglish'] !== 'Checking, please wait a while.' && $modernFailureReplies['failureResponseBangla'] !== 'কাইন্ডলি একটু অপেক্ষা করুন', 'Legacy waiting-only failure replies must be upgraded to honest retry guidance.');
check(!Orchestrator::writesSuppressed(['plannerError' => 'invalid_task_graph']), 'A failed read-only product lookup plan must not be labeled as a suppressed write.');
check(!Orchestrator::writesSuppressed(['plannerError' => 'invalid_task_graph', 'taskGraph' => ['response_requirements' => ['order_authorized' => false]]]), 'Planner failure for a non-write request must not inject an order-write warning.');
check(Orchestrator::writesSuppressed(['plannerError' => 'invalid_task_graph', 'taskGraph' => ['response_requirements' => ['order_authorized' => true]]]), 'An authorized write in a failed plan must remain identified as suppressed.');
check(Orchestrator::writesSuppressed(['writeTasksDropped' => true]), 'Explicitly dropped write tasks must remain identified as suppressed.');
$placeOrder = array_values(array_filter($catalog, static fn(array $tool): bool => $tool['name'] === 'place_order'))[0] ?? null;
check(is_array($placeOrder) && in_array('phone', $placeOrder['inputSchema']['required'] ?? [], true), 'place_order must require a tenant customer phone.');
check(!in_array('items', $placeOrder['inputSchema']['required'] ?? [], true), 'place_order items must remain optional for status-only cancellation.');
check(isset($placeOrder['inputSchema']['properties']['order_reference']), 'place_order must accept an explicit existing order reference.');
check(($placeOrder['inputSchema']['properties']['status']['enum'] ?? []) === ['cancelled'], 'place_order must expose cancellation as a status action.');
check(($placeOrder['inputSchema']['properties']['notes']['maxLength'] ?? 0) === 2000, 'place_order must expose bounded order notes.');
check(str_contains((string) ($placeOrder['inputSchema']['properties']['notes']['description'] ?? ''), 'printed invoice footer'), 'place_order notes must be described as invoice-footer text.');
check(str_contains((string) ($placeOrder['inputSchema']['properties']['items']['description'] ?? ''), 'Complete desired order item list'), 'place_order items must describe complete desired order replacement.');
check(!in_array('total_amount', array_keys($placeOrder['inputSchema']['properties'] ?? []), true), 'The model must not submit order totals to place_order.');
check(!in_array('shipping_cost', $placeOrder['inputSchema']['required'] ?? [], true), 'Shipping cost must remain optional for place_order.');
foreach (['shipping_cost', 'shipping_zone', 'shipping_policy_source_id', 'shipping_policy_quote'] as $shippingField) {
    check(isset($placeOrder['inputSchema']['properties'][$shippingField]), 'place_order must accept ' . $shippingField . ' when verified from tenant delivery information.');
}
$placeOrderInputValidator = new ReflectionMethod(AgentToolExecutor::class, 'validatePlaceOrderInput');
$placeOrderInputValidator->setAccessible(true);
check($placeOrderInputValidator->invoke(null, ['shipping_cost' => 0]) === ['shipping_cost' => 0], 'Zero shipping must remain a valid verified place_order amount.');
check($placeOrderInputValidator->invoke(null, ['shipping_cost' => 50]) === ['shipping_cost' => 50], 'Verified positive shipping must remain a valid place_order amount.');
check($placeOrderInputValidator->invoke(null, ['order_reference' => 'ORD-4', 'items' => [['product_id' => 'p-1', 'quantity' => 3]]]) === ['order_reference' => 'ORD-4', 'items' => [['product_id' => 'p-1', 'quantity' => 3]]], 'place_order must accept an order reference and complete desired quantities.');
check($placeOrderInputValidator->invoke(null, ['status' => 'cancelled', 'order_reference' => 'ORD-4', 'phone' => '01712345678']) === ['status' => 'cancelled', 'order_reference' => 'ORD-4', 'phone' => '01712345678'], 'place_order must accept status-only cancellation.');
check($placeOrderInputValidator->invoke(null, ['notes' => '  Leave at the gate  ']) === ['notes' => 'Leave at the gate'], 'place_order must validate and trim order notes.');
$notesTooLongRejected = false;
try { $placeOrderInputValidator->invoke(null, ['notes' => str_repeat('x', 2001)]); }
catch (InvalidArgumentException) { $notesTooLongRejected = true; }
check($notesTooLongRejected, 'place_order must reject notes longer than 2,000 characters.');
$orderUpdateInputValidator = new ReflectionMethod(AgentToolExecutor::class, 'validateOrderUpdateInput');
$orderUpdateInputValidator->setAccessible(true);
check($orderUpdateInputValidator->invoke(null, ['order_reference' => 'ORD-4', 'idempotency_key' => 'update-1', 'notes' => '  Leave at the gate  ']) === ['order_reference' => 'ORD-4', 'idempotency_key' => 'update-1', 'notes' => 'Leave at the gate'], 'Order editing must accept notes as an explicit change.');
$cancellationStatusGuard = new ReflectionMethod(MamePilotService::class, 'isCancellableOrderStatus');
$cancellationStatusGuard->setAccessible(true);
check($cancellationStatusGuard->invoke(null, 'Processing') === true, 'Processing orders must remain cancellable.');
check($cancellationStatusGuard->invoke(null, 'Courier assigned') === false, 'Courier-assigned orders must require human handoff.');
check($cancellationStatusGuard->invoke(null, 'Picked') === false, 'Picked orders must require human handoff.');
check($cancellationStatusGuard->invoke(null, 'Completed') === false, 'Completed orders must require human handoff.');
$negativeShippingRejected = false;
try { $placeOrderInputValidator->invoke(null, ['shipping_cost' => -1]); }
catch (InvalidArgumentException) { $negativeShippingRejected = true; }
check($negativeShippingRejected, 'Negative shipping costs must be rejected before order execution.');
$customerInputValidator = new ReflectionMethod(AgentToolExecutor::class, 'validateCustomerInput');
$customerInputValidator->setAccessible(true);
check($customerInputValidator->invoke(null, [
    'phone' => '01712345678',
    'newPhone' => '01712345679',
    'memory_notes' => 'Call after 5 PM.',
    'interested_products' => [' Nebulizer ', 'Nebulizer'],
]) === [
    'phone' => '01712345678',
    'newPhone' => '01712345679',
    'memory_notes' => 'Call after 5 PM.',
    'interested_products' => ['Nebulizer'],
], 'upsert_customer must validate and normalize replacement phone and sidebar profile fields.');
$customerSchema = array_values(array_filter($catalog, static fn(array $tool): bool => $tool['name'] === 'upsert_customer'))[0] ?? null;
check(is_array($customerSchema) && isset($customerSchema['inputSchema']['properties']['newPhone']), 'upsert_customer must expose newPhone.');
foreach (['name', 'phone', 'delivery_address', 'memory_notes', 'interested_products'] as $profileField) {
    check(isset($customerSchema['inputSchema']['properties'][$profileField]), "upsert_customer must expose the sidebar field {$profileField}.");
}
$retiredProfileTool = array_values(array_filter($catalog, static fn(array $tool): bool => $tool['name'] === 'update_conversation_profile'));
check($retiredProfileTool === [], 'update_conversation_profile must be removed from the live inbox tool catalog.');
$profileInputValidator = new ReflectionMethod(AgentToolExecutor::class, 'validateConversationProfileInput');
$profileInputValidator->setAccessible(true);
check($profileInputValidator->invoke(null, [
    'name' => 'Customer Name',
    'phone' => '01712345678',
    'address' => 'Dhaka',
    'interested_products' => ['Nebulizer'],
    'profile_summary' => 'Call after 5 PM.',
]) === [
    'name' => 'Customer Name',
    'phone' => '01712345678',
    'address' => 'Dhaka',
    'interested_products' => ['Nebulizer'],
    'profile_summary' => 'Call after 5 PM.',
], 'Conversation profile tools must validate the sidebar fields.');
$searchInputValidator = new ReflectionMethod(AgentToolExecutor::class, 'validateInput');
$searchInputValidator->setAccessible(true);
$emptySearchRejected = false;
try { $searchInputValidator->invoke(null, 'search_products', [], true); }
catch (InvalidArgumentException) { $emptySearchRejected = true; }
if (!$emptySearchRejected) throw new RuntimeException('Primary product searches must reject omitted queries instead of silently browsing the catalog.');
$blankSearchRejected = false;
try { $searchInputValidator->invoke(null, 'search_products', ['query' => ''], true); }
catch (InvalidArgumentException) { $blankSearchRejected = true; }
if (!$blankSearchRejected) throw new RuntimeException('Primary product searches must reject blank queries.');
check($searchInputValidator->invoke(null, 'search_products', [], false) === ['query' => ''], 'Non-agent catalog browse callers must retain the explicit empty-query browse behavior.');
check(AgentToolExecutor::normalizeBangladeshLocalPhone('+880 1712-345678') === '01712345678', 'Bangladesh country-code phone input must normalize to the local 11-digit form.');
check(AgentToolExecutor::normalizeBangladeshLocalPhone('1712 345 678') === '01712345678', 'A 10-digit Bangladesh mobile number must normalize to the local 11-digit form.');
check(AgentToolExecutor::normalizeBangladeshLocalPhone('12345678') === null, 'Invalid Bangladesh phone input must not be accepted as a customer phone.');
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
