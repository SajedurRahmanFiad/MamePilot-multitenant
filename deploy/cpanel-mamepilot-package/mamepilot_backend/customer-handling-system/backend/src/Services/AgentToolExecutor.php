<?php
declare(strict_types=1);

/** Tenant-scoped tools; writes are enabled only through the validated order workflow. */
final class AgentToolExecutor
{
    /** Retired model-facing operations retained only for legacy orchestrator compatibility. */
    private const HIDDEN_LEGACY_TOOLS = ['create_customer', 'create_order', 'update_order'];
    private const RETIRED_TOOLS = ['inspect_attachment'];
    private const TOOLS = [
        'search_products' => ['label' => 'Search products', 'description' => 'Search the active tenant catalog using text, an original customer image attachment ID, or both. Use search_mode=text for text, image for an image-only request, and hybrid when both are present. image_url must be an attachment ID from this conversation, never a description or arbitrary URL. The configured product-search model ranks candidates; verify live facts through get_product_details.', 'requiresModel' => true],
        'search_customers' => ['label' => 'Search customers', 'description' => 'Search tenant MamePilot customers and use the configured customer-search model to rank safe candidate-match indicators; returns tenant customer IDs only when the evidence supports a match.', 'requiresModel' => true],
        'get_product_details' => ['label' => 'Get product details and availability', 'description' => 'Read authoritative current product facts from the active tenant catalog by verified product ID, including its full description and gallery image URLs, live availability, inventory status, stock count, current price, variants, and specifications. Use this to answer product questions; never infer stock from search results or memory.'],
        'search_business_knowledge' => ['label' => 'Search business knowledge', 'description' => 'Retrieve relevant published policies, FAQs, indexed sources, business details, and brand guidance.'],
        'get_customer_context' => ['label' => 'Get customer context', 'description' => 'Read the current customer profile and stored order history.'],
        'get_conversation_profile' => ['label' => 'Get conversation profile', 'description' => 'Read the name, phone, delivery address, interested products, and customer preferences saved for this conversation. Use this before asking for customer details or placing an order.'],
        'summarize_conversation' => ['label' => 'Summarize conversation', 'description' => 'Summarize the whole customer conversation with the configured shared summarization model. Use for conversation recaps, handoff context, or staff review. When the conversation reveals something significant to remember, the result is also appended to the Special note shown in the inbox conversation sidebar; an ordinary summary leaves that note unchanged.', 'requiresModel' => true],
        'list_customer_orders' => ['label' => 'List customer orders', 'description' => 'Read orders belonging to the current conversation customer.'],
        'lookup_delivery_options' => ['label' => 'Lookup delivery options', 'description' => 'Read configured delivery zones, fees, carriers, and COD availability.'],
        'get_business_settings' => ['label' => 'Get business settings', 'description' => 'Read business identity, public contact, and support hours.'],
        'upsert_customer' => ['label' => 'Resolve or save customer', 'description' => 'Resolve by tenant-scoped phone identity, then create or update the matching customer and the current conversation sidebar with explicitly verified fields. Supply newPhone only when changing the existing customer phone; phone remains the identity used to find the customer. Use interested_products for product interests and memory_notes for sidebar notes. The server normalizes supported Bangladesh phone formats to local 11-digit form.'],
        'create_customer' => ['label' => 'Create customer', 'description' => 'Create-only compatibility tool. If the phone already exists, returns the existing customer ID without changing it; continue with upsert_customer to save explicitly provided fields. Prefer upsert_customer for customer resolution and order flows. Requires name, Bangladesh mobile number, and delivery address.'],
        'place_order' => ['label' => 'Place order', 'description' => 'Resolve or create a customer and place an order from verified products and quantities. Only Draft orders may be changed in place. If the latest order is Processing or Courier assigned, do not change it: return a handoff message for staff review. If the latest order is in any other status, leave it untouched and create a new order. Items are append-only when editing a Draft: existing order lines and quantities are preserved, and matching products have their quantities increased.'],
        'order_status_lookup' => ['label' => 'Look up order status', 'description' => 'Read one order\'s current status and activity timeline for the current conversation customer, or for an explicitly supplied phone. The order is resolved the same way place_order resolves it: order_reference targets a specific order, otherwise the customer\'s current Draft/Processing order is used and the most recent order is the fallback. Timeline entries report clock times as period-of-day words (morning, noon, afternoon, evening, night) instead of exact times. Read-only: it never creates, edits, or cancels anything.'],
        'create_order' => ['label' => 'Create order', 'description' => 'Create an order for an existing tenant customer from verified product IDs and quantities. The server validates current stock and prices and calculates totals. Delivery coverage and fees are checked separately against tenant delivery policies; a configured zone is not required to persist the order.'],
        'update_order' => ['label' => 'Update order', 'description' => 'Apply explicitly requested changes to an active order owned by the current tenant and customer; server verifies and recalculates all item totals.'],
    ];

    public static function ensureCatalog(string $tenantId): void
    {
        foreach (self::HIDDEN_LEGACY_TOOLS as $legacyName) {
            Database::update('agent_tools', ['is_enabled' => 0], 'tenant_id = :t AND name = :n', ['t' => $tenantId, 'n' => $legacyName]);
        }
        foreach (self::RETIRED_TOOLS as $retiredName) {
            Database::update('agent_tools', ['is_enabled' => 0], 'tenant_id = :t AND name = :n', ['t' => $tenantId, 'n' => $retiredName]);
        }
        foreach (self::TOOLS as $name => $tool) {
            if (in_array($name, self::HIDDEN_LEGACY_TOOLS, true)) continue;
            $exists = Database::fetchOne('SELECT id, input_schema FROM agent_tools WHERE tenant_id = :t AND name = :n', ['t' => $tenantId, 'n' => $name]);
            if ($exists) {
                $updates = [];
                if (in_array($name, ['search_products', 'search_customers', 'summarize_conversation', 'search_business_knowledge', 'get_customer_context', 'upsert_customer', 'create_customer', 'place_order', 'create_order', 'order_status_lookup'], true)) {
                    $updates['description'] = $tool['description'];
                }
                if (in_array($name, ['search_products', 'search_customers', 'summarize_conversation'], true)) $updates['label'] = $tool['label'];
                if (in_array($name, ['create_customer', 'place_order', 'create_order', 'order_status_lookup'], true)) $updates['input_schema'] = Database::json(self::inputSchema($name));

                if ($name === 'search_products') {
                    $updates['input_schema'] = Database::json(self::inputSchema($name));
                }
                if ($name === 'create_order') {
                    $updates['input_schema'] = Database::json(self::inputSchema($name));
                }
                if ($updates !== []) Database::update('agent_tools', $updates, 'id = :id AND tenant_id = :t', ['id' => $exists['id'], 't' => $tenantId]);
                continue;
            }
            $schema = self::inputSchema($name);
            $write = self::isWriteTool($name);
            try {
                Database::insert('agent_tools', [
                    'id' => Util::id('tool'), 'tenant_id' => $tenantId, 'name' => $name,
                    'label' => $tool['label'], 'description' => $tool['description'],
                    'permission_level' => $write ? 'Write' : 'Read', 'classification' => $write ? 'write' : 'read',
                    'required_permissions' => Database::json([]), 'timeout_ms' => 3000,
                    'retry_policy' => Database::json(['maxRetries' => 0]), 'rate_limit' => Database::json(['perMinute' => 60]),
                    'approval_requirement' => 'autonomous', 'audit_logging' => 1,
                    'input_schema' => Database::json($schema), 'hardcoded_code_guardrails' => Database::json([$write ? 'Workflow-only write; tenant scope and idempotency are validated by the server' : 'Read-only; tenant scope is supplied by the server']),
                    'success_response_format' => Database::json(['ok' => true, 'data' => 'object']),
                    'failure_response_format' => Database::json(['ok' => false, 'error' => 'string']), 'is_enabled' => 1,
                ]);
            } catch (Throwable $e) {
                // A concurrent request may have created the same tenant tool.
                if (!Database::fetchOne('SELECT id FROM agent_tools WHERE tenant_id = :t AND name = :n', ['t' => $tenantId, 'n' => $name])) throw $e;
            }
        }
    }

    public static function discoveryProductCandidates(string $tenantId, string $query): array
    {
        return self::searchProducts($tenantId, $query);
    }

    public static function productDetailsByIds(string $tenantId, array $ids): array
    {
        return self::productDetails($tenantId, $ids);
    }

    public static function definitions(): array { return array_diff_key(self::TOOLS, array_fill_keys(self::HIDDEN_LEGACY_TOOLS, true)); }

    public static function isWriteTool(string $toolName): bool
    {
        return in_array($toolName, ['upsert_customer', 'create_customer', 'place_order', 'create_order', 'update_order'], true);
    }

    public static function defaultCatalog(): array
    {
        $catalog = [];
        foreach (self::definitions() as $name => $tool) {
            $write = self::isWriteTool($name);
            $catalog[] = [
                'id' => $name,
                'name' => $name,
                'label' => $tool['label'],
                'description' => $tool['description'],
                'requiresModel' => (bool) ($tool['requiresModel'] ?? false),
                'permissionLevel' => $write ? 'Write' : 'Read',
                'classification' => $write ? 'write' : 'read',
                'requiredPermissions' => [],
                'applicableTenant' => 'All tenants',
                'timeoutMs' => 3000,
                'retryPolicy' => ['maxRetries' => 0, 'backoffMs' => 0, 'retryableStatuses' => []],
                'rateLimit' => ['requestsPerMin' => 60, 'burstLimit' => 60],
                'approvalRequirement' => 'autonomous',
                'auditLogging' => true,
                'inputSchema' => self::inputSchema($name),
                'hardcodedCodeGuardrails' => [$write ? 'Workflow-only write; tenant scope and idempotency are validated by the server' : 'Read-only; tenant scope is supplied by the server'],
                'successResponseFormat' => ['ok' => true, 'data' => 'object'],
                'failureResponseFormat' => ['ok' => false, 'error' => 'string'],
                'isEnabled' => true,
                'stats' => ['callsToday' => 0, 'successRate' => 100, 'avgExecutionMs' => 0],
            ];
        }
        return $catalog;
    }

    private static function inputSchema(string $name): array
    {
        return match ($name) {
            'search_products' => ['type' => 'object', 'properties' => ['query' => ['type' => 'string', 'maxLength' => 500, 'description' => 'Text request or product requirements. Required for text and hybrid mode.'], 'image_url' => ['type' => 'string', 'maxLength' => 128, 'description' => 'Original uploaded image attachment ID from this conversation. Required for image and hybrid mode.'], 'search_mode' => ['type' => 'string', 'enum' => ['text', 'image', 'hybrid']]], 'required' => ['search_mode'], 'additionalProperties' => false],
            'search_business_knowledge' => ['type' => 'object', 'properties' => ['query' => ['type' => 'string']], 'required' => ['query']],
            'search_customers' => ['type' => 'object', 'properties' => ['query' => ['type' => 'string', 'description' => 'Customer name, city, customer number, or other search description.']], 'required' => ['query']],
            'get_product_details' => ['type' => 'object', 'properties' => ['productIds' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 5, 'description' => 'Verified product IDs from this tenant catalog'], 'requestedFields' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['description', 'image_urls', 'image_description', 'specifications', 'variants', 'compatibility', 'price', 'discounted_price', 'currency', 'inventory_status', 'stock_count', 'warranty_info', 'shipping_restrictions', 'product_url', 'sku', 'category']], 'description' => 'Product description and gallery URLs are available. Ask for inventory_status and stock_count when the customer asks about availability.']], 'required' => ['productIds']],
            'get_customer_context', 'list_customer_orders' => ['type' => 'object', 'properties' => ['phone' => ['type' => 'string', 'description' => 'Optional tenant-scoped customer lookup phone explicitly supplied for this request.']], 'required' => []],
            'get_conversation_profile' => ['type' => 'object', 'properties' => [], 'required' => []],
            'summarize_conversation' => ['type' => 'object', 'properties' => ['focus' => ['type' => 'string', 'maxLength' => 300, 'description' => 'Optional staff or agent focus for the summary']], 'required' => []],
            'lookup_delivery_options' => ['type' => 'object', 'properties' => ['location' => ['type' => 'string']], 'required' => []],
            'upsert_customer' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string', 'description' => 'Verified customer name; also updates this conversation sidebar'], 'phone' => ['type' => 'string', 'description' => 'Current phone number used to identify the customer'], 'newPhone' => ['type' => 'string', 'description' => 'Optional replacement phone number; phone remains the identity used to find the customer'], 'email' => ['type' => 'string'], 'city' => ['type' => 'string'], 'delivery_address' => ['type' => 'string', 'description' => 'Verified delivery address; also updates this conversation sidebar'], 'channel' => ['type' => 'string'], 'language' => ['type' => 'string'], 'memory_notes' => ['type' => 'string', 'description' => 'Customer memory notes; also displayed as this conversation sidebar notes'], 'interested_products' => ['type' => 'array', 'items' => ['type' => 'string', 'maxLength' => 180], 'maxItems' => 30, 'description' => 'Product names the customer is interested in; saved to this conversation sidebar'], 'tags' => ['type' => 'array', 'items' => ['type' => 'string']]], 'required' => []],
            'create_customer' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string', 'minLength' => 1, 'description' => 'Required customer name'], 'phone' => ['type' => 'string', 'minLength' => 1, 'description' => 'Required Bangladesh mobile number; the server normalizes supported formats to local 11-digit form'], 'address' => ['type' => 'string', 'minLength' => 1, 'description' => 'Required customer delivery address']], 'required' => ['name', 'phone', 'address']],
            'place_order' => ['type' => 'object', 'properties' => ['order_reference' => ['type' => 'string', 'maxLength' => 100, 'description' => 'Existing order ID or order number. Required for cancellation; optional for item edits'], 'status' => ['type' => 'string', 'enum' => ['cancelled'], 'description' => 'Set to cancelled to cancel an existing order. Courier-assigned or later stages require human handoff.'], 'name' => ['type' => 'string', 'description' => 'Customer name, omitted when available in the conversation profile'], 'phone' => ['type' => 'string', 'description' => 'Bangladesh mobile number, omitted when available in the conversation profile'], 'delivery_address' => ['type' => 'string', 'description' => 'Delivery address, omitted when available in the conversation profile'], 'delivery_location' => ['type' => 'string', 'description' => 'Optional city or locality for separate delivery-policy validation'], 'notes' => ['type' => 'string', 'maxLength' => 2000, 'description' => 'Optional customer-provided text appended to this order\'s printed invoice footer, in addition to the configured business footer'], 'shipping_cost' => ['type' => 'number', 'minimum' => 0, 'description' => 'Verified delivery fee from lookup_delivery_options or published delivery policy; omit or use 0 when no fee applies'], 'shipping_zone' => ['type' => 'string', 'maxLength' => 120, 'description' => 'Configured delivery zone matching the shipping fee, when available'], 'shipping_policy_source_id' => ['type' => 'string', 'maxLength' => 100, 'description' => 'Published policy or FAQ ID supporting a non-standard shipping fee'], 'shipping_policy_quote' => ['type' => 'string', 'maxLength' => 500, 'description' => 'Exact published quote containing the shipping fee'], 'items' => ['type' => 'array', 'description' => 'Complete desired order item list for create/edit calls. Every listed product is appended to the targeted order: existing order lines, products, and quantities are never replaced or removed, and a product already on the order has its quantity increased by the submitted quantity. Omit for cancellation.', 'items' => ['type' => 'object', 'properties' => ['product_id' => ['type' => 'string', 'description' => 'Verified tenant catalog product ID'], 'quantity' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000]], 'required' => ['product_id', 'quantity']], 'maxItems' => 20]], 'required' => ['phone']],
            'order_status_lookup' => ['type' => 'object', 'properties' => ['order_reference' => ['type' => 'string', 'maxLength' => 100, 'description' => 'Existing order ID or order number. Omit to resolve the customer\'s current Draft/Processing order, falling back to the most recent order.'], 'phone' => ['type' => 'string', 'description' => 'Optional tenant-scoped customer lookup phone explicitly supplied for this request.']], 'required' => []],
            'create_order' => ['type' => 'object', 'properties' => ['customer_id' => ['type' => 'string', 'description' => 'Existing tenant customer ID'], 'items' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['product_id' => ['type' => 'string', 'description' => 'Verified tenant catalog product ID'], 'quantity' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000]], 'required' => ['product_id', 'quantity'], 'maxItems' => 20], 'description' => 'Products and quantities only. Current prices and totals are calculated by the backend.'], 'delivery_address' => ['type' => 'string', 'description' => 'Optional new delivery address; existing customer address is used when omitted'], 'delivery_location' => ['type' => 'string', 'description' => 'Optional city or delivery zone; profile location/address is used when available']], 'required' => ['customer_id', 'items']],
            'update_order' => ['type' => 'object', 'properties' => ['order_reference' => ['type' => 'string'], 'customer_name' => ['type' => 'string'], 'customer_phone' => ['type' => 'string'], 'customer_email' => ['type' => 'string'], 'delivery_address' => ['type' => 'string'], 'items' => ['type' => 'array', 'description' => 'Complete desired order item list; omitted products are removed.', 'items' => ['type' => 'object', 'properties' => ['product_id' => ['type' => 'string'], 'quantity' => ['type' => 'integer']], 'required' => ['product_id', 'quantity']]], 'items_to_add' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['product_id' => ['type' => 'string'], 'quantity' => ['type' => 'integer']], 'required' => ['product_id', 'quantity']]], 'shipping_cost' => ['type' => 'number'], 'shipping_zone' => ['type' => 'string'], 'shipping_policy_source_id' => ['type' => 'string'], 'shipping_policy_quote' => ['type' => 'string'], 'idempotency_key' => ['type' => 'string']], 'required' => ['order_reference', 'idempotency_key']],
            default => ['type' => 'object', 'properties' => [], 'required' => []],
        };
    }

    public static function isEnabled(string $toolName, bool $tenantEnabled): bool
    {
        if (in_array($toolName, self::HIDDEN_LEGACY_TOOLS, true)) return false;
        return $tenantEnabled;
    }

    public static function isSharedToolEnabled(string $toolName, bool $tenantEnabled, ?array $settings): bool
    {
        // Retained for legacy callers; shared settings never authorize tenant tools.
        return $tenantEnabled;
    }

    public static function safeInputForTrace(array $input): array
    {
        if (array_key_exists('image_url', $input)) $input['image_url'] = '[attachment reference redacted]';
        foreach (['query', 'location'] as $key) {
            if (!isset($input[$key]) || !is_string($input[$key])) continue;
            $value = mb_substr($input[$key], 0, 240);
            $value = preg_replace('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', '[email]', $value) ?? $value;
            $input[$key] = preg_replace('/(?:\+?\d[\d\s().-]{7,}\d)/', '[phone]', $value) ?? $value;
        }
        foreach (['phone', 'newPhone', 'customer_phone', 'email', 'customer_email', 'name', 'customer_name', 'delivery_address', 'address', 'memory_notes', 'notes', 'profile_summary', 'interested_products'] as $key) if (array_key_exists($key, $input)) $input[$key] = str_contains($key, 'phone') ? self::maskPhone((string) $input[$key]) : '[' . $key . ' redacted]';
        return $input;
    }

    private static function maskPhone(string $phone): string
    {
        $digits = self::normalizePhoneDigits($phone);
        return strlen($digits) > 4 ? str_repeat('*', strlen($digits) - 4) . substr($digits, -4) : '[phone redacted]';
    }

    /** Convert supported Unicode decimal digits to ASCII before canonicalization. */
    public static function normalizePhoneDigits(string $phone): string
    {
        $maps = [
            '০১২৩৪৫৬৭৮৯' => '0123456789',
            '٠١٢٣٤٥٦٧٨٩' => '0123456789',
            '۰۱۲۳۴۵۶۷۸۹' => '0123456789',
        ];
        $translation = [];
        foreach ($maps as $localized => $ascii) {
            $from = preg_split('//u', $localized, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $to = str_split($ascii);
            foreach ($from as $i => $digit) $translation[$digit] = $to[$i];
        }
        $digits = preg_replace('/[^0-9]/', '', strtr($phone, $translation)) ?? '';
        if (str_starts_with($digits, '00880')) $digits = substr($digits, 5);
        elseif (str_starts_with($digits, '880')) $digits = substr($digits, 3);
        if (strlen($digits) === 10 && $digits[0] === '1') $digits = '0' . $digits;
        return $digits;
    }

    /** Canonicalize Bangladesh mobile numbers for customer and order writes. */
    public static function normalizeBangladeshLocalPhone(string $phone): ?string
    {
        $digits = self::normalizePhoneDigits($phone);
        return preg_match('/^01[3-9][0-9]{8}$/', $digits) === 1 ? $digits : null;
    }

    public static function execute(string $tenantId, string $conversationId, string $customerId, string $toolName, array $input, string $correlationId, string $agentRunId, bool $audit = true, bool $allowWrite = false, bool $dryRun = false, ?callable $onModelActivity = null, bool $playgroundVectorMode = false, string $systemInstruction = '', bool $playgroundIntelligentTools = false, bool $staffOrderAction = false): array
    {
        if (!isset(self::TOOLS[$toolName])) throw new InvalidArgumentException('Tool is not registered');
        $registered = Database::fetchOne('SELECT name FROM agent_tools WHERE tenant_id = :t AND name = :n', ['t' => $tenantId, 'n' => $toolName]);
        $writeTool = self::isWriteTool($toolName);
        $config = $GLOBALS['mamepilot_config'] ?? null;
        $shared = $config instanceof \App\Config ? (new \App\CentralPlatformSettings($config))->get('customerHandlingTools') : [];
        $toolPolicy = is_array($shared['toolSettings'][$toolName] ?? null) ? $shared['toolSettings'][$toolName] : ['enabled' => true, 'approvalRequirement' => 'autonomous'];
        // A preview may call a write-classified tool only to run its dry-run
        // validation path. No writes or external syncs are allowed in dry-run.
        if (!$registered || empty($toolPolicy['enabled'])) throw new RuntimeException('Tool is disabled or not authorized for this workflow');
        if (in_array($toolName, ['place_order', 'create_order', 'update_order'], true) && empty($input['idempotency_key'])) {
            $input['idempotency_key'] = 'agent-' . substr(hash('sha256', $tenantId . ':' . $conversationId . ':' . $correlationId . ':' . $toolName), 0, 48);
        }
        if (in_array($toolName, ['place_order', 'create_order'], true)) {
            $profileFields = $toolName === 'create_order'
                ? ['delivery_address' => 'address']
                : ['name' => 'name', 'phone' => 'phone', 'delivery_address' => 'address'];
            $needsProfile = false;
            foreach (array_keys($profileFields) as $inputKey) {
                if (trim((string) ($input[$inputKey] ?? '')) === '') { $needsProfile = true; break; }
            }
            if ($needsProfile) {
                // In Playground conversations the profile row may not be linked to
                // a customer yet. Never let that block a write whose required
                // values were supplied directly in the tool call.
                try {
                    $profile = self::conversationProfile($tenantId, $conversationId);
                } catch (Throwable) {
                    $profile = [];
                }
                foreach ($profileFields as $inputKey => $profileKey) {
                    if (trim((string) ($input[$inputKey] ?? '')) === '' && trim((string) ($profile[$profileKey] ?? '')) !== '') {
                        $input[$inputKey] = $profile[$profileKey];
                    }
                }
            }
        }
        try {
            $input = self::validateInput($toolName, $input, $playgroundIntelligentTools);
        } catch (InvalidArgumentException $error) {
            if ($audit) Database::insert('tool_audit_logs', [
                'id' => Util::id('ta'), 'tenant_id' => $tenantId, 'correlation_id' => $correlationId,
                'tool_name' => $toolName, 'caller' => 'ai_model',
                'customer_masked_id' => Util::mask($customerId, 4), 'input_payload' => Database::json(self::safeInputForTrace($input)),
                'auth_decision' => 'blocked_by_guardrail', 'guardrail_reason' => 'Input validation rejected the call before execution.',
                'execution_status' => 'failed', 'execution_time_ms' => 0,
                'result_summary' => mb_substr($error->getMessage(), 0, 180),
            ]);
            throw $error;
        }
        if ($writeTool && !$dryRun && !$allowWrite) throw new RuntimeException('This agent mode does not authorize writes.');
        if ($audit) {
            $perMinute = 60;
            $since = date('Y-m-d H:i:s', time() - 60);
            $calls = (int) Database::scalar('SELECT COUNT(*) FROM tool_audit_logs WHERE tenant_id = :t AND tool_name = :n AND created_at >= :s', ['t' => $tenantId, 'n' => $toolName, 's' => $since]);
            if ($calls >= $perMinute) throw new RuntimeException('Tool rate limit exceeded');
        }

        if ($writeTool && !$dryRun && ($toolPolicy['approvalRequirement'] ?? 'autonomous') !== 'autonomous') {
            if ($audit) Database::insert('tool_audit_logs', [
                'id' => Util::id('ta'), 'tenant_id' => $tenantId, 'correlation_id' => $correlationId,
                'tool_name' => $toolName, 'caller' => 'ai_model', 'customer_masked_id' => Util::mask($customerId, 4),
                'input_payload' => Database::json(self::safeInputForTrace($input)), 'auth_decision' => 'pending_approval',
                'guardrail_reason' => 'Configured approval is required; the model request was not executed.',
                'execution_status' => 'pending', 'execution_time_ms' => 0,
                'result_summary' => 'Staff approval required; no write was executed.',
            ]);
            return ['ok' => false, 'data' => ['error' => 'This write requires staff approval and was not executed.', 'code' => 'approval_required'], 'latencyMs' => 0];
        }

        $started = microtime(true);
        $status = 'success';
        try {
            $result = match ($toolName) {
                'search_products' => $playgroundIntelligentTools
                    ? AgentIntelligentToolService::discoverProducts($tenantId, (string) ($input['query'] ?? ''), $correlationId, $onModelActivity, (string) ($input['image_url'] ?? ''), (string) ($input['search_mode'] ?? 'text'), $conversationId)
                    : (in_array((string) ($input['search_mode'] ?? 'text'), ['image', 'hybrid'], true)
                        ? AgentIntelligentToolService::discoverProducts($tenantId, (string) ($input['query'] ?? ''), $correlationId, $onModelActivity, (string) ($input['image_url'] ?? ''), (string) ($input['search_mode'] ?? 'text'), $conversationId)
                    : self::searchProducts($tenantId, (string) ($input['query'] ?? ''))),
                'search_customers' => $playgroundIntelligentTools
                    ? AgentIntelligentToolService::searchCustomers($tenantId, (string) ($input['query'] ?? ''), $correlationId, $onModelActivity)
                    : throw new RuntimeException('Customer search is available only in the Customer Handling Playground.'),
                'get_product_details' => self::productDetails($tenantId, (array) ($input['productIds'] ?? []), (array) ($input['requestedFields'] ?? [])),
                'search_business_knowledge' => $playgroundVectorMode
                    ? self::searchTenantVectorKnowledge($tenantId, (string) ($input['query'] ?? ''), $systemInstruction)
                    : self::searchKnowledge($tenantId, (string) ($input['query'] ?? '')),
                'get_customer_context' => self::customerContext($tenantId, $customerId, $input),
                'get_conversation_profile' => self::conversationProfile($tenantId, $conversationId),
                'summarize_conversation' => AgentIntelligentToolService::summarizeConversation($tenantId, $conversationId, (string) ($input['focus'] ?? ''), $correlationId, $onModelActivity),
                'list_customer_orders' => self::customerOrders($tenantId, $customerId, $input),
                'order_status_lookup' => self::orderStatusLookup($tenantId, $customerId, $input),
                'lookup_delivery_options' => self::deliveryOptions($tenantId, (string) ($input['location'] ?? '')),
                'get_business_settings' => self::businessSettings($tenantId),
                'upsert_customer' => self::upsertCustomer($tenantId, $conversationId, $input, $dryRun),
                'create_customer' => self::createCustomer($tenantId, $input, $dryRun),
                'place_order' => self::placeOrder($tenantId, $conversationId, $customerId, $input, $dryRun, $staffOrderAction),
                'create_order' => self::createOrderFromCustomer($tenantId, $input, $dryRun),
                'update_order' => self::updateOrder($tenantId, $customerId, $input, $dryRun),
            };
        } catch (Throwable $e) {
            $status = 'failed';
            $result = ['error' => 'tool_failed', 'message' => mb_substr($e->getMessage(), 0, 180)];
        }
        if ($toolName === 'place_order' && !$dryRun && !empty($result['handoff_text']) && !empty($result['order_id'])) {
            $customer = Database::fetchOne('SELECT name, phone, delivery_address FROM customers WHERE tenant_id = :t AND id = :id', ['t' => $tenantId, 'id' => $customerId]) ?: [];
            $orderRow = Database::fetchOne('SELECT order_number, external_order_id FROM customer_orders WHERE tenant_id = :t AND id = :id', ['t' => $tenantId, 'id' => $result['order_id']]) ?: [];
            $productNames = [];
            foreach (MamePilotService::catalogueProducts($tenantId, array_column((array) ($input['items'] ?? []), 'product_id')) as $product) $productNames[(string) $product['id']] = (string) $product['name'];
            $requestItems = array_map(static fn(array $item): array => $item + ['name' => $productNames[(string) ($item['product_id'] ?? '')] ?? (string) ($item['product_id'] ?? '')], (array) ($input['items'] ?? []));
            Database::update('conversations', [
                'order_action_request' => Database::json([
                    'request_id' => Util::id('oar'),
                    'summary' => 'Customer asked to change an order by adding products.',
                    'customer' => ['name' => (string) ($input['name'] ?? $customer['name'] ?? ''), 'phone' => (string) ($input['phone'] ?? $customer['phone'] ?? ''), 'address' => (string) ($input['delivery_address'] ?? $customer['delivery_address'] ?? '')],
                    'items' => $requestItems,
                    'order' => array_intersect_key($input, array_flip(['notes', 'shipping_cost', 'shipping_zone', 'shipping_policy_source_id', 'shipping_policy_quote'])),
                    'order_reference' => (string) ($orderRow['order_number'] ?? $orderRow['external_order_id'] ?? $result['order_id']),
                ]),
            ], 'id = :id AND tenant_id = :t', ['id' => $conversationId, 't' => $tenantId]);
        }
        $ms = (int) round((microtime(true) - $started) * 1000);
        if ($audit) Database::insert('tool_audit_logs', [
            'id' => Util::id('ta'), 'tenant_id' => $tenantId, 'correlation_id' => $correlationId,
            'tool_name' => $toolName, 'caller' => 'ai_model',
            'customer_masked_id' => Util::mask($customerId, 4), 'input_payload' => Database::json(self::safeInputForTrace($input)),
            'auth_decision' => 'authorized', 'guardrail_reason' => null, 'execution_status' => $status,
            'execution_time_ms' => $ms, 'result_summary' => $status === 'success' ? self::summary($result) : (string) ($result['message'] ?? 'Tool failed'),
        ]);
        return ['ok' => $status === 'success', 'data' => $result, 'latencyMs' => $ms];
    }

    private static function searchProducts(string $tenantId, string $query): array
    {
        $settings = AgentRegistry::get('product_discovery')['settings'] ?? [];
        $maxResults = max(1, min(3, (int) ($settings['maxResults'] ?? 3)));
        $maxCandidates = max($maxResults, min(60, (int) ($settings['maxCandidates'] ?? max($maxResults, $maxResults * 3))));
        $descriptionLimit = max(500, min(12000, (int) ($settings['maxDescriptionCharacters'] ?? 6000)));
        $imageDescriptionLimit = max(0, min(12000, (int) ($settings['maxImageDescriptionCharacters'] ?? 6000)));
        $minimumScore = max(0, min(1, (float) ($settings['minRelevanceScore'] ?? 0)));
        $query = trim($query);
        if ($query === '' || self::normalize($query) === '' || self::isCatalogBrowseQuery($query)) {
            $rows = MamePilotService::catalogueProducts($tenantId);
            usort($rows, static fn($a, $b) => strcasecmp((string) $a['name'], (string) $b['name']));
            $selected = array_slice($rows, 0, $maxResults);
            $ids = array_values(array_map(static fn($row) => (string) $row['id'], $selected));
            return [
                'matches' => array_map(static fn($row) => [
                    'productId' => (string) $row['id'],
                    'name' => (string) $row['name'],
                    'sku' => (string) $row['sku'],
                    'category' => (string) $row['category'],
                    'relevanceScore' => null,
                    'matchReason' => 'Catalog browse result; no relevance ranking was applied.',
                ], $selected),
                'product_ids' => $ids,
                'products' => self::productDetails($tenantId, $ids)['products'],
                'candidate_products' => [],
                'catalogCount' => count($rows),
                'listedCount' => count($selected),
                'hasMore' => count($rows) > count($selected),
                'searchMode' => 'browse',
                'scoreMeaning' => 'No relevance scoring is applied to general catalog listings.',
            ];
        }
        $rows = MamePilotService::catalogueProducts($tenantId);
        $terms = array_slice(self::terms($query), 0, 20);
        $matches = []; $rejected = []; $scores = [];
        foreach ($rows as $p) {
            $variants = json_encode($p['variants'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
            $haystack = self::normalize(implode(' ', [$p['name'], $p['sku'], $p['description'] ?? '', $p['image_description'] ?? '', $p['category'] ?? '', $variants]));
            $name = self::normalize((string) $p['name']);
            $score = str_contains($name, self::normalize($query)) ? 1.0 : 0.0;
            $hit = 0;
            foreach ($terms as $term) {
                if (str_contains($haystack, $term)) { $hit++; continue; }
                $best = 99;
                foreach (self::terms((string) $p['name']) as $nameTerm) $best = min($best, levenshtein($term, $nameTerm));
                if (strlen($term) >= 5 && $best <= 2) $hit += 0.7;
            }
            if ($terms) $score = max($score, min(0.96, $hit / count($terms)));
            $row = ['productId' => $p['id'], 'name' => $p['name'], 'sku' => $p['sku'], 'category' => $p['category'], 'relevanceScore' => round($score, 3), 'matchReason' => 'Matched ' . $hit . ' of ' . count($terms) . ' normalized query terms across stored catalog fields.'];
            $scores[$p['id']] = $score;
            if ($score > 0 && $score >= $minimumScore) $matches[] = $row;
            elseif ($score > 0) $rejected[] = ['productId' => $p['id'], 'name' => $p['name'], 'relevanceScore' => round($score, 3), 'reason' => 'Below the configured minimum relevance threshold.'];
        }
        usort($matches, fn($a, $b) => $b['relevanceScore'] <=> $a['relevanceScore']);
        usort($rejected, fn($a, $b) => $b['relevanceScore'] <=> $a['relevanceScore']);
        $matches = array_slice($matches, 0, $maxResults);
        $rankedIds = array_values(array_unique(array_merge(array_column($matches, 'productId'), array_column($rejected, 'productId'))));
        $fallbackRows = $rows;
        usort($fallbackRows, static fn($a, $b) => strcasecmp((string) $a['name'], (string) $b['name']));
        foreach ($fallbackRows as $row) if (!in_array($row['id'], $rankedIds, true)) $rankedIds[] = $row['id'];
        $candidateLimit = $maxCandidates;
        $candidateIds = array_slice($rankedIds, 0, $candidateLimit);
        $rowsById = []; foreach ($rows as $row) $rowsById[$row['id']] = $row;
        $candidateProducts = [];
        foreach ($candidateIds as $id) if (isset($rowsById[$id])) {
            $row = $rowsById[$id];
            $candidate = [
                'productId' => $id,
                'name' => $row['name'],
                'sku' => $row['sku'],
                'category' => $row['category'],
                'description' => mb_substr((string) ($row['description'] ?? ''), 0, $descriptionLimit),
                'variants' => mb_substr(json_encode($row['variants'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '', 0, 1000),
                'price' => (float) ($row['price'] ?? 0) > 0 ? (float) $row['price'] : null,
                'currency' => $row['currency'] ?? null,
                'inventoryStatus' => $row['inventory_status'] ?? null,
                'stockCount' => $row['stock_count'] ?? null,
                'retrievalScore' => round((float) ($scores[$id] ?? 0), 3),
            ];
            // Keep detailed visual evidence for only the strongest candidates to
            // improve semantic matching without flooding every discovery call.
            if ($imageDescriptionLimit > 0 && count($candidateProducts) < $maxResults && trim((string) ($row['image_description'] ?? '')) !== '') $candidate['imageDescription'] = mb_substr((string) $row['image_description'], 0, $imageDescriptionLimit);
            $candidateProducts[] = $candidate;
        }
        $productIds = array_values(array_map(static fn($match) => $match['productId'], $matches));
        $productDetails = self::productDetails($tenantId, $productIds)['products'];
        return [
            'matches' => $matches,
            'product_ids' => $productIds,
            'products' => $productDetails,
            'rejected_candidates' => array_slice($rejected, 0, min(5, $maxResults)),
            'candidate_products' => $candidateProducts,
            'scoreMeaning' => 'Retrieval ranking only; scores are not calibrated probabilities.',
        ];
    }

    private static function validateInput(string $toolName, array $input, bool $requireProductQuery = false): array
    {
        if ($toolName === 'place_order') return self::validatePlaceOrderInput($input);
        if ($toolName === 'create_order') {
            $allowed = ['customer_id', 'items', 'product_id', 'quantity', 'subtotal', 'shipping_cost', 'total_amount', 'delivery_address', 'ordered_at', 'timezone', 'shipping_zone', 'shipping_policy_source_id', 'shipping_policy_quote', 'idempotency_key'];
            return array_intersect_key($input, array_fill_keys($allowed, true));
        }
        if ($toolName === 'update_order') return self::validateOrderUpdateInput($input);
        if ($toolName === 'order_status_lookup') return self::validateOrderStatusLookupInput($input);
        return match ($toolName) {
            'search_products' => self::validateProductSearchInput($input, $requireProductQuery),
            'search_customers' => self::validatedStringInput($input, 'query', true, 500),
            'search_business_knowledge' => self::validatedStringInput($input, 'query', true, 500),
            'get_customer_context', 'list_customer_orders' => isset($input['phone']) ? self::validatedStringInput($input, 'phone', false, 32) : [],
            'get_conversation_profile' => [],
            'summarize_conversation' => isset($input['focus']) ? self::validatedStringInput($input, 'focus', false, 300) : [],
            'get_product_details' => self::validatedIds($input),
            'lookup_delivery_options' => self::validatedStringInput($input, 'location', false, 120),
            'upsert_customer' => self::validateCustomerInput($input),
            'create_customer' => self::validateCreateCustomerInput($input),
            'place_order' => self::validatePlaceOrderInput($input),
            'create_order' => self::validateCreateOrderInput($input),
            default => [],
        };
    }

    private static function validateCustomerInput(array $input): array
    {
        $allowed = ['name', 'phone', 'newPhone', 'email', 'city', 'delivery_address', 'channel', 'language', 'memory_notes', 'interested_products', 'tags'];
        $out = [];
        foreach ($allowed as $key) if (array_key_exists($key, $input)) $out[$key] = $input[$key];
        foreach (['name' => 160, 'phone' => 32, 'newPhone' => 32, 'email' => 160, 'city' => 120, 'delivery_address' => 1000, 'channel' => 24, 'language' => 24, 'memory_notes' => 2000] as $key => $max) {
            if (isset($out[$key]) && (!is_string($out[$key]) || mb_strlen(trim($out[$key])) > $max)) throw new InvalidArgumentException("{$key} is invalid or too long");
            if (isset($out[$key])) $out[$key] = trim($out[$key]);
        }
        if (array_key_exists('interested_products', $out)) {
            if (!is_array($out['interested_products']) || !array_is_list($out['interested_products']) || count($out['interested_products']) > 30) {
                throw new InvalidArgumentException('interested_products must be a list of up to 30 product names');
            }
            $products = [];
            foreach ($out['interested_products'] as $product) {
                if (!is_string($product) || mb_strlen(trim($product)) > 180) throw new InvalidArgumentException('interested_products must contain product names up to 180 characters');
                $product = trim($product);
                if ($product !== '') $products[] = $product;
            }
            $out['interested_products'] = array_values(array_unique($products));
        }
        if (isset($out['tags']) && (!is_array($out['tags']) || array_filter($out['tags'], static fn($tag) => !is_string($tag)) !== [])) throw new InvalidArgumentException('tags must be an array of strings');
        return $out;
    }

    private static function validateCreateCustomerInput(array $input): array
    {
        $out = array_intersect_key($input, array_fill_keys(['name', 'phone', 'address'], true));
        if (array_key_exists('address', $out)) $out['delivery_address'] = $out['address'];
        unset($out['address']);
        $out = self::validateCustomerInput($out);
        if (isset($out['phone'])) {
            $normalized = self::normalizeBangladeshLocalPhone($out['phone']);
            if ($normalized === null) throw new InvalidArgumentException('phone must be a valid Bangladesh mobile number');
            $out['phone'] = $normalized;
        }
        return $out;
    }

    private static function validateCreateOrderInput(array $input): array
    {
        $allowed = ['customer_id', 'items', 'delivery_address', 'delivery_location', 'idempotency_key'];
        $out = array_intersect_key($input, array_fill_keys($allowed, true));
        foreach (['customer_id' => 100, 'delivery_address' => 1000, 'delivery_location' => 120, 'idempotency_key' => 96] as $field => $limit) {
            if (isset($out[$field]) && (!is_string($out[$field]) || trim($out[$field]) === '' || mb_strlen(trim($out[$field])) > $limit)) throw new InvalidArgumentException("{$field} is invalid");
            if (isset($out[$field])) $out[$field] = trim($out[$field]);
        }
        if (isset($out['items'])) {
            if (!is_array($out['items']) || !array_is_list($out['items']) || $out['items'] === [] || count($out['items']) > 20) throw new InvalidArgumentException('items must contain between 1 and 20 products');
            foreach ($out['items'] as &$item) {
                if (!is_array($item) || !is_string($item['product_id'] ?? null) || trim($item['product_id']) === '' || !is_int($item['quantity'] ?? null) || $item['quantity'] < 1 || $item['quantity'] > 1000) throw new InvalidArgumentException('Each item needs a product ID and quantity from 1 to 1000');
                $item['product_id'] = trim($item['product_id']);
            }
            unset($item);
        }
        return $out;
    }

    private static function validatePlaceOrderInput(array $input): array
    {
        $allowed = ['order_reference', 'status', 'name', 'phone', 'email', 'city', 'delivery_address', 'delivery_location', 'notes', 'channel', 'language', 'items', 'idempotency_key', 'shipping_cost', 'shipping_zone', 'shipping_policy_source_id', 'shipping_policy_quote'];
        $out = array_intersect_key($input, array_fill_keys($allowed, true));
        foreach (['order_reference' => 100, 'name' => 160, 'phone' => 32, 'email' => 160, 'city' => 120, 'delivery_address' => 1000, 'delivery_location' => 120, 'notes' => 2000, 'channel' => 24, 'language' => 24, 'idempotency_key' => 96, 'shipping_zone' => 120, 'shipping_policy_source_id' => 100, 'shipping_policy_quote' => 500] as $key => $max) {
            if (isset($out[$key]) && (!is_string($out[$key]) || mb_strlen(trim($out[$key])) > $max)) throw new InvalidArgumentException("{$key} is invalid or too long");
            if (isset($out[$key])) $out[$key] = trim($out[$key]);
        }
        if (isset($out['shipping_cost']) && (!is_numeric($out['shipping_cost']) || (float) $out['shipping_cost'] < 0)) throw new InvalidArgumentException('shipping_cost must be a non-negative number');
        if (isset($out['email']) && $out['email'] !== '' && !filter_var($out['email'], FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('email is invalid');
        if (isset($out['phone'])) {
            $digits = self::normalizeBangladeshLocalPhone($out['phone']);
            if ($digits === null) throw new InvalidArgumentException('phone must be a valid Bangladesh mobile number');
            $out['phone'] = $digits;
        }
        if (isset($out['channel']) && !in_array($out['channel'], ['whatsapp', 'messenger', 'instagram'], true)) throw new InvalidArgumentException('channel is invalid');
        if (isset($out['status']) && strtolower($out['status']) !== 'cancelled') throw new InvalidArgumentException('status must be cancelled');
        if (isset($out['status'])) $out['status'] = 'cancelled';
        if (isset($out['items'])) {
            if (!is_array($out['items']) || !array_is_list($out['items']) || count($out['items']) > 20) throw new InvalidArgumentException('items must be a list with at most 20 products');
            foreach ($out['items'] as &$item) {
                if (!is_array($item) || !is_string($item['product_id'] ?? null) || trim($item['product_id']) === '' || !is_int($item['quantity'] ?? null) || $item['quantity'] < 1 || $item['quantity'] > 1000) throw new InvalidArgumentException('Each item needs a product ID and quantity from 1 to 1000');
                $item['product_id'] = trim($item['product_id']);
            }
            unset($item);
        }
        return $out;
    }

    private static function upsertCustomer(string $tenantId, string $conversationId, array $input, bool $dryRun = false, bool $syncMamePilot = true): array
    {
        $phone = trim((string) ($input['phone'] ?? ''));
        if ($phone === '') {
            $conversationCustomer = Database::fetchOne(
                'SELECT c.profile_phone, cu.phone AS customer_phone FROM conversations c JOIN customers cu ON cu.id = c.customer_id AND cu.tenant_id = c.tenant_id WHERE c.tenant_id = :t AND c.id = :c LIMIT 1',
                ['t' => $tenantId, 'c' => $conversationId]
            );
            $phone = trim((string) ($conversationCustomer['profile_phone'] ?? ($conversationCustomer['customer_phone'] ?? '')));
        }
        $phoneKey = self::normalizePhoneDigits($phone);
        if (strlen($phoneKey) < 7 || strlen($phoneKey) > 15) return ['customer_id' => null, 'created' => false, 'customer' => null, 'missing_information' => ['phone'], 'clarification_needed' => true];
        $newPhoneKey = '';
        if (array_key_exists('newPhone', $input)) {
            $newPhoneKey = self::normalizePhoneDigits((string) $input['newPhone']);
            if (strlen($newPhoneKey) < 7 || strlen($newPhoneKey) > 15) return ['customer_id' => null, 'created' => false, 'customer' => null, 'missing_information' => ['newPhone'], 'clarification_needed' => true];
        }

        // Canonical phone is the lookup key; phone_key remains only for legacy rows.
        $existing = Database::fetchOne('SELECT * FROM customers WHERE tenant_id = :t AND phone = :p LIMIT 1', ['t' => $tenantId, 'p' => $phoneKey]);
        if (!$existing) {
            foreach (Database::fetchAll('SELECT * FROM customers WHERE tenant_id = :t AND phone IS NOT NULL', ['t' => $tenantId]) as $row) {
                if (self::normalizePhoneDigits((string) $row['phone']) === $phoneKey) { $existing = $row; break; }
            }
        }
        if (!$existing) {
            $mamePilotCustomer = MamePilotService::findCustomerByPhone($tenantId, $phoneKey);
            if ($mamePilotCustomer !== null) {
                $localId = MamePilotService::ensureLocalCustomer($tenantId, (string) $mamePilotCustomer['id'], $dryRun);
                if ($dryRun) return ['customer_id' => $localId, 'created' => false, 'simulated' => true, 'customer' => ['id' => $localId, 'name' => (string) ($mamePilotCustomer['name'] ?? '')], 'missing_information' => [], 'clarification_needed' => false];
                $existing = Database::fetchOne('SELECT * FROM customers WHERE tenant_id = :t AND id = :id', ['t' => $tenantId, 'id' => $localId]);
            }
        }
        $missing = [];
        if (!$existing && trim((string) ($input['name'] ?? '')) === '') $missing[] = 'name';
        if (!$existing && $missing) return ['customer_id' => null, 'created' => false, 'customer' => null, 'missing_information' => $missing, 'clarification_needed' => true];
        $channel = in_array(($input['channel'] ?? ''), ['whatsapp', 'messenger', 'instagram'], true) ? $input['channel'] : 'whatsapp';
        $safeFields = [];
        foreach (['name', 'email', 'city', 'delivery_address', 'language', 'memory_notes'] as $field) if (isset($input[$field]) && trim((string) $input[$field]) !== '') $safeFields[$field] = $input[$field];
        if (isset($input['tags'])) $safeFields['tags'] = Database::json(array_values(array_unique($input['tags'])));
        if ($existing) {
            if ($dryRun) return ['customer_id' => $existing['id'], 'created' => false, 'simulated' => true, 'customer' => ['id' => $existing['id'], 'name' => $existing['name']], 'missing_information' => [], 'clarification_needed' => false];
            $updatedPhoneKey = $newPhoneKey !== '' ? $newPhoneKey : $phoneKey;
            $updates = $safeFields + [
                'phone' => $updatedPhoneKey,
                'phone_key' => $updatedPhoneKey,
                'external_id' => 'phone_' . $updatedPhoneKey,
                'last_active_at' => Database::now(),
            ];
            if (isset($input['channel']) && trim((string) $input['channel']) !== '') $updates['channel'] = $channel;
            try { Database::update('customers', $updates, 'id = :id AND tenant_id = :t', ['id' => $existing['id'], 't' => $tenantId]); }
            catch (Throwable $e) {
                $collision = Database::fetchOne(
                    'SELECT id FROM customers WHERE tenant_id = :t AND (phone = :p OR phone_key = :p2 OR external_id = :e) LIMIT 1',
                    ['t' => $tenantId, 'p' => $updatedPhoneKey, 'p2' => $updatedPhoneKey, 'e' => 'phone_' . $updatedPhoneKey]
                );
                if (!$collision || $collision['id'] !== $existing['id']) throw $e;
                Database::update('customers', $safeFields, 'id = :id AND tenant_id = :t', ['id' => $existing['id'], 't' => $tenantId]);
            }
            $id = $existing['id']; $created = false;
        } else {
            $id = Util::id('cus');
            if ($dryRun) return ['customer_id' => 'preview_' . $id, 'created' => false, 'simulated' => true, 'customer' => $safeFields + ['id' => 'preview_' . $id, 'phone' => self::maskPhone($phone), 'delivery_address' => '[address redacted]'], 'missing_information' => [], 'clarification_needed' => false];
            try {
                Database::transaction(static function () use ($tenantId, $safeFields, $id, $phoneKey, $channel, $input): void {
                    self::lockTenantNumbering($tenantId);
                    $number = self::nextPublicNumber('customers', 'customer_number', 'CUS-', $tenantId);
                    $fields = $safeFields + ['id' => $id, 'tenant_id' => $tenantId, 'customer_number' => $number, 'phone' => $phoneKey, 'external_id' => 'phone_' . $phoneKey, 'channel' => $channel, 'language' => $input['language'] ?? 'Bangla', 'total_orders' => 0, 'total_spent' => 0, 'created_at' => Database::now(), 'last_active_at' => Database::now()];
                    Database::insert('customers', $fields);
                });
                $created = true;
            }
            catch (Throwable $e) {
                $collision = Database::fetchOne('SELECT id FROM customers WHERE tenant_id = :t AND phone = :p', ['t' => $tenantId, 'p' => $phoneKey]);
                if (!$collision) throw $e;
                $id = $collision['id']; $created = false;
                Database::update('customers', $safeFields, 'id = :id AND tenant_id = :t', ['id' => $id, 't' => $tenantId]);
            }
        }
        $customer = Database::fetchOne('SELECT id, customer_number, name, phone, email, city, delivery_address, channel, language, memory_notes, total_orders, total_spent, tags FROM customers WHERE id = :id AND tenant_id = :t', ['id' => $id, 't' => $tenantId]);
        $mamePilotCustomerId = $syncMamePilot ? MamePilotService::syncCustomer($tenantId, (string) $id) : null;
        if ($customer) $customer['tags'] = Database::decodeJson($customer['tags'] ?? null) ?? [];
        if (!$dryRun && $customer) {
            $profile = [];
            if (array_key_exists('name', $input)) $profile['name'] = (string) ($customer['name'] ?? '');
            if (array_key_exists('phone', $input) || array_key_exists('newPhone', $input)) $profile['phone'] = (string) ($customer['phone'] ?? '');
            if (array_key_exists('delivery_address', $input)) $profile['address'] = (string) ($customer['delivery_address'] ?? '');
            if (array_key_exists('memory_notes', $input)) $profile['profile_summary'] = (string) ($customer['memory_notes'] ?? '');
            if (array_key_exists('interested_products', $input)) $profile['interested_products'] = $input['interested_products'];
            if ($profile !== []) self::persistConversationProfile($tenantId, $conversationId, $profile);
        }
        return ['customer_id' => $id, 'mamepilot_customer_id' => $mamePilotCustomerId, 'created' => $created, 'customer' => $customer, 'missing_information' => $missing, 'clarification_needed' => $missing !== []];
    }

    private static function createCustomer(string $tenantId, array $input, bool $dryRun = false): array
    {
        $name = trim((string) ($input['name'] ?? ''));
        $phone = trim((string) ($input['phone'] ?? ''));
        $phoneKey = self::normalizeBangladeshLocalPhone($phone) ?? '';
        $address = trim((string) ($input['delivery_address'] ?? ''));
        $missing = [];
        if ($name === '') $missing[] = 'name';
        if ($phoneKey === '') $missing[] = 'phone';
        if ($address === '') $missing[] = 'address';
        if ($missing) {
            return ['customer_id' => null, 'created' => false, 'missing_information' => $missing, 'clarification_needed' => true];
        }

        $existing = Database::fetchOne(
            'SELECT id, customer_number, name FROM customers WHERE tenant_id = :t AND phone = :p LIMIT 1',
            ['t' => $tenantId, 'p' => $phoneKey],
        );
        if (!$existing) {
            foreach (Database::fetchAll('SELECT id, customer_number, name, phone FROM customers WHERE tenant_id = :t AND phone IS NOT NULL', ['t' => $tenantId]) as $row) {
                if (self::normalizePhoneDigits((string) $row['phone']) === $phoneKey) {
                    $existing = $row;
                    break;
                }
            }
        }
        if ($existing) {
            return [
                'customer_id' => (string) $existing['id'],
                'created' => false,
                'duplicate' => true,
                'customer' => ['id' => (string) $existing['id'], 'customer_number' => $existing['customer_number'] ?? null, 'name' => (string) ($existing['name'] ?? '')],
                'message' => 'A tenant customer already uses this phone number. No customer was changed.',
            ];
        }
        $mamePilotCustomer = MamePilotService::findCustomerByPhone($tenantId, $phoneKey);
        if ($mamePilotCustomer !== null) {
            $localId = MamePilotService::ensureLocalCustomer($tenantId, (string) $mamePilotCustomer['id'], $dryRun);
            return [
                'customer_id' => $localId,
                'mamepilot_customer_id' => (string) $mamePilotCustomer['id'],
                'created' => false,
                'duplicate' => true,
                'simulated' => $dryRun,
                'customer' => ['id' => $localId, 'name' => (string) ($mamePilotCustomer['name'] ?? $name)],
                'message' => $dryRun
                    ? 'A MamePilot customer already uses this phone number. It would be linked instead of creating a duplicate.'
                    : 'A MamePilot customer already uses this phone number. The existing customer was linked instead of creating a duplicate.',
            ];
        }

        $safeFields = [];
        foreach (['name', 'email', 'city', 'language'] as $field) {
            if (isset($input[$field]) && trim((string) $input[$field]) !== '') $safeFields[$field] = trim((string) $input[$field]);
        }
        $safeFields['delivery_address'] = $address;
        if (isset($input['tags'])) $safeFields['tags'] = Database::json(array_values(array_unique($input['tags'])));
        $channel = in_array(($input['channel'] ?? ''), ['whatsapp', 'messenger', 'instagram'], true) ? $input['channel'] : 'whatsapp';
        $id = Util::id('cus');
        if ($dryRun) {
            return [
                'customer_id' => 'preview_' . $id,
                'created' => false,
                'simulated' => true,
                'customer' => ['id' => 'preview_' . $id, 'name' => $name, 'phone' => self::maskPhone($phone)],
            ];
        }

        try {
            Database::transaction(static function () use ($tenantId, $safeFields, $id, $phoneKey, $channel, $input): void {
                self::lockTenantNumbering($tenantId);
                $number = self::nextPublicNumber('customers', 'customer_number', 'CUS-', $tenantId);
                Database::insert('customers', $safeFields + [
                    'id' => $id,
                    'tenant_id' => $tenantId,
                    'customer_number' => $number,
                    'phone' => $phoneKey,
                    'external_id' => 'phone_' . $phoneKey,
                    'channel' => $channel,
                    'language' => $input['language'] ?? 'Bangla',
                    'total_orders' => 0,
                    'total_spent' => 0,
                    'created_at' => Database::now(),
                    'last_active_at' => Database::now(),
                ]);
            });
        } catch (Throwable $error) {
            $collision = Database::fetchOne(
                'SELECT id, customer_number, name FROM customers WHERE tenant_id = :t AND phone = :p LIMIT 1',
                ['t' => $tenantId, 'p' => $phoneKey],
            );
            if (!$collision) throw $error;
            return [
                'customer_id' => (string) $collision['id'],
                'created' => false,
                'duplicate' => true,
                'customer' => ['id' => (string) $collision['id'], 'customer_number' => $collision['customer_number'] ?? null, 'name' => (string) ($collision['name'] ?? '')],
                'message' => 'A tenant customer already uses this phone number. No customer was changed.',
            ];
        }

        $mamePilotCustomerId = MamePilotService::syncCustomer($tenantId, $id);
        $customer = Database::fetchOne(
            'SELECT id, customer_number, name, city, channel, language FROM customers WHERE tenant_id = :t AND id = :id',
            ['t' => $tenantId, 'id' => $id],
        );
        return [
            'customer_id' => $id,
            'mamepilot_customer_id' => $mamePilotCustomerId,
            'created' => true,
            'customer' => $customer,
        ];
    }

    /** Low-level tenant order write called by placeOrder after it resolves all facts. */
    private static function createOrder(string $tenantId, array $input, bool $dryRun = false, bool $syncMamePilot = true): array
    {
        $required = ['customer_id', 'subtotal', 'shipping_cost', 'total_amount', 'ordered_at', 'timezone', 'idempotency_key'];
        $missing = [];
        foreach ($required as $field) if (!isset($input[$field]) || $input[$field] === '') $missing[] = $field;
        $items = $input['items'] ?? [];
        if (!is_array($items) || !array_is_list($items) || $items === []) $missing[] = 'items';
        if ($missing !== []) return ['order_id' => null, 'created' => false, 'missing_information' => array_values(array_unique($missing)), 'clarification_needed' => true];
        if (count($items) > 20) throw new InvalidArgumentException('An order may contain at most 20 distinct products');

        $quantities = [];
        foreach ($items as $item) {
            if (!is_array($item) || !is_string($item['product_id'] ?? null) || trim($item['product_id']) === '' || !is_int($item['quantity'] ?? null) || $item['quantity'] < 1 || $item['quantity'] > 1000) throw new InvalidArgumentException('Each order item requires a product ID and quantity from 1 to 1000');
            $productId = trim($item['product_id']);
            $quantities[$productId] = ($quantities[$productId] ?? 0) + $item['quantity'];
            if ($quantities[$productId] > 1000) throw new InvalidArgumentException('Combined product quantity exceeds 1000');
        }

        $customer = Database::fetchOne('SELECT id FROM customers WHERE tenant_id = :t AND id = :id', ['t' => $tenantId, 'id' => (string) $input['customer_id']]);
        if (!$customer) throw new RuntimeException('Customer is not available in this tenant');
        $products = [];
        foreach ($quantities as $productId => $quantity) {
            $product = MamePilotService::catalogueProducts($tenantId, [$productId])[0] ?? null;
            if (!$product || empty($product['is_active'])) throw new RuntimeException('An order product is not available in this tenant catalog');
            if (!is_numeric($product['stock_count'] ?? null) || (int) $product['stock_count'] < $quantity) throw new RuntimeException('Insufficient or unverified stock for ' . (string) $product['name']);
            $products[$productId] = $product;
        }
        $pricing = self::calculatePlaceOrderAmounts($products, $quantities);
        $subtotal = round((float) $input['subtotal'], 2);
        $shipping = round((float) $input['shipping_cost'], 2);
        $total = round((float) $input['total_amount'], 2);
        if (abs($subtotal - $pricing['subtotal']) > 0.01) throw new RuntimeException('Subtotal does not match current tenant catalog prices');
        if ($shipping < 0 || abs($total - round($subtotal + $shipping, 2)) > 0.01) throw new RuntimeException('Order total is invalid');
        if (!self::verifiedShippingFee($tenantId, $shipping, $input)) throw new RuntimeException('Shipping fee does not match configured tenant delivery options');

        $profile = Database::fetchOne('SELECT time_zone FROM business_profiles WHERE tenant_id = :t', ['t' => $tenantId]);
        $timezone = trim((string) ($profile['time_zone'] ?? '')) ?: (string) (Database::scalar('SELECT timezone FROM tenants WHERE id = :t', ['t' => $tenantId]) ?: 'UTC');
        if ((string) $input['timezone'] !== $timezone) throw new RuntimeException('Order timezone does not match tenant settings');
        try { $dateZone = new DateTimeZone($timezone); } catch (Throwable) { $dateZone = new DateTimeZone('UTC'); $timezone = 'UTC'; }
        $orderedAt = (string) $input['ordered_at'];
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $orderedAt, $dateZone);
        if (!$parsed || $parsed->format('Y-m-d H:i:s') !== $orderedAt) throw new InvalidArgumentException('ordered_at must be a tenant-local datetime');
        $key = substr(preg_replace('/[^A-Za-z0-9_.:-]/', '', (string) $input['idempotency_key']) ?? '', 0, 96);
        if ($key === '') throw new InvalidArgumentException('idempotency_key is required');
        $existing = $dryRun ? null : Database::fetchOne('SELECT id, customer_id, COALESCE(order_number, external_order_id) AS external_order_id, amount, total_amount, currency_code FROM customer_orders WHERE tenant_id = :t AND idempotency_key = :k', ['t' => $tenantId, 'k' => $key]);
        if ($existing) {
            $rootId = $syncMamePilot ? MamePilotService::syncOrder($tenantId, (string) $existing['id']) : null;
            return ['order_id' => $existing['id'], 'external_order_id' => $existing['external_order_id'], 'customer_id' => $existing['customer_id'], 'mamepilot_order_id' => $rootId, 'created' => false, 'replayed' => true, 'total_amount' => (float) ($existing['total_amount'] ?? $existing['amount']), 'currency_code' => $existing['currency_code'] ?? $pricing['currency_code'], 'missing_information' => [], 'clarification_needed' => false];
        }
        if ($dryRun) return ['order_id' => 'preview_ord_' . substr(hash('sha256', $key), 0, 12), 'created' => false, 'simulated' => true, 'total_amount' => $total, 'currency_code' => $pricing['currency_code'], 'missing_information' => [], 'clarification_needed' => false];

        $orderId = Util::id('ord');
        $firstProduct = reset($products);
        try {
            Database::transaction(static function () use ($tenantId, $customer, $products, $quantities, $firstProduct, $input, $orderId, $subtotal, $shipping, $total, $timezone, $orderedAt, $key): void {
                self::lockTenantNumbering($tenantId);
                $number = self::nextPublicNumber('customer_orders', 'order_number', 'ORD-', $tenantId);
                $summary = implode(', ', array_map(static fn($productId, $quantity) => $quantity . ' x ' . $products[$productId]['name'], array_keys($quantities), array_values($quantities)));
                $firstId = (string) $firstProduct['id'];
                $firstQuantity = (int) $quantities[$firstId];
                Database::insert('customer_orders', ['id' => $orderId, 'tenant_id' => $tenantId, 'customer_id' => $customer['id'], 'order_number' => $number, 'external_order_id' => $number, 'items' => mb_substr($summary, 0, 255), 'amount' => $total, 'product_id' => $firstId, 'quantity' => $firstQuantity, 'subtotal' => $subtotal, 'shipping_cost' => $shipping, 'total_amount' => $total, 'delivery_address' => trim((string) ($input['delivery_address'] ?? '')), 'notes' => trim((string) ($input['notes'] ?? '')) !== '' ? trim((string) $input['notes']) : null, 'timezone' => $timezone, 'currency_code' => (string) $firstProduct['currency'], 'idempotency_key' => $key, 'status' => 'confirmed', 'ordered_at' => $orderedAt]);
                foreach ($quantities as $productId => $quantity) {
                    $product = $products[$productId];
                    $unit = !empty($product['mamepilot_product_id']) ? (float) $product['price'] : ((float) ($product['discounted_price'] ?? 0) > 0 ? (float) $product['discounted_price'] : (float) $product['price']);
                    self::insertOrderLine($tenantId, $orderId, $product, (int) $quantity, $unit);
                }
                Database::run('UPDATE customers SET total_orders = total_orders + 1, total_spent = total_spent + :amount WHERE tenant_id = :t AND id = :id', ['amount' => $total, 't' => $tenantId, 'id' => $customer['id']]);
            });
        } catch (Throwable $error) {
            $existing = Database::fetchOne('SELECT id, customer_id, COALESCE(order_number, external_order_id) AS external_order_id, amount, total_amount, currency_code FROM customer_orders WHERE tenant_id = :t AND idempotency_key = :k', ['t' => $tenantId, 'k' => $key]);
            if (!$existing) throw $error;
            $rootId = $syncMamePilot ? MamePilotService::syncOrder($tenantId, (string) $existing['id']) : null;
            return ['order_id' => $existing['id'], 'external_order_id' => $existing['external_order_id'], 'customer_id' => $existing['customer_id'], 'mamepilot_order_id' => $rootId, 'created' => false, 'replayed' => true, 'total_amount' => (float) ($existing['total_amount'] ?? $existing['amount']), 'currency_code' => $existing['currency_code'] ?? $pricing['currency_code'], 'missing_information' => [], 'clarification_needed' => false];
        }
        $savedNumber = (string) (Database::scalar('SELECT COALESCE(order_number, external_order_id) FROM customer_orders WHERE tenant_id = :t AND id = :id', ['t' => $tenantId, 'id' => $orderId]) ?: '');
        $rootOrderId = $syncMamePilot ? MamePilotService::syncOrder($tenantId, $orderId) : null;
        return ['order_id' => $orderId, 'external_order_id' => $savedNumber, 'mamepilot_order_id' => $rootOrderId, 'created' => true, 'total_amount' => $total, 'currency_code' => $pricing['currency_code'], 'ordered_at' => $orderedAt, 'timezone' => $timezone, 'missing_information' => [], 'clarification_needed' => false];
    }

    private static function createOrderFromCustomer(string $tenantId, array $input, bool $dryRun = false): array
    {
        $missing = [];
        if (!is_string($input['customer_id'] ?? null) || trim($input['customer_id']) === '') $missing[] = 'customer_id';
        if (!is_array($input['items'] ?? null) || $input['items'] === []) $missing[] = 'items';
        if ($missing !== []) return ['order_id' => null, 'created' => false, 'missing_information' => $missing, 'clarification_needed' => true];

        $customerId = trim((string) $input['customer_id']);
        $customer = Database::fetchOne('SELECT id, name, phone, email, city, delivery_address, channel, language FROM customers WHERE tenant_id = :t AND id = :id', ['t' => $tenantId, 'id' => $customerId]);
        if (!$customer) {
            $localId = MamePilotService::ensureLocalCustomer($tenantId, $customerId, $dryRun);
            if ($dryRun && str_starts_with($localId, 'preview_')) return ['order_id' => null, 'created' => false, 'missing_information' => ['customer_id'], 'clarification_needed' => true, 'reason' => 'Customer details must be loaded before this order can be previewed.'];
            $customer = Database::fetchOne('SELECT id, name, phone, email, city, delivery_address, channel, language FROM customers WHERE tenant_id = :t AND id = :id', ['t' => $tenantId, 'id' => $localId]);
        }
        if (!$customer) throw new RuntimeException('Customer is not available in this tenant.');
        $name = trim((string) ($customer['name'] ?? ''));
        $phone = trim((string) ($customer['phone'] ?? ''));
        $address = trim((string) ($input['delivery_address'] ?? $customer['delivery_address'] ?? ''));
        $location = trim((string) ($input['delivery_location'] ?? $customer['city'] ?? ''));

        $items = $input['items'];
        $quantities = [];
        foreach ($items as $item) $quantities[$item['product_id']] = ($quantities[$item['product_id']] ?? 0) + $item['quantity'];
        $products = [];
        foreach ($quantities as $productId => $quantity) {
            $product = MamePilotService::catalogueProducts($tenantId, [$productId])[0] ?? null;
            if (!$product || empty($product['is_active'])) throw new RuntimeException('An order product is not available in this tenant catalog');
            if (!is_numeric($product['stock_count'] ?? null) || (int) $product['stock_count'] < $quantity) throw new RuntimeException('Insufficient or unverified stock for ' . (string) $product['name']);
            $products[$productId] = $product;
        }
        $pricing = self::calculatePlaceOrderAmounts($products, $quantities);
        $profile = Database::fetchOne('SELECT time_zone FROM business_profiles WHERE tenant_id = :t', ['t' => $tenantId]);
        $timezone = trim((string) ($profile['time_zone'] ?? '')) ?: (string) (Database::scalar('SELECT timezone FROM tenants WHERE id = :t', ['t' => $tenantId]) ?: 'UTC');
        try { $dateZone = new DateTimeZone($timezone); } catch (Throwable) { $dateZone = new DateTimeZone('UTC'); $timezone = 'UTC'; }
        $orderedAt = (new DateTimeImmutable('now', $dateZone))->format('Y-m-d H:i:s');
        $idempotencyKey = (string) ($input['idempotency_key'] ?? '');
        if (!$dryRun) {
            $appended = self::appendToExistingOrder($tenantId, (string) $customer['id'], $items, $idempotencyKey, false);
            if ($appended !== null) {
                return [
                    'order_id' => $appended['order_id'] ?? null,
                    'external_order_id' => $appended['external_order_id'] ?? null,
                    'customer_id' => (string) $customer['id'],
                    'mamepilot_order_id' => $appended['mamepilot_order_id'] ?? null,
                    'created' => false,
                    'updated' => true,
                    'replayed' => (bool) ($appended['replayed'] ?? false),
                    'total_amount' => (float) ($appended['total_amount'] ?? 0),
                    'currency_code' => $appended['currency_code'] ?? $pricing['currency_code'],
                    'missing_information' => [],
                    'clarification_needed' => false,
                ];
            }
        }
        $result = self::createOrder($tenantId, [
            'customer_id' => (string) $customer['id'], 'items' => $items,
            'subtotal' => $pricing['subtotal'], 'shipping_cost' => 0.0,
            'total_amount' => $pricing['subtotal'],
            'delivery_address' => $address, 'ordered_at' => $orderedAt, 'timezone' => $timezone,
            'shipping_zone' => null, 'idempotency_key' => $idempotencyKey,
        ], $dryRun);
        $result['subtotal'] = $pricing['subtotal'];
        $result['shipping_cost'] = 0.0;
        $result['shipping_zone'] = null;
        return $result;
    }

    private static function editExistingOrder(string $tenantId, string $customerId, array $items, string $idempotencyKey, bool $dryRun = false, array $shippingInput = [], ?string $orderReference = null, array $orderInput = [], bool $staffOrderAction = false): ?array
    {
        $orderId = $orderReference;
        $rootStatus = '';
        if ($orderId === null || trim($orderId) === '') {
            if ($dryRun) return null;
            $appendable = MamePilotService::findAppendableOrder($tenantId, $customerId);
            if ($appendable === null) return null;
            $orderId = (string) $appendable['order_id'];
            $rootStatus = (string) ($appendable['status'] ?? '');
        } else {
            $reference = trim((string) $orderId);
            $order = Database::fetchOne(
                'SELECT id, order_number, external_order_id FROM customer_orders
                 WHERE tenant_id = :t AND customer_id = :c
                   AND (id = :r1 OR order_number = :r2 OR external_order_id = :r3)
                 LIMIT 1',
                ['t' => $tenantId, 'c' => $customerId, 'r1' => $reference, 'r2' => $reference, 'r3' => $reference]
            );
            if (!$order) throw new RuntimeException('Order was not found for the current customer in this tenant');
            $orderId = (string) $order['id'];
            $snapshot = MamePilotService::orderActivitySnapshot($tenantId, $orderId);
            $rootStatus = trim((string) ($snapshot['status'] ?? ''));
        }

        $disposition = MamePilotService::orderEditDisposition($rootStatus);
        if ($disposition === 'handoff' && !$staffOrderAction) {
            // A courier already holds this order: report the block and change nothing.
            $handoffText = "This order has already reached {$rootStatus}, so its items cannot be changed automatically. A team member will review the request and contact you.";
            $target = Database::fetchOne(
                'SELECT COALESCE(order_number, external_order_id) AS external_order_id FROM customer_orders WHERE tenant_id = :t AND id = :id',
                ['t' => $tenantId, 'id' => $orderId]
            );
            return [
                'order_id' => $orderId,
                'external_order_id' => (string) ($target['external_order_id'] ?? ''),
                'customer_id' => $customerId,
                'created' => false,
                'updated' => false,
                'replayed' => false,
                'simulated' => false,
                'action' => 'handoff',
                'code' => 'order_edit_handoff',
                'message' => $handoffText,
                'handoff' => true,
                'handoff_text' => $handoffText,
                'missing_information' => [],
                'clarification_needed' => false,
            ];
        }
        // The order moved past preparation: leave it untouched and let the caller create a new order.
        if ($disposition === 'new_order') return null;

        $update = [
            'order_reference' => (string) $orderId,
            'items' => $items,
            'idempotency_key' => $idempotencyKey,
        ];
        foreach (['shipping_cost', 'shipping_zone', 'shipping_policy_source_id', 'shipping_policy_quote'] as $field) {
            if (array_key_exists($field, $shippingInput) && $shippingInput[$field] !== null && $shippingInput[$field] !== '') $update[$field] = $shippingInput[$field];
        }
        if (array_key_exists('notes', $orderInput)) $update['notes'] = $orderInput['notes'];
        return self::updateOrder($tenantId, $customerId, $update, $dryRun, true, $staffOrderAction);
    }

    private static function placeOrder(string $tenantId, string $conversationId, string $customerId, array $input, bool $dryRun = false, bool $staffOrderAction = false): array
    {
        if (($input['status'] ?? '') === 'cancelled') {
            $required = ['phone', 'order_reference'];
            $missing = [];
            foreach ($required as $field) {
                if (!array_key_exists($field, $input) || trim((string) $input[$field]) === '') $missing[] = $field;
            }
            if ($missing !== []) return ['order_id' => null, 'cancelled' => false, 'missing_information' => $missing, 'clarification_needed' => true];
            $key = substr(preg_replace('/[^A-Za-z0-9_.:-]/', '', (string) ($input['idempotency_key'] ?? '')) ?? '', 0, 96);
            if ($key === '') throw new InvalidArgumentException('idempotency_key is required');
            $resolved = self::resolveTenantCustomer($tenantId, $customerId, $input['phone']);
            if (($resolved['status'] ?? '') !== 'matched') {
                return ['order_id' => null, 'cancelled' => false, 'missing_information' => ['phone'], 'clarification_needed' => true];
            }
            $resolvedCustomerId = (string) ($resolved['customer']['id'] ?? '');
            $reference = trim((string) $input['order_reference']);
            $order = Database::fetchOne(
                'SELECT id, order_number, external_order_id FROM customer_orders
                 WHERE tenant_id = :t AND customer_id = :c
                   AND (id = :r1 OR order_number = :r2 OR external_order_id = :r3)
                 LIMIT 1',
                ['t' => $tenantId, 'c' => $resolvedCustomerId, 'r1' => $reference, 'r2' => $reference, 'r3' => $reference]
            );
            if (!$order) throw new RuntimeException('Order was not found for the current customer in this tenant');
            $result = MamePilotService::cancelOrder($tenantId, (string) $order['id'], $key, $dryRun);
            return [
                'order_id' => (string) $order['id'],
                'external_order_id' => (string) ($order['order_number'] ?: $order['external_order_id']),
                'customer_id' => $resolvedCustomerId,
                'cancelled' => (bool) ($result['cancelled'] ?? false),
                'replayed' => (bool) ($result['replayed'] ?? false),
                'action' => (string) ($result['action'] ?? 'handoff'),
                'message' => (string) ($result['message'] ?? ''),
                'handoff' => (bool) ($result['handoff'] ?? false),
                'handoff_text' => (string) ($result['handoff_text'] ?? ''),
                'missing_information' => [],
                'clarification_needed' => false,
            ];
        }
        $required = ['phone', 'items'];
        $missing = [];
        foreach ($required as $field) {
            if (!array_key_exists($field, $input) || $input[$field] === '' || $input[$field] === null || ($field === 'items' && $input[$field] === [])) $missing[] = $field;
        }
        if ($missing !== []) return ['order_id' => null, 'created' => false, 'missing_information' => $missing, 'clarification_needed' => true];

        $key = substr(preg_replace('/[^A-Za-z0-9_.:-]/', '', (string) ($input['idempotency_key'] ?? '')) ?? '', 0, 96);
        if ($key === '') throw new InvalidArgumentException('idempotency_key is required');
        if (!$dryRun) {
            $existing = Database::fetchOne('SELECT id, customer_id, COALESCE(order_number, external_order_id) AS external_order_id, amount, subtotal, shipping_cost, total_amount, currency_code FROM customer_orders WHERE tenant_id = :t AND idempotency_key = :k', ['t' => $tenantId, 'k' => $key]);
            if ($existing) {
                $rootOrderId = MamePilotService::syncOrder($tenantId, (string) $existing['id']);
                return [
                    'order_id' => $existing['id'], 'external_order_id' => $existing['external_order_id'],
                    'customer_id' => $existing['customer_id'], 'mamepilot_order_id' => $rootOrderId,
                    'created' => false, 'updated' => false, 'replayed' => true, 'action' => 'replayed',
                    'message' => 'This order was already recorded; no duplicate order was created.',
                    'subtotal' => (float) ($existing['subtotal'] ?? 0), 'shipping_cost' => (float) ($existing['shipping_cost'] ?? 0),
                    'total_amount' => (float) ($existing['total_amount'] ?? $existing['amount']), 'currency_code' => $existing['currency_code'],
                    'missing_information' => [], 'clarification_needed' => false,
                ];
            }
        }

        $items = $input['items'];
        if (!is_array($items) || !array_is_list($items) || count($items) > 20) throw new InvalidArgumentException('items must be a list with at most 20 products');
        $quantities = [];
        foreach ($items as $item) {
            if (!is_array($item) || !is_string($item['product_id'] ?? null) || trim($item['product_id']) === '' || !is_int($item['quantity'] ?? null) || $item['quantity'] < 1 || $item['quantity'] > 1000) throw new InvalidArgumentException('Each item needs a product ID and quantity from 1 to 1000');
            $id = trim($item['product_id']);
            $quantities[$id] = ($quantities[$id] ?? 0) + $item['quantity'];
            if ($quantities[$id] > 1000) throw new InvalidArgumentException('Combined product quantity exceeds 1000');
        }
        if ($quantities === []) return ['order_id' => null, 'created' => false, 'missing_information' => ['items'], 'clarification_needed' => true];

        // Re-read every candidate from the MamePilot catalogue immediately before creating the order.
        $products = [];
        foreach ($quantities as $productId => $quantity) {
            $product = MamePilotService::catalogueProducts($tenantId, [$productId])[0] ?? null;
            if (!$product || empty($product['is_active'])) throw new RuntimeException('An order product is not available in this tenant catalog');
            if (!is_numeric($product['stock_count'] ?? null)) throw new RuntimeException('Current stock could not be verified for an order product');
            if ((int) $product['stock_count'] < $quantity) throw new RuntimeException('Insufficient stock for ' . (string) $product['name']);
            $products[$productId] = $product;
        }
        $pricing = self::calculatePlaceOrderAmounts($products, $quantities);
        $subtotal = $pricing['subtotal'];
        $currency = $pricing['currency_code'];

        // Delivery coverage/fees are a separate policy lookup. An absent zone
        // must not block resolving the customer or creating its product order.
        $location = trim((string) ($input['delivery_location'] ?? $input['city'] ?? $input['delivery_address']));
        $shipping = isset($input['shipping_cost']) ? round((float) $input['shipping_cost'], 2) : 0.0;
        $zoneName = trim((string) ($input['shipping_zone'] ?? '')) ?: null;
        if ($shipping > 0 && !self::verifiedShippingFee($tenantId, $shipping, $input)) {
            throw new InvalidArgumentException('Shipping cost does not match verified tenant delivery information');
        }
        $shippingInput = array_intersect_key($input, array_flip(['shipping_cost', 'shipping_zone', 'shipping_policy_source_id', 'shipping_policy_quote']));
        if (array_key_exists('shipping_cost', $shippingInput)) $shippingInput['shipping_cost'] = $shipping;

        $profile = Database::fetchOne('SELECT time_zone FROM business_profiles WHERE tenant_id = :t', ['t' => $tenantId]);
        $timezone = trim((string) ($profile['time_zone'] ?? '')) ?: (string) (Database::scalar('SELECT timezone FROM tenants WHERE id = :t', ['t' => $tenantId]) ?: 'UTC');
        try { $zone = new DateTimeZone($timezone); } catch (Throwable) { $zone = new DateTimeZone('UTC'); $timezone = 'UTC'; }
        $orderedAt = (new DateTimeImmutable('now', $zone))->format('Y-m-d H:i:s');
        $customerInput = [
            'name' => (string) ($input['name'] ?? ''), 'phone' => (string) $input['phone'],
            'delivery_address' => (string) ($input['delivery_address'] ?? ''), 'email' => (string) ($input['email'] ?? ''),
            'channel' => (string) ($input['channel'] ?? ''), 'language' => (string) ($input['language'] ?? ''),
        ];
        if (array_key_exists('city', $input)) $customerInput['city'] = (string) $input['city'];
        $order = Database::transaction(static function () use ($tenantId, $conversationId, $customerInput, $items, $subtotal, $shipping, $zoneName, $orderedAt, $timezone, $key, $dryRun, $shippingInput, $input, $staffOrderAction): array {
            $customer = self::upsertCustomer($tenantId, $conversationId, $customerInput, $dryRun, false);
            if (!empty($customer['clarification_needed']) || !is_string($customer['customer_id'] ?? null) || $customer['customer_id'] === '') {
                return ['customer' => $customer, 'order' => null];
            }
            $deliveryAddress = trim((string) ($customer['customer']['delivery_address'] ?? ''));
            if ($deliveryAddress === '') {
                return [
                    'customer' => $customer,
                    'order' => ['order_id' => null, 'created' => false, 'missing_information' => ['delivery_address'], 'clarification_needed' => true],
                ];
            }
            $edited = self::editExistingOrder(
                $tenantId,
                (string) $customer['customer_id'],
                $items,
                $key,
                $dryRun,
                $shippingInput,
                trim((string) ($input['order_reference'] ?? '')) ?: null,
                array_intersect_key($input, ['notes' => true]),
                $staffOrderAction
            );
            if ($edited !== null) {
                if (!empty($edited['handoff'])) return ['customer' => $customer, 'order' => $edited, 'blocked' => true];
                return ['customer' => $customer, 'order' => $edited, 'updated' => true];
            }
            $created = self::createOrder($tenantId, [
                'customer_id' => (string) $customer['customer_id'],
                'items' => $items,
                'subtotal' => $subtotal,
                'shipping_cost' => $shipping,
                'total_amount' => round($subtotal + $shipping, 2),
                'delivery_address' => $deliveryAddress,
                'ordered_at' => $orderedAt,
                'timezone' => $timezone,
                'shipping_zone' => $zoneName,
                'shipping_policy_source_id' => $input['shipping_policy_source_id'] ?? null,
                'shipping_policy_quote' => $input['shipping_policy_quote'] ?? null,
                'notes' => $input['notes'] ?? null,
                'idempotency_key' => $key,
            ], $dryRun, false);
            return ['customer' => $customer, 'order' => $created];
        });
        if (!empty($order['customer']['clarification_needed'])) return [
            'order_id' => null, 'created' => false, 'clarification_needed' => true,
            'missing_information' => (array) ($order['customer']['missing_information'] ?? []),
        ];
        $created = (array) ($order['order'] ?? []);
        if (!empty($created['clarification_needed'])) return [
            'order_id' => null, 'created' => false, 'clarification_needed' => true,
            'missing_information' => (array) ($created['missing_information'] ?? []),
        ];
        if (empty($order['updated']) && !empty($order['blocked'])) {
            // Courier-held order: nothing was written, so report the handoff to the primary agent.
            $blocked = (array) ($order['order'] ?? []);
            $blocked['customer_id'] = (string) ($order['customer']['customer_id'] ?? ($blocked['customer_id'] ?? $customerId));
            return $blocked;
        }
        if (!empty($order['updated'])) {
            $replayed = (bool) ($created['replayed'] ?? false);
            $simulated = (bool) ($created['simulated'] ?? false);
            return [
                'order_id' => $created['order_id'] ?? null,
                'external_order_id' => $created['external_order_id'] ?? null,
                'customer_id' => $order['customer']['customer_id'],
                'mamepilot_order_id' => $created['mamepilot_order_id'] ?? null,
                'customer_created' => (bool) ($order['customer']['created'] ?? false),
                'created' => false,
                'updated' => !$replayed && !$simulated,
                'replayed' => $replayed,
                'action' => $replayed ? 'replayed' : ($simulated ? 'simulated' : 'updated'),
                'message' => $replayed
                    ? 'This order update was already recorded; no duplicate change was applied.'
                    : ($simulated ? 'Order edit preview completed without writing data.' : 'The existing order was updated with the requested items and delivery charge.'),
                'subtotal' => (float) ($created['subtotal'] ?? $subtotal),
                'shipping_cost' => (float) ($created['shipping_cost'] ?? $shipping),
                'shipping_zone' => $created['shipping_zone'] ?? $zoneName,
                'total_amount' => (float) ($created['total_amount'] ?? 0),
                'currency_code' => $created['currency_code'] ?? $currency,
                'missing_information' => [],
                'clarification_needed' => false,
            ];
        }
        if (empty($created['order_id'])) throw new RuntimeException('The backend did not return a valid order result');
        $mamePilotOrderId = null;
        if (!$dryRun && empty($created['simulated'])) $mamePilotOrderId = MamePilotService::syncOrder($tenantId, (string) $created['order_id']);
        $replayed = (bool) ($created['replayed'] ?? false);
        $action = !empty($created['simulated']) ? 'simulated' : ($replayed ? 'replayed' : (!empty($created['created']) ? 'created' : 'updated'));
        return [
            'order_id' => $created['order_id'], 'external_order_id' => $created['external_order_id'] ?? null,
            'customer_id' => $order['customer']['customer_id'], 'mamepilot_order_id' => $mamePilotOrderId,
            'customer_created' => (bool) ($order['customer']['created'] ?? false),
            'created' => (bool) ($created['created'] ?? false), 'updated' => $action === 'updated', 'replayed' => $replayed,
            'action' => $action,
            'message' => match ($action) {
                'created' => 'A new order was created successfully.',
                'updated' => 'The existing order was updated successfully.',
                'replayed' => 'This order was already recorded; no duplicate order was created.',
                default => 'Order preview completed without writing data.',
            },
            'subtotal' => $subtotal, 'shipping_cost' => $shipping, 'shipping_zone' => $zoneName,
            'delivery_location' => $location, 'total_amount' => (float) ($created['total_amount'] ?? round($subtotal + $shipping, 2)),
            'currency_code' => $created['currency_code'] ?? $currency,
            'missing_information' => [], 'clarification_needed' => false,
        ];
    }

    /** Pure pricing validation used only after product rows are re-read from MamePilot. */
    public static function calculatePlaceOrderAmounts(array $productsById, array $quantities): array
    {
        $subtotal = 0.0;
        $currency = null;
        foreach ($quantities as $productId => $quantity) {
            $product = $productsById[$productId] ?? null;
            if (!is_array($product) || empty($product['is_active'])) throw new RuntimeException('An order product is not available in this tenant catalog');
            if (!is_numeric($product['stock_count'] ?? null) || (int) $product['stock_count'] < (int) $quantity) throw new RuntimeException('Insufficient or unverified stock for ' . (string) ($product['name'] ?? 'product'));
            $unit = !empty($product['mamepilot_product_id'])
                ? (float) $product['price']
                : ((float) ($product['discounted_price'] ?? 0) > 0 ? (float) $product['discounted_price'] : (float) $product['price']);
            if ($unit <= 0) throw new RuntimeException('An order product does not have a valid catalog price');
            $productCurrency = (string) ($product['currency'] ?? '');
            if ($currency !== null && strcasecmp($currency, $productCurrency) !== 0) throw new RuntimeException('Order products must use the same tenant currency');
            $currency = $productCurrency;
            $subtotal += round($unit * (int) $quantity, 2);
        }
        if ($quantities === []) throw new InvalidArgumentException('At least one order item is required');
        return ['subtotal' => round($subtotal, 2), 'currency_code' => $currency];
    }

    /** Deterministically resolve only an explicitly configured tenant delivery zone. */
    public static function selectPlaceOrderDeliveryZone(string $location, array $zones): array
    {
        $normalizedLocation = self::normalize($location);
        $matches = [];
        foreach ($zones as $zone) {
            if (!is_array($zone)) continue;
            $zoneName = trim((string) ($zone['zone'] ?? ''));
            $normalizedZone = self::normalize($zoneName);
            if ($normalizedZone !== '' && ($normalizedZone === $normalizedLocation || str_contains($normalizedLocation, $normalizedZone))) $matches[] = $zone;
        }
        if ($matches === []) return ['status' => 'unmatched', 'candidates' => []];
        usort($matches, static fn(array $a, array $b): int => mb_strlen((string) $b['zone']) <=> mb_strlen((string) $a['zone']));
        $bestLength = mb_strlen((string) $matches[0]['zone']);
        $bestMatches = array_values(array_filter($matches, static fn(array $zone): bool => mb_strlen((string) $zone['zone']) === $bestLength));
        if (count($bestMatches) !== 1) return ['status' => 'ambiguous', 'candidates' => $bestMatches];
        return ['status' => 'matched', 'zone' => $bestMatches[0]];
    }

    private static function validateOrderUpdateInput(array $input): array
    {
        $allowed = ['order_reference', 'customer_name', 'customer_phone', 'customer_email', 'delivery_address', 'notes', 'items', 'items_to_add', 'shipping_cost', 'shipping_zone', 'shipping_policy_source_id', 'shipping_policy_quote', 'idempotency_key'];
        $out = array_intersect_key($input, array_fill_keys($allowed, true));
        foreach (['order_reference' => 100, 'customer_name' => 160, 'customer_phone' => 32, 'customer_email' => 160, 'delivery_address' => 1000, 'notes' => 2000, 'idempotency_key' => 96, 'shipping_zone' => 120, 'shipping_policy_source_id' => 100, 'shipping_policy_quote' => 500] as $field => $max) {
            if (isset($out[$field]) && (!is_string($out[$field]) || ($field !== 'notes' && trim($out[$field]) === '') || mb_strlen(trim($out[$field])) > $max)) throw new InvalidArgumentException("{$field} is invalid");
            if (isset($out[$field])) $out[$field] = trim($out[$field]);
        }
        if (!isset($out['order_reference'], $out['idempotency_key'])) throw new InvalidArgumentException('order_reference and idempotency_key are required');
        if (isset($out['customer_email']) && !filter_var($out['customer_email'], FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('customer_email is invalid');
        if (isset($out['customer_phone'])) { $digits = self::normalizePhoneDigits($out['customer_phone']); if (strlen($digits) < 7 || strlen($digits) > 15) throw new InvalidArgumentException('customer_phone is invalid'); }
        if (isset($out['items']) && isset($out['items_to_add'])) throw new InvalidArgumentException('items and items_to_add cannot be used together');
        if (isset($out['items'])) {
            if (!is_array($out['items']) || !array_is_list($out['items']) || $out['items'] === [] || count($out['items']) > 20) throw new InvalidArgumentException('items must contain between 1 and 20 products');
            foreach ($out['items'] as &$line) if (!is_array($line) || !is_string($line['product_id'] ?? null) || trim($line['product_id']) === '' || !is_int($line['quantity'] ?? null) || $line['quantity'] < 1 || $line['quantity'] > 1000) throw new InvalidArgumentException('Each item requires a product ID and quantity from 1 to 1000');
            unset($line);
        }
        if (isset($out['items_to_add'])) {
            if (!is_array($out['items_to_add']) || !array_is_list($out['items_to_add']) || count($out['items_to_add']) > 20) throw new InvalidArgumentException('items_to_add must be a bounded list');
            foreach ($out['items_to_add'] as &$line) if (!is_array($line) || !is_string($line['product_id'] ?? null) || trim($line['product_id']) === '' || !is_int($line['quantity'] ?? null) || $line['quantity'] < 1 || $line['quantity'] > 1000) throw new InvalidArgumentException('Each added item requires a product ID and quantity from 1 to 1000');
            unset($line);
        }
        if (isset($out['shipping_cost']) && (!is_numeric($out['shipping_cost']) || (float) $out['shipping_cost'] < 0)) throw new InvalidArgumentException('shipping_cost must be non-negative');
        if (!array_intersect(array_keys($out), ['customer_name', 'customer_phone', 'customer_email', 'delivery_address', 'notes', 'items', 'items_to_add', 'shipping_cost'])) throw new InvalidArgumentException('At least one explicit change is required');
        return $out;
    }

    private static function validateOrderStatusLookupInput(array $input): array
    {
        $out = [];
        if (array_key_exists('order_reference', $input)) {
            $reference = $input['order_reference'];
            if (!is_string($reference) || trim($reference) === '' || mb_strlen(trim($reference)) > 100) throw new InvalidArgumentException('order_reference is invalid');
            $out['order_reference'] = trim($reference);
        }
        if (array_key_exists('phone', $input) && is_string($input['phone']) && trim($input['phone']) !== '') {
            $out['phone'] = self::validatedStringInput($input, 'phone', false, 32)['phone'];
        }
        return $out;
    }

    private static function insertOrderLine(string $tenantId, string $orderId, array $product, int $quantity, float $unitPrice): void
    {
        Database::insert('customer_order_items', ['id' => Util::id('oi'), 'tenant_id' => $tenantId, 'order_id' => $orderId, 'product_id' => $product['id'], 'product_name_snapshot' => mb_substr((string) $product['name'], 0, 255), 'quantity' => $quantity, 'unit_price' => round($unitPrice, 2), 'line_total' => round($quantity * $unitPrice, 2), 'currency_code' => (string) ($product['currency'] ?? ''), 'created_at' => Database::now()]);
    }

    private static function updateOrder(string $tenantId, string $customerId, array $input, bool $dryRun = false, bool $appendItems = false, bool $staffOrderAction = false): array
    {
        $order = Database::fetchOne('SELECT * FROM customer_orders WHERE tenant_id = :t AND customer_id = :c AND (id = :r1 OR order_number = :r2 OR external_order_id = :r3) LIMIT 1', ['t' => $tenantId, 'c' => $customerId, 'r1' => $input['order_reference'], 'r2' => $input['order_reference'], 'r3' => $input['order_reference']]);
        if (!$order) throw new RuntimeException('Order was not found for the current customer in this tenant');
        $key = substr(preg_replace('/[^A-Za-z0-9_.:-]/', '', (string) $input['idempotency_key']) ?? '', 0, 96);
        $prior = Database::fetchOne('SELECT changes FROM customer_order_updates WHERE tenant_id = :t AND idempotency_key = :k', ['t' => $tenantId, 'k' => $key]);
        if ($prior) {
            if ($dryRun) return ['order_id' => $order['id'], 'external_order_id' => $order['order_number'] ?: $order['external_order_id'], 'updated' => false, 'replayed' => true, 'simulated' => true, 'action' => 'replayed', 'changes' => Database::decodeJson($prior['changes']) ?? [], 'subtotal' => (float) ($order['subtotal'] ?? 0), 'shipping_cost' => (float) ($order['shipping_cost'] ?? 0), 'total_amount' => (float) ($order['total_amount'] ?? $order['amount']), 'currency_code' => $order['currency_code'], 'missing_information' => [], 'clarification_needed' => false];
            MamePilotService::syncCustomer($tenantId, $customerId);
            $mamePilotOrderId = MamePilotService::syncOrder($tenantId, (string) $order['id']);
            return ['order_id' => $order['id'], 'external_order_id' => $order['order_number'] ?: $order['external_order_id'], 'mamepilot_order_id' => $mamePilotOrderId, 'updated' => true, 'replayed' => true, 'action' => 'replayed', 'changes' => Database::decodeJson($prior['changes']) ?? [], 'subtotal' => (float) ($order['subtotal'] ?? 0), 'shipping_cost' => (float) ($order['shipping_cost'] ?? 0), 'total_amount' => (float) ($order['total_amount'] ?? $order['amount']), 'currency_code' => $order['currency_code'], 'missing_information' => [], 'clarification_needed' => false];
        }
        if (!$staffOrderAction && !in_array(strtolower((string) $order['status']), ['confirmed', 'pending', 'processing'], true)) throw new RuntimeException('This order cannot be changed in its current status');
        if ($dryRun) return ['order_id' => $order['id'], 'external_order_id' => $order['order_number'] ?: $order['external_order_id'], 'updated' => false, 'simulated' => true, 'action' => 'simulated', 'subtotal' => (float) ($order['subtotal'] ?? 0), 'shipping_cost' => (float) ($order['shipping_cost'] ?? 0), 'total_amount' => (float) ($order['total_amount'] ?? $order['amount']), 'currency_code' => $order['currency_code'], 'missing_information' => [], 'clarification_needed' => false];
        $replaceItems = array_key_exists('items', $input) && !$appendItems;
        $appendRequested = $appendItems && array_key_exists('items', $input);
        $items = Database::fetchAll('SELECT id, product_id, product_name_snapshot AS name, quantity, unit_price, currency_code FROM customer_order_items WHERE tenant_id = :t AND order_id = :o ORDER BY created_at, id', ['t' => $tenantId, 'o' => $order['id']]);
        $legacyLine = null;
        $legacyIndex = null;
        if (!$items && !empty($order['product_id']) && (int) ($order['quantity'] ?? 0) > 0) {
            $legacy = MamePilotService::catalogueProducts($tenantId, [(string) $order['product_id']])[0] ?? null;
            if ($legacy) { $legacySubtotal = isset($order['subtotal']) ? (float) $order['subtotal'] : max(0, (float) $order['amount'] - (float) ($order['shipping_cost'] ?? 0)); $legacyLine = ['product_id' => $legacy['id'], 'name' => $legacy['name'], 'quantity' => (int) $order['quantity'], 'unit_price' => $legacySubtotal / max(1, (int) $order['quantity']), 'currency_code' => $order['currency_code'] ?: $legacy['currency']]; $items[] = $legacyLine; $legacyIndex = count($items) - 1; }
        }
        $added = [];
        $quantityIncreases = [];
        if ($replaceItems) {
            $quantities = [];
            foreach ((array) $input['items'] as $line) {
                $id = (string) $line['product_id'];
                $quantities[$id] = ($quantities[$id] ?? 0) + (int) $line['quantity'];
                if ($quantities[$id] > 1000) throw new InvalidArgumentException('Combined product quantity exceeds 1000');
            }
            $products = [];
            foreach ($quantities as $productId => $quantity) {
                $product = MamePilotService::catalogueProducts($tenantId, [$productId])[0] ?? null;
                if (!$product || empty($product['is_active'])) throw new RuntimeException('An order product is not available in this tenant catalog');
                if (!is_numeric($product['stock_count'] ?? null) || (int) $product['stock_count'] < $quantity) throw new RuntimeException('Insufficient stock for ' . (string) $product['name']);
                if (!empty($order['currency_code']) && strcasecmp((string) $order['currency_code'], (string) $product['currency']) !== 0) throw new RuntimeException('Order product currency does not match the order currency');
                $products[$productId] = $product;
            }
            $pricing = self::calculatePlaceOrderAmounts($products, $quantities);
            $items = [];
            foreach ($quantities as $productId => $quantity) {
                $product = $products[$productId];
                $unit = !empty($product['mamepilot_product_id'])
                    ? (float) $product['price']
                    : ((float) ($product['discounted_price'] ?? 0) > 0 ? (float) $product['discounted_price'] : (float) $product['price']);
                $items[] = ['product_id' => $product['id'], 'name' => $product['name'], 'quantity' => $quantity, 'unit_price' => $unit, 'currency_code' => $product['currency']];
            }
            $subtotal = (float) $pricing['subtotal'];
        } elseif ($appendRequested) {
            // Append-only edit: existing order lines are never removed or replaced.
            $lineIndexByProduct = [];
            foreach ($items as $index => $line) $lineIndexByProduct[(string) $line['product_id']] = $index;
            $quantityIncreases = [];
            foreach ((array) $input['items'] as $line) {
                $productId = (string) $line['product_id'];
                $quantity = (int) $line['quantity'];
                $product = MamePilotService::catalogueProducts($tenantId, [$productId])[0] ?? null;
                if (!$product || empty($product['is_active'])) throw new RuntimeException('An order product is not available in this tenant catalog');
                if (!empty($order['currency_code']) && strcasecmp((string) $order['currency_code'], (string) $product['currency']) !== 0) throw new RuntimeException('Order product currency does not match the order currency');
                $unit = !empty($product['mamepilot_product_id']) ? (float) $product['price'] : ((float) ($product['discounted_price'] ?? 0) > 0 ? (float) $product['discounted_price'] : (float) $product['price']);
                if ($unit <= 0) throw new RuntimeException('An order product does not have a valid catalog price');
                if (isset($lineIndexByProduct[$productId])) {
                    $index = $lineIndexByProduct[$productId];
                    $newQuantity = (int) $items[$index]['quantity'] + $quantity;
                    if ($newQuantity > 1000) throw new InvalidArgumentException('Combined product quantity exceeds 1000');
                    if (!is_numeric($product['stock_count'] ?? null) || (int) $product['stock_count'] < $newQuantity) throw new RuntimeException('Insufficient stock for ' . (string) $product['name']);
                    $items[$index]['quantity'] = $newQuantity;
                    $quantityIncreases[$index] = [
                        'line_id' => isset($items[$index]['id']) ? (string) $items[$index]['id'] : null,
                        'product_id' => $productId,
                        'quantity' => $newQuantity,
                        'unit_price' => (float) $items[$index]['unit_price'],
                    ];
                    continue;
                }
                if (!is_numeric($product['stock_count'] ?? null) || (int) $product['stock_count'] < $quantity) throw new RuntimeException('Insufficient stock for ' . (string) $product['name']);
                $newLine = ['product_id' => $product['id'], 'name' => $product['name'], 'quantity' => $quantity, 'unit_price' => $unit, 'currency_code' => $product['currency']];
                $items[] = $newLine;
                $lineIndexByProduct[$productId] = count($items) - 1;
                $added[] = $newLine;
            }
            if ($legacyIndex !== null && isset($quantityIncreases[$legacyIndex])) {
                // The legacy single-product row has no line to update; it is inserted below.
                $legacyLine['quantity'] = (int) $quantityIncreases[$legacyIndex]['quantity'];
                unset($quantityIncreases[$legacyIndex]);
            }
            if ($items === []) throw new RuntimeException('Existing order has no verifiable items');
            $subtotal = 0.0;
            foreach ($items as $line) $subtotal += (float) $line['unit_price'] * (int) $line['quantity'];
            $subtotal = round($subtotal, 2);
        } else {
            foreach ((array) ($input['items_to_add'] ?? []) as $line) {
                $product = MamePilotService::catalogueProducts($tenantId, [(string) $line['product_id']])[0] ?? null;
                if (!$product) throw new RuntimeException('An added product is not active in this tenant catalog');
                if (!empty($order['currency_code']) && strcasecmp((string) $order['currency_code'], (string) $product['currency']) !== 0) throw new RuntimeException('Added product currency does not match the order currency');
                $unit = !empty($product['mamepilot_product_id']) ? (float) $product['price'] : ($product['discounted_price'] !== null && (float) $product['discounted_price'] > 0 ? (float) $product['discounted_price'] : (float) $product['price']);
                if ($unit <= 0) throw new RuntimeException('Added product has no verified current price');
                $newLine = ['product_id' => $product['id'], 'name' => $product['name'], 'quantity' => $line['quantity'], 'unit_price' => $unit, 'currency_code' => $product['currency']];
                $items[] = $newLine; $added[] = $newLine;
            }
            if (!$items) throw new RuntimeException('Existing order has no verifiable items');
            $subtotal = 0.0;
            foreach ($items as $line) $subtotal += (float) $line['unit_price'] * (int) $line['quantity'];
            $subtotal = round($subtotal, 2);
        }
        $shipping = isset($input['shipping_cost']) ? round((float) $input['shipping_cost'], 2) : round((float) ($order['shipping_cost'] ?? 0), 2);
        if (isset($input['shipping_cost']) && !self::verifiedShippingFee($tenantId, $shipping, $input)) throw new RuntimeException('Shipping cost does not match verified tenant delivery information');
        $total = round($subtotal + $shipping, 2); $auditChanges = [];
        if (isset($input['customer_name'])) $auditChanges['customer_name'] = $input['customer_name'];
        if (isset($input['customer_phone'])) $auditChanges['customer_phone'] = self::maskPhone($input['customer_phone']);
        if (isset($input['customer_email'])) $auditChanges['customer_email'] = '[email redacted]';
        if (isset($input['delivery_address'])) $auditChanges['delivery_address'] = '[address updated]';
        if (array_key_exists('notes', $input)) $auditChanges['notes'] = '[order notes updated]';
        if ($replaceItems) $auditChanges['items_replaced'] = array_map(static fn($line) => ['product_id' => $line['product_id'], 'quantity' => $line['quantity']], $items);
        if ($added) $auditChanges['items_added'] = array_map(static fn($line) => ['product_id' => $line['product_id'], 'quantity' => $line['quantity']], $added);
        if ($quantityIncreases) $auditChanges['quantities_increased'] = array_values(array_map(static fn(array $increase): array => ['product_id' => $increase['product_id'], 'quantity' => $increase['quantity']], $quantityIncreases));
        if (isset($input['shipping_cost'])) $auditChanges['shipping_cost'] = $shipping;
        Database::transaction(static function () use ($tenantId, $customerId, $order, $input, $items, $legacyLine, $added, $quantityIncreases, $replaceItems, $subtotal, $shipping, $total, $key, $auditChanges): void {
            if ($replaceItems) {
                Database::delete('customer_order_items', 'tenant_id = :t AND order_id = :o', ['t' => $tenantId, 'o' => $order['id']]);
                foreach ($items as $line) self::insertOrderLine($tenantId, (string) $order['id'], ['id' => $line['product_id'], 'name' => $line['name'], 'currency' => $line['currency_code']], (int) $line['quantity'], (float) $line['unit_price']);
            } else {
                if ($legacyLine) self::insertOrderLine($tenantId, (string) $order['id'], ['id' => $legacyLine['product_id'], 'name' => $legacyLine['name'], 'currency' => $legacyLine['currency_code']], (int) $legacyLine['quantity'], (float) $legacyLine['unit_price']);
                foreach ($added as $line) self::insertOrderLine($tenantId, (string) $order['id'], ['id' => $line['product_id'], 'name' => $line['name'], 'currency' => $line['currency_code']], (int) $line['quantity'], (float) $line['unit_price']);
                foreach ($quantityIncreases as $increase) {
                    if (($increase['line_id'] ?? null) === null) continue;
                    Database::update(
                        'customer_order_items',
                        ['quantity' => (int) $increase['quantity'], 'line_total' => round((float) $increase['unit_price'] * (int) $increase['quantity'], 2)],
                        'id = :id AND tenant_id = :t',
                        ['id' => $increase['line_id'], 't' => $tenantId]
                    );
                }
            }
            $customerPatch = [];
            if (isset($input['customer_name'])) $customerPatch['name'] = $input['customer_name'];
            if (isset($input['customer_email'])) $customerPatch['email'] = $input['customer_email'];
            if (isset($input['customer_phone'])) { $phone = self::normalizePhoneDigits((string) $input['customer_phone']); $externalId = 'phone_' . $phone; $collision = Database::fetchOne('SELECT id FROM customers WHERE tenant_id = :t AND (phone = :p OR phone_key = :p2 OR external_id = :e) AND id <> :c', ['t' => $tenantId, 'p' => $phone, 'p2' => $phone, 'e' => $externalId, 'c' => $customerId]); if ($collision) throw new RuntimeException('Phone number is already assigned to another customer'); $customerPatch['phone'] = $phone; $customerPatch['phone_key'] = $phone; $customerPatch['external_id'] = $externalId; }
            if (isset($input['delivery_address'])) $customerPatch['delivery_address'] = $input['delivery_address'];
            if ($customerPatch) Database::update('customers', $customerPatch, 'id = :c AND tenant_id = :t', ['c' => $customerId, 't' => $tenantId]);
            Database::run('UPDATE customers SET total_spent = total_spent + :delta WHERE tenant_id = :t AND id = :c', ['delta' => $total - (float) ($order['total_amount'] ?? $order['amount']), 't' => $tenantId, 'c' => $customerId]);
            $address = $input['delivery_address'] ?? $order['delivery_address'];
            $description = implode(', ', array_map(static fn($line) => (int) $line['quantity'] . ' x ' . $line['name'], $items));
            $orderPatch = ['items' => mb_substr($description, 0, 255), 'quantity' => array_sum(array_map(static fn($line) => (int) $line['quantity'], $items)), 'subtotal' => $subtotal, 'shipping_cost' => $shipping, 'total_amount' => $total, 'amount' => $total, 'delivery_address' => $address];
            if (array_key_exists('notes', $input)) $orderPatch['notes'] = trim((string) $input['notes']) !== '' ? trim((string) $input['notes']) : null;
            if ($replaceItems) $orderPatch['product_id'] = $items[0]['product_id'];
            Database::update('customer_orders', $orderPatch, 'id = :o AND tenant_id = :t AND customer_id = :c', ['o' => $order['id'], 't' => $tenantId, 'c' => $customerId]);
            Database::insert('customer_order_updates', ['id' => Util::id('ou'), 'tenant_id' => $tenantId, 'order_id' => $order['id'], 'idempotency_key' => $key, 'changes' => Database::json($auditChanges), 'created_at' => Database::now()]);
        });
        MamePilotService::syncCustomer($tenantId, $customerId);
        $mamePilotOrderId = MamePilotService::syncOrder($tenantId, (string) $order['id']);
        return ['order_id' => $order['id'], 'external_order_id' => $order['order_number'] ?: $order['external_order_id'], 'mamepilot_order_id' => $mamePilotOrderId, 'updated' => true, 'action' => 'updated', 'changes' => $auditChanges, 'subtotal' => $subtotal, 'shipping_cost' => $shipping, 'total_amount' => $total, 'currency_code' => $order['currency_code'], 'missing_information' => [], 'clarification_needed' => false];
    }

    private static function lockTenantNumbering(string $tenantId): void
    {
        if (Database::driver() === 'mysql') Database::fetchOne('SELECT id FROM tenants WHERE id = :t FOR UPDATE', ['t' => $tenantId]);
    }

    private static function nextPublicNumber(string $table, string $column, string $prefix, string $tenantId): string
    {
        $allowed = ['customers' => ['customer_number' => 'CUS-'], 'customer_orders' => ['order_number' => 'ORD-']];
        if (($allowed[$table][$column] ?? null) !== $prefix) throw new InvalidArgumentException('Invalid public number sequence');
        $max = 0;
        foreach (Database::fetchAll("SELECT {$column} AS number FROM {$table} WHERE tenant_id = :t", ['t' => $tenantId]) as $row) {
            if (preg_match('/^' . preg_quote($prefix, '/') . '(\d+)$/', (string) ($row['number'] ?? ''), $match)) $max = max($max, (int) $match[1]);
        }
        return $prefix . ($max + 1);
    }

    private static function verifiedShippingFee(string $tenantId, float $fee, array $input): bool
    {
        // An order may be recorded before delivery terms are resolved. Zero
        // here means no shipping charge has been applied, not that delivery
        // is free or covered by a configured option.
        if (abs($fee) < 0.01) return true;
        if (Database::fetchOne('SELECT id FROM delivery_zones WHERE tenant_id = :t AND ABS(standard_fee - :fee) < 0.01 LIMIT 1', ['t' => $tenantId, 'fee' => $fee])) return true;
        $sourceId = (string) ($input['shipping_policy_source_id'] ?? '');
        $quote = trim((string) ($input['shipping_policy_quote'] ?? ''));
        if ($sourceId === '' || $quote === '') return false;
        $source = Database::fetchOne("SELECT id, full_text AS text FROM business_policies WHERE tenant_id = :t AND id = :id AND publication_status = 'Published'", ['t' => $tenantId, 'id' => $sourceId]);
        if (!$source) $source = Database::fetchOne("SELECT id, approved_answer AS text FROM faqs WHERE tenant_id = :t AND id = :id AND status = 'Published'", ['t' => $tenantId, 'id' => $sourceId]);
        if (!$source || stripos((string) $source['text'], $quote) === false) return false;
        $feeText = rtrim(rtrim(number_format($fee, 2, '.', ''), '0'), '.');
        return (bool) preg_match('/(?<!\d)' . preg_quote($feeText, '/') . '(?:\.0+)?(?!\d)/u', $quote);
    }

    private static function validatedStringInput(array $input, string $key, bool $required, int $max): array
    {
        $value = $input[$key] ?? '';
        if (!is_string($value) || ($required && trim($value) === '')) throw new InvalidArgumentException("$key must be a non-empty string");
        return [$key => mb_substr(trim($value), 0, $max)];
    }

    private static function validateProductSearchInput(array $input, bool $requireProductQuery): array
    {
        foreach (['search_mode', 'query', 'image_url'] as $field) if (array_key_exists($field, $input) && !is_string($input[$field])) throw new InvalidArgumentException($field . ' must be a string.');
        $mode = trim((string) ($input['search_mode'] ?? ''));
        $query = trim((string) ($input['query'] ?? ''));
        $image = trim((string) ($input['image_url'] ?? ''));
        if ($mode === '') $mode = $image !== '' ? ($query !== '' ? 'hybrid' : 'image') : 'text';
        if ($mode === 'text' && $query === '' && $image === '' && !$requireProductQuery) return ['query' => ''];
        if (!in_array($mode, ['text', 'image', 'hybrid'], true)) throw new InvalidArgumentException('search_mode must be text, image, or hybrid.');
        if (($mode === 'text' || $mode === 'hybrid' || ($requireProductQuery && $image === '')) && $query === '') throw new InvalidArgumentException('A non-empty query is required for text or hybrid product search.');
        if (($mode === 'image' || $mode === 'hybrid') && $image === '') throw new InvalidArgumentException('An original customer image attachment ID is required for image or hybrid search.');
        if ($image !== '' && (strlen($image) > 128 || preg_match('/^[A-Za-z0-9_-]+$/', $image) !== 1)) throw new InvalidArgumentException('image_url must be a valid customer attachment reference.');
        $out = ['search_mode' => $mode];
        if ($query !== '') $out['query'] = mb_substr($query, 0, 500);
        if ($image !== '') $out['image_url'] = $image;
        return $out;
    }

    private static function validatedIds(array $input): array
    {
        $ids = $input['productIds'] ?? null;
        if (!is_array($ids) || count($ids) > 5) throw new InvalidArgumentException('productIds must contain at most five product IDs');
        foreach ($ids as $id) if (!is_string($id) || $id === '') throw new InvalidArgumentException('Each product ID must be a non-empty string');
        $fields = $input['requestedFields'] ?? null;
        if ($fields !== null) {
            $allowed = ['description', 'image_urls', 'image_description', 'specifications', 'variants', 'compatibility', 'price', 'discounted_price', 'currency', 'inventory_status', 'stock_count', 'warranty_info', 'shipping_restrictions', 'product_url', 'sku', 'category'];
            if (!is_array($fields) || count($fields) > count($allowed)) throw new InvalidArgumentException('requestedFields must be a bounded list');
            foreach ($fields as $field) if (!is_string($field) || !in_array($field, $allowed, true)) throw new InvalidArgumentException('requestedFields contains an unsupported catalog field');
            if ($fields === []) throw new InvalidArgumentException('requestedFields must identify at least one field');
        }
        $result = ['productIds' => array_values(array_unique($ids))];
        if ($fields !== null) $result['requestedFields'] = array_values(array_unique($fields));
        return $result;
    }

    private static function productDetails(string $tenantId, array $ids, array $requestedFields = []): array
    {
        $maxProducts = max(1, min(5, (int) (AgentRegistry::get('product_facts')['settings']['maxProducts'] ?? 5)));
        $ids = array_slice(array_values(array_filter(array_map('strval', $ids))), 0, $maxProducts);
        if (!$ids) return ['products' => []];
        $columnMap = ['description' => ['description'], 'image_urls' => ['image_urls'], 'image_description' => ['image_description'], 'specifications' => ['description', 'variants'], 'variants' => ['variants'], 'compatibility' => ['description', 'variants'], 'price' => ['price'], 'discounted_price' => ['discounted_price'], 'currency' => ['currency'], 'inventory_status' => ['inventory_status'], 'stock_count' => ['stock_count'], 'warranty_info' => ['warranty_info'], 'shipping_restrictions' => ['shipping_restrictions'], 'product_url' => ['product_url'], 'sku' => ['sku'], 'category' => ['category']];
        $allColumns = ['sku', 'description', 'image_urls', 'image_description', 'category', 'variants', 'price', 'currency', 'discounted_price', 'inventory_status', 'stock_count', 'warranty_info', 'shipping_restrictions', 'product_url'];
        $selected = $requestedFields ? array_values(array_unique(array_merge(...array_map(static fn($field) => $columnMap[$field] ?? [], $requestedFields)))) : $allColumns;
        $rows = MamePilotService::catalogueProducts($tenantId, $ids);
        $products = [];
        foreach ($rows as $row) {
            $product = ['id' => $row['id'], 'name' => $row['name']];
            foreach ($selected as $field) $product[$field] = $row[$field] ?? null;
            if (array_key_exists('price', $product)) {
                $price = (float) $product['price'];
                $product['priceConfigured'] = $price > 0;
                $product['price'] = $price > 0 ? $price : null;
            }
            $product['source'] = ['table' => 'products', 'id' => $product['id']];
            $products[] = $product;
        }
        return ['products' => $products];
    }

    private static function searchKnowledge(string $tenantId, string $query): array
    {
        $settings = AgentRegistry::get('business_knowledge')['settings'] ?? [];
        $maxSources = max(1, min(10, (int) ($settings['maxSources'] ?? 6)));
        $threshold = max(0, min(1, (float) ($settings['minRelevanceScore'] ?? 0.15)));
        $sources = array_values(array_filter(KnowledgeService::retrieve($tenantId, $query, $maxSources, false), static fn($source) => (float) $source['score'] >= $threshold));
        return ['sources' => array_map(static fn($s) => ['id' => $s['id'] ?? null, 'title' => $s['title'], 'text' => $s['text'], 'score' => $s['score']], $sources)];
    }

    private static function searchTenantVectorKnowledge(string $tenantId, string $query, string $systemInstruction): array
    {
        $settings = AgentRegistry::get('business_knowledge')['settings'] ?? [];
        $maxSources = max(1, min(10, (int) ($settings['maxSources'] ?? 6)));
        $threshold = max(0, min(1, (float) ($settings['minRelevanceScore'] ?? 0.15)));
        $sources = array_values(array_filter(
            KnowledgeService::retrieveFromTenantVectorStore($tenantId, $query, $systemInstruction, $maxSources),
            static fn($source): bool => (float) ($source['score'] ?? 0) >= $threshold,
        ));
        return [
            'sources' => array_map(static fn($source): array => [
                'id' => $source['id'] ?? null,
                'title' => (string) ($source['title'] ?? ''),
                'text' => (string) ($source['text'] ?? ''),
                'score' => (float) ($source['score'] ?? 0),
            ], $sources),
        ];
    }

    private static function conversationProfile(string $tenantId, string $conversationId): array
    {
        $row = Database::fetchOne('SELECT c.profile_name, c.profile_phone, c.profile_address, c.interested_products, c.profile_summary, cu.name AS customer_name, cu.phone AS customer_phone, cu.delivery_address AS customer_address, cu.memory_notes FROM conversations c JOIN customers cu ON cu.id = c.customer_id AND cu.tenant_id = c.tenant_id WHERE c.tenant_id = :t AND c.id = :c LIMIT 1', ['t' => $tenantId, 'c' => $conversationId]);
        if (!$row) throw new RuntimeException('Conversation profile is unavailable for this tenant conversation.');
        $storedPhone = (string) (($row['profile_phone'] ?? '') ?: ($row['customer_phone'] ?? ''));
        $normalizedPhone = $storedPhone !== '' ? self::normalizeBangladeshLocalPhone($storedPhone) : null;
        return [
            'name' => (string) (($row['profile_name'] ?? '') ?: ($row['customer_name'] ?? '')), 'phone' => $normalizedPhone ?? '',
            'address' => (string) (($row['profile_address'] ?? '') ?: ($row['customer_address'] ?? '')),
            'interested_products' => Database::decodeJson($row['interested_products'] ?? null) ?: [],
            'profile_summary' => (string) (($row['profile_summary'] ?? '') ?: ($row['memory_notes'] ?? '')),
        ];
    }

    private static function validateConversationProfileInput(array $input): array
    {
        $out = array_intersect_key($input, array_fill_keys(['name', 'phone', 'address', 'interested_products', 'profile_summary'], true));
        foreach (['name' => 160, 'phone' => 32, 'address' => 1000, 'profile_summary' => 2000] as $field => $limit) {
            if (isset($out[$field]) && (!is_string($out[$field]) || mb_strlen(trim($out[$field])) > $limit)) throw new InvalidArgumentException("{$field} is invalid or too long");
            if (isset($out[$field])) $out[$field] = trim($out[$field]);
        }
        if (isset($out['phone']) && $out['phone'] !== '') {
            $phone = self::normalizeBangladeshLocalPhone($out['phone']);
            if ($phone === null) throw new InvalidArgumentException('phone must be a valid Bangladesh mobile number');
            $out['phone'] = $phone;
        }
        if (isset($out['interested_products'])) {
            if (!is_array($out['interested_products']) || count($out['interested_products']) > 30) throw new InvalidArgumentException('interested_products must be a list of up to 30 product names');
            $out['interested_products'] = array_values(array_unique(array_filter(array_map(static function ($value) {
                if (!is_string($value)) return '';
                return mb_substr(trim($value), 0, 180);
            }, $out['interested_products']))));
        }
        return $out;
    }

    public static function saveInboxConversationProfile(string $tenantId, string $conversationId, array $input): array
    {
        $profile = self::validateConversationProfileInput($input);
        if ($profile === []) throw new InvalidArgumentException('Provide at least one profile field to update.');
        $updates = self::persistConversationProfile($tenantId, $conversationId, $profile);
        return ['profile' => self::conversationProfile($tenantId, $conversationId), 'updated' => array_keys($updates)];
    }

    private static function persistConversationProfile(string $tenantId, string $conversationId, array $profile, bool $dryRun = false): array
    {
        $updates = [];
        foreach (['name' => 'profile_name', 'phone' => 'profile_phone', 'address' => 'profile_address', 'profile_summary' => 'profile_summary'] as $key => $column) {
            if (array_key_exists($key, $profile)) $updates[$column] = $profile[$key] !== '' ? $profile[$key] : null;
        }
        if (array_key_exists('interested_products', $profile)) $updates['interested_products'] = Database::json($profile['interested_products']);
        if ($updates !== [] && !$dryRun) {
            Database::update('conversations', $updates, 'tenant_id = :t AND id = :c', ['t' => $tenantId, 'c' => $conversationId]);
        }
        return $updates;
    }

    private static function customerContext(string $tenantId, string $customerId, array $input = []): array
    {
        $identity = self::resolveTenantCustomer($tenantId, $customerId, $input['phone'] ?? null);
        $customer = $identity['customer'];
        $c = $customer ? Database::fetchOne('SELECT id, name, city, language, memory_notes, total_orders, total_spent, tags FROM customers WHERE tenant_id = :t AND id = :c', ['t' => $tenantId, 'c' => $customer['id']]) : null;
        $orders = self::customerOrders($tenantId, (string) ($customer['id'] ?? ''), [])['orders'];
        return ['customer' => $c ?: null, 'orders' => $orders, 'identityStatus' => $identity['status'], 'source' => $c ? ['table' => 'customers', 'id' => $c['id']] : null];
    }

    private static function customerOrders(string $tenantId, string $customerId, array $input = []): array
    {
        $identity = self::resolveTenantCustomer($tenantId, $customerId, $input['phone'] ?? null);
        $customer = $identity['customer'];
        if (!$customer) return ['orders' => [], 'source' => ['table' => 'customer_orders', 'identityResolved' => false, 'identityStatus' => $identity['status']]];
        $customerId = (string) $customer['id'];
        $limit = max(1, min(50, (int) (AgentRegistry::get('customer_orders')['settings']['maxOrders'] ?? 10)));
        $rows = Database::fetchAll('SELECT id, COALESCE(order_number, external_order_id) AS order_number, external_order_id, items, product_id, quantity, amount, subtotal, shipping_cost, total_amount, currency_code, delivery_address, timezone, status, ordered_at FROM customer_orders WHERE tenant_id = :t AND customer_id = :c ORDER BY ordered_at DESC LIMIT ' . $limit, ['t' => $tenantId, 'c' => $customerId]);
        foreach ($rows as &$row) {
            $row['amount'] = (float) $row['amount'];
            foreach (['subtotal', 'shipping_cost', 'total_amount'] as $amountField) $row[$amountField] = $row[$amountField] === null ? null : (float) $row[$amountField];
            if ($row['total_amount'] === null) $row['total_amount'] = $row['amount'];
            $row['quantity'] = $row['quantity'] === null ? null : (int) $row['quantity'];
            $row['items'] = Database::decodeJson($row['items']) ?? $row['items'];
        }
        unset($row);
        if ($rows) {
            $marks = []; $params = ['t' => $tenantId];
            foreach ($rows as $i => $row) { $marks[] = ':o' . $i; $params['o' . $i] = $row['id']; }
            $lines = Database::fetchAll('SELECT order_id, product_id, product_name_snapshot AS product_name, quantity, unit_price, line_total, currency_code FROM customer_order_items WHERE tenant_id = :t AND order_id IN (' . implode(',', $marks) . ') ORDER BY created_at, id', $params);
            $byOrder = []; foreach ($lines as $line) { $line['quantity'] = (int) $line['quantity']; $line['unit_price'] = (float) $line['unit_price']; $line['line_total'] = (float) $line['line_total']; $byOrder[$line['order_id']][] = $line; }
            foreach ($rows as &$row) $row['line_items'] = $byOrder[$row['id']] ?? [];
            unset($row);
        }
        return ['orders' => $rows, 'source' => ['table' => 'customer_orders', 'customerId' => $customerId]];
    }

    /** Read-only status/activity lookup that resolves the order the same way place_order does. */
    private static function orderStatusLookup(string $tenantId, string $customerId, array $input): array
    {
        $identity = self::resolveTenantCustomer($tenantId, $customerId, $input['phone'] ?? null);
        $customer = $identity['customer'];
        if (!$customer) return ['found' => false, 'identityStatus' => (string) ($identity['status'] ?? ''), 'message' => 'No customer could be resolved for this order lookup.'];
        $resolvedCustomerId = (string) $customer['id'];

        $orderId = null;
        $reference = trim((string) ($input['order_reference'] ?? ''));
        if ($reference !== '') {
            $order = Database::fetchOne(
                'SELECT id FROM customer_orders WHERE tenant_id = :t AND customer_id = :c AND (id = :r1 OR order_number = :r2 OR external_order_id = :r3) LIMIT 1',
                ['t' => $tenantId, 'c' => $resolvedCustomerId, 'r1' => $reference, 'r2' => $reference, 'r3' => $reference]
            );
            if (!$order) return ['found' => false, 'identityStatus' => 'matched', 'order_reference' => $reference, 'message' => 'No order matched the supplied order reference for this customer.'];
            $orderId = (string) $order['id'];
        } else {
            try {
                $appendable = MamePilotService::findAppendableOrder($tenantId, $resolvedCustomerId);
            } catch (Throwable) {
                $appendable = null;
            }
            if ($appendable !== null) $orderId = (string) $appendable['order_id'];
            if ($orderId === null) {
                $latest = Database::fetchOne(
                    'SELECT id FROM customer_orders WHERE tenant_id = :t AND customer_id = :c ORDER BY ordered_at DESC, id DESC LIMIT 1',
                    ['t' => $tenantId, 'c' => $resolvedCustomerId]
                );
                if ($latest) $orderId = (string) $latest['id'];
            }
            if ($orderId === null) return ['found' => false, 'identityStatus' => 'matched', 'message' => 'This customer has no order to report on.'];
        }

        $snapshot = MamePilotService::orderActivitySnapshot($tenantId, $orderId);
        if ($snapshot === null) return ['found' => false, 'identityStatus' => 'matched', 'message' => 'The order could not be loaded for this tenant.'];

        $profile = Database::fetchOne('SELECT time_zone FROM business_profiles WHERE tenant_id = :t', ['t' => $tenantId]);
        $timezone = trim((string) ($profile['time_zone'] ?? ''))
            ?: trim((string) (Database::scalar('SELECT timezone FROM tenants WHERE id = :t', ['t' => $tenantId]) ?? ''))
            ?: 'UTC';
        $status = trim((string) ($snapshot['status'] ?? ''));
        $orderNumber = trim((string) ($snapshot['order_number'] ?? ''));

        return [
            'found' => true,
            'order_id' => (string) $snapshot['order_id'],
            'external_order_id' => $orderNumber,
            'mamepilot_order_id' => (string) ($snapshot['root_order_id'] ?? ''),
            'customer_id' => $resolvedCustomerId,
            'status' => $status,
            'timeline' => self::orderTimeline($snapshot, $timezone),
            'message' => 'Order ' . ($orderNumber !== '' ? $orderNumber : 'for this customer') . ' is currently ' . ($status !== '' ? $status : 'without a recorded status') . '.',
        ];
    }

    /** Activity timeline for one order, with clock times rewritten to period-of-day words. */
    private static function orderTimeline(array $snapshot, string $timezone): array
    {
        $history = is_array($snapshot['history'] ?? null) ? $snapshot['history'] : [];
        $entries = [];
        foreach ($history as $key => $text) {
            if (!is_string($text)) continue;
            foreach (preg_split('/\r?\n/', $text) as $line) {
                $line = trim($line);
                if ($line !== '') $entries[] = ['text' => $line];
            }
        }
        if ($entries === []) {
            $createdAt = trim((string) ($snapshot['created_at'] ?? ''));
            $orderNumber = trim((string) ($snapshot['order_number'] ?? ''));
            $status = trim((string) ($snapshot['status'] ?? ''));
            if ($createdAt !== '') $entries[] = ['text' => 'Order ' . ($orderNumber !== '' ? $orderNumber : '') . ' was created on ' . self::historyMoment($createdAt, $timezone) . '.'];
            if ($status !== '') $entries[] = ['text' => 'Current status: ' . $status . '.'];
        }
        usort($entries, static function (array $a, array $b): int {
            $aAt = self::timelineTimestamp($a['text']);
            $bAt = self::timelineTimestamp($b['text']);
            if ($aAt === null && $bAt === null) return 0;
            if ($aAt === null) return 1;
            if ($bAt === null) return -1;
            return $aAt <=> $bAt;
        });
        return array_values(array_map(
            static fn(array $entry): string => self::periodOfDayText($entry['text'], $timezone),
            $entries
        ));
    }

    /** Render a stored order timestamp as "13 Dec 2026, at 10:45 PM" in the tenant timezone. */
    private static function historyMoment(string $value, string $timezone): string
    {
        try {
            $zone = new DateTimeZone($timezone);
        } catch (Throwable) {
            $zone = new DateTimeZone('UTC');
        }
        $naive = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, $zone);
        if ($naive instanceof DateTimeImmutable) return $naive->format('j M Y') . ', at ' . $naive->format('h:i A');
        $timestamp = strtotime($value);
        if ($timestamp === false) return $value;
        $moment = (new DateTimeImmutable('@' . $timestamp))->setTimezone($zone);
        return $moment->format('j M Y') . ', at ' . $moment->format('h:i A');
    }

    /** First clock time inside a timeline entry, used only to order entries chronologically. */
    private static function timelineTimestamp(string $text): ?int
    {
        if (preg_match('/(\d{1,2})\s+([A-Za-z]{3})\s+(\d{4})/', $text, $date) === 1
            && preg_match('/(\d{1,2}):(\d{2})\s*(AM|PM)/i', $text, $time) === 1) {
            $hour = (int) $time[1];
            $meridiem = strtolower((string) $time[3]);
            if ($meridiem === 'pm' && $hour !== 12) $hour += 12;
            elseif ($meridiem === 'am' && $hour === 12) $hour = 0;
            $parsed = strtotime(sprintf('%s %s %s %02d:%02d:00', $date[1], $date[2], $date[3], $hour, (int) $time[2]));
            if ($parsed !== false) return $parsed;
        }
        if (preg_match('/(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2})/', $text, $iso) === 1) {
            $parsed = strtotime($iso[1] . ' ' . $iso[2] . ':00');
            if ($parsed !== false) return $parsed;
        }
        return null;
    }

    /** Replace clock times such as "10:45 PM" with their period of day, for example "night". */
    private static function periodOfDayText(string $text, string $timezone): string
    {
        try {
            $zone = new DateTimeZone($timezone);
        } catch (Throwable) {
            $zone = new DateTimeZone('UTC');
        }
        // ISO-8601 stamps carry their own zone: convert them to the tenant's period of day first.
        $withIsoDates = preg_replace_callback(
            '/\b\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(?::\d{2})?(?:\.\d+)?\s*(?:Z|[+-]\d{2}:?\d{2})?/',
            static function (array $match) use ($zone): string {
                try {
                    $iso = str_replace(' ', 'T', trim($match[0]));
                    $offset = null;
                    if (preg_match('/(Z|[+-]\d{2}:?\d{2})$/', $iso, $found) === 1) {
                        $raw = strtoupper($found[1]) === 'Z' ? '+0000' : $found[1];
                        $offset = str_contains($raw, ':') ? $raw : substr($raw, 0, 3) . ':' . substr($raw, 3);
                        $iso = substr($iso, 0, -strlen($found[1]));
                    }
                    $moment = (new DateTimeImmutable($iso . ($offset ?? ''), $zone))->setTimezone($zone);
                    return $moment->format('j M Y') . ' at ' . self::periodOfDayWord((int) $moment->format('G'));
                } catch (Throwable) {
                    return $match[0];
                }
            },
            $text
        );
        $source = $withIsoDates ?? $text;
        $rewritten = preg_replace_callback(
            '/(?<![0-9A-Za-z+:\-])(\d{1,2}):(\d{2})(?::\d{2})?\s*(AM|PM)?\b/i',
            static function (array $match): string {
                $hour = (int) $match[1];
                $minute = (int) $match[2];
                if ($hour > 23 || $minute > 59) return $match[0];
                $meridiem = strtoupper((string) ($match[3] ?? ''));
                if ($meridiem === 'PM' && $hour !== 12) $hour += 12;
                elseif ($meridiem === 'AM' && $hour === 12) $hour = 0;
                return self::periodOfDayWord($hour);
            },
            $source
        );
        return $rewritten ?? $source;
    }

    /** Period-of-day buckets: morning, noon, afternoon, evening, night. */
    private static function periodOfDayWord(int $hour): string
    {
        if ($hour >= 5 && $hour < 12) return 'morning';
        if ($hour === 12) return 'noon';
        if ($hour >= 13 && $hour < 17) return 'afternoon';
        if ($hour >= 17 && $hour < 20) return 'evening';
        return 'night';
    }

    /** Resolve a tenant customer from an ID or an equivalent national/international phone representation. */
    private static function resolveTenantCustomer(string $tenantId, string $customerId, mixed $phone): array
    {
        if ($customerId !== '' && $customerId !== 'dry') {
            $current = Database::fetchOne('SELECT id FROM customers WHERE tenant_id = :t AND id = :c', ['t' => $tenantId, 'c' => $customerId]);
            if ($current) return ['customer' => $current, 'status' => 'matched'];
        }
        if (!is_string($phone) || trim($phone) === '') return ['customer' => null, 'status' => 'phone_not_provided'];
        $digits = preg_replace('/\\D+/', '', $phone) ?? '';
        if (strlen($digits) < 7 || strlen($digits) > 15) return ['customer' => null, 'status' => 'invalid_phone'];
        $queryVariants = self::phoneVariants($digits);
        $exactMatches = [];
        foreach ($queryVariants as $variant) {
            $exact = Database::fetchOne(
                'SELECT id, phone, phone_key, external_id FROM customers WHERE tenant_id = :t AND (phone = :p1 OR phone_key = :p2 OR external_id = :e) LIMIT 1',
                ['t' => $tenantId, 'p1' => $variant, 'p2' => $variant, 'e' => 'phone_' . $variant]
            );
            if ($exact) $exactMatches[$exact['id']] = ['id' => $exact['id']];
        }
        if (count($exactMatches) === 1) return ['customer' => reset($exactMatches), 'status' => 'matched'];
        if (count($exactMatches) > 1) return ['customer' => null, 'status' => 'ambiguous_phone'];
        $suffix = '%' . substr($digits, -min(8, strlen($digits)));
        $candidates = Database::fetchAll(
            'SELECT id, phone, phone_key, external_id FROM customers WHERE tenant_id = :t AND '
                . '(phone LIKE :suffix1 OR phone_key LIKE :suffix2 OR external_id LIKE :suffix3)',
            ['t' => $tenantId, 'suffix1' => $suffix, 'suffix2' => $suffix, 'suffix3' => $suffix]
        );
        $matches = [];
        foreach ($candidates as $candidate) {
            $stored = [];
            foreach (['phone', 'phone_key', 'external_id'] as $field) {
                $storedDigits = preg_replace('/\\D+/', '', (string) ($candidate[$field] ?? '')) ?? '';
                if (strlen($storedDigits) >= 7) $stored = array_merge($stored, self::phoneVariants($storedDigits));
            }
            foreach (array_unique($queryVariants) as $queryVariant) foreach (array_unique($stored) as $storedVariant) {
                $shorter = min(strlen($queryVariant), strlen($storedVariant));
                if ($queryVariant === $storedVariant || ($shorter >= 8 && (str_ends_with($queryVariant, $storedVariant) || str_ends_with($storedVariant, $queryVariant)))) {
                    $matches[$candidate['id']] = ['id' => $candidate['id']];
                    break 2;
                }
            }
        }
        // A national number may share a suffix with another tenant customer.
        // Resolve only a unique match; ambiguous phone identities reveal no order data.
        if (count($matches) === 1) return ['customer' => reset($matches), 'status' => 'matched'];
        return ['customer' => null, 'status' => count($matches) > 1 ? 'ambiguous_phone' : 'not_found'];
    }

    /** Digits-only forms; remove only standard international access or trunk prefixes. */
    private static function phoneVariants(string $digits): array
    {
        $variants = [$digits];
        if (str_starts_with($digits, '00') && strlen($digits) > 2) $variants[] = substr($digits, 2);
        if (str_starts_with($digits, '0') && strlen($digits) > 1) $variants[] = substr($digits, 1);
        return array_values(array_unique(array_filter($variants, static fn($value) => strlen($value) >= 7)));
    }

    private static function deliveryOptions(string $tenantId, string $location): array
    {
        $limit = max(1, min(20, (int) (AgentRegistry::get('delivery')['settings']['maxOptions'] ?? 10)));
        $allRows = Database::fetchAll('SELECT zone, courier_partner, estimated_delivery, standard_fee, cash_on_delivery_available FROM delivery_zones WHERE tenant_id = :t', ['t' => $tenantId]);
        $q = self::normalize($location);
        $exactRows = $q !== '' ? array_values(array_filter($allRows, fn($r) => str_contains(self::normalize($r['zone']), $q) || str_contains($q, self::normalize($r['zone'])))) : [];
        // An unmatched neighborhood may fall under a city-wide policy. Return
        // configured candidates for Delivery to map geographically; never invent terms.
        $rows = $exactRows ?: array_slice($allRows, 0, $limit);
        $options = array_map(static function ($r) { $r['standard_fee'] = (float) $r['standard_fee']; $r['cash_on_delivery_available'] = (bool) $r['cash_on_delivery_available']; return $r; }, array_slice($rows, 0, $limit));
        $policyRows = Database::fetchAll(
            "SELECT id, name, category, full_text FROM business_policies
             WHERE tenant_id = :t AND publication_status = 'Published'
               AND (LOWER(category) LIKE '%delivery%' OR LOWER(category) LIKE '%shipping%' OR LOWER(name) LIKE '%delivery%' OR LOWER(name) LIKE '%shipping%')
             ORDER BY name LIMIT 4",
            ['t' => $tenantId]
        );
        $faqRows = Database::fetchAll(
            "SELECT id, question, approved_answer FROM faqs
             WHERE tenant_id = :t AND status = 'Published' AND LOWER(category) LIKE '%delivery%'
             ORDER BY priority DESC LIMIT 2",
            ['t' => $tenantId]
        );
        $policyEvidence = array_map(static fn($row) => ['id' => $row['id'], 'title' => $row['name'], 'text' => mb_substr((string) $row['full_text'], 0, 1800), 'sourceType' => 'published_policy'], $policyRows);
        foreach ($faqRows as $row) $policyEvidence[] = ['id' => $row['id'], 'title' => 'FAQ: ' . $row['question'], 'text' => mb_substr((string) $row['approved_answer'], 0, 1500), 'sourceType' => 'published_faq'];
        try {
            $retrieved = KnowledgeService::retrieve($tenantId, trim($location . ' delivery zones coverage fees city-level policy'), 4, false);
            foreach ($retrieved as $row) $policyEvidence[] = ['id' => (string) ($row['id'] ?? ''), 'title' => (string) ($row['title'] ?? 'Delivery information'), 'text' => mb_substr((string) ($row['text'] ?? ''), 0, 1400), 'sourceType' => (string) ($row['sourceType'] ?? 'knowledge')];
        } catch (Throwable) {
            // Delivery-zone and published policy-table lookups remain available if RAG is unavailable.
        }
        $policyEvidence = array_slice($policyEvidence, 0, 10);
        return ['options' => $options, 'policyEvidence' => $policyEvidence, 'location' => mb_substr($location, 0, 120), 'lookupMode' => $exactRows ? 'direct_zone_match' : 'policy_zone_candidates', 'source' => ['tables' => ['delivery_zones', 'business_policies', 'faqs']]];
    }

    public static function attachmentMetadata(string $tenantId, string $conversationId, array $attachmentIds = []): array
    {
        $limit = max(1, min(20, (int) (AgentRegistry::get('attachment_understanding')['settings']['maxAttachments'] ?? 10)));
        $attachmentIds = array_slice(array_values(array_unique(array_filter($attachmentIds, 'is_string'))), 0, $limit);
        if (!$attachmentIds) return ['attachments' => []];
        $params = ['t' => $tenantId, 'c' => $conversationId];
        $marks = [];
        foreach ($attachmentIds as $i => $id) { $key = 'a' . $i; $marks[] = ':' . $key; $params[$key] = $id; }
        $rows = Database::fetchAll('SELECT a.id, a.message_id, a.type, a.url, a.name, a.size, a.insights FROM message_attachments a JOIN messages m ON m.id = a.message_id AND m.tenant_id = a.tenant_id WHERE a.tenant_id = :t AND m.conversation_id = :c AND a.id IN (' . implode(',', $marks) . ') ORDER BY a.created_at LIMIT ' . $limit, $params);
        // Playground uploads live in their own tenant/conversation scoped table.
        if (count($rows) < count($attachmentIds)) {
            $remaining = array_values(array_diff($attachmentIds, array_column($rows, 'id')));
            $playParams = ['t' => $tenantId, 'c' => $conversationId]; $playMarks = [];
            foreach ($remaining as $i => $id) { $key = 'p' . $i; $playMarks[] = ':' . $key; $playParams[$key] = $id; }
            if ($playMarks) {
                $playRows = Database::fetchAll('SELECT id, conversation_id AS message_id, type, file_url AS url, file_name AS name, file_size AS size, NULL AS insights FROM agent_playground_attachments WHERE tenant_id = :t AND conversation_id = :c AND id IN (' . implode(',', $playMarks) . ') LIMIT ' . $limit, $playParams);
                $rows = array_merge($rows, $playRows);
            }
        }
        foreach ($rows as &$row) {
            $row['insights'] = Database::decodeJson($row['insights']);
            if (is_array($row['insights'])) unset($row['insights']['_sourceUrl']);
        }
        return ['attachments' => array_map(static fn($row) => ['id' => $row['id'], 'message_id' => $row['message_id'], 'type' => $row['type'], 'name' => $row['name'], 'size' => $row['size'], 'insights' => $row['insights']], $rows)];
    }

    /** Resolve only explicitly selected, tenant/conversation-owned files for the specialist model call. */
    public static function attachmentMedia(string $tenantId, string $conversationId, array $attachmentIds): array
    {
        $metadata = self::attachmentMetadata($tenantId, $conversationId, $attachmentIds)['attachments'];
        $out = [];
        foreach ($metadata as $item) {
            $row = Database::fetchOne('SELECT url, name, size, insights FROM message_attachments WHERE id = :id AND tenant_id = :t', ['id' => $item['id'], 't' => $tenantId]);
            if (!$row) $row = Database::fetchOne('SELECT file_url AS url, file_name AS name, file_size AS size FROM agent_playground_attachments WHERE id = :id AND tenant_id = :t AND conversation_id = :c', ['id' => $item['id'], 't' => $tenantId, 'c' => $conversationId]);
            if (!$row) continue;
            $insights = Database::decodeJson($row['insights'] ?? null);
            $url = trim((string) ($row['url'] ?? ''));
            if ($url === '' && is_array($insights)) $url = trim((string) ($insights['_sourceUrl'] ?? ''));
            $path = parse_url($url, PHP_URL_PATH);
            $bytes = null; $mime = 'application/octet-stream'; $localFile = null;
            if (is_string($path) && (str_starts_with($path, '/storage/uploads/attachments/') || str_starts_with($path, '/storage/uploads/playground/'))) {
                $base = realpath((string) Config::get('APP_BASE_PATH') . '/storage/uploads');
                $file = realpath((string) Config::get('APP_BASE_PATH') . $path);
                if ($base && $file && str_starts_with($file, $base . DIRECTORY_SEPARATOR) && is_file($file)) {
                    $bytes = file_get_contents($file); $localFile = $file;
                    $mime = Uploads::mimeType($file, (string) $row['name']);
                }
            } elseif (is_string($path) && str_starts_with($url, '/uploads/') && !str_starts_with($url, '//')) {
                $file = self::resolveTenantUploadPath($path);
                if ($file !== null) {
                    $bytes = file_get_contents($file); $localFile = $file;
                    $mime = Uploads::mimeType($file, (string) $row['name']);
                }
            } elseif (str_starts_with(strtolower($url), 'https://')) {
                [$bytes, $mime] = self::downloadPublicAttachment($url);
            }
            if (!is_string($bytes) || $bytes === '') continue;
            $mime = Uploads::normalizeMimeType($mime, (string) $row['name']);
            $extension = strtolower(pathinfo((string) (is_string($path) ? $path : $row['name']), PATHINFO_EXTENSION));
            $documentText = $localFile ? self::extractOfficeText($localFile, $extension) : null;
            if ($documentText !== null) { $bytes = $documentText; $mime = 'text/plain'; }
            $out[] = ['id' => $item['id'], 'name' => (string) $row['name'], 'mimeType' => $mime, 'bytes' => $bytes];
        }
        return $out;
    }

    public static function productImageBytes(string $tenantId, string $path): ?array
    {
        if (!str_starts_with($path, '/uploads/') || str_starts_with($path, '//') || str_contains(rawurldecode($path), '..')) return null;
        $file = self::resolveTenantUploadPath($path, true);
        if ($file === null || !is_file($file) || filesize($file) > 20 * 1024 * 1024) return null;
        $bytes = file_get_contents($file);
        if (!is_string($bytes) || $bytes === '') return null;
        $mime = Uploads::mimeType($file, basename($file));
        if (!in_array(strtolower($mime), ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) return null;
        return ['bytes' => $bytes, 'mimeType' => $mime];
    }

    private static function resolveTenantUploadPath(string $path, bool $productImage = false): ?string
    {
        $path = rawurldecode($path);
        $tenantId = \App\TenantContext::tenantId();
        $scope = \App\TenantContext::uploadScopeKey();
        $categories = $productImage ? '(?:messenger|whatsapp|product-images)' : '(?:messenger|whatsapp)';
        if ($tenantId !== null) {
            if ($scope === '' || preg_match('~^/uploads/tenants/([a-f0-9]{24})/' . $categories . '/([a-zA-Z0-9_.-]+)$~', $path, $matches) !== 1
                || !hash_equals($scope, $matches[1])) return null;
        } elseif (preg_match('~^/uploads/' . $categories . '/([a-zA-Z0-9_.-]+)$~', $path, $matches) !== 1) {
            return null;
        }

        $roots = [];
        $config = $GLOBALS['mamepilot_config'] ?? null;
        if ($config instanceof \App\Config) {
            foreach (['UPDATE_PUBLIC_ROOT', 'UPDATE_DOCUMENT_ROOT'] as $key) {
                $configuredRoot = trim((string) $config->get($key, ''));
                if ($configuredRoot !== '') $roots[] = $configuredRoot;
            }
        }
        $documentRoot = trim((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''));
        if ($documentRoot !== '') $roots[] = $documentRoot;
        $roots[] = dirname(__DIR__, 4) . DIRECTORY_SEPARATOR . 'public';

        foreach (array_unique($roots) as $root) {
            $resolvedRoot = realpath($root);
            if ($resolvedRoot === false || !is_dir($resolvedRoot)) continue;
            $candidate = realpath($resolvedRoot . DIRECTORY_SEPARATOR . ltrim(str_replace('/', DIRECTORY_SEPARATOR, $path), DIRECTORY_SEPARATOR));
            if ($candidate === false || !is_file($candidate)) continue;
            $rootPrefix = rtrim(str_replace('\\', '/', strtolower($resolvedRoot)), '/') . '/';
            $candidatePath = str_replace('\\', '/', strtolower($candidate));
            if (str_starts_with($candidatePath, $rootPrefix)) return $candidate;
        }
        return null;
    }

    /** Fetch channel-hosted media over HTTPS only, pinning a public DNS result and bounding response bytes. */
    public static function downloadPublicAttachment(string $url): array
    {
        if (!function_exists('curl_init')) return [null, null];
        $current = $url;
        for ($redirect = 0; $redirect <= 3; $redirect++) {
            $parts = parse_url($current);
            if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || (isset($parts['port']) && (int) $parts['port'] !== 443)) return [null, null];
            $host = strtolower((string) $parts['host']);
            if (filter_var($host, FILTER_VALIDATE_IP)) return [null, null];
            $records = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];
            $public = [];
            foreach ($records as $record) {
                $ip = $record['ip'] ?? $record['ipv6'] ?? null;
                if (is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) $public[] = $ip;
            }
            if (!$public) return [null, null];
            $ip = $public[0]; $resolveIp = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
            $body = ''; $location = '';
            $curl = curl_init($current);
            curl_setopt_array($curl, [
                CURLOPT_RETURNTRANSFER => false, CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 20,
                CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_RESOLVE => [$host . ':443:' . $resolveIp], CURLOPT_NOPROXY => '*',
                CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$location): int {
                    if (stripos($line, 'Location:') === 0) $location = trim(substr($line, 9));
                    return strlen($line);
                },
                CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                    if (strlen($body) + strlen($chunk) > Uploads::MAX_BYTES) return 0;
                    $body .= $chunk; return strlen($chunk);
                },
            ]);
            $ok = curl_exec($curl); $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE); curl_close($curl);
            if ($ok !== false && $status >= 200 && $status < 300 && $body !== '') {
                $finfo = new finfo(FILEINFO_MIME_TYPE);
                return [$body, $finfo->buffer($body) ?: 'application/octet-stream'];
            }
            if ($status < 300 || $status >= 400 || $location === '' || $redirect === 3) return [null, null];
            if (str_starts_with($location, '//')) $current = 'https:' . $location;
            elseif (str_starts_with(strtolower($location), 'https://')) $current = $location;
            elseif (str_starts_with($location, '/')) $current = 'https://' . $host . $location;
            else return [null, null];
        }
        return [null, null];
    }

    /** Extract searchable text from common Office Open XML and RTF files when PHP can read the archive. */
    private static function extractOfficeText(string $file, string $extension): ?string
    {
        if ($extension === 'rtf') {
            $raw = file_get_contents($file);
            if (!is_string($raw)) return null;
            $text = preg_replace('/\\\\(?:[a-zA-Z]+-?\d* ?|.)/s', ' ', $raw) ?? $raw;
            $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
        }
        if (!in_array($extension, ['docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp'], true) || !class_exists(ZipArchive::class)) return null;
        $zip = new ZipArchive();
        if ($zip->open($file) !== true) return null;
        try {
            $names = [];
            for ($i = 0; $i < $zip->numFiles && $i < 300; $i++) {
                $name = $zip->getNameIndex($i);
                if (!is_string($name)) continue;
                if (($extension === 'docx' && $name === 'word/document.xml') || ($extension === 'xlsx' && (str_starts_with($name, 'xl/sharedStrings.xml') || preg_match('#^xl/worksheets/sheet\d+\.xml$#', $name))) || ($extension === 'pptx' && preg_match('#^ppt/slides/slide\d+\.xml$#', $name)) || (in_array($extension, ['odt', 'ods', 'odp'], true) && $name === 'content.xml')) $names[] = $name;
            }
            natsort($names);
            $chunks = [];
            foreach ($names as $name) {
                $xml = $zip->getFromName($name);
                if (!is_string($xml)) continue;
                if (in_array($extension, ['odt', 'ods', 'odp'], true)) {
                    $chunks[] = html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1, 'UTF-8');
                    continue;
                }
                preg_match_all('/<(?:[A-Za-z0-9]+:)?t\b[^>]*>(.*?)<\/(?:[A-Za-z0-9]+:)?t>/s', $xml, $matches);
                if (!empty($matches[1])) $chunks[] = html_entity_decode(strip_tags(implode(' ', $matches[1])), ENT_QUOTES | ENT_XML1, 'UTF-8');
                if (strlen(implode("\n", $chunks)) > 500000) break;
            }
            $text = trim(preg_replace('/\s+/u', ' ', implode("\n", $chunks)) ?? implode("\n", $chunks));
            return $text !== '' ? mb_substr($text, 0, 500000) : null;
        } finally { $zip->close(); }
    }

    private static function businessSettings(string $tenantId): array
    {
        $settings = AgentRegistry::get('business_settings')['settings'] ?? [];
        $profile = !empty($settings['includeProfile']) ? Database::fetchOne('SELECT business_name, industry, business_description, website, contact_phone, support_email, business_hours_start, business_hours_end, time_zone, operating_locations FROM business_profiles WHERE tenant_id = :t', ['t' => $tenantId]) : null;
        $service = !empty($settings['includeServiceSettings']) ? Database::fetchOne('SELECT customer_support_hours, support_phone, support_email, out_of_hours_behavior, default_greeting_message, out_of_hours_message FROM service_settings WHERE tenant_id = :t', ['t' => $tenantId]) : null;
        return ['profile' => $profile, 'service' => $service, 'source' => ['tables' => ['business_profiles', 'service_settings']]];
    }

    private static function terms(string $text): array
    {
        $words = preg_split('/[^\pL\pN]+/u', self::normalize($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $stop = ['the','a','an','for','to','of','is','in','and','or','do','you','have','price','cost','available','show','need','want'];
        return array_values(array_unique(array_filter($words, fn($w) => mb_strlen($w) > 1 && !in_array($w, $stop, true))));
    }

    public static function isCatalogBrowseQuery(string $query): bool
    {
        $query = preg_replace('/\bcustomer message \d+:\s*/i', ' ', $query) ?? $query;
        $normalized = self::normalize($query);
        $hasCatalogIntent = (bool) preg_match('/\b(products?|items?|catalog(?:ue)?|inventory)\b/u', $normalized)
            || (bool) preg_match('/\b(what|which)\b.*\b(sell|offer|carry)\b/u', $normalized);
        if (!$hasCatalogIntent) return false;

        $browseWords = [
            'what', 'which', 'do', 'does', 'you', 'your', 'we', 'our', 'it', 'have',
            'sell', 'offer', 'carry', 'available', 'show', 'list', 'all', 'tell', 'me',
            'about', 'product', 'products', 'item', 'items', 'catalog', 'catalogue',
            'inventory', 'range', 'give', 'there', 'any', 'are', 'is', 'the', 'currently',
            'in', 'store', 'stock', 'business', 'company', 'shop', 'brand', 'tenant',
            'they', 'their', 'has', 'make', 'made',
        ];
        foreach (preg_split('/\s+/u', $normalized, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            if (!in_array($word, $browseWords, true)) return false;
        }
        return true;
    }

    private static function normalize(string $text): string
    {
        $text = mb_strtolower($text);
        return trim(preg_replace('/[^\pL\pN]+/u', ' ', $text) ?? $text);
    }

    private static function summary(array $result): string
    {
        if (array_key_exists('created', $result) || array_key_exists('existing_customer', $result)) {
            return !empty($result['created']) ? 'Customer record created' : 'Customer record resolved';
        }
        if (array_key_exists('order_id', $result)) {
            if (!empty($result['updated'])) return 'Existing order updated';
            return !empty($result['created']) ? 'Order record created' : 'Existing order returned';
        }
        $count = count($result['matches'] ?? $result['products'] ?? $result['sources'] ?? $result['orders'] ?? $result['options'] ?? $result['attachments'] ?? []);
        return 'Read-only lookup returned ' . $count . ' result(s)';
    }
}
