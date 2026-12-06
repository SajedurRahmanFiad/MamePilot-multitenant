<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/backend/bootstrap.php';

use App\Config;
use App\Database;
use App\TenantOnboardingPolicy;

$pdo = new PDO('sqlite::memory:');
$pdo->exec(
    'CREATE TABLE users (
        id TEXT PRIMARY KEY,
        role TEXT NOT NULL,
        is_system INTEGER NOT NULL DEFAULT 0,
        deleted_at TEXT NULL
    )'
);
$pdo->exec(
    "INSERT INTO users (id, role, is_system, deleted_at) VALUES
     ('employee', 'Employee', 0, NULL),
     ('system-admin', 'Admin', 1, NULL),
     ('deleted-admin', 'Admin', 0, '2026-01-01 00:00:00')"
);

$database = new Database(new Config([]));
$pdoProperty = new ReflectionProperty(Database::class, 'pdo');
$pdoProperty->setAccessible(true);
$pdoProperty->setValue($database, $pdo);

if (!TenantOnboardingPolicy::setupRequired($database)) {
    throw new RuntimeException('Employees, system users, and soft-deleted admins must not block first-admin onboarding.');
}

$pdo->exec("INSERT INTO users (id, role, is_system, deleted_at) VALUES ('admin', 'Admin', 0, NULL)");
if (TenantOnboardingPolicy::setupRequired($database)) {
    throw new RuntimeException('An active tenant Admin must complete first-admin onboarding.');
}

$pdo->exec("UPDATE users SET deleted_at = '2026-01-02 00:00:00' WHERE id = 'admin'");
if (!TenantOnboardingPolicy::setupRequired($database)) {
    throw new RuntimeException('A soft-deleted tenant Admin must not block first-admin onboarding.');
}

echo "Tenant onboarding eligibility checks passed.\n";
