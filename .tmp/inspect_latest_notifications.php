<?php
require __DIR__ . '/../backend/bootstrap.php';
$config = App\Config::load(dirname(__DIR__));
$db = new App\PlatformDatabase($config);
$notifications = $db->fetchAll('SELECT id, subject, target_roles, target_deployments, deployment_scope, starts_at, ends_at, is_active, created_at FROM legacy_notifications ORDER BY created_at DESC LIMIT 5');
foreach ($notifications as &$row) {
    $row['target_roles'] = json_decode((string) $row['target_roles'], true);
    $row['target_deployments'] = json_decode((string) $row['target_deployments'], true);
}
unset($row);
$tenants = $db->fetchAll("SELECT * FROM tenants WHERE LOWER(name) LIKE '%cymbah%' OR LOWER(slug) LIKE '%cymbah%'");
$domain = $db->fetchOne("SELECT hostname FROM tenant_domains WHERE tenant_id = :id AND status = 'active' ORDER BY is_primary DESC LIMIT 1", [':id' => $tenants[0]['id']]);
$tenantSnapshot = null;
if ($domain !== null) {
    $resolved = (new App\TenantResolver($config, $db))->resolveForHostname((string) $domain['hostname']);
    if ($resolved !== null) {
        App\TenantContext::set($resolved['tenant'], $resolved['domain']);
        $tenantDb = new App\Database($config);
        $tenantDb->useTenantConnection([
            'host' => $resolved['infrastructure']['host'],
            'port' => $resolved['infrastructure']['port'],
            'database' => $resolved['infrastructure']['database_name'],
            'username' => $resolved['infrastructure']['database_username'],
            'password' => $resolved['infrastructure']['password'],
        ]);
        $users = $tenantDb->fetchAll("SELECT id, name, role FROM users ORDER BY created_at LIMIT 20");
        $local = $tenantDb->fetchAll("SELECT id, subject, target_roles, system_key, created_at FROM notifications WHERE subject IN ('Hii', 'Test') ORDER BY created_at DESC");
        $centralRows = (new App\PlatformDatabase($config))->fetchAll(
            'SELECT n.id, n.subject, n.target_roles, n.target_deployments, n.deployment_scope, n.is_active,
                    (n.target_roles LIKE :target_role_check) AS role_match
             FROM legacy_notifications n
             WHERE (n.target_roles LIKE :target_role_0)
               AND n.is_active = 1
               AND (n.starts_at IS NULL OR n.starts_at <= UTC_TIMESTAMP())
               AND (n.ends_at IS NULL OR n.ends_at >= UTC_TIMESTAMP())
             ORDER BY n.created_at DESC LIMIT 20',
            [':target_role_check' => '%"Admin"%', ':target_role_0' => '%"Admin"%']
        );
        $exactCentralRows = (new App\PlatformDatabase($config))->fetchAll(
            'SELECT n.id, n.subject, n.target_roles, n.target_deployments, n.deployment_scope,
                    IFNULL(r.is_read, 0) AS is_read, r.read_at
             FROM legacy_notifications n
             LEFT JOIN platform_administrators a ON a.id = n.created_by
             LEFT JOIN legacy_notification_receipts r ON r.notification_id = n.id
               AND r.tenant_slug = :tenant_slug AND r.user_id = :receipt_user_id
             WHERE n.target_roles LIKE :target_role_0 AND n.is_active = 1
               AND (n.starts_at IS NULL OR n.starts_at <= UTC_TIMESTAMP())
               AND (n.ends_at IS NULL OR n.ends_at >= UTC_TIMESTAMP())
             ORDER BY COALESCE(n.updated_at, n.starts_at, n.created_at) DESC, n.id DESC LIMIT 500',
            [
                ':tenant_slug' => 'cymbah',
                ':receipt_user_id' => hash('sha256', 'cymbah' . "\0" . (string) $users[0]['id']),
                ':target_role_0' => '%"Admin"%',
            ]
        );
        $tenantSnapshot = [
            'domain' => $domain['hostname'], 'central_mode_enabled' => filter_var($config->get('CENTRAL_MODE_ENABLED', 'false'), FILTER_VALIDATE_BOOLEAN),
            'users' => $users, 'local_notifications' => $local, 'central_role_matches' => $centralRows,
            'exact_central_feed' => $exactCentralRows,
        ];
    }
}
foreach ($tenants as &$tenant) {
    foreach (array_keys($tenant) as $key) {
        if (preg_match('/pass|secret|token|key/i', $key)) unset($tenant[$key]);
    }
}
unset($tenant);
echo json_encode(['notifications' => $notifications, 'tenants' => $tenants, 'tenant_snapshot' => $tenantSnapshot], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
