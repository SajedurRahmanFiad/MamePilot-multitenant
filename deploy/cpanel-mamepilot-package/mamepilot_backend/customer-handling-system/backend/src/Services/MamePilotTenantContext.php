<?php
declare(strict_types=1);

final class MamePilotTenantContext
{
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
        Database::useSharedConnection($database->connect());

        $GLOBALS['mamepilot_config'] = $config;
        $GLOBALS['mamepilot_database'] = $database;
        $GLOBALS['mamepilot_auth'] = new \App\Auth($config, $database);

        $tenantId = self::tenantId();
        $tenant = \App\TenantContext::tenant() ?? [];
        $company = $database->fetchOne('SELECT name FROM company_settings ORDER BY updated_at DESC LIMIT 1');
        $name = trim((string) ($tenant['business_name'] ?? $tenant['name'] ?? $company['name'] ?? 'MamePilot workspace'));
        $status = strtolower(trim((string) ($tenant['status'] ?? 'active'))) === 'suspended' ? 'suspended' : 'active';
        Database::run(
            'INSERT INTO tenants (id, business_name, status, currency_code, timezone)
             VALUES (:id, :name, :status, :currency, :timezone)
             ON DUPLICATE KEY UPDATE business_name = VALUES(business_name), status = VALUES(status),
                 currency_code = VALUES(currency_code), timezone = VALUES(timezone)',
            [
                'id' => $tenantId,
                'name' => $name,
                'status' => $status,
                'currency' => strtoupper(trim((string) ($tenant['currency_code'] ?? 'BDT'))) ?: 'BDT',
                'timezone' => trim((string) ($tenant['timezone'] ?? 'Asia/Dhaka')) ?: 'Asia/Dhaka',
            ]
        );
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
