<?php
declare(strict_types=1);
require getcwd() . '/backend/bootstrap.php';
$config = App\Config::load(getcwd());
$platform = new App\PlatformDatabase($config);
$rows = $platform->fetchAll(
    "SELECT t.slug, d.hostname FROM tenants t
     JOIN tenant_domains d ON d.tenant_id = t.id AND d.status = 'active'
     WHERE t.deleted_at IS NULL AND t.status = 'active'
     ORDER BY d.is_primary DESC, t.slug LIMIT 20"
);
foreach ($rows as $row) echo $row['slug'] . ':' . $row['hostname'] . PHP_EOL;
