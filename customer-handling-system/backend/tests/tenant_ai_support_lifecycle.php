<?php
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/backend/bootstrap.php';

$config = App\Config::load(dirname(__DIR__, 3));
$platform = new App\PlatformDatabase($config);
$database = new App\Database($config);
$service = new App\TenantProvisioningService($config, $platform, $database);

$suffix = substr(hash('sha256', 'ai-support-lifecycle'), 0, 8);
$mainDatabase = 'mp_lifecycle_' . $suffix;
$mainUser = 'mp_lifecycle_' . $suffix;
$aiDatabase = 'mp_lifecycle_' . $suffix . '_ai_support';
$aiUser = 'ai_lifecycle_' . $suffix;

try {
    $method = new ReflectionMethod(App\TenantProvisioningService::class, 'createDatabase');
    $method->setAccessible(true);
    $connection = $method->invoke(
        $service,
        $mainDatabase,
        $mainUser,
        'test-password',
        $aiDatabase,
        $aiUser,
        'test-password',
        false,
    );

    if (($connection['database'] ?? '') !== $mainDatabase || ($connection['aiSupportDatabase'] ?? '') !== $aiDatabase) {
        throw new RuntimeException('The provisioning helper did not return both temporary database names.');
    }
} finally {
    $service->deleteDatabases([
        'database_name' => $mainDatabase,
        'database_username' => $mainUser,
        'ai_support_database_name' => $aiDatabase,
        'ai_support_database_username' => $aiUser,
    ]);
}

echo "Tenant AI support database lifecycle check passed.\n";
