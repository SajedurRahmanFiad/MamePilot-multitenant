<?php

declare(strict_types=1);

use App\Config;
use App\PlatformDatabase;

require_once dirname(__DIR__) . '/bootstrap.php';

$config = Config::load(dirname(__DIR__, 2));
$name = getOption('--name', 'Platform Administrator');
$email = strtolower(trim((string) getOption('--email', '')));
$phone = trim((string) getOption('--phone', ''));
$password = (string) getOption('--password', getenv('MAMEPILOT_PLATFORM_ADMIN_PASSWORD') ?: '');

try {
    $server = new PDO(
        sprintf(
            'mysql:host=%s;port=%s;charset=utf8mb4',
            $config->get('CENTRAL_DB_HOST', $config->get('DB_HOST', '127.0.0.1')),
            $config->get('CENTRAL_DB_PORT', $config->get('DB_PORT', '3306'))
        ),
        $config->get('CENTRAL_DB_USER', $config->get('DB_USER', 'root')) ?? 'root',
        $config->get('CENTRAL_DB_PASS', $config->get('DB_PASS', '')) ?? '',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    $centralName = (string) $config->get('CENTRAL_DB_NAME', 'mamepilot_platform');
    if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $centralName)) throw new RuntimeException('Invalid central database name.');
    $server->exec("CREATE DATABASE IF NOT EXISTS `{$centralName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

    $platform = new PlatformDatabase($config);
    $sql = file_get_contents(dirname(__DIR__, 2) . '/deploy/central-platform-schema.sql');
    if (!is_string($sql)) throw new RuntimeException('Central platform schema could not be read.');
    foreach (splitStatements($sql) as $statement) {
        if (trim($statement) !== '') $platform->connect()->exec($statement);
    }

    $platformPhoneIndex = $platform->fetchOne(
        'SELECT INDEX_NAME FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name AND INDEX_NAME = :index_name LIMIT 1',
        [':table_name' => 'platform_administrators', ':index_name' => 'uq_platform_admin_phone']
    );
    if ($platformPhoneIndex === null) $platform->connect()->exec('ALTER TABLE platform_administrators ADD UNIQUE INDEX uq_platform_admin_phone (phone)');

    // A phone number identifies an owner contact, not a tenant. The same
    // business owner may legitimately administer multiple isolated tenants.
    // Remove the legacy global uniqueness constraint without changing rows.
    $legacyOwnerPhoneIndex = $platform->fetchOne(
        'SELECT INDEX_NAME FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name AND INDEX_NAME = :index_name
         LIMIT 1',
        [':table_name' => 'tenants', ':index_name' => 'uq_tenants_owner_phone']
    );
    if ($legacyOwnerPhoneIndex !== null) {
        $platform->connect()->exec('ALTER TABLE tenants DROP INDEX uq_tenants_owner_phone');
        echo "Removed legacy unique constraint on tenant owner phone numbers.\n";
    }

    $platform->connect()->exec('ALTER TABLE tenants MODIFY owner_name VARCHAR(255) NULL, MODIFY owner_email VARCHAR(255) NULL, MODIFY owner_phone VARCHAR(64) NULL');

    if ($phone !== '' || $password !== '') {
        if (!preg_match('/^[0-9+() -]{7,32}$/', $phone)) throw new RuntimeException('--phone must be a valid phone number.');
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('--email must be a valid email address when supplied.');
        if (strlen($password) < 12) throw new RuntimeException('--password must contain at least 12 characters.');
        $id = bin2hex(random_bytes(16));
        $platform->execute(
            'INSERT INTO platform_administrators (id, name, email, phone, password_hash, role, status)
             VALUES (:id, :name, :email, :phone, :password_hash, :role, :status)
             ON DUPLICATE KEY UPDATE name = VALUES(name), email = VALUES(email), phone = VALUES(phone), password_hash = VALUES(password_hash), status = VALUES(status), updated_at = UTC_TIMESTAMP()',
            [
                ':id' => $id,
                ':name' => $name,
                ':email' => $email !== '' ? $email : null,
                ':phone' => $phone,
                ':password_hash' => password_hash($password, PASSWORD_DEFAULT),
                ':role' => 'super_admin',
                ':status' => 'active',
            ]
        );
        echo "Platform administrator created for phone: {$phone}\n";
    }

    $planCount = (int) ($platform->fetchOne('SELECT COUNT(*) AS count FROM subscription_plans')['count'] ?? 0);
    if ($planCount === 0) {
        $platform->execute(
            "INSERT INTO subscription_plans (id, plan_key, name, billing_cycle, monthly_price, yearly_price, features_json, status)
             VALUES
             (:p1, 'pilot', 'Pilot', 'monthly', 599, 6800, '[]', 'active'),
             (:p2, 'captain', 'Captain', 'monthly', 999, 11500, '[]', 'active'),
             (:p3, 'autopilot', 'Autopilot', 'monthly', 1799, 20800, '[]', 'active')",
            [
                ':p1' => bin2hex(random_bytes(16)),
                ':p2' => bin2hex(random_bytes(16)),
                ':p3' => bin2hex(random_bytes(16)),
            ]
        );
    }

    $roleDefinitions = [
        'super_admin' => 'Super Administrator',
        'operations_admin' => 'Operations Administrator',
        'billing_admin' => 'Billing Administrator',
        'support_admin' => 'Technical Support',
        'infrastructure_admin' => 'Infrastructure Administrator',
        'integration_admin' => 'Integration Administrator',
        'read_only_auditor' => 'Read-only Auditor',
    ];
    foreach ($roleDefinitions as $roleKey => $roleName) {
        $roleId = 'role-' . $roleKey;
        $platform->execute(
            'INSERT INTO platform_roles (id, role_key, name, is_system)
             VALUES (:id, :key, :name, 1)
             ON DUPLICATE KEY UPDATE name = VALUES(name), updated_at = UTC_TIMESTAMP()',
            [':id' => $roleId, ':key' => $roleKey, ':name' => $roleName]
        );
    }

    $permissions = [
        'tenants.view', 'tenants.create', 'tenants.update', 'tenants.suspend', 'tenants.delete',
        'tenants.impersonate', 'domains.manage', 'subscriptions.manage', 'payments.record',
        'integrations.manage', 'backups.create', 'backups.restore', 'migrations.execute',
        'platform.settings.manage', 'administrators.manage', 'audit_logs.view',
    ];
    foreach ($permissions as $permissionKey) {
        $platform->execute(
            'INSERT INTO platform_permissions (id, permission_key, name)
             VALUES (:id, :key, :name)
             ON DUPLICATE KEY UPDATE name = VALUES(name)',
            [':id' => 'perm-' . str_replace('.', '-', $permissionKey), ':key' => $permissionKey, ':name' => ucwords(str_replace(['.', '_'], [' ', ' '], $permissionKey))]
        );
    }

    $rolePermissions = [
        'operations_admin' => ['tenants.view', 'tenants.create', 'tenants.update', 'tenants.suspend', 'domains.manage'],
        'billing_admin' => ['tenants.view', 'subscriptions.manage', 'payments.record'],
        'support_admin' => ['tenants.view', 'tenants.update', 'audit_logs.view'],
        'infrastructure_admin' => ['tenants.view', 'backups.create', 'backups.restore', 'migrations.execute'],
        'integration_admin' => ['tenants.view', 'integrations.manage'],
        'read_only_auditor' => ['tenants.view', 'audit_logs.view'],
    ];
    foreach ($rolePermissions as $roleKey => $rolePermissionKeys) {
        foreach ($rolePermissionKeys as $permissionKey) {
            $platform->execute(
                'INSERT IGNORE INTO platform_role_permissions (role_id, permission_id)
                 VALUES (:role_id, :permission_id)',
                [
                    ':role_id' => 'role-' . $roleKey,
                    ':permission_id' => 'perm-' . str_replace('.', '-', $permissionKey),
                ]
            );
        }
    }

    echo "Central platform database installed: {$centralName}\n";
    exit(0);
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage() . PHP_EOL);
    exit(1);
}

function getOption(string $name, ?string $default = null): ?string
{
    global $argv;
    foreach ($argv as $index => $arg) {
        if ($arg === $name && isset($argv[$index + 1])) return $argv[$index + 1];
        if (str_starts_with($arg, $name . '=')) return substr($arg, strlen($name) + 1);
    }
    return $default;
}

function splitStatements(string $sql): array
{
    $sql = preg_replace('/^\xEF\xBB\xBF/', '', $sql) ?? $sql;
    $parts = explode(';', $sql);
    $statements = [];
    foreach ($parts as $part) {
        $statement = trim($part);
        if ($statement !== '') $statements[] = $statement;
    }
    return $statements;
}
