<?php

declare(strict_types=1);

namespace App;

use RuntimeException;

final class PlatformApi
{
    private ?string $actorId = null;

    public function __construct(
        private Config $config,
        private PlatformDatabase $platform,
        private PlatformAuth $auth,
        private TenantProvisioningService $provisioning,
    ) {
    }

    public function platformLogin(array $payload): array
    {
        $phone = trim((string) ($payload['phone'] ?? ''));
        $password = (string) ($payload['password'] ?? '');
        if ($phone === '' || $password === '') throw new RuntimeException('Phone and password are required.');
        $admin = $this->platform->fetchOne(
            'SELECT * FROM platform_administrators WHERE phone = :phone AND deleted_at IS NULL LIMIT 1',
            [':phone' => $phone]
        );
        if (!is_array($admin) || (string) ($admin['status'] ?? '') !== 'active') {
            return ['admin' => null, 'error' => 'Invalid credentials'];
        }
        if (!password_verify($password, (string) $admin['password_hash'])) {
            return ['admin' => null, 'error' => 'Invalid credentials'];
        }
        $this->platform->execute(
            'UPDATE platform_administrators SET last_login_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE id = :id',
            [':id' => $admin['id']]
        );
        return [
            'admin' => ['id' => $admin['id'], 'name' => $admin['name'], 'phone' => $admin['phone'], 'role' => $admin['role']],
            'token' => $this->auth->issueToken($admin),
            'error' => null,
        ];
    }

    public function platformBootstrap(array $payload = []): array
    {
        $admin = $this->authorize('tenants.view');
        return [
            'admin' => ['id' => $admin['id'], 'name' => $admin['name'], 'phone' => $admin['phone'], 'role' => $admin['role']],
        ];
    }

    public function fetchPlatformSharedSettings(array $payload = []): array
    {
        $this->authorize('platform.settings.manage');
        $settings = (new CentralPlatformSettings($this->config))->all();
        if (isset($settings['metaMessaging'])) {
            foreach (['messengerAppSecret', 'whatsappAppSecret'] as $secretField) {
                $settings['metaMessaging']['has' . ucfirst($secretField)] = trim((string) ($settings['metaMessaging'][$secretField] ?? '')) !== '';
                $settings['metaMessaging'][$secretField] = '';
            }
            $settings['metaMessaging']['hasVerifyToken'] = trim((string) ($settings['metaMessaging']['verifyToken'] ?? '')) !== '';
            unset($settings['metaMessaging']['appSecret']);
            $settings['metaMessaging']['verifyToken'] = '';
        }
        return ['settings' => $settings];
    }

    public function savePlatformSharedSetting(array $payload): array
    {
        $admin = $this->authorize('platform.settings.manage');
        $key = trim((string) ($payload['key'] ?? ''));
        $value = $payload['value'] ?? null;
        if (!in_array($key, ['maintenance', 'paymentGateway', 'fraudChecker', 'email', 'llmSettings', 'metaMessaging'], true) || !is_array($value)) {
            throw new RuntimeException('Choose a supported shared setting and provide its values.');
        }
        $fields = [
            'maintenance' => ['maintenanceEnabled', 'enabled', 'imageUrl', 'imageName', 'caption', 'subtitle', 'explanation', 'endsAt'],
            'paymentGateway' => ['piprapayBaseUrl', 'piprapayApiKey', 'piprapayMerchantId', 'piprapayIpnSecret'],
            'fraudChecker' => ['provider', 'apiKey', 'fraudspyApiKey'],
            'email' => ['recipientEmail', 'smtpHost', 'smtpPort', 'smtpUsername', 'smtpPassword', 'smtpEncryption', 'senderEmail', 'senderName'],
            'llmSettings' => ['configurations', 'assignments', 'multimodalConfigurations', 'multimodalAssignment'],
            'metaMessaging' => ['messengerAppId', 'messengerAppSecret', 'whatsappAppId', 'whatsappAppSecret', 'messengerConfigId', 'whatsappConfigId', 'verifyToken', 'graphVersion'],
        ];
        $value = array_intersect_key($value, array_fill_keys($fields[$key], true));
        if ($key === 'maintenance') {
            $value['maintenanceEnabled'] = filter_var($value['maintenanceEnabled'] ?? $value['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN);
            unset($value['enabled']);
            $value['imageUrl'] = $this->storePlatformMaintenanceImage((string) ($value['imageUrl'] ?? ''), (string) ($value['imageName'] ?? ''));
            unset($value['imageName']);
        }
        if ($key === 'fraudChecker') $value['provider'] = ($value['provider'] ?? '') === 'fraudspy' ? 'fraudspy' : 'bdcourier';
        if ($key === 'llmSettings') $value = $this->normalizePlatformLlmSettings($value);
        if ($key === 'email') {
            if (isset($value['smtpEncryption']) && !in_array($value['smtpEncryption'], ['tls', 'ssl', 'none'], true)) throw new RuntimeException('Email encryption must be tls, ssl, or none.');
            if (isset($value['smtpPort'])) $value['smtpPort'] = max(1, min(65535, (int) $value['smtpPort']));
        }
        if ($key === 'metaMessaging') {
            $shared = new CentralPlatformSettings($this->config);
            $previous = $shared->get('metaMessaging') ?? [];
            foreach (['messengerAppId' => 'appId', 'whatsappAppId' => 'appId', 'messengerAppSecret' => 'appSecret', 'whatsappAppSecret' => 'appSecret'] as $newField => $oldField) {
                if (!isset($previous[$newField]) && trim((string) ($value[$newField] ?? '')) === '' && trim((string) ($previous[$oldField] ?? '')) !== '') $value[$newField] = $previous[$oldField];
            }
            foreach (['messengerAppId', 'messengerAppSecret', 'whatsappAppId', 'whatsappAppSecret', 'messengerConfigId', 'whatsappConfigId', 'verifyToken', 'graphVersion'] as $field) {
                $submitted = trim((string) ($value[$field] ?? ''));
                if ($submitted !== '') $value[$field] = $submitted;
                elseif (isset($previous[$field])) $value[$field] = $previous[$field];
                else unset($value[$field]);
            }
            foreach (['messengerAppId', 'whatsappAppId', 'messengerConfigId', 'whatsappConfigId'] as $field) {
                if (isset($value[$field]) && preg_match('/^\d{5,32}$/', (string) $value[$field]) !== 1) throw new RuntimeException('Meta App ID and product configuration IDs must be numeric IDs.');
            }
            if (isset($value['verifyToken']) && strlen((string) $value['verifyToken']) > 255) throw new RuntimeException('Webhook verify token is too long.');
            $value['graphVersion'] = preg_match('/^v\d+\.\d+$/', (string) ($value['graphVersion'] ?? '')) ? $value['graphVersion'] : 'v27.0';
        }
        (new CentralPlatformSettings($this->config))->save($key, $value, (string) $admin['id']);
        $this->audit('save_platform_shared_setting', '', ['setting' => $key]);
        return ['ok' => true, 'value' => in_array($key, ['maintenance', 'llmSettings'], true) ? $value : null];
    }

    private function normalizePlatformLlmSettings(array $settings): array
    {
        $client = new LlmClient(new Database($this->config), $this->config);
        $rawConfigurations = is_array($settings['configurations'] ?? null) ? array_values($settings['configurations']) : [];
        $rawMultimodal = is_array($settings['multimodalConfigurations'] ?? null) ? array_values($settings['multimodalConfigurations']) : [];
        if (count($rawConfigurations) > 100 || count($rawMultimodal) > 100) throw new RuntimeException('You can save up to 100 profiles in each LLM group.');
        $normalizeList = static function (array $rows, bool $multimodal) use ($client): array {
            $result = []; $ids = [];
            foreach ($rows as $row) {
                if (!is_array($row)) continue;
                $config = $client->normalizeConfiguration($row);
                $id = trim((string) ($config['id'] ?? ''));
                if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id) || isset($ids[$id])) throw new RuntimeException('LLM profiles need unique valid ids.');
                if ($config['label'] === '' || $config['apiKey'] === '' || $config['model'] === '') throw new RuntimeException('Every LLM profile needs a name, API key, and model.');
                $ids[$id] = $config;
                if ($multimodal) {
                    $config['systemPrompt'] = trim((string) ($row['systemPrompt'] ?? ''));
                    $config['temperature'] = max(0, min(2, (float) ($row['temperature'] ?? 0.1)));
                    $config['maxTokens'] = max(64, min(16384, (int) ($row['maxTokens'] ?? 4096)));
                    $config['supportsVision'] = !array_key_exists('supportsVision', $row) || !empty($row['supportsVision']);
                    $config['supportsAudio'] = !array_key_exists('supportsAudio', $row) || !empty($row['supportsAudio']);
                }
                $result[] = $config;
            }
            return [$result, $ids];
        };
        [$configurations, $ids] = $normalizeList($rawConfigurations, false);
        [$multimodalConfigurations, $multimodalIds] = $normalizeList($rawMultimodal, true);
        $rawAssignments = is_array($settings['assignments'] ?? null) ? $settings['assignments'] : [];
        $assignments = [];
        foreach (LlmClient::features() as $feature) {
            $id = trim((string) ($rawAssignments[$feature] ?? ''));
            if ($id !== '' && (!isset($ids[$id]) || empty($ids[$id]['enabled']))) throw new RuntimeException('A feature assignment points to a missing or disabled LLM profile.');
            $assignments[$feature] = $id !== '' ? $id : null;
        }
        $multimodalAssignment = trim((string) ($settings['multimodalAssignment'] ?? ''));
        if ($multimodalAssignment !== '' && (!isset($multimodalIds[$multimodalAssignment]) || empty($multimodalIds[$multimodalAssignment]['enabled']))) throw new RuntimeException('The selected multimodal profile is missing or disabled.');
        return ['configurations' => $configurations, 'assignments' => $assignments, 'multimodalConfigurations' => $multimodalConfigurations, 'multimodalAssignment' => $multimodalAssignment !== '' ? $multimodalAssignment : null];
    }

    public function discoverPlatformLlmModels(array $payload): array
    {
        $this->authorize('platform.settings.manage');
        $configuration = is_array($payload['configuration'] ?? null) ? $payload['configuration'] : $payload;
        return ['models' => (new LlmClient(new Database($this->config), $this->config))->discoverModels($configuration)];
    }

    public function runPlatformTenantDeveloperAction(array $payload): array
    {
        $admin = $this->authorize('platform.settings.manage');
        $action = trim((string) ($payload['developerAction'] ?? $payload['action'] ?? ''));
        $allowed = [
            'fetchDeployments',
            'fetchCapabilitySettings', 'updateCapabilitySettings',
            'fetchCourierSettings', 'updateCourierSettings', 'connectFraudspySteadfast',
            'fetchPaymentGatewaySettings', 'updatePaymentGatewaySettings',
            'fetchMaintenanceStatus', 'setMaintenanceStatus',
            'fetchAgentSettings', 'updateAgentSettings',
            'fetchBusinessGrowthSettings', 'updateBusinessGrowthSettings',
            'fetchEmailSettings', 'updateEmailSettings',
            'fetchVoiceSurveyIntegrationSettings', 'updateVoiceSurveyIntegrationSettings',
            'fetchSmsSettings', 'updateSmsSettings',
            'fetchSystemDefaults',
            'fetchWebhookEventsPage', 'fetchWebhookEventDetail', 'setWebhookSavingEnabled',
            'fetchDeveloperNotes', 'updateDeveloperNotes',
            'fetchDeveloperTenantSubscriptions', 'saveDeveloperTenantSubscriptionOverrides',
            'updateDeveloperTenantSubscriptionRenewalDate', 'updateDeveloperTenantSubscriptionPricing',
        ];
        if (!in_array($action, $allowed, true)) throw new RuntimeException('Developer action "' . ($action !== '' ? $action : '(empty)') . '" is not available for tenant management.');
        $tenantId = trim((string) ($payload['tenantId'] ?? ''));
        $params = is_array($payload['payload'] ?? null) ? $payload['payload'] : [];
        return $this->withPlatformTenantDeveloper($tenantId, $admin, function (MasterDataApi $master, Database $database, Auth $auth) use ($action, $params): array {
            $service = match ($action) {
                'fetchSmsSettings', 'updateSmsSettings' => new SmsApi($database, $auth, $this->config),
                'fetchVoiceSurveyIntegrationSettings', 'updateVoiceSurveyIntegrationSettings' => new AutoCallApi($database, $auth, $this->config),
                'connectFraudspySteadfast', 'fetchWebhookEventsPage', 'fetchWebhookEventDetail', 'setWebhookSavingEnabled' => new CourierApi($database, $auth, $this->config, new OperationsApi($database, $auth, $this->config)),
                default => $master,
            };
            if (!method_exists($service, $action)) throw new RuntimeException('The requested tenant setting is not supported.');
            $result = $service->{$action}($params);
            return is_array($result) ? $result : ['result' => $result];
        });
    }

    public function runPlatformTenantDeveloperRest(array $payload): array
    {
        $admin = $this->authorize('platform.settings.manage');
        $method = strtoupper(trim((string) ($payload['method'] ?? 'GET')));
        $path = trim((string) ($payload['path'] ?? ''));
        $keyId = null;
        if ($path !== 'keys' && preg_match('#^keys/([A-Za-z0-9_-]{1,80})$#', $path, $matches) === 1) $keyId = $matches[1];
        elseif ($path !== 'keys') throw new RuntimeException('Only tenant API key management is available from this modal.');
        if (!in_array($method, ['GET', 'POST', 'DELETE'], true)) throw new RuntimeException('Unsupported tenant API key operation.');
        $tenantId = trim((string) ($payload['tenantId'] ?? ''));
        $body = is_array($payload['body'] ?? null) ? $payload['body'] : [];
        return $this->withPlatformTenantDeveloper($tenantId, $admin, function (MasterDataApi $master, Database $database, Auth $auth) use ($method, $keyId, $body): array {
            return (new ExternalApiKeyService($database, $auth, $this->config))->handleManagementRequest($method, $keyId, $body);
        });
    }

    private function withPlatformTenantDeveloper(string $tenantId, array $admin, callable $callback): array
    {
        if ($tenantId === '') throw new RuntimeException('Choose a tenant first.');
        $tenant = $this->platform->fetchOne('SELECT * FROM tenants WHERE id = :id AND deleted_at IS NULL LIMIT 1', [':id' => $tenantId]);
        if (!is_array($tenant)) throw new RuntimeException('Tenant not found.');
        if (in_array((string) ($tenant['status'] ?? ''), ['deleted', 'deleting', 'deprovisioning', 'provisioning_failed'], true)) throw new RuntimeException('This tenant is not available for settings management.');
        $domain = $this->platform->fetchOne('SELECT * FROM tenant_domains WHERE tenant_id = :tenant_id AND is_primary = 1 ORDER BY created_at ASC LIMIT 1', [':tenant_id' => $tenantId]) ?? [];
        $infrastructure = $this->platform->fetchOne('SELECT * FROM tenant_infrastructure WHERE tenant_id = :tenant_id LIMIT 1', [':tenant_id' => $tenantId]);
        if (!is_array($infrastructure) || trim((string) ($infrastructure['database_name'] ?? '')) === '') throw new RuntimeException('This tenant has not finished provisioning.');
        $password = $this->decryptTenantDatabasePassword((string) ($infrastructure['credentials_encrypted'] ?? ''));
        $tenantContext = ['id' => $tenantId, 'slug' => (string) ($tenant['slug'] ?? ''), 'name' => (string) ($tenant['name'] ?? ''), 'status' => (string) ($tenant['status'] ?? ''), 'timezone' => (string) ($tenant['timezone'] ?? 'Asia/Dhaka'), 'currency' => (string) ($tenant['currency'] ?? 'BDT')];
        TenantContext::set($tenantContext, $domain);
        try {
            $database = new Database($this->config);
            $database->useTenantConnection(['host' => (string) ($infrastructure['host'] ?? $this->config->get('DB_HOST', '127.0.0.1')), 'port' => (int) ($infrastructure['port'] ?? $this->config->get('DB_PORT', '3306')), 'database' => (string) $infrastructure['database_name'], 'username' => (string) $infrastructure['database_username'], 'password' => $password]);
            $shadowId = 'platform-dev-' . substr(hash('sha256', (string) $admin['id']), 0, 48);
            $shadowPhone = 'platform-' . substr(hash('sha256', (string) $admin['id']), 0, 48);
            $database->execute(
                'INSERT INTO users (id, name, phone, role, email, password_hash, is_system) VALUES (:id, :name, :phone, :role, :email, :hash, 1)
                 ON DUPLICATE KEY UPDATE name = VALUES(name), phone = VALUES(phone), role = VALUES(role), email = VALUES(email), password_hash = VALUES(password_hash), deleted_at = NULL, updated_at = UTC_TIMESTAMP()',
                [':id' => $shadowId, ':name' => (string) ($admin['name'] ?? 'Platform administrator'), ':phone' => $shadowPhone, ':role' => 'Developer', ':email' => (string) ($admin['email'] ?? ''), ':hash' => (string) ($admin['password_hash'] ?? '')]
            );
            $auth = (new Auth($this->config, $database))->forUserId($shadowId);
            $master = new MasterDataApi($database, $auth, $this->config);
            return $callback($master, $database, $auth);
        } finally {
            TenantContext::clear();
        }
    }

    private function decryptTenantDatabasePassword(string $encrypted): string
    {
        if (!str_starts_with($encrypted, 'v2:') || !extension_loaded('openssl')) throw new RuntimeException('Tenant database credentials are unavailable.');
        $key = (string) $this->config->get('PLATFORM_CREDENTIALS_KEY', '');
        $raw = base64_decode(substr($encrypted, 3), true);
        if ($key === '' || $raw === false || strlen($raw) < 29) throw new RuntimeException('Tenant database credentials could not be read.');
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', hash('sha256', $key, true), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        $decoded = json_decode($plain === false ? '' : $plain, true);
        $password = is_array($decoded) ? (string) ($decoded['password'] ?? '') : '';
        if ($password === '') throw new RuntimeException('Tenant database credentials could not be decrypted.');
        return $password;
    }

    private function storePlatformMaintenanceImage(string $value, string $originalName): string
    {
        $value = trim($value);
        if ($value === '') return '';
        if (!str_starts_with(strtolower($value), 'data:')) return $value;
        if (!preg_match('/^data:image\/(jpeg|png|gif|webp);base64,([A-Za-z0-9+\/=\r\n]+)$/i', $value, $matches)) {
            throw new RuntimeException('Upload a valid JPEG, PNG, GIF, or WebP image.');
        }
        $data = base64_decode(preg_replace('/\s+/', '', $matches[2]), true);
        if ($data === false || strlen($data) > 8 * 1024 * 1024 || @getimagesizefromstring($data) === false) {
            throw new RuntimeException('The maintenance image is invalid or exceeds the 8 MB upload limit.');
        }
        $mime = strtolower((string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($data));
        $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];
        if (!isset($extensions[$mime]) || !in_array($mime, [$matches[1] === 'jpeg' ? 'image/jpeg' : 'image/' . strtolower($matches[1])], true)) throw new RuntimeException('Upload a JPEG, PNG, GIF, or WebP image whose contents match its file type.');
        $projectRoot = dirname(dirname(__DIR__));
        $publicRoot = trim((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''));
        if (PHP_SAPI === 'cli' || PHP_SAPI === 'cli-server' || $publicRoot === '' || !is_dir($publicRoot)) $publicRoot = $projectRoot . DIRECTORY_SEPARATOR . 'public';
        $script = trim((string) ($_SERVER['SCRIPT_FILENAME'] ?? ''));
        if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'cli-server' && $script !== '' && strtolower(basename(dirname($script))) === 'api') $publicRoot = dirname(dirname($script));
        $directory = rtrim($publicRoot, '/\\') . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'maintenance';
        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) throw new RuntimeException('Could not create the maintenance image upload folder.');
        $stem = preg_replace('/[^a-zA-Z0-9_-]+/', '-', pathinfo($originalName, PATHINFO_FILENAME)) ?: 'maintenance-image';
        $filename = trim($stem, '-_') . '-' . bin2hex(random_bytes(8)) . '.' . $extensions[$mime];
        if (file_put_contents($directory . DIRECTORY_SEPARATOR . $filename, $data, LOCK_EX) === false) throw new RuntimeException('Could not save the maintenance image.');
        @chmod($directory . DIRECTORY_SEPARATOR . $filename, 0644);
        return '/uploads/maintenance/' . $filename;
    }

    public function updatePlatformDeveloperAccount(array $payload): array
    {
        $admin = $this->authorize('platform.settings.manage');
        $name = trim((string) ($payload['name'] ?? ''));
        $phone = trim((string) ($payload['phone'] ?? ''));
        $password = (string) ($payload['password'] ?? '');
        if ($name === '' || !preg_match('/^[0-9+() -]{7,32}$/', $phone)) throw new RuntimeException('A name and valid phone number are required.');
        if ($password !== '' && strlen($password) < 12) throw new RuntimeException('The shared developer password must contain at least 12 characters.');
        $duplicatePhone = $this->platform->fetchOne('SELECT id FROM platform_administrators WHERE phone = :phone AND id <> :id AND deleted_at IS NULL LIMIT 1', [':phone' => $phone, ':id' => (string) $admin['id']]);
        if ($duplicatePhone !== null) throw new RuntimeException('That phone number is already assigned to another platform administrator.');
        $hash = $password !== '' ? password_hash($password, PASSWORD_DEFAULT) : (string) $admin['password_hash'];
        $this->platform->execute(
            'UPDATE platform_administrators SET name = :name, phone = :phone, password_hash = :hash, updated_at = UTC_TIMESTAMP() WHERE id = :id',
            [':name' => $name, ':phone' => $phone, ':hash' => $hash, ':id' => (string) $admin['id']]
        );
        $this->audit('update_platform_developer_account');
        return ['ok' => true, 'admin' => ['id' => $admin['id'], 'name' => $name, 'phone' => $phone, 'role' => $admin['role']]];
    }

    public function platformOverview(array $payload = []): array
    {
        $this->authorize('tenants.view');
        $counts = $this->platform->fetchOne(
            "SELECT
              (SELECT COUNT(*) FROM tenants WHERE deleted_at IS NULL) AS tenants,
              (SELECT COUNT(*) FROM tenants WHERE status = 'active') AS active_tenants,
              (SELECT COUNT(*) FROM tenants WHERE provisioning_status = 'failed') AS failed_tenants,
              (SELECT COUNT(*) FROM tenant_domains WHERE status = 'active') AS active_domains,
              (SELECT COUNT(*) FROM provisioning_jobs WHERE status = 'running') AS running_jobs"
        ) ?? [];
        $recent = $this->platform->fetchAll(
            'SELECT t.id, t.slug, t.name, t.status, t.provisioning_status, t.created_at,
                    d.hostname
             FROM tenants t
             LEFT JOIN tenant_domains d ON d.tenant_id = t.id AND d.is_primary = 1
             WHERE t.deleted_at IS NULL
             ORDER BY t.created_at DESC LIMIT 10'
        );
        return ['counts' => $counts, 'recentTenants' => $recent];
    }

    public function createTenant(array $payload): array
    {
        $this->authorize('tenants.create');
        $result = $this->provisioning->create($payload);
        $tenantId = (string) (($result['job']['tenant_id'] ?? '') ?: '');
        $tenant = $tenantId !== ''
            ? $this->platform->fetchOne('SELECT t.*, d.hostname FROM tenants t LEFT JOIN tenant_domains d ON d.tenant_id = t.id AND d.is_primary = 1 WHERE t.id = :id LIMIT 1', [':id' => $tenantId])
            : null;
        $this->audit('create_tenant', $tenantId, ['slug' => $tenant['slug'] ?? null]);
        return ['tenant' => $tenant, 'provisioning' => $result];
    }

    public function listTenants(array $payload): array
    {
        $this->authorize('tenants.view');
        $search = '%' . strtolower(trim((string) ($payload['search'] ?? ''))) . '%';
        $rows = $this->platform->fetchAll(
            'SELECT t.*, d.hostname, i.database_name, i.health_status, i.database_size_bytes,
                    s.status AS subscription_status, s.trial_ends_at, s.ends_at,
                    p.name AS subscription_plan_name, p.plan_key AS subscription_plan_key
             FROM tenants t
             LEFT JOIN tenant_domains d ON d.tenant_id = t.id AND d.is_primary = 1
             LEFT JOIN tenant_infrastructure i ON i.tenant_id = t.id
             LEFT JOIN tenant_subscriptions s ON s.tenant_id = t.id
             LEFT JOIN subscription_plans p ON p.id = s.plan_id
             WHERE t.deleted_at IS NULL
               AND (:search = \'%%\' OR LOWER(t.name) LIKE :search_name OR LOWER(t.slug) LIKE :search_slug OR LOWER(COALESCE(d.hostname, \'\')) LIKE :search_domain)
             ORDER BY t.created_at DESC LIMIT 100',
            [
                ':search' => $search,
                ':search_name' => $search,
                ':search_slug' => $search,
                ':search_domain' => $search,
            ]
        );
        return ['tenants' => $rows];
    }

    public function tenantProvisioningStatus(array $payload): array
    {
        $this->authorize('tenants.view');
        $jobId = trim((string) ($payload['jobId'] ?? ''));
        if ($jobId === '') throw new RuntimeException('jobId is required.');
        return $this->provisioning->status($jobId);
    }

    public function retryTenantProvisioning(array $payload): array
    {
        $this->authorize('tenants.update');
        $tenantId = trim((string) ($payload['tenantId'] ?? ''));
        if ($tenantId === '') throw new RuntimeException('tenantId is required.');
        $job = $this->platform->fetchOne(
            'SELECT * FROM provisioning_jobs WHERE tenant_id = :tenant_id ORDER BY created_at DESC LIMIT 1',
            [':tenant_id' => $tenantId]
        );
        if (!is_array($job)) throw new RuntimeException('Provisioning job not found.');
        $result = $this->provisioning->run((string) $job['id']);
        $this->audit('retry_tenant_provisioning', $tenantId);
        return $result;
    }

    public function suspendTenant(array $payload): array
    {
        $this->authorize('tenants.suspend');
        $tenantId = trim((string) ($payload['tenantId'] ?? ''));
        if ($tenantId === '') throw new RuntimeException('tenantId is required.');
        $tenant = $this->platform->fetchOne(
            'SELECT status, provisioning_status FROM tenants WHERE id = :id AND deleted_at IS NULL LIMIT 1',
            [':id' => $tenantId]
        );
        if (!is_array($tenant)) throw new RuntimeException('Tenant not found.');
        if ((string) ($tenant['provisioning_status'] ?? '') === 'running') {
            throw new RuntimeException('Wait for the active provisioning step to finish before suspending this tenant.');
        }
        $reason = trim((string) ($payload['reason'] ?? 'Suspended by platform administrator'));
        $this->platform->execute(
            'UPDATE tenants SET status = :status, suspended_at = UTC_TIMESTAMP(), suspension_reason = :reason, updated_at = UTC_TIMESTAMP() WHERE id = :id',
            [':status' => 'suspended', ':reason' => $reason, ':id' => $tenantId]
        );
        $this->audit('suspend_tenant', $tenantId, ['reason' => $reason]);
        return ['ok' => true];
    }

    public function activateTenant(array $payload): array
    {
        $this->authorize('tenants.suspend');
        $tenantId = trim((string) ($payload['tenantId'] ?? ''));
        if ($tenantId === '') throw new RuntimeException('tenantId is required.');
        $tenant = $this->platform->fetchOne(
            'SELECT status, provisioning_status FROM tenants WHERE id = :id AND deleted_at IS NULL LIMIT 1',
            [':id' => $tenantId]
        );
        if (!is_array($tenant)) throw new RuntimeException('Tenant not found.');
        if ((string) $tenant['provisioning_status'] !== 'completed') {
            throw new RuntimeException('A tenant cannot be activated until provisioning has completed successfully.');
        }
        $this->platform->execute(
            'UPDATE tenants SET status = :status, suspended_at = NULL, suspension_reason = NULL, activated_at = COALESCE(activated_at, UTC_TIMESTAMP()), updated_at = UTC_TIMESTAMP() WHERE id = :id',
            [':status' => 'active', ':id' => $tenantId]
        );
        $this->audit('activate_tenant', $tenantId);
        return ['ok' => true];
    }

    public function listPlans(array $payload = []): array
    {
        $this->authorize('subscriptions.manage');
        return ['plans' => $this->platform->fetchAll('SELECT * FROM subscription_plans ORDER BY created_at ASC')];
    }

    public function listSubscriptionPlans(array $payload = []): array
    {
        return $this->listPlans($payload);
    }

    public function saveSubscriptionPlan(array $payload): array
    {
        $this->authorize('subscriptions.manage');
        $id = trim((string) ($payload['id'] ?? '')) ?: bin2hex(random_bytes(16));
        $key = strtolower(trim((string) ($payload['planKey'] ?? '')));
        $name = trim((string) ($payload['name'] ?? ''));
        $features = $payload['features'] ?? null;
        $limits = $payload['limits'] ?? null;
        if ($limits === null) {
            $current = $this->platform->fetchOne('SELECT limits_json FROM subscription_plans WHERE id = :id LIMIT 1', [':id' => $id]);
            $limits = json_decode((string) ($current['limits_json'] ?? ''), true);
            if (!is_array($limits)) $limits = [];
        }
        if (!preg_match('/^[a-z0-9][a-z0-9_-]{1,63}$/', $key) || $name === '' || !is_array($features) || !is_array($limits)) {
            throw new RuntimeException('Tier key, name, capability map, and limits are required.');
        }
        $featuresJson = json_encode($features, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $limitsJson = json_encode($limits, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $this->platform->execute(
            'INSERT INTO subscription_plans (id, plan_key, name, billing_cycle, monthly_price, yearly_price, features_json, limits_json, status)
             VALUES (:id, :key, :name, :cycle, :monthly, :yearly, :features, :limits, :status)
             ON DUPLICATE KEY UPDATE name = VALUES(name), billing_cycle = VALUES(billing_cycle), monthly_price = VALUES(monthly_price), yearly_price = VALUES(yearly_price), features_json = VALUES(features_json), limits_json = VALUES(limits_json), status = VALUES(status), updated_at = UTC_TIMESTAMP()',
            [
                ':id' => $id, ':key' => $key, ':name' => $name,
                ':cycle' => in_array(($payload['billingCycle'] ?? 'monthly'), ['monthly', 'yearly'], true) ? $payload['billingCycle'] ?? 'monthly' : 'monthly',
                ':monthly' => max(0, (float) ($payload['monthlyPrice'] ?? 0)),
                ':yearly' => max(0, (float) ($payload['yearlyPrice'] ?? 0)),
                ':features' => $featuresJson,
                ':limits' => $limitsJson,
                ':status' => !empty($payload['active']) ? 'active' : 'inactive',
            ]
        );
        $savedPlan = $this->platform->fetchOne(
            'SELECT * FROM subscription_plans WHERE plan_key = :key LIMIT 1',
            [':key' => $key]
        );
        if (!is_array($savedPlan)) {
            throw new RuntimeException('Could not verify the saved tier. Please try again.');
        }
        $savedFeatures = json_decode((string) ($savedPlan['features_json'] ?? ''), true);
        if (!is_array($savedFeatures) || $savedFeatures !== $features) {
            throw new RuntimeException('Could not verify the saved tier capabilities. Please try again.');
        }
        $this->audit('save_subscription_plan', '', ['plan_key' => $key]);
        return ['ok' => true, 'plan' => $savedPlan];
    }

    public function tenantDetails(array $payload): array
    {
        $this->authorize('tenants.view');
        $tenantId = trim((string) ($payload['tenantId'] ?? $payload['id'] ?? ''));
        if ($tenantId === '') throw new RuntimeException('tenantId is required.');
        $tenant = $this->platform->fetchOne(
            'SELECT t.*, d.hostname, d.domain_type, d.status AS domain_status,
                    i.database_name, i.database_username, i.health_status, i.database_size_bytes,
                    i.last_health_check_at, i.last_backup_at, i.storage_prefix,
                    s.id AS subscription_id, s.status AS subscription_status, s.plan_id,
                    s.billing_cycle, s.trial_ends_at, s.ends_at
             FROM tenants t
             LEFT JOIN tenant_domains d ON d.tenant_id = t.id AND d.is_primary = 1
             LEFT JOIN tenant_infrastructure i ON i.tenant_id = t.id
             LEFT JOIN tenant_subscriptions s ON s.tenant_id = t.id
             WHERE t.id = :id AND t.deleted_at IS NULL LIMIT 1',
            [':id' => $tenantId]
        );
        if (!is_array($tenant)) throw new RuntimeException('Tenant not found.');
        $activity = $this->platform->fetchAll(
            'SELECT * FROM platform_audit_logs WHERE tenant_id = :tenant_id ORDER BY created_at DESC LIMIT 50',
            [':tenant_id' => $tenantId]
        );
        $domains = $this->platform->fetchAll('SELECT * FROM tenant_domains WHERE tenant_id = :tenant_id ORDER BY is_primary DESC, created_at ASC', [':tenant_id' => $tenantId]);
        $job = $this->platform->fetchOne('SELECT * FROM provisioning_jobs WHERE tenant_id = :tenant_id ORDER BY created_at DESC LIMIT 1', [':tenant_id' => $tenantId]);
        return ['tenant' => $tenant, 'domains' => $domains, 'activity' => $activity, 'provisioning' => $job];
    }

    public function listDomains(array $payload = []): array
    {
        $this->authorize('domains.manage');
        $rows = $this->platform->fetchAll(
            'SELECT d.*, t.name AS tenant_name, t.slug
             FROM tenant_domains d
             JOIN tenants t ON t.id = d.tenant_id
             WHERE (:status_filter = "" OR d.status = :status_value)
             ORDER BY d.created_at DESC LIMIT 500',
            [
                ':status_filter' => trim((string) ($payload['status'] ?? '')),
                ':status_value' => trim((string) ($payload['status'] ?? '')),
            ]
        );
        return ['domains' => $rows];
    }

    public function setCentralMaintenance(array $payload): array
    {
        $this->authorize('platform.settings.manage');
        $scope = trim((string) ($payload['deploymentScope'] ?? 'all'));
        if (!in_array($scope, ['all', 'include', 'exclude'], true)) throw new RuntimeException('Maintenance scope is invalid.');
        $targets = $payload['targetDeployments'] ?? [];
        if (!is_array($targets)) throw new RuntimeException('Deployment targets must be a list.');
        $targets = array_values(array_unique(array_filter(array_map('strval', $targets))));
        $enabled = !empty($payload['enabled']);
        if ($enabled && $scope === 'include' && $targets === []) throw new RuntimeException('Select at least one deployment for include mode.');
        $this->assertTenantSlugs($targets);
        $imageUrl = trim((string) ($payload['imageUrl'] ?? ''));
        if ($imageUrl !== '' && (!filter_var($imageUrl, FILTER_VALIDATE_URL) || !in_array(strtolower((string) parse_url($imageUrl, PHP_URL_SCHEME)), ['https', 'http'], true))) {
            throw new RuntimeException('Maintenance image must use a valid HTTP or HTTPS URL.');
        }
        $this->platform->execute(
            'INSERT INTO legacy_maintenance_settings
              (id, enabled, target_deployments, deployment_scope, image_url, caption, subtitle, explanation, ends_at)
             VALUES (\'maintenance\', :enabled, :targets, :scope, :image, :caption, :subtitle, :explanation, :ends)
             ON DUPLICATE KEY UPDATE enabled = VALUES(enabled), target_deployments = VALUES(target_deployments),
               deployment_scope = VALUES(deployment_scope), image_url = VALUES(image_url), caption = VALUES(caption),
               subtitle = VALUES(subtitle), explanation = VALUES(explanation), ends_at = VALUES(ends_at), updated_at = UTC_TIMESTAMP()',
            [
                ':enabled' => $enabled ? 1 : 0, ':targets' => json_encode($targets), ':scope' => $scope,
                ':image' => $imageUrl !== '' ? $imageUrl : null,
                ':caption' => trim((string) ($payload['caption'] ?? '')) ?: null,
                ':subtitle' => trim((string) ($payload['subtitle'] ?? '')) ?: null,
                ':explanation' => trim((string) ($payload['explanation'] ?? '')) ?: null,
                ':ends' => trim((string) ($payload['endsAt'] ?? '')) ?: null,
            ]
        );
        $this->audit('set_legacy_central_maintenance', '', ['enabled' => $enabled, 'scope' => $scope, 'target_count' => count($targets)]);
        return ['ok' => true];
    }

    public function createCentralNotification(array $payload): array
    {
        $this->authorize('platform.settings.manage');
        $subject = trim((string) ($payload['subject'] ?? ''));
        $content = trim((string) ($payload['content'] ?? ''));
        $roles = $payload['targetRoles'] ?? [];
        $scope = trim((string) ($payload['deploymentScope'] ?? 'all'));
        $targets = $payload['targetDeployments'] ?? [];
        if ($subject === '' || $content === '' || !is_array($roles) || $roles === []) throw new RuntimeException('Title, message and at least one role are required.');
        if (!in_array($scope, ['all', 'include', 'exclude'], true) || !is_array($targets)) throw new RuntimeException('Notification audience is invalid.');
        if ($scope === 'include' && $targets === []) throw new RuntimeException('Select at least one deployment.');
        $this->assertTenantSlugs($targets);
        $actionConfig = is_array($payload['actionConfig'] ?? null) ? $payload['actionConfig'] : [];
        $kind = trim((string) ($actionConfig['kind'] ?? 'none'));
        if (!in_array($kind, ['none', 'decision', 'link_and_decision'], true)) throw new RuntimeException('Notice action type is invalid.');
        $actionConfig['kind'] = $kind;
        if ($kind === 'link_and_decision') {
            $url = trim((string) ($actionConfig['linkUrl'] ?? $actionConfig['url'] ?? ''));
            if (!filter_var($url, FILTER_VALIDATE_URL) || !in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['https', 'http'], true)) throw new RuntimeException('Notice action link must be a valid HTTP or HTTPS URL.');
            $actionConfig['linkUrl'] = $url;
            unset($actionConfig['url']);
        }
        if ($kind !== 'none') {
            $actionConfig['decisionScope'] = in_array(($actionConfig['decisionScope'] ?? ''), ['single_user', 'all_users'], true) ? $actionConfig['decisionScope'] : 'all_users';
            $actionConfig['decisionMode'] = 'record_only';
        }
        $id = 'NT-' . strtoupper(bin2hex(random_bytes(8)));
        $safeHtml = '<p>' . nl2br(htmlspecialchars($content, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) . '</p>';
        $this->platform->execute(
            'INSERT INTO legacy_notifications (id, subject, content_html, target_roles, target_deployments, deployment_scope, starts_at, ends_at, action_config, created_by, is_active)
             VALUES (:id, :subject, :content, :roles, :targets, :scope, :starts, :ends, :action_config, :actor, 1)',
            [
                ':id' => $id, ':subject' => $subject, ':content' => $safeHtml, ':roles' => json_encode(array_values($roles)),
                ':targets' => json_encode(array_values(array_unique(array_map('strval', $targets)))), ':scope' => $scope,
                ':starts' => trim((string) ($payload['startsAt'] ?? '')) ?: null,
                ':ends' => trim((string) ($payload['endsAt'] ?? '')) ?: null,
                ':action_config' => json_encode($actionConfig, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                ':actor' => $this->actorId,
            ]
        );
        $this->audit('create_legacy_notification', '', ['notification_id' => $id]);
        return ['ok' => true, 'id' => $id];
    }

    public function listCentralNotifications(array $payload = []): array
    {
        $this->authorize('platform.settings.manage');
        $rows = $this->platform->fetchAll(
            'SELECT n.*, a.name AS created_by_name,
                    (SELECT COUNT(*) FROM legacy_notification_receipts r WHERE r.notification_id = n.id) AS recipient_count,
                    (SELECT COUNT(*) FROM legacy_notification_receipts r WHERE r.notification_id = n.id AND r.is_read = 1) AS read_count,
                    (SELECT COUNT(*) FROM legacy_notification_receipts r WHERE r.notification_id = n.id AND r.action_result IS NOT NULL) AS acted_count
             FROM legacy_notifications n
             LEFT JOIN platform_administrators a ON a.id = n.created_by
             ORDER BY n.created_at DESC
             LIMIT 200'
        );
        $items = array_map(static function (array $row): array {
            $decode = static function ($value, array $fallback = []): array {
                if (is_array($value)) return $value;
                $parsed = json_decode((string) ($value ?? ''), true);
                return is_array($parsed) ? $parsed : $fallback;
            };
            return [
                'id' => (string) $row['id'],
                'subject' => (string) $row['subject'],
                'contentHtml' => (string) $row['content_html'],
                'targetRoles' => $decode($row['target_roles'] ?? null),
                'targetDeployments' => $decode($row['target_deployments'] ?? null),
                'deploymentScope' => (string) ($row['deployment_scope'] ?? 'all'),
                'startsAt' => $row['starts_at'] ?? null,
                'endsAt' => $row['ends_at'] ?? null,
                'createdAt' => $row['created_at'] ?? null,
                'updatedAt' => $row['updated_at'] ?? null,
                'createdByName' => (string) ($row['created_by_name'] ?? 'Platform administrator'),
                'actionConfig' => $decode($row['action_config'] ?? null),
                'isActive' => (int) ($row['is_active'] ?? 0) === 1,
                'isSystemGenerated' => (int) ($row['is_system_generated'] ?? 0) === 1,
                'recipientCount' => (int) ($row['recipient_count'] ?? 0),
                'readCount' => (int) ($row['read_count'] ?? 0),
                'actedCount' => (int) ($row['acted_count'] ?? 0),
            ];
        }, $rows);
        return ['notifications' => $items];
    }

    public function setCentralNotificationStatus(array $payload): array
    {
        $this->authorize('platform.settings.manage');
        $id = trim((string) ($payload['id'] ?? ''));
        if ($id === '') throw new RuntimeException('Notification identifier is required.');
        $changed = $this->platform->execute(
            'UPDATE legacy_notifications SET is_active = :active, updated_at = UTC_TIMESTAMP() WHERE id = :id AND is_system_generated = 0',
            [':active' => !empty($payload['active']) ? 1 : 0, ':id' => $id]
        );
        if ($changed < 1 && $this->platform->fetchOne('SELECT id FROM legacy_notifications WHERE id = :id', [':id' => $id]) === null) throw new RuntimeException('Notification not found.');
        $this->audit('set_legacy_notification_status', '', ['notification_id' => $id, 'active' => !empty($payload['active'])]);
        return ['ok' => true];
    }

    public function centralNotificationRecipients(array $payload): array
    {
        $this->authorize('tenants.view');
        $id = trim((string) ($payload['id'] ?? ''));
        if ($id === '') throw new RuntimeException('Notification identifier is required.');
        $notification = $this->platform->fetchOne(
            'SELECT id, subject, content_html, target_roles, target_deployments, deployment_scope FROM legacy_notifications WHERE id = :id LIMIT 1',
            [':id' => $id]
        );
        if (!is_array($notification)) throw new RuntimeException('Notification not found.');
        $receipts = $this->platform->fetchAll(
            'SELECT tenant_slug, user_id, user_name, user_role, is_read, read_at, action_result, acted_at
             FROM legacy_notification_receipts WHERE notification_id = :id ORDER BY tenant_slug, user_name LIMIT 2000',
            [':id' => $id]
        );
        return [
            'notification' => ['id' => $notification['id'], 'subject' => $notification['subject'], 'contentHtml' => $notification['content_html']],
            'targetRoles' => json_decode((string) ($notification['target_roles'] ?? '[]'), true) ?: [],
            'deploymentScope' => (string) ($notification['deployment_scope'] ?? 'all'),
            'targetDeployments' => json_decode((string) ($notification['target_deployments'] ?? '[]'), true) ?: [],
            'recipients' => $receipts,
        ];
    }

    public function updateTenantStatus(array $payload): array
    {
        $this->authorize('tenants.update');
        $tenantId = trim((string) ($payload['tenantId'] ?? ''));
        $status = trim((string) ($payload['status'] ?? ''));
        $allowed = ['active', 'suspended', 'maintenance', 'archived'];
        if ($tenantId === '' || !in_array($status, $allowed, true)) {
            throw new RuntimeException('A valid tenantId and status are required.');
        }
        if ($status === 'active') {
            $tenant = $this->platform->fetchOne(
                'SELECT provisioning_status FROM tenants WHERE id = :id AND deleted_at IS NULL LIMIT 1',
                [':id' => $tenantId]
            );
            if (!is_array($tenant)) throw new RuntimeException('Tenant not found.');
            if ((string) $tenant['provisioning_status'] !== 'completed') {
                throw new RuntimeException('A tenant cannot be activated until provisioning has completed successfully.');
            }
        }
        $reason = trim((string) ($payload['reason'] ?? ''));
        $this->platform->execute(
            'UPDATE tenants SET status = :status,
             suspended_at = CASE WHEN :status = \'suspended\' THEN UTC_TIMESTAMP() ELSE suspended_at END,
             suspension_reason = CASE WHEN :status = \'suspended\' THEN :reason ELSE NULL END,
             activated_at = CASE WHEN :status = \'active\' THEN COALESCE(activated_at, UTC_TIMESTAMP()) ELSE activated_at END,
             updated_at = UTC_TIMESTAMP()
             WHERE id = :id',
            [':status' => $status, ':reason' => $reason !== '' ? $reason : 'Status changed by platform administrator', ':id' => $tenantId]
        );
        $this->audit('update_tenant_status', $tenantId, ['status' => $status, 'reason' => $reason]);
        return ['ok' => true];
    }

    /** @param array<int, string> $slugs */
    private function assertTenantSlugs(array $slugs): void
    {
        $slugs = array_values(array_unique(array_filter(array_map(static fn($value): string => trim((string) $value), $slugs))));
        if ($slugs === []) return;
        $holders = [];
        $bindings = [];
        foreach ($slugs as $index => $slug) {
            $holder = ':tenant_slug_' . $index;
            $holders[] = $holder;
            $bindings[$holder] = $slug;
        }
        $rows = $this->platform->fetchAll(
            'SELECT slug FROM tenants WHERE deleted_at IS NULL AND slug IN (' . implode(',', $holders) . ')',
            $bindings
        );
        $found = array_fill_keys(array_map(static fn(array $row): string => (string) $row['slug'], $rows), true);
        foreach ($slugs as $slug) {
            if (!isset($found[$slug])) throw new RuntimeException('A selected tenant slug is not registered on this platform.');
        }
    }

    public function archiveTenant(array $payload): array
    {
        $payload['status'] = 'archived';
        return $this->updateTenantStatus($payload);
    }

    public function scheduleTenantDeletion(array $payload): array
    {
        $this->authorize('tenants.delete');
        $tenantId = trim((string) ($payload['tenantId'] ?? ''));
        $days = max(1, (int) ($payload['retentionDays'] ?? 30));
        if ($tenantId === '') throw new RuntimeException('tenantId is required.');
        $this->platform->execute(
            'UPDATE tenants SET status = :status, scheduled_deletion_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL :days DAY), updated_at = UTC_TIMESTAMP() WHERE id = :id',
            [':status' => 'deletion_scheduled', ':days' => $days, ':id' => $tenantId]
        );
        $this->audit('schedule_tenant_deletion', $tenantId, ['retentionDays' => $days]);
        return ['ok' => true];
    }

    public function deleteTenant(array $payload): array
    {
        $this->authorize('tenants.delete');
        $tenantId = trim((string) ($payload['tenantId'] ?? ''));
        $confirmation = strtolower(trim((string) ($payload['hostname'] ?? '')));
        if ($tenantId === '') throw new RuntimeException('tenantId is required.');
        $tenant = $this->platform->fetchOne('SELECT * FROM tenants WHERE id = :id AND deleted_at IS NULL LIMIT 1', [':id' => $tenantId]);
        if (!is_array($tenant)) throw new RuntimeException('Tenant not found.');
        $domain = $this->platform->fetchOne('SELECT hostname FROM tenant_domains WHERE tenant_id = :id AND is_primary = 1 ORDER BY created_at ASC LIMIT 1', [':id' => $tenantId]);
        $hostname = strtolower(trim((string) ($domain['hostname'] ?? '')));
        if ($hostname === '' || !hash_equals($hostname, $confirmation)) throw new RuntimeException('Type the tenant domain exactly to confirm deletion.');
        $job = $this->platform->fetchOne("SELECT id FROM provisioning_jobs WHERE tenant_id = :id AND status = 'running' LIMIT 1", [':id' => $tenantId]);
        if ($job !== null) throw new RuntimeException('Wait for tenant provisioning to finish before deleting it.');
        $infrastructure = $this->platform->fetchOne('SELECT database_name, database_username FROM tenant_infrastructure WHERE tenant_id = :id LIMIT 1', [':id' => $tenantId]);
        if (is_array($infrastructure)) {
            $databaseName = (string) ($infrastructure['database_name'] ?? '');
            $username = (string) ($infrastructure['database_username'] ?? '');
            if ($databaseName !== '' && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $databaseName)) {
                $host = (string) $this->config->get('DB_TENANT_USER_HOST', 'localhost');
                $pdo = (new Database($this->config))->connectServer();
                $pdo->exec('DROP DATABASE IF EXISTS `' . str_replace('`', '``', $databaseName) . '`');
                if ($username !== '' && preg_match('/^[A-Za-z0-9_]+$/', $username)) {
                    $pdo->exec("DROP USER IF EXISTS '" . str_replace("'", "''", $username) . "'@'" . str_replace("'", "''", $host) . "'");
                }
            }
        }
        $this->platform->execute('DELETE FROM tenants WHERE id = :id', [':id' => $tenantId]);
        $this->audit('delete_tenant', $tenantId, ['hostname' => $hostname, 'database' => $infrastructure['database_name'] ?? null]);
        return ['ok' => true];
    }

    public function cancelTenantDeletion(array $payload): array
    {
        $this->authorize('tenants.update');
        $tenantId = trim((string) ($payload['tenantId'] ?? ''));
        if ($tenantId === '') throw new RuntimeException('tenantId is required.');
        $this->platform->execute(
            'UPDATE tenants SET status = :status, scheduled_deletion_at = NULL, updated_at = UTC_TIMESTAMP() WHERE id = :id',
            [':status' => 'active', ':id' => $tenantId]
        );
        $this->audit('cancel_tenant_deletion', $tenantId);
        return ['ok' => true];
    }

    private function audit(string $action, string $tenantId = '', array $details = []): void
    {
        $id = bin2hex(random_bytes(16));
        $this->platform->execute(
            'INSERT INTO platform_audit_logs (id, actor_type, actor_id, action, tenant_id, ip_address, details_json)
             VALUES (:id, :actor_type, :actor_id, :action, :tenant_id, :ip, :details)',
            [
                ':id' => $id,
                ':actor_type' => 'platform_administrator',
                ':actor_id' => $this->actorId,
                ':action' => $action,
                ':tenant_id' => $tenantId !== '' ? $tenantId : null,
                ':ip' => $_SERVER['REMOTE_ADDR'] ?? null,
                ':details' => json_encode($details, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ]
        );
    }

    private function authorize(string $permission = 'tenants.view'): array
    {
        $admin = $this->auth->requireAdmin();
        if ((string) ($admin['role'] ?? '') !== 'super_admin') {
            $allowed = $this->platform->fetchOne(
                'SELECT 1 AS allowed
                 FROM platform_administrators a
                 JOIN platform_roles r ON r.role_key = a.role
                 JOIN platform_role_permissions rp ON rp.role_id = r.id
                 JOIN platform_permissions p ON p.id = rp.permission_id
                 WHERE a.id = :admin_id AND p.permission_key = :permission
                 LIMIT 1',
                [':admin_id' => (string) $admin['id'], ':permission' => $permission]
            );
            if ($allowed === null) {
                throw new RuntimeException('You do not have permission to perform this platform action.');
            }
        }
        $this->actorId = (string) $admin['id'];
        return $admin;
    }
}
