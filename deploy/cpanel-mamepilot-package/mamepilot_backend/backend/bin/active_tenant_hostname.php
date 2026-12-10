<?php

declare(strict_types=1);

use App\Config;
use App\PlatformDatabase;

require_once dirname(__DIR__) . '/bootstrap.php';

$config = Config::load(dirname(__DIR__, 2));
$platform = new PlatformDatabase($config);
$tenant = $platform->fetchOne(
    "SELECT d.hostname
     FROM tenants t
     JOIN tenant_domains d ON d.tenant_id = t.id AND d.status = 'active'
     WHERE t.deleted_at IS NULL AND t.status = 'active'
     ORDER BY d.is_primary DESC, t.slug ASC
     LIMIT 1"
);

$hostname = trim((string) ($tenant['hostname'] ?? ''));
if ($hostname === '' || preg_match('/^[A-Za-z0-9.-]+$/', $hostname) !== 1) {
    fwrite(STDERR, "No valid active tenant hostname is available.\n");
    exit(1);
}

echo $hostname, PHP_EOL;
