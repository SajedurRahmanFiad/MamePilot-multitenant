<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/backend/bootstrap.php';

use App\Auth;
use App\Config;
use App\Database;
use App\MasterDataApi;
use App\PlatformDatabase;
use App\TenantContext;

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec(
    'CREATE TABLE users (
        id TEXT PRIMARY KEY,
        name TEXT NOT NULL,
        phone TEXT NOT NULL UNIQUE,
        role TEXT NOT NULL,
        is_system INTEGER NOT NULL DEFAULT 0,
        email TEXT NULL,
        password_hash TEXT NOT NULL,
        image TEXT NULL,
        address TEXT NULL,
        birthday TEXT NULL,
        nid_passport_copy TEXT NULL,
        gender TEXT NULL,
        blood_group TEXT NULL,
        nationality TEXT NULL,
        cv TEXT NULL,
        fixed_salary REAL NULL,
        unit_amount REAL NULL,
        is_commission_based INTEGER NULL,
        unit_amount_type TEXT NULL,
        created_at TEXT NULL,
        deleted_at TEXT NULL,
        deleted_by TEXT NULL,
        updated_at TEXT NULL
    )'
);
$pdo->exec(
    'CREATE TABLE platform_administrators (
        id TEXT PRIMARY KEY,
        name TEXT NOT NULL,
        phone TEXT NOT NULL,
        email TEXT NULL,
        password_hash TEXT NOT NULL,
        status TEXT NOT NULL,
        role TEXT NOT NULL,
        deleted_at TEXT NULL
    )'
);

$localPassword = 'tenant-password';
$platformPassword = 'platform-password';
$pdo->prepare(
    'INSERT INTO users (id, name, phone, role, password_hash) VALUES (:id, :name, :phone, :role, :hash)'
)->execute([
    ':id' => 'tenant-admin',
    ':name' => 'Tenant Admin',
    ':phone' => '5550100',
    ':role' => 'Admin',
    ':hash' => password_hash($localPassword, PASSWORD_DEFAULT),
]);
$pdo->prepare(
    'INSERT INTO platform_administrators (id, name, phone, email, password_hash, status, role) VALUES (:id, :name, :phone, :email, :hash, :status, :role)'
)->execute([
    ':id' => 'platform-admin',
    ':name' => 'Platform Admin',
    ':phone' => '5550100',
    ':email' => 'platform@example.test',
    ':hash' => password_hash($platformPassword, PASSWORD_DEFAULT),
    ':status' => 'active',
    ':role' => 'super_admin',
]);

$config = new Config([
    'CENTRAL_MODE_ENABLED' => 'true',
    'APP_JWT_SECRET' => str_repeat('test-secret-', 4),
]);
$database = new Database($config);
$databasePdoProperty = new ReflectionProperty(Database::class, 'pdo');
$databasePdoProperty->setAccessible(true);
$databasePdoProperty->setValue($database, $pdo);
$platform = new PlatformDatabase($config);
$platformPdoProperty = new ReflectionProperty(PlatformDatabase::class, 'pdo');
$platformPdoProperty->setAccessible(true);
$platformPdoProperty->setValue($platform, $pdo);

TenantContext::set(['id' => 'tenant-id', 'slug' => 'demo'], ['hostname' => 'demo.example.test']);
try {
    $api = new MasterDataApi($database, new Auth($config, $database), $config, $platform);
    $tenantLogin = $api->loginUser(['phone' => '5550100', 'password' => $localPassword]);
    if (($tenantLogin['user']['id'] ?? null) !== 'tenant-admin') {
        throw new RuntimeException('Tenant credentials must authenticate the tenant Admin when a platform account shares its phone.');
    }

    $platformLogin = $api->loginUser(['phone' => '5550100', 'password' => $platformPassword]);
    if (($platformLogin['user']['role'] ?? null) !== 'Developer') {
        throw new RuntimeException('Platform credentials must still authenticate the shared Developer account.');
    }
} finally {
    TenantContext::clear();
}

echo "Tenant login collision checks passed.\n";
