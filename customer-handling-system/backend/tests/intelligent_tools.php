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
            return $GLOBALS['intelligent_tool_settings'][$key] ?? null;
        }
    }
}

namespace {
    use App\Config;

    require_once __DIR__ . '/../src/Services/AgentTrace.php';
    require_once __DIR__ . '/../src/Services/AgentIntelligentToolService.php';

    final class Database
    {
        public static function fetchAll(string $query, array $params = []): array
        {
            return $GLOBALS['intelligent_tool_candidates'];
        }
    }

    final class AgentConfigService
    {
        public static function promptPipelineLayers(string $tenantId, string $layerType): array
        {
            return [['systemPrompt' => 'Use only the supplied sanitized candidate indicators.']];
        }
    }

    final class AgentToolExecutor
    {
        public static function discoveryProductCandidates(string $tenantId, string $query): array
        {
            return $GLOBALS['intelligent_tool_retrieval'] ?? ['searchMode' => 'semantic'];
        }

        public static function productDetailsByIds(string $tenantId, array $ids): array
        {
            return ['products' => array_values(array_filter(MamePilotService::catalogueProducts($tenantId), static fn(array $product): bool => in_array((string) $product['id'], $ids, true)))];
        }

        public static function normalizePhoneDigits(string $phone): string
        {
            return preg_replace('/\D+/', '', $phone) ?? '';
        }
    }

    final class MamePilotService
    {
        public static string $lastTenantId = '';
        public static string $lastQuery = '';

        public static function searchCustomerCandidates(string $tenantId, string $query): array
        {
            self::$lastTenantId = $tenantId;
            self::$lastQuery = $query;
            return $GLOBALS['intelligent_tool_candidates'];
        }

        public static function catalogueProducts(string $tenantId): array
        {
            return [['id' => 'product-1', 'name' => 'Angle Grinder', 'sku' => 'GR-1', 'description' => 'A compact 4-inch grinder.', 'price' => 2500, 'currency' => 'BDT']];
        }
    }

    final class TenantVectorStore
    {
        public static bool $failSearch = false;

        public static function syncTenantProducts(string $tenantId, array $products): void
        {
            if (self::$failSearch) throw new RuntimeException('test semantic store unavailable');
        }

        public static function searchProductCatalog(string $tenantId, string $query, int $limit): array
        {
            return [['id' => 'product:product-1', 'score' => 0.91]];
        }
    }

    final class TestIntelligentProvider
    {
        public function name(): string
        {
            return 'test provider';
        }
    }

    final class LLMFactory
    {
        public static function platformModelReference(string $profileId): string
        {
            return 'platform:' . $profileId;
        }

        public static function forModel(string $reference, bool $tenantLocal): TestIntelligentProvider
        {
            return new TestIntelligentProvider();
        }

        public static function cacheSessionId(string $tenantId, string $sessionId): string
        {
            return 'test-session';
        }
    }

    final class AgentRegistry
    {
        public static array $messages = [];
        public static array $options = [];
        public static bool $fail = false;

        public static function get(string $agentId): array
        {
            return ['settings' => ['maxCandidates' => 60]];
        }

        public static function completeStructuredWithRetry(
            string $agentId,
            TestIntelligentProvider $provider,
            array $messages,
            array $options,
            ?callable $onActivity,
            int $attempts,
            array $schema,
        ): array {
            self::$messages = $messages;
            self::$options = $options;
            if (self::$fail) throw new RuntimeException('test ranking provider unavailable');
            $matches = $agentId === 'product_discovery'
                ? [['productId' => 'product-1', 'relevanceScore' => 0.96, 'reason' => 'Matches the requested grinder.']]
                : [['candidateKey' => 'candidate_2', 'relevanceScore' => 0.94, 'reason' => 'Requested customer match.']];
            return [
                'output' => ['matches' => $matches],
                'completion' => ['model' => $options['model'], 'provider' => $provider->name()],
            ];
        }
    }

    $GLOBALS['mamepilot_config'] = new Config();
    $GLOBALS['intelligent_tool_settings'] = [
        'customerHandlingTools' => [
            'primaryModelId' => 'primary-profile',
            'toolModelAssignments' => [
                'search_customers' => ['modelId' => 'customer-profile', 'fallbackModelId' => null],
                'search_products' => ['modelId' => 'product-profile', 'fallbackModelId' => null],
            ],
        ],
        'llmSettings' => [
            'configurations' => [
                ['id' => 'primary-profile', 'enabled' => true],
                ['id' => 'customer-profile', 'enabled' => true],
                ['id' => 'product-profile', 'enabled' => true],
            ],
            'assignments' => [],
        ],
    ];
    $GLOBALS['intelligent_tool_candidates'] = [
        ['id' => 'tenant-customer-1', 'mamepilot_customer_id' => 'mamepilot-customer-1', 'customer_number' => 'CUS-001', 'name' => 'Alice Example', 'phone' => '8801711111111', 'city' => 'Dhaka'],
        ['id' => 'tenant-customer-2', 'mamepilot_customer_id' => 'mamepilot-customer-2', 'customer_number' => 'CUS-002', 'name' => 'Alice Smith', 'phone' => '8801712345678', 'city' => 'Chattogram'],
    ];

    $result = AgentIntelligentToolService::searchCustomers(
        'tenant-one',
        'Find Alice Example, phone +8801712345678, alice@example.com',
        'test-run',
    );
    $serializedPrompt = json_encode(AgentRegistry::$messages, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
    if (str_contains($serializedPrompt, '8801712345678')) throw new RuntimeException('Customer search sent a phone number to the assigned LLM.');
    if (str_contains($serializedPrompt, 'alice@example.com')) throw new RuntimeException('Customer search sent an email address to the assigned LLM.');
    if (str_contains($serializedPrompt, 'Alice Example') || str_contains($serializedPrompt, 'Alice Smith')) throw new RuntimeException('Customer search sent customer names to the assigned LLM.');
    if (AgentRegistry::$options['model'] !== 'platform:customer-profile') throw new RuntimeException('Customer search did not use its independent shared model profile.');
    if (MamePilotService::$lastTenantId !== 'tenant-one' || MamePilotService::$lastQuery !== 'Find Alice Example, phone +8801712345678, alice@example.com') throw new RuntimeException('Customer search did not query the active tenant MamePilot customer source.');
    if (($result['matches'][0]['customerId'] ?? '') !== 'tenant-customer-2') throw new RuntimeException('Customer search did not map the model-ranked candidate back to its tenant record.');
    if (($result['matches'][0]['mamepilotCustomerId'] ?? '') !== 'mamepilot-customer-2') throw new RuntimeException('Customer search did not return the matched MamePilot customer ID.');
    if (($result['matches'][0]['phoneMasked'] ?? '') !== '*********5678') throw new RuntimeException('Customer search returned an unmasked phone number.');

    $productResult = AgentIntelligentToolService::discoverProducts(
        'tenant-one',
        'Do you have a grinder? Call +8801712345678 or email buyer@example.com.',
        'product-run',
    );
    $productPrompt = json_encode(AgentRegistry::$messages, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
    if (str_contains($productPrompt, '+8801712345678') || str_contains($productPrompt, 'buyer@example.com')) throw new RuntimeException('Product discovery sent contact details to the ranking model.');
    if (!str_contains($productPrompt, '[phone redacted]') || !str_contains($productPrompt, '[email redacted]')) throw new RuntimeException('Product discovery did not redact contact details before ranking.');
    if (($productResult['matches'][0]['productId'] ?? '') !== 'product-1') throw new RuntimeException('Product discovery failed to rank the supplied grinder candidate.');
    if (!str_contains((string) ($productPrompt), 'internal product candidate ranker') || !str_contains((string) ($productPrompt), 'Never omit the matches field')) throw new RuntimeException('Product ranking did not receive its dedicated strict output instructions.');

    AgentRegistry::$fail = true;
    $fallbackEvents = [];
    $customerFallback = AgentIntelligentToolService::searchCustomers(
        'tenant-one',
        'Find Alice Example, phone +8801712345678',
        'customer-fallback-run',
        static function (array $event) use (&$fallbackEvents): void { $fallbackEvents[] = $event; },
    );
    AgentRegistry::$fail = false;
    if (($customerFallback['matches'][0]['customerId'] ?? '') !== 'tenant-customer-2') throw new RuntimeException('Customer search did not preserve a strong exact-contact match when its ranking model failed.');
    if (!in_array('fallback', array_column($fallbackEvents, 'status'), true)) throw new RuntimeException('Customer search did not report its deterministic identity fallback.');

    $GLOBALS['intelligent_tool_retrieval'] = [
        'searchMode' => 'semantic',
        'matches' => [['productId' => 'product-1', 'name' => 'Angle Grinder', 'relevanceScore' => 0.8, 'matchReason' => 'Matched catalog terms.']],
        'product_ids' => ['product-1'],
        'products' => [['id' => 'product-1', 'name' => 'Angle Grinder']],
        'candidate_products' => [['productId' => 'product-1']],
    ];
    TenantVectorStore::$failSearch = true;
    $catalogFallback = AgentIntelligentToolService::discoverProducts('tenant-one', 'angle grinder', 'catalog-fallback-run');
    TenantVectorStore::$failSearch = false;
    unset($GLOBALS['intelligent_tool_retrieval']);
    if (($catalogFallback['matches'][0]['productId'] ?? '') !== 'product-1' || ($catalogFallback['rankedBy']['provider'] ?? '') !== 'tenant catalog search fallback') {
        throw new RuntimeException('Product search did not fall back to tenant-scoped database catalog results when semantic retrieval failed.');
    }

    echo "Intelligent tool privacy, ranking contracts, product discovery, and tool fallback checks passed.\n";
}
