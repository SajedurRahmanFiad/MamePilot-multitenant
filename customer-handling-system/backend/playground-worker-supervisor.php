<?php
declare(strict_types=1);

/**
 * Keeps one Playground worker attached to each active, fully provisioned tenant.
 * Tenant creation needs no privileged systemd call: this supervisor discovers
 * newly activated tenants and starts their workers on its next refresh.
 */

use App\Config;
use App\PlatformDatabase;

$projectRoot = dirname(__DIR__, 2);
require_once $projectRoot . '/backend/bootstrap.php';
$config = Config::load($projectRoot);
$platform = new PlatformDatabase($config);
$workerPath = __DIR__ . '/worker.php';
$phpBinary = PHP_BINARY;
$children = [];
$refreshSeconds = max(5, (int) ($argv[1] ?? 15));

if (!function_exists('proc_open')) {
    fwrite(STDERR, "PHP proc_open is required for Playground worker supervision.\n");
    exit(1);
}

$log = static function (string $message): void {
    echo '[' . gmdate('c') . '] ' . $message . PHP_EOL;
};

while (true) {
    try {
        $tenants = $platform->fetchAll(
            "SELECT t.id AS tenant_id, d.hostname
             FROM tenants t
             JOIN tenant_domains d ON d.tenant_id = t.id AND d.status = 'active'
             JOIN tenant_infrastructure i ON i.tenant_id = t.id
             WHERE t.deleted_at IS NULL AND t.status = 'active'
               AND t.provisioning_status = 'completed'
             ORDER BY d.is_primary DESC, d.created_at ASC"
        );
    } catch (Throwable $exception) {
        $log('Tenant discovery failed: ' . $exception->getMessage());
        sleep($refreshSeconds);
        continue;
    }

    $desired = [];
    foreach ($tenants as $tenant) {
        $tenantId = trim((string) ($tenant['tenant_id'] ?? ''));
        $hostname = strtolower(trim((string) ($tenant['hostname'] ?? '')));
        if ($tenantId === '' || preg_match('/^[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/', $hostname) !== 1) continue;
        $desired[$tenantId] ??= $hostname;
    }

    foreach ($children as $tenantId => $child) {
        if (!isset($desired[$tenantId]) || $desired[$tenantId] !== $child['hostname']) {
            proc_terminate($child['process']);
            proc_close($child['process']);
            unset($children[$tenantId]);
            $log("Stopped Playground worker for tenant {$tenantId}.");
        }
    }

    foreach ($desired as $tenantId => $hostname) {
        if (isset($children[$tenantId])) continue;
        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', 'php://stdout', 'a'],
            2 => ['file', 'php://stderr', 'a'],
        ];
        $process = proc_open(
            [$phpBinary, $workerPath, '--playground', '--daemon', '--tenant-host=' . $hostname],
            $descriptors,
            $pipes,
            $projectRoot,
            null,
            ['bypass_shell' => true]
        );
        if (!is_resource($process)) {
            $log("Could not start Playground worker for tenant {$tenantId}.");
            continue;
        }
        $children[$tenantId] = ['hostname' => $hostname, 'process' => $process];
        $log("Started Playground worker for tenant {$tenantId} ({$hostname}).");
    }

    foreach ($children as $tenantId => $child) {
        $status = proc_get_status($child['process']);
        if (!$status['running']) {
            proc_close($child['process']);
            unset($children[$tenantId]);
            $log("Playground worker for tenant {$tenantId} exited; it will be restarted.");
        }
    }

    sleep($refreshSeconds);
}
