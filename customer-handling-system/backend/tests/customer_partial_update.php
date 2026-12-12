<?php
declare(strict_types=1);

final class Database
{
    public static array $updates = [];
    public static int $fetchCount = 0;

    public static function fetchOne(string $query, array $params = []): ?array
    {
        self::$fetchCount++;
        if (self::$fetchCount === 1) {
            return [
                'id' => 'customer-1',
                'tenant_id' => 'tenant-1',
                'customer_number' => 'CUS-001',
                'name' => 'Existing Name',
                'phone' => '01712345678',
                'email' => null,
                'city' => 'Dhaka',
                'delivery_address' => 'Existing Address',
                'channel' => 'messenger',
                'language' => 'Bangla',
                'memory_notes' => null,
                'tags' => null,
            ];
        }
        return [
            'id' => 'customer-1',
            'customer_number' => 'CUS-001',
            'name' => 'Existing Name',
            'phone' => '01712345678',
            'email' => null,
            'city' => 'Dhaka',
            'delivery_address' => 'Existing Address',
            'channel' => 'messenger',
            'language' => 'Bangla',
            'memory_notes' => null,
            'total_orders' => 0,
            'total_spent' => 0,
            'tags' => null,
        ];
    }

    public static function fetchAll(string $query, array $params = []): array
    {
        return [];
    }

    public static function update(string $table, array $values, string $where, array $params = []): void
    {
        self::$updates = $values;
    }

    public static function decodeJson(?string $raw): mixed
    {
        return $raw === null ? null : json_decode($raw, true);
    }

    public static function now(): string
    {
        return '2026-12-11 12:00:00';
    }
}

final class MamePilotService
{
    public static function syncCustomer(string $tenantId, string $customerId): ?string
    {
        return 'mamepilot-customer-1';
    }
}

final class Util
{
    public static function id(string $prefix): string
    {
        return $prefix . '-test';
    }
}

require_once __DIR__ . '/../src/Services/AgentToolExecutor.php';

$method = new ReflectionMethod(AgentToolExecutor::class, 'upsertCustomer');
$method->setAccessible(true);
$result = $method->invoke(null, 'tenant-1', ['phone' => '01712345678'], false, true);

if (($result['customer_id'] ?? '') !== 'customer-1') throw new RuntimeException('Phone-only customer lookup did not reuse the existing customer.');
if (array_intersect(['name', 'delivery_address', 'channel', 'email', 'city', 'language', 'memory_notes'], array_keys(Database::$updates)) !== []) {
    throw new RuntimeException('Phone-only input changed a field that was not provided.');
}
if (!array_key_exists('phone', Database::$updates) || !array_key_exists('last_active_at', Database::$updates)) {
    throw new RuntimeException('The supplied phone and activity timestamp were not updated.');
}

echo "Customer partial-update contract passed.\n";
