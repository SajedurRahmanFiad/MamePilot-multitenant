<?php
declare(strict_types=1);

final class MamePilotTenantContext
{
    private static bool $sharedPipelineDefaultsEnsured = false;

    public static function boot(string $projectRoot): void
    {
        $bootstrap = $projectRoot . DIRECTORY_SEPARATOR . 'backend' . DIRECTORY_SEPARATOR . 'bootstrap.php';
        if (!is_file($bootstrap)) {
            throw new RuntimeException('MamePilot backend is not available for customer handling.');
        }

        require_once $bootstrap;

        $config = \App\Config::load($projectRoot);
        $database = new \App\Database($config);
        \App\TenantRequestBootstrap::connectTenantDatabase($config, $database);

        $aiSupportConnection = null;
        if (filter_var($config->get('CENTRAL_MODE_ENABLED', 'false'), FILTER_VALIDATE_BOOLEAN)) {
            $resolved = (new \App\TenantResolver($config, new \App\PlatformDatabase($config)))
                ->resolveForHostname(\App\TenantResolver::requestHostname());
            $aiSupportConnection = is_array($resolved)
                ? ($resolved['infrastructure']['ai_support'] ?? null)
                : null;
        }
        if (is_array($aiSupportConnection)) {
            Database::useDedicatedConnection(self::dedicatedPdo($aiSupportConnection));
        } elseif (filter_var($config->get('CENTRAL_MODE_ENABLED', 'false'), FILTER_VALIDATE_BOOLEAN)) {
            // Existing tenants are temporarily kept on the MamePilot database
            // until their dedicated AI support database is backfilled.
            Database::useSharedConnection($database->connect());
        } else {
            Database::useDedicatedConnection(self::dedicatedPdo([
                'host' => (string) $config->get('DB_HOST', '127.0.0.1'),
                'port' => (int) $config->get('DB_PORT', '3306'),
                'database' => (string) $config->get('DB_NAME', 'ai_support'),
                'username' => (string) $config->get('DB_USER', 'root'),
                'password' => (string) $config->get('DB_PASSWORD', ''),
            ]));
        }

        self::ensureSharedPipelineDefaults();

        $GLOBALS['mamepilot_config'] = $config;
        $GLOBALS['mamepilot_database'] = $database;
        $GLOBALS['mamepilot_auth'] = new \App\Auth($config, $database);

        $tenantId = self::tenantId();
        $tenant = \App\TenantContext::tenant() ?? [];
        $company = $database->fetchOne('SELECT name FROM company_settings ORDER BY updated_at DESC LIMIT 1');
        $name = trim((string) ($tenant['business_name'] ?? $tenant['name'] ?? $company['name'] ?? 'MamePilot workspace'));
        $status = strtolower(trim((string) ($tenant['status'] ?? 'active'))) === 'suspended' ? 'suspended' : 'active';
        $hasWorkspaceSlug = !Database::usesSharedConnection();
        $slugColumn = $hasWorkspaceSlug ? 'slug, ' : '';
        $slugValue = $hasWorkspaceSlug ? ':slug, ' : '';
        $slugUpdate = $hasWorkspaceSlug ? 'slug = VALUES(slug), ' : '';
        $ownerColumns = $hasWorkspaceSlug ? 'owner_name, owner_email, owner_phone, ' : '';
        $ownerValues = $hasWorkspaceSlug ? ':owner_name, :owner_email, :owner_phone, ' : '';
        $ownerUpdate = $hasWorkspaceSlug
            ? 'owner_name = VALUES(owner_name), owner_email = VALUES(owner_email), owner_phone = VALUES(owner_phone), '
            : '';
        $workspaceParams = [
            'id' => $tenantId,
            'name' => $name,
            'status' => $status,
            'currency' => strtoupper(trim((string) ($tenant['currency_code'] ?? 'BDT'))) ?: 'BDT',
            'timezone' => trim((string) ($tenant['timezone'] ?? 'Asia/Dhaka')) ?: 'Asia/Dhaka',
        ];
        if ($hasWorkspaceSlug) {
            $workspaceParams['slug'] = trim((string) ($tenant['slug'] ?? '')) ?: $tenantId;
            $workspaceParams['owner_name'] = trim((string) ($tenant['owner_name'] ?? ''));
            $workspaceParams['owner_email'] = trim((string) ($tenant['owner_email'] ?? ''));
            $workspaceParams['owner_phone'] = trim((string) ($tenant['owner_phone'] ?? ''));
        }
        Database::run(
            'INSERT INTO tenants (id, ' . $slugColumn . $ownerColumns . 'business_name, status, currency_code, timezone)
             VALUES (:id, ' . $slugValue . $ownerValues . ':name, :status, :currency, :timezone)
             ON DUPLICATE KEY UPDATE ' . $slugUpdate . $ownerUpdate . 'business_name = VALUES(business_name), status = VALUES(status),
                 currency_code = VALUES(currency_code), timezone = VALUES(timezone)',
            $workspaceParams
        );
    }

    private static function dedicatedPdo(array $connection): PDO
    {
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            (string) ($connection['host'] ?? '127.0.0.1'),
            (int) ($connection['port'] ?? 3306),
            (string) ($connection['database'] ?? ''),
        );
        $pdo = new PDO(
            $dsn,
            (string) ($connection['username'] ?? 'root'),
            (string) ($connection['password'] ?? ''),
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_TIMEOUT => 5,
                PDO::ATTR_PERSISTENT => false,
            ],
        );
        $pdo->exec("SET time_zone = '+00:00'");
        $pdo->exec('SET NAMES utf8mb4');
        return $pdo;
    }

    /** Keep the shared commerce prompts available in every MamePilot tenant database. */
    private static function ensureSharedPipelineDefaults(): void
    {
        if (self::$sharedPipelineDefaultsEnsured) return;
        require_once Config::get('APP_BASE_PATH') . '/database/registries.php';
        $existing = [];
        foreach (Database::fetchAll('SELECT layer_type, system_prompt, guidance_notes FROM global_pipeline_layers') as $row) {
            $existing[(string) $row['layer_type']] = $row;
        }
        foreach (RegistryData::globalLayers() as $layer) {
            $type = (string) $layer[0];
            if (!isset($existing[$type])) {
                Database::run(
                    'INSERT IGNORE INTO global_pipeline_layers
                     (id, layer_type, layer_order, title, subtitle, description, default_model_id, default_fallback_model_id,
                      default_temperature, default_max_tokens, system_prompt, guidance_notes, input_description, output_description,
                      is_mandatory, is_active_globally)
                     VALUES (:id,:type,:order,:title,:subtitle,:description,:model,:fallback,:temperature,:tokens,:prompt,:guidance,:input,:output,:mandatory,:active)',
                    ['id' => Util::id('gpl'), 'type' => $type, 'order' => $layer[1], 'title' => $layer[2], 'subtitle' => $layer[3],
                     'description' => $layer[4], 'model' => $layer[5], 'fallback' => $layer[6], 'temperature' => $layer[7],
                     'tokens' => $layer[8], 'prompt' => $layer[9], 'guidance' => $layer[10], 'input' => $layer[11],
                     'output' => $layer[12], 'mandatory' => $layer[13], 'active' => $layer[14]],
                );
                continue;
            }
            if ($type !== 'final_generation') continue;
            $oldPrompt = 'You are the brand support agent. Reply in the customer language, ground in retrieved knowledge, follow policy.';
            $oldGuidance = 'Escalate on low confidence. Never invent prices.';
            $changes = [];
            if (trim((string) ($existing[$type]['system_prompt'] ?? '')) === '' || trim((string) $existing[$type]['system_prompt']) === $oldPrompt) $changes['system_prompt'] = $layer[9];
            if (trim((string) ($existing[$type]['guidance_notes'] ?? '')) === '' || trim((string) $existing[$type]['guidance_notes']) === $oldGuidance) $changes['guidance_notes'] = $layer[10];
            if ($changes) Database::update('global_pipeline_layers', $changes, 'layer_type = :l', ['l' => $type]);
        }
        self::$sharedPipelineDefaultsEnsured = true;
    }

    public static function tenantId(): string
    {
        $tenantId = \App\TenantContext::tenantId();
        if ($tenantId !== null) {
            return $tenantId;
        }

        $config = $GLOBALS['mamepilot_config'] ?? null;
        if (!$config instanceof \App\Config) {
            throw new RuntimeException('MamePilot tenant context has not been initialized.');
        }

        return 'local_' . \App\TenantContext::scopeKey((string) $config->get('DB_NAME', 'mamepilot'));
    }
}
