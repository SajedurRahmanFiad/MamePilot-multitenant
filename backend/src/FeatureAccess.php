<?php

declare(strict_types=1);

namespace App;

final class FeatureAccess
{
    private const DEFAULT_CAPABILITIES = [
        'dashboard' => true,
        'inventory' => true,
        'sales' => true,
        'pos' => true,
        'recycle_bin_undoer' => false,
        'purchases' => false,
        'banking' => false,
        'human_resources' => false,
        'advanced_reports' => false,
        'fraud_checker' => false,
        'whitelabel' => false,
        'custom_roles' => false,
        'courier_automation' => false,
        'marketing' => false,
        'enterprise_ai_agent' => false,
        'grow_your_business' => false,
        'be_smart' => false,
        'shared_inbox' => false,
        'mamecx' => false,
        'auto_calling' => false,
        'sms' => false,
        'woocommerce' => false,
        'shopify' => false,
        'recurring_transactions' => false,
    ];

    /**
     * Read-only preview actions that are always allowed regardless of
     * capability state. These supply UI form scaffolding (e.g. the next
     * order/bill number) and must remain reachable even when the parent
     * feature is disabled — the actual write actions are separately gated.
     */
    private const PREVIEW_ACTIONS = [
        'getNextOrderNumber',
        'getNextBillNumber',
        // Product pickers are required scaffolding for sales/purchase forms.
        // Keep these bounded read-only lookups available even when the
        // standalone inventory module is disabled.
        'fetchProductsMini',
        'fetchProductsSearch',
        'fetchProductsSearchPage',
        // Common creator-name and role labels are used by sales and inventory
        // views even when the separate HR management capability is disabled.
        'fetchUsersMini',
    ];

    /**
     * Retired capability keys still present in stored plan/subscription JSON.
     * whatsapp + messenger were merged into shared_inbox; automatic_leads was
     * absorbed by mamecx (AI Support System).
     */
    private const LEGACY_CAPABILITY_ALIASES = [
        'whatsapp' => 'shared_inbox',
        'messenger' => 'shared_inbox',
        'automatic_leads' => 'mamecx',
    ];

    /**
     * Capability dependencies: a capability listed here cannot be enabled unless
     * every capability in its requirements list is also enabled.
     * Currently: AI Support System (mamecx) requires Shared Inbox (shared_inbox).
     */
    private const CAPABILITY_REQUIREMENTS = [
        'mamecx' => ['shared_inbox'],
    ];

    /**
     * Enforce capability requirements in the *grant* direction: when a
     * capability is enabled, its requirements are enabled too. Runs on every
     * read so stored data that lacks the requirement still satisfies
     * mamecx => shared_inbox.
     */
    public static function enforceCapabilityRequirements(array $capabilities): array
    {
        foreach (self::CAPABILITY_REQUIREMENTS as $capability => $requirements) {
            if (empty($capabilities[$capability])) {
                continue;
            }
            foreach ($requirements as $requirement) {
                $capabilities[$requirement] = true;
            }
        }
        return $capabilities;
    }

    // Maps sub-capability keys to their parent capability keys
    private const SUB_CAPABILITY_PARENTS = [
        'hr_management' => 'human_resources',
        'payroll' => 'human_resources',
        'accounts' => 'banking',
        'transactions' => 'banking',
        'transfer' => 'banking',
        'steadfast_courier' => 'courier_automation',
        'carrybee_courier' => 'courier_automation',
        'paperfly_courier' => 'courier_automation',
        'pathao_courier' => 'courier_automation',
        'recycle_bin' => 'recycle_bin_undoer',
        'undoer' => 'recycle_bin_undoer',
        'batch_management' => 'inventory',
    ];

    private const ACTION_CAPABILITIES = [
        'fetchDashboardSnapshot' => 'dashboard',
        'fetchDashboardSettings' => 'dashboard',
        'fetchProducts' => 'inventory',
        'fetchProductById' => 'inventory',
        'fetchProductImagesByIds' => 'inventory',
        'fetchProductsPage' => 'inventory',
        'fetchProductFilterOptions' => 'inventory',
        'fetchProductsMini' => 'inventory',
        'fetchProductsSearch' => 'inventory',
        'fetchProductsSearchPage' => 'inventory',
        'createProduct' => 'inventory',
        'duplicateProduct' => 'inventory',
        'updateProduct' => 'inventory',
        'deleteProduct' => 'inventory',
        'fetchOrders' => ['sales', 'pos'],
        'fetchOrderById' => ['sales', 'pos'],
        'fetchOrdersPage' => ['sales', 'pos'],
        'fetchOrderFilterOptions' => ['sales', 'pos'],
        'fetchOrdersByCustomerId' => ['sales', 'pos'],
        'fetchOrderSearchPreview' => 'sales',
        'fetchOrderByNumber' => 'sales',
        'getNextOrderNumber' => 'sales',
        'createOrder' => 'sales',
        'createPosOrder' => 'pos',
        'fetchPosInit' => 'pos',
        'fetchPosPendingSales' => 'pos',
        'cancelPosPendingSale' => 'pos',
        'savePosDraft' => 'pos',
        'fetchPosDraft' => 'pos',
        'clearPosDraft' => 'pos',
        'updateOrder' => 'sales',
        'deleteOrder' => 'sales',
        'addCourierCompletionExpense' => 'sales',
        'completePickedOrder' => 'sales',
        'confirmPartialDelivery' => 'sales',
        'fetchOrderCogsBackfillStatus' => 'sales',
        'backfillOrderCogsExpenses' => 'sales',
        'fetchCustomers' => 'sales',
        'fetchLeadsPage' => 'mamecx',
        'fetchLeadById' => 'mamecx',
        'fetchLeadIntelligence' => 'mamecx',
        'analyzeLead' => 'mamecx',
        'fetchLeadEvents' => 'mamecx',
        'markLeadSuggestionSent' => 'mamecx',
        'fetchCustomerById' => 'sales',
        'fetchCustomersPage' => 'sales',
        'fetchCustomerFilterOptions' => 'sales',
        'fetchCustomersMini' => 'sales',
        'createCustomer' => 'sales',
        'lookupCustomerBySmartInput' => 'sales',
        'lookupVendorBySmartInput' => 'purchases',
        'updateCustomer' => 'sales',
        'deleteCustomer' => 'sales',
        'fetchBills' => 'purchases',
        'fetchBillById' => 'purchases',
        'fetchBillsPage' => 'purchases',
        'fetchBillFilterOptions' => 'purchases',
        'fetchBillsByVendorId' => 'purchases',
        'getNextBillNumber' => 'purchases',
        'createBill' => 'purchases',
        'updateBill' => 'purchases',
        'deleteBill' => 'purchases',
        'fetchVendors' => 'purchases',
        'fetchVendorById' => 'purchases',
        'fetchVendorsPage' => 'purchases',
        'fetchVendorFilterOptions' => 'purchases',
        'createVendor' => 'purchases',
        'updateVendor' => 'purchases',
        'deleteVendor' => 'purchases',
        'fetchAccounts' => 'accounts',
        'fetchAccountById' => 'accounts',
        'createAccount' => 'accounts',
        'updateAccount' => 'accounts',
        'deleteAccount' => 'accounts',
        'fetchTransactions' => 'transactions',
        'fetchTransactionById' => 'transactions',
        'fetchTransactionsPage' => 'transactions',
        'fetchTransactionFilterOptions' => 'transactions',
        'createTransaction' => 'transactions',
        'createTransfer' => 'transfer',
        'updateTransaction' => 'transactions',
        'deleteTransaction' => 'transactions',
        'reviewTransactionApproval' => 'transactions',
        'fetchUsers' => 'hr_management',
        'fetchUsersPage' => 'hr_management',
        'fetchUsersMini' => 'hr_management',
        'fetchUserFilterOptions' => 'hr_management',
        'fetchDeliveryPersonsPage' => 'hr_management',
        'fetchDeliveryPersonFilterOptions' => 'hr_management',
        'fetchUserById' => 'hr_management',
        'fetchUserByPhone' => 'hr_management',
        'createUser' => 'hr_management',
        'updateUser' => 'hr_management',
        'deleteUser' => 'hr_management',
        'fetchPayrollSettings' => 'payroll',
        'updatePayrollSettings' => 'payroll',
        'fetchWalletSettings' => 'payroll',
        'updateWalletSettings' => 'payroll',
        'fetchPayrollEmployees' => 'payroll',
        'fetchPayrollHistory' => 'payroll',
        'fetchPayrollSummaries' => 'payroll',
        'fetchDeliveryPersonPayrollSummaries' => 'payroll',
        'fetchDeliveryPersonPayrollCreditsPage' => 'payroll',
        'fetchDeliveryPersonPayrollPaymentsPage' => 'payroll',
        'createDeliveryPersonPayrollCredit' => 'payroll',
        'markPayrollPaid' => 'payroll',
        'fetchEmployeeWalletCards' => 'payroll',
        'fetchEmployeeWalletCardsPage' => 'payroll',
        'fetchMyWallet' => 'payroll',
        'fetchMyWalletBalance' => 'payroll',
        'fetchWalletActivity' => 'payroll',
        'fetchWalletActivityPage' => 'payroll',
        'payEmployeeWallet' => 'payroll',
        'payDeliveryPersonPayroll' => 'payroll',
        'deleteEmployeeWalletPayout' => 'payroll',
        'deleteDeliveryPersonPayrollPayment' => 'payroll',
        'fetchIncomeSummaryReport' => 'advanced_reports',
        'fetchExpenseSummaryReport' => 'advanced_reports',
        'fetchExpenseSummaryCsv' => 'advanced_reports',
        'fetchIncomeVsExpenseReport' => 'advanced_reports',
        'fetchProfitLossReport' => 'advanced_reports',
        'fetchProductQuantitySoldReport' => 'advanced_reports',
        'fetchCustomerSalesReport' => 'advanced_reports',
        'fetchUserActivityPerformanceReportPage' => 'advanced_reports',
        'fetchUserActivityPerformanceLog' => 'advanced_reports',
        'fetchRecycleBinItems' => 'recycle_bin',
        'fetchRecycleBinPage' => 'recycle_bin',
        'fetchRecycleBinFilterOptions' => 'recycle_bin',
        'restoreDeletedItem' => 'recycle_bin',
        'permanentlyDeleteDeletedItem' => 'recycle_bin',
        'fetchOrderUndoPlan' => 'undoer',
        'revertOrderStatus' => 'undoer',
        'checkFraudCourierHistory' => 'fraud_checker',
        'connectFraudspySteadfast' => 'fraud_checker',
        'submitCarryBeeOrder' => 'carrybee_courier',
        'fetchCarryBeeAddressDetails' => 'carrybee_courier',
        'submitPaperflyOrder' => 'paperfly_courier',
        'submitSteadfastOrder' => 'steadfast_courier',
        'fetchSteadfastStatusByTrackingCode' => 'steadfast_courier',
        'fetchSteadfastStatusByConsignmentId' => 'steadfast_courier',
        'syncCarryBeeTransferStatuses' => 'carrybee_courier',
        'syncPaperflyOrderStatuses' => 'paperfly_courier',
        'syncSteadfastDeliveryStatuses' => 'steadfast_courier',
        'submitPathaoOrder' => 'pathao_courier',
        'fetchPathaoCities' => 'pathao_courier',
        'fetchPathaoZones' => 'pathao_courier',
        'fetchPathaoAreas' => 'pathao_courier',
        'generatePathaoToken' => 'pathao_courier',
        'refreshPathaoToken' => 'pathao_courier',
        'syncPathaoDeliveryStatuses' => 'pathao_courier',
        'fetchPathaoOrderInfo' => 'pathao_courier',
        'updatePermissionsSettings' => 'custom_roles',
        'updateDashboardSettings' => 'dashboard',
        'fetchAgentSettings' => 'enterprise_ai_agent',
        'updateAgentSettings' => 'enterprise_ai_agent',
        'mameChat' => 'enterprise_ai_agent',
        'legacyMameChat' => 'enterprise_ai_agent',
        'fetchAgentRunStream' => 'enterprise_ai_agent',
        'startAgentRun' => 'enterprise_ai_agent',
        'agentRunStream' => 'enterprise_ai_agent',
        'fetchAgentRunEvents' => 'enterprise_ai_agent',
        'streamAgentRunEvents' => 'enterprise_ai_agent',
        'cancelAgentRun' => 'enterprise_ai_agent',
        'confirmAgentActionBundle' => 'enterprise_ai_agent',
        'rejectAgentActionBundle' => 'enterprise_ai_agent',
        'fetchAgentConversations' => 'enterprise_ai_agent',
        'fetchAgentConversation' => 'enterprise_ai_agent',
        'createAgentAttachment' => 'enterprise_ai_agent',
        'fetchBusinessRecommendations' => 'grow_your_business',
        'refreshBusinessRecommendations' => 'grow_your_business',
        'fetchBusinessGrowthSettings' => 'grow_your_business',
        'updateBusinessGrowthSettings' => 'grow_your_business',
        'fetchBeSmartSettings' => 'be_smart',
        'updateBeSmartSettings' => 'be_smart',
        'fetchVoiceSurveySettings' => 'auto_calling',
        'fetchSmsSettings' => 'sms',
        'updateSmsSettings' => 'sms',
        'fetchSmsBalance' => 'sms',
        'fetchSmsSummary' => 'sms',
        'fetchSmsHistory' => 'sms',
        'fetchSmsRechargeHistory' => 'sms',
        'initiateSmsRechargeCheckout' => 'sms',
        'sendSms' => 'sms',
        'updateVoiceSurveySettings' => 'auto_calling',
        'fetchVoiceSurveyIntegrationSettings' => 'auto_calling',
        'updateVoiceSurveyIntegrationSettings' => 'auto_calling',
        'triggerSurveyCall' => 'auto_calling',
        'retrySurveyCall' => 'auto_calling',
        'cancelSurveyCall' => 'auto_calling',
        'fetchOrderSurveyStatus' => 'auto_calling',
        'fetchSurveyBalance' => 'auto_calling',
        'fetchSurveyHistory' => 'auto_calling',
        'fetchSurveyBroadcasts' => 'auto_calling',
        'fetchSurveySummary' => 'auto_calling',
        'initiateRechargeCheckout' => 'auto_calling',
        'fetchRechargeHistory' => 'auto_calling',
        'fetchWhatsAppSettings' => 'shared_inbox',
        'updateWhatsAppSettings' => 'shared_inbox',
        'fetchWhatsAppPushSettings' => 'shared_inbox',
        'updateWhatsAppPushPreference' => 'shared_inbox',
        'updateWhatsAppEmbeddedSignupConfiguration' => 'shared_inbox',
        'connectWhatsAppEmbeddedSignup' => 'shared_inbox',
        'syncWhatsAppBusinessAppData' => 'shared_inbox',
        'updateWhatsAppWelcomeExperience' => 'shared_inbox',
        'testWhatsAppConnection' => 'shared_inbox',
        'fetchWhatsAppContacts' => 'shared_inbox',
        'fetchWhatsAppMessages' => 'shared_inbox',
        'createWhatsAppConversation' => 'shared_inbox',
        'markWhatsAppConversationRead' => 'shared_inbox',
        'sendWhatsAppTypingIndicator' => 'shared_inbox',
        'sendWhatsAppMessage' => 'shared_inbox',
        'sendWhatsAppMediaMessage' => 'shared_inbox',
        'sendWhatsAppReaction' => 'shared_inbox',
        'disconnectWhatsAppIntegration' => 'shared_inbox',
        'fetchWhatsAppTemplates' => 'shared_inbox',
        'sendWhatsAppTemplate' => 'shared_inbox',
        'fetchMessengerSettings' => 'shared_inbox',
        'updateMessengerSettings' => 'shared_inbox',
        'fetchMessengerPushSettings' => 'shared_inbox',
        'updateMessengerPushPreference' => 'shared_inbox',
        'testMessengerConnection' => 'shared_inbox',
        'subscribeMessengerPage' => 'shared_inbox',
        'fetchMessengerProfile' => 'shared_inbox',
        'updateMessengerProfile' => 'shared_inbox',
        'fetchMessengerContacts' => 'shared_inbox',
        'refreshMessengerContactProfile' => 'shared_inbox',
        'fetchMessengerMessages' => 'shared_inbox',
        'markMessengerConversationRead' => 'shared_inbox',
        'sendMessengerMessage' => 'shared_inbox',
        'sendMessengerMediaMessage' => 'shared_inbox',
        'sendMessengerQuickReplies' => 'shared_inbox',
        'sendMessengerCard' => 'shared_inbox',
        'sendMessengerReaction' => 'shared_inbox',
        'completeMessengerBusinessLogin' => 'shared_inbox',
        'disconnectMessengerAccount' => 'shared_inbox',
        'sendMessengerSenderAction' => 'shared_inbox',
        'fetchWooCommerceStores' => 'woocommerce',
        'saveWooCommerceStore' => 'woocommerce',
        'deleteWooCommerceStore' => 'woocommerce',
        'testWooCommerceStore' => 'woocommerce',
        'registerWooCommerceWebhook' => 'woocommerce',
        'syncWooCommerceOrders' => 'woocommerce',
        'syncWooCommerceProducts' => 'woocommerce',
        'fetchShopifyStores' => 'shopify',
        'saveShopifyStore' => 'shopify',
        'deleteShopifyStore' => 'shopify',
        'testShopifyStore' => 'shopify',
        'registerShopifyWebhook' => 'shopify',
        'syncShopifyProducts' => 'shopify',
        'syncShopifyOrders' => 'shopify',
        'checkShopifyWebhookHealth' => 'shopify',
        'repairShopifyWebhook' => 'shopify',
        'checkWebhookHealth' => 'woocommerce',
        'repairWebhook' => 'woocommerce',
        'fetchMetaAdsConnectionStatus' => 'marketing',
        'fetchMetaAdsSyncCache' => 'marketing',
        'fetchMetaAdsSyncStatus' => 'marketing',
        'fetchMetaAds' => 'marketing',
        'fetchMetaAdOptions' => 'marketing',
        'fetchMetaAdById' => 'marketing',
        'fetchMetaAdsFilters' => 'marketing',
        'fetchMetaAdInsightsDaily' => 'marketing',
        'fetchMetaAdInsightsDemographics' => 'marketing',
        'fetchMetaAdInsightsPlacements' => 'marketing',
        'fetchMetaAdInsightsDevices' => 'marketing',
        'fetchMarketingDashboard' => 'marketing',
        'syncMetaAds' => 'marketing',
        'submitCarryBeeExchangeOrder' => 'carrybee_courier',
        'fetchCarryBeeOrderDetails' => 'carrybee_courier',
        'submitPaperflyExchangeOrder' => 'paperfly_courier',
        'fetchPaperflyOrderTracking' => 'paperfly_courier',
        'syncExchangeConsignmentStatuses' => 'courier_automation',
        'processCustomerFraudCheck' => 'fraud_checker',
        'fetchRecurringTransactionsPage' => 'recurring_transactions',
        'fetchRecurringTransactionById' => 'recurring_transactions',
        'fetchRecurringTransactionFormOptions' => 'recurring_transactions',
        'createRecurringTransaction' => 'recurring_transactions',
        'updateRecurringTransaction' => 'recurring_transactions',
        'deleteRecurringTransaction' => 'recurring_transactions',
        // Batch Management
        'fetchBatchesPage' => 'inventory',
        'fetchBatchById' => 'inventory',
        'createBatch' => 'inventory',
        'updateBatch' => 'inventory',
        'deleteBatch' => 'inventory',
        'fetchBatchCategories' => 'inventory',
        'createBatchCategory' => 'inventory',
        'updateBatchCategory' => 'inventory',
        'deleteBatchCategory' => 'inventory',
        'fetchBatchEventTypes' => 'inventory',
        'fetchBatchEventsPage' => 'inventory',
        'createBatchEvent' => 'inventory',
        'deleteBatchEvent' => 'inventory',
    ];

    private Database $database;
    private Auth $auth;

    public function __construct(Database $database, Auth $auth)
    {
        $this->database = $database;
        $this->auth = $auth;
    }

    public static function defaultCapabilities(): array
    {
        return self::DEFAULT_CAPABILITIES;
    }

    /**
     * Fold retired capability keys into their replacement so stored plan and
     * subscription JSON written before the merge keeps working.
     */
    private static function withLegacyCapabilityAliases(array $features): array
    {
        foreach (self::LEGACY_CAPABILITY_ALIASES as $legacyKey => $targetKey) {
            if (!array_key_exists($legacyKey, $features)) {
                continue;
            }
            $features[$targetKey] = !empty($features[$targetKey]) || !empty($features[$legacyKey]);
            unset($features[$legacyKey]);
        }
        return $features;
    }

    public function assertActionAllowed(string $action, array $payload = []): void
    {
        if ($action === 'updateCourierSettings') {
            $this->assertCourierSettingsAllowed($payload);
            return;
        }

        $capability = self::ACTION_CAPABILITIES[$action] ?? null;
        if ($capability === null) {
            return;
        }

        $user = $this->auth->requireUser();
        if (trim((string) ($user['role'] ?? '')) === 'Developer') {
            return;
        }

        // Preview actions supply read-only UI scaffolding (e.g. next
        // order/bill number) and must remain reachable even when the
        // parent capability is disabled.
        if (in_array($action, self::PREVIEW_ACTIONS, true)) {
            return;
        }

        $capabilities = $this->fetchCapabilities();

        // An action may be allowed by any one of several capabilities
        // (e.g. order history is reachable with sales OR pos enabled).
        $allowedKeys = is_array($capability) ? $capability : [$capability];
        foreach ($allowedKeys as $allowedKey) {
            // Check if this is a sub-capability
            $parentKey = self::SUB_CAPABILITY_PARENTS[$allowedKey] ?? null;
            if ($parentKey !== null) {
                // Parent capability must be enabled
                if (empty($capabilities[$parentKey])) {
                    continue;
                }
                // Check sub-capability override (stored in capabilities.subCapabilities)
                $subCapabilities = $capabilities['subCapabilities'] ?? [];
                if (is_array($subCapabilities) && array_key_exists($allowedKey, $subCapabilities) && $subCapabilities[$allowedKey] === false) {
                    continue;
                }
                return;
            }

            // Regular capability check
            if (!empty($capabilities[$allowedKey])) {
                return;
            }
        }

        throw new ApiException('This feature is not enabled for this installation.', 403, 'FEATURE_LOCKED', [
            'capability' => $capability,
        ]);
    }

    private function assertCourierSettingsAllowed(array $payload): void
    {
        $user = $this->auth->requireUser();
        if (trim((string) ($user['role'] ?? '')) === 'Developer') {
            return;
        }

        $capabilities = $this->fetchCapabilities();
        $subCapabilities = $capabilities['subCapabilities'] ?? [];
        if (!is_array($subCapabilities)) {
            $subCapabilities = [];
        }
        $hasCourierPayload = isset($payload['steadfast']) || isset($payload['carryBee']) || isset($payload['paperfly']) || isset($payload['pathao']);
        $hasFraudPayload = isset($payload['fraudChecker']);

        if ($hasCourierPayload && empty($capabilities['courier_automation'])) {
            throw new ApiException('Courier automation is not enabled for this installation.', 403, 'FEATURE_LOCKED', [
                'capability' => 'courier_automation',
            ]);
        }

        // Check individual courier sub-capabilities for settings
        if (isset($payload['steadfast']) && !empty($capabilities['courier_automation']) && ($subCapabilities['steadfast_courier'] ?? true) === false) {
            throw new ApiException('Steadfast courier is not enabled for this installation.', 403, 'FEATURE_LOCKED', [
                'capability' => 'steadfast_courier',
            ]);
        }
        if (isset($payload['carryBee']) && !empty($capabilities['courier_automation']) && ($subCapabilities['carrybee_courier'] ?? true) === false) {
            throw new ApiException('CarryBee courier is not enabled for this installation.', 403, 'FEATURE_LOCKED', [
                'capability' => 'carrybee_courier',
            ]);
        }
        if (isset($payload['paperfly']) && !empty($capabilities['courier_automation']) && ($subCapabilities['paperfly_courier'] ?? true) === false) {
            throw new ApiException('Paperfly courier is not enabled for this installation.', 403, 'FEATURE_LOCKED', [
                'capability' => 'paperfly_courier',
            ]);
        }
        if (isset($payload['pathao']) && !empty($capabilities['courier_automation']) && ($subCapabilities['pathao_courier'] ?? true) === false) {
            throw new ApiException('Pathao courier is not enabled for this installation.', 403, 'FEATURE_LOCKED', [
                'capability' => 'pathao_courier',
            ]);
        }

        if ($hasFraudPayload && empty($capabilities['fraud_checker'])) {
            throw new ApiException('Fraud Checker is not enabled for this installation.', 403, 'FEATURE_LOCKED', [
                'capability' => 'fraud_checker',
            ]);
        }
    }

    public function fetchCapabilities(): array
    {
        $row = $this->tableExists('app_capability_settings')
            ? $this->database->fetchOne('SELECT * FROM app_capability_settings LIMIT 1')
            : null;
        $decoded = [];
        if ($row !== null && trim((string) ($row['capabilities'] ?? '')) !== '') {
            $candidate = json_decode((string) $row['capabilities'], true);
            $decoded = is_array($candidate) ? $candidate : [];
        }

        $capabilities = self::DEFAULT_CAPABILITIES;
        $decoded = self::withLegacyCapabilityAliases($decoded);
        foreach ($capabilities as $key => $default) {
            if (array_key_exists($key, $decoded)) {
                $capabilities[$key] = (bool) $decoded[$key];
            }
        }

        $decodedSubCapabilities = $decoded['subCapabilities'] ?? null;
        if (is_array($decodedSubCapabilities)) {
            $subCapabilities = [];
            foreach (self::SUB_CAPABILITY_PARENTS as $key => $_parent) {
                if (array_key_exists($key, $decodedSubCapabilities) && is_bool($decodedSubCapabilities[$key])) {
                    $subCapabilities[$key] = $decodedSubCapabilities[$key];
                }
            }
            if ($subCapabilities !== []) {
                $capabilities['subCapabilities'] = $subCapabilities;
            }
        }

        if (TenantContext::tenantId() !== null && filter_var($this->database->config()->get('CENTRAL_MODE_ENABLED', 'false'), FILTER_VALIDATE_BOOLEAN)) {
            $tenantFeatures = self::withLegacyCapabilityAliases($this->centralTenantFeatures());
            foreach (self::DEFAULT_CAPABILITIES as $key => $_default) {
                if (array_key_exists($key, $tenantFeatures)) $capabilities[$key] = (bool) $tenantFeatures[$key];
            }
            if (is_array($tenantFeatures['subCapabilities'] ?? null)) {
                $capabilities['subCapabilities'] = array_merge($capabilities['subCapabilities'] ?? [], $tenantFeatures['subCapabilities']);
            }
        }

        return self::enforceCapabilityRequirements($capabilities);
    }

    private function centralTenantFeatures(): array
    {
        $platform = new PlatformDatabase($this->database->config());
        $row = $platform->fetchOne(
            'SELECT p.features_json, s.feature_overrides_json
             FROM tenant_subscriptions s JOIN subscription_plans p ON p.id = s.plan_id
             WHERE s.tenant_id = :tenant_id LIMIT 1',
            [':tenant_id' => TenantContext::tenantId()]
        );
        if (!is_array($row)) return [];
        $features = json_decode((string) ($row['features_json'] ?? ''), true);
        if (!is_array($features)) $features = [];
        if (isset($features['capabilities']) && is_array($features['capabilities'])) {
            $features = array_merge($features['capabilities'], ['subCapabilities' => $features['subCapabilities'] ?? []]);
        } elseif (array_is_list($features)) {
            $features = array_fill_keys(array_map('strval', $features), true);
        }
        $overrides = json_decode((string) ($row['feature_overrides_json'] ?? ''), true);
        if (is_array($overrides)) {
            if (isset($overrides['capabilities']) && is_array($overrides['capabilities'])) {
                $overrides = array_merge($overrides['capabilities'], ['subCapabilities' => $overrides['subCapabilities'] ?? []]);
            }
            $features = array_replace_recursive($features, $overrides);
        }
        return $features;
    }

    private function tableExists(string $table): bool
    {
        $row = $this->database->fetchOne(
            'SELECT 1 AS present
             FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = :table
             LIMIT 1',
            [':table' => $table]
        );

        return $row !== null;
    }
}
