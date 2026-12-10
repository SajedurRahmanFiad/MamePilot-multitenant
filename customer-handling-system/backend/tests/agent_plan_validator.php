<?php
declare(strict_types=1);

final class Database
{
    public static function fetchAll(string $sql, array $params = []): array
    {
        $available = $params['t'] === 'tenant-a' && in_array('p1', array_values(array_filter($params, 'is_string')), true);
        return $available ? [['id' => 'p1']] : [];
    }
}
final class MamePilotService
{
    public static function catalogueProducts(string $tenantId, array $ids): array
    {
        return $tenantId === 'tenant-a' && in_array('p1', $ids, true) ? [['id' => 'p1']] : [];
    }
}
require_once __DIR__ . '/../src/Services/AgentPlanValidator.php';

$catalog = [
    'product_discovery' => ['requiredInputs' => ['query'], 'optionalInputs' => ['hard_requirements', 'preferences', 'budget'], 'inputTypes' => ['query' => 'string', 'hard_requirements' => 'object', 'preferences' => 'object', 'budget' => ['string', 'number']], 'outputs' => ['product_ids', 'matches', 'rejected_candidates'], 'outputTypes' => ['product_ids' => 'array', 'matches' => 'array', 'rejected_candidates' => 'array']],
    'product_facts' => ['requiredInputs' => ['requested_fields'], 'optionalInputs' => ['product_ids'], 'inputTypes' => ['product_ids' => 'array', 'requested_fields' => 'array'], 'fieldOptions' => ['description', 'specifications', 'price', 'stock_count', 'variants'], 'outputs' => ['products'], 'outputTypes' => ['products' => 'array'], 'maxProductIds' => 5],
    'business_knowledge' => ['requiredInputs' => ['query'], 'optionalInputs' => [], 'outputs' => ['evidence']],
    'customer_orders' => ['requiredInputs' => [], 'optionalInputs' => [], 'outputs' => ['orders']],
    'delivery' => ['requiredInputs' => [], 'optionalInputs' => ['location'], 'inputTypes' => ['location' => 'string'], 'outputs' => ['options'], 'outputTypes' => ['options' => 'array']],
    'customer_management' => ['requiredInputs' => [], 'optionalInputs' => ['name', 'phone', 'delivery_address'], 'inputTypes' => ['name' => 'string', 'phone' => 'string', 'delivery_address' => 'string'], 'outputs' => ['customer_id'], 'outputTypes' => ['customer_id' => 'string'], 'access' => 'write'],
    'order_handling' => ['requiredInputs' => [], 'optionalInputs' => ['customer_id', 'product_id', 'product_ids', 'quantity', 'delivery_address', 'delivery_options'], 'inputTypes' => ['customer_id' => 'string', 'product_id' => 'string', 'product_ids' => 'array', 'quantity' => 'integer', 'delivery_address' => 'string', 'delivery_options' => 'array'], 'outputs' => ['order_id'], 'outputTypes' => ['order_id' => 'string'], 'upstreamInputBindings' => ['delivery:options' => 'delivery_options'], 'access' => 'write'],
];
$base = ['intents' => ['product_question'], 'requirements' => ['hard' => [], 'preferences' => [], 'unknown' => []], 'response_requirements' => ['needs_customer_reply' => true, 'needs_human_handover' => false, 'order_authorized' => false]];
$check = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$validate = static fn(array $tasks): array => AgentPlanValidator::validate($GLOBALS['base'] + ['tasks' => $tasks], $GLOBALS['catalog']);

// Exact, previously resolved product ID: no discovery dependency is needed.
$exact = $validate([['id' => 'facts', 'specialist' => 'product_facts', 'objective' => 'Read requested specifications', 'depends_on' => [], 'inputs' => ['product_ids' => ['p1'], 'requested_fields' => ['specifications']], 'inputs_from_tasks' => [], 'required_outputs' => ['products']]]);
$check($exact['valid'], 'Exact product ID should allow Product Facts directly.');
$tenantExact = AgentPlanValidator::validate($base + ['tasks' => [['id' => 'facts', 'specialist' => 'product_facts', 'objective' => 'Read stored specs', 'depends_on' => [], 'inputs' => ['product_ids' => ['p1'], 'requested_fields' => ['specifications']], 'inputs_from_tasks' => [], 'required_outputs' => ['products']]]], $catalog, 6, 'tenant-a', ['p1']);
$check($tenantExact['valid'], 'A verified product ID in the matching tenant should validate.');
$crossTenant = AgentPlanValidator::validate($base + ['tasks' => [['id' => 'facts', 'specialist' => 'product_facts', 'objective' => 'Read stored specs', 'depends_on' => [], 'inputs' => ['product_ids' => ['p1'], 'requested_fields' => ['specifications']], 'inputs_from_tasks' => [], 'required_outputs' => ['products']]]], $catalog, 6, 'tenant-b', ['p1']);
$check(!$crossTenant['valid'] && in_array('PRODUCT_ID_NOT_AVAILABLE', array_column($crossTenant['errors'], 'code'), true), 'A product ID must be checked against the current tenant catalog.');

// Natural recommendation: discovery provides IDs, then facts consumes them.
$chain = $validate([
    ['id' => 'discover', 'specialist' => 'product_discovery', 'objective' => 'Find matching products', 'depends_on' => [], 'inputs' => ['query' => 'wall mountable TV with YouTube under 40k'], 'inputs_from_tasks' => [], 'required_outputs' => ['product_ids']],
    ['id' => 'facts', 'specialist' => 'product_facts', 'objective' => 'Verify requested specifications', 'depends_on' => ['discover'], 'inputs' => ['requested_fields' => ['specifications']], 'inputs_from_tasks' => ['product_ids' => 'discover.product_ids'], 'required_outputs' => ['products']],
]);
$check($chain['valid'], 'Discovery to Product Facts dependency should validate.');

// Recover the model's observed task-graph shape from the latest playground turn:
// camelCase input key, reverse task reference, interpolation placeholder, and
// catalog fields mistakenly listed as specialist wrapper outputs.
$modelPlan = $base + ['tasks' => [
    ['id' => 'discover', 'specialist' => 'product_discovery', 'objective' => 'Find the requested product', 'depends_on' => [], 'inputs' => ['query' => '303 Mesh Nebulizer'], 'inputs_from_tasks' => [], 'required_outputs' => ['product_ids']],
    ['id' => 'facts', 'specialist' => 'product_facts', 'objective' => 'Read requested catalog fields', 'depends_on' => ['discover'], 'inputs' => ['product_ids' => ['{{discover.product_ids}}'], 'requestedFields' => ['price', 'stock_count', 'variants']], 'inputs_from_tasks' => ['discover' => 'product_ids'], 'required_outputs' => ['price', 'stock_count', 'variants']],
]];
$normalized = AgentPlanValidator::normalizeModelOutput($modelPlan, $catalog);
$normalizedFacts = $normalized['plan']['tasks'][1];
$check($normalizedFacts['inputs'] === ['requested_fields' => ['price', 'stock_count', 'variants']], 'Model task placeholders should not be passed as literal product IDs, and camelCase input keys should normalize to the registered schema.');
$check($normalizedFacts['inputs_from_tasks'] === ['product_ids' => 'discover.product_ids'], 'Reverse task references should normalize to receiving-input -> task.output form.');
$check($normalizedFacts['required_outputs'] === ['products'], 'Requested catalog fields should not be confused with the registered Product Facts envelope output.');
$normalizedValidation = AgentPlanValidator::validate($normalized['plan'], $catalog);
$check($normalizedValidation['valid'], 'The observed malformed Product Facts graph should validate after contract-based normalization: ' . json_encode($normalizedValidation['errors']));

$arrayWrappedReference = $base + ['tasks' => [
    ['id' => 'discover', 'specialist' => 'product_discovery', 'objective' => 'Find the requested product', 'depends_on' => [], 'inputs' => ['query' => '303 Mesh Nebulizer'], 'inputs_from_tasks' => [], 'required_outputs' => ['product_ids']],
    ['id' => 'facts', 'specialist' => 'product_facts', 'objective' => 'Read requested catalog fields', 'depends_on' => ['discover'], 'inputs' => ['requested_fields' => ['price']], 'inputs_from_tasks' => ['product_ids' => ['discover.product_ids']], 'required_outputs' => ['products']],
]];
$arrayWrappedNormalized = AgentPlanValidator::normalizeModelOutput($arrayWrappedReference, $catalog);
$arrayWrappedFacts = $arrayWrappedNormalized['plan']['tasks'][1];
$check($arrayWrappedFacts['inputs_from_tasks'] === ['product_ids' => 'discover.product_ids'], 'A single-element array-wrapped task reference should normalize to task_id.output_field.');
$check(AgentPlanValidator::validate($arrayWrappedNormalized['plan'], $catalog)['valid'], 'Array-wrapped upstream references should remain valid after normalization.');

$orderBase = $base;
$orderBase['intents'] = ['order_placement'];
$orderBase['response_requirements']['order_authorized'] = true;
$badOrderGraph = $orderBase + ['tasks' => [
    ['id' => 'customer', 'specialist' => 'customer_management', 'objective' => 'Resolve the customer', 'depends_on' => [], 'inputs' => ['name' => 'Customer', 'phone' => '01234567890'], 'inputs_from_tasks' => [], 'required_outputs' => ['customer_id']],
    ['id' => 'delivery', 'specialist' => 'delivery', 'objective' => 'Resolve verified delivery fee options', 'depends_on' => [], 'inputs' => ['location' => 'Uttara'], 'inputs_from_tasks' => [], 'required_outputs' => ['options']],
    ['id' => 'create_order', 'specialist' => 'order_handling', 'objective' => 'Create the authorized order', 'depends_on' => ['customer', 'delivery'], 'inputs' => ['product_id' => 'p1', 'quantity' => 1], 'inputs_from_tasks' => ['customer_id' => 'customer.customer_id', 'shipping_cost' => 'delivery.options[0].fee'], 'required_outputs' => ['order_id']],
]];
$normalizedOrder = AgentPlanValidator::normalizeModelOutput($badOrderGraph, $catalog);
$orderTask = $normalizedOrder['plan']['tasks'][2];
$check($orderTask['inputs']['product_ids'] === ['p1'] && !isset($orderTask['inputs']['product_id']), 'A scalar product ID should normalize to the order contract product_ids list.');
$check($orderTask['inputs_from_tasks']['delivery_options'] === 'delivery.options', 'Nested Delivery option references should bind the whole options array to the registered receiving input.');
$check(!isset($orderTask['inputs_from_tasks']['shipping_cost']), 'A delivery options array must not be wired directly to a numeric shipping cost.');
$check(AgentPlanValidator::validate($normalizedOrder['plan'], $catalog, 6, null, ['p1'])['valid'], 'The malformed order graph from the latest conversation should validate after applying registered input bindings.');

// Independent order and product branches are one ready batch.
$independent = [
    ['id' => 'discover', 'specialist' => 'product_discovery', 'objective' => 'Find products', 'depends_on' => [], 'inputs' => ['query' => 'webcam'], 'inputs_from_tasks' => [], 'required_outputs' => ['product_ids']],
    ['id' => 'orders', 'specialist' => 'customer_orders', 'objective' => 'Check current customer orders', 'depends_on' => [], 'inputs' => [], 'inputs_from_tasks' => [], 'required_outputs' => ['orders']],
];
$batches = AgentPlanValidator::readyBatches($independent);
$check(count($batches) === 1 && count($batches[0]) === 2, 'Independent tasks must remain independently schedulable.');

// Product information and a policy answer can be fetched independently.
$mixed = $validate([
    ['id' => 'discover', 'specialist' => 'product_discovery', 'objective' => 'Find a wall mountable television within the stated budget', 'depends_on' => [], 'inputs' => ['query' => 'wall mountable TV', 'budget' => 40000, 'hard_requirements' => ['mountable' => true], 'preferences' => ['youtube' => true]], 'inputs_from_tasks' => [], 'required_outputs' => ['product_ids']],
    ['id' => 'policy', 'specialist' => 'business_knowledge', 'objective' => 'Find the relevant return policy', 'depends_on' => [], 'inputs' => ['query' => 'return policy'], 'inputs_from_tasks' => [], 'required_outputs' => ['evidence']],
    ['id' => 'facts', 'specialist' => 'product_facts', 'objective' => 'Verify requested television specifications', 'depends_on' => ['discover'], 'inputs' => ['requested_fields' => ['specifications']], 'inputs_from_tasks' => ['product_ids' => 'discover.product_ids'], 'required_outputs' => ['products']],
]);
$check($mixed['valid'], 'Product and policy tasks should validate with only the product facts dependency.');
$mixedBatches = AgentPlanValidator::readyBatches([
    ['id' => 'discover', 'depends_on' => []], ['id' => 'policy', 'depends_on' => []], ['id' => 'facts', 'depends_on' => ['discover']],
]);
$check(count($mixedBatches) === 2 && count($mixedBatches[0]) === 2 && count($mixedBatches[1]) === 1, 'Only dependent work should be scheduled in a later batch.');

$missingIds = $validate([['id' => 'facts', 'specialist' => 'product_facts', 'objective' => 'Read specs', 'depends_on' => [], 'inputs' => ['requested_fields' => ['specifications']], 'inputs_from_tasks' => [], 'required_outputs' => ['products']]]);
$check(!$missingIds['valid'] && in_array('MISSING_RESOLVED_PRODUCT_IDS', array_column($missingIds['errors'], 'code'), true), 'Product Facts without IDs must be rejected.');

$cycle = $validate([
    ['id' => 'a', 'specialist' => 'customer_orders', 'objective' => 'Check orders', 'depends_on' => ['b'], 'inputs' => [], 'inputs_from_tasks' => [], 'required_outputs' => ['orders']],
    ['id' => 'b', 'specialist' => 'business_knowledge', 'objective' => 'Search policy', 'depends_on' => ['a'], 'inputs' => ['query' => 'returns'], 'inputs_from_tasks' => [], 'required_outputs' => ['evidence']],
]);
$check(!$cycle['valid'] && in_array('CIRCULAR_DEPENDENCY', array_column($cycle['errors'], 'code'), true), 'Circular dependencies must be rejected.');

$badReference = $validate([
    ['id' => 'discover', 'specialist' => 'product_discovery', 'objective' => 'Find product', 'depends_on' => [], 'inputs' => ['query' => 'webcam'], 'inputs_from_tasks' => [], 'required_outputs' => ['product_ids']],
    ['id' => 'facts', 'specialist' => 'product_facts', 'objective' => 'Read specs', 'depends_on' => [], 'inputs' => ['requested_fields' => ['specifications']], 'inputs_from_tasks' => ['product_ids' => 'discover.product_ids'], 'required_outputs' => ['products']],
]);
$check(!$badReference['valid'] && in_array('MISSING_REQUIRED_DEPENDENCY', array_column($badReference['errors'], 'code'), true), 'References without dependency edges must be rejected.');

echo "Agent plan validator fixtures passed.\n";
