<?php

declare(strict_types=1);

use App\Config;
use App\Database;
use App\PlatformDatabase;
use App\SchemaManager;
use App\TenantResolver;

require_once dirname(__DIR__) . '/bootstrap.php';

$root = dirname(__DIR__, 2);
$schemaPath = $root . '/backend/database/schema-only.sql';
if (!is_file($schemaPath)) {
    fwrite(STDERR, "Tenant schema upgrade file not found: {$schemaPath}\n");
    exit(2);
}

$config = Config::load($root);
$platform = new PlatformDatabase($config);
$resolver = new TenantResolver($config, $platform);
$tenants = $platform->fetchAll(
    "SELECT t.slug, d.hostname
     FROM tenants t
     JOIN tenant_domains d ON d.tenant_id = t.id AND d.status = 'active'
     JOIN tenant_infrastructure i ON i.tenant_id = t.id
     WHERE t.deleted_at IS NULL AND t.status = 'active'
     ORDER BY t.slug, d.is_primary DESC"
);

$failures = 0;
foreach ($tenants as $tenant) {
    $slug = (string) ($tenant['slug'] ?? '');
    $hostname = (string) ($tenant['hostname'] ?? '');
    try {
        $resolved = $resolver->resolveForHostname($hostname);
        if (!is_array($resolved)) {
            throw new RuntimeException('Active tenant domain could not be resolved.');
        }

        $database = new Database($config);
        $database->useTenantConnection([
            'host' => (string) $resolved['infrastructure']['host'],
            'port' => (int) $resolved['infrastructure']['port'],
            'database' => (string) $resolved['infrastructure']['database_name'],
            'username' => (string) $resolved['infrastructure']['database_username'],
            'password' => (string) $resolved['infrastructure']['password'],
        ]);
        (new SchemaManager($config, $database))->runSqlFile($schemaPath, false);
        echo $slug . ': applied schema-only.sql' . PHP_EOL;
    } catch (Throwable $exception) {
        $failures++;
        fwrite(STDERR, $slug . ': schema update failed - ' . $exception->getMessage() . PHP_EOL);
    }
}

if ($tenants === []) {
    echo "No active tenants with databases were found.\n";
}

exit($failures === 0 ? 0 : 1);
