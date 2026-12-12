<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Core/Database.php';

$reflection = new ReflectionClass(Database::class);
$shared = $reflection->getProperty('sharedConnection');
$shared->setAccessible(true);
$shared->setValue(null, true);
$method = $reflection->getMethod('namespaceChildTables');
$method->setAccessible(true);

$sql = 'INSERT INTO usage_counters (tenant_id, period_start, conversations)
        VALUES (:t, :p, 1)
        ON DUPLICATE KEY UPDATE conversations = conversations + 1';
$normalized = $method->invoke(null, $sql);

$check = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

$check(str_contains($normalized, 'INSERT INTO ch_usage_counters'), 'Shared-database SQL must namespace the target table.');
$check(str_contains($normalized, 'ON DUPLICATE KEY UPDATE conversations = conversations + 1'), 'ON DUPLICATE KEY UPDATE must not be rewritten as a table update.');
$check(!str_contains($normalized, 'UPDATE ch_conversations'), 'The conversations column must not be mistaken for a table.');

echo "Shared database table namespace checks passed.\n";
