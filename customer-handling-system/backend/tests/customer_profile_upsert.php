<?php
declare(strict_types=1);

namespace App {
    final class Config {}
    final class CentralPlatformSettings
    {
        public function __construct(Config $config) {}
        public function get(string $key): ?array
        {
            return $key === 'customerHandlingTools'
                ? ['toolSettings' => ['upsert_customer' => ['enabled' => true, 'approvalRequirement' => 'autonomous']]]
                : null;
        }
    }
}

namespace {
    final class Database
    {
        public static array $customer = [
            'id' => 'customer-1',
            'customer_number' => 'CUS-1',
            'name' => 'Old Name',
            'phone' => '01712345678',
            'email' => '',
            'city' => '',
            'delivery_address' => '',
            'channel' => 'whatsapp',
            'language' => 'Bangla',
            'memory_notes' => '',
            'total_orders' => 0,
            'total_spent' => 0,
            'tags' => '[]',
        ];
        public static array $conversation = [
            'profile_name' => null,
            'profile_phone' => null,
            'profile_address' => null,
            'interested_products' => null,
            'profile_summary' => null,
        ];

        public static function fetchOne(string $sql, array $params = []): ?array
        {
            if (str_contains($sql, 'FROM agent_tools')) return ['name' => $params['n'] ?? 'upsert_customer'];
            if (str_contains($sql, 'JOIN customers')) {
                return self::$conversation + [
                    'customer_name' => self::$customer['name'],
                    'customer_phone' => self::$customer['phone'],
                    'customer_address' => self::$customer['delivery_address'],
                    'memory_notes' => self::$customer['memory_notes'],
                ];
            }
            if (str_contains($sql, 'FROM customers')) return self::$customer;
            return null;
        }

        public static function update(string $table, array $data, string $where, array $params = []): void
        {
            if ($table === 'customers') self::$customer = array_merge(self::$customer, $data);
            if ($table === 'conversations' && ($params['c'] ?? '') === 'conversation-1' && ($params['t'] ?? '') === 'tenant-1') {
                self::$conversation = array_merge(self::$conversation, $data);
            }
        }

        public static function decodeJson(mixed $value): mixed
        {
            if (is_array($value)) return $value;
            return is_string($value) ? (json_decode($value, true) ?: []) : [];
        }

        public static function json(mixed $value): string
        {
            return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: 'null';
        }

        public static function now(): string { return '2026-12-13 00:00:00'; }
    }

    final class MamePilotService
    {
        public static function syncCustomer(string $tenantId, string $customerId): ?string { return null; }
    }

    require_once __DIR__ . '/../src/Services/AgentToolExecutor.php';

    $saved = AgentToolExecutor::execute(
        'tenant-1',
        'conversation-1',
        'customer-1',
        'upsert_customer',
        [
            'name' => 'Updated Name',
            'phone' => '01712345678',
            'city' => 'Dhaka',
            'delivery_address' => '12 Main Road',
            'memory_notes' => 'Call after 5 PM.',
            'interested_products' => ['Nebulizer'],
        ],
        'correlation-1',
        'run-1',
        false,
        true,
    );
    if (empty($saved['ok'])) throw new RuntimeException('upsert_customer did not complete successfully.');
    if (Database::$conversation['profile_name'] !== 'Updated Name'
        || Database::$conversation['profile_phone'] !== '01712345678'
        || Database::$conversation['profile_address'] !== '12 Main Road'
        || Database::decodeJson(Database::$conversation['interested_products']) !== ['Nebulizer']
        || Database::$conversation['profile_summary'] !== 'Call after 5 PM.') {
        throw new RuntimeException('upsert_customer did not persist the conversation sidebar profile.');
    }

    $profile = AgentToolExecutor::execute(
        'tenant-1',
        'conversation-1',
        'customer-1',
        'get_conversation_profile',
        [],
        'correlation-2',
        'run-2',
        false,
        false,
    );
    if (empty($profile['ok']) || ($profile['data']['name'] ?? '') !== 'Updated Name'
        || ($profile['data']['address'] ?? '') !== '12 Main Road'
        || ($profile['data']['interested_products'] ?? []) !== ['Nebulizer']
        || ($profile['data']['profile_summary'] ?? '') !== 'Call after 5 PM.') {
        throw new RuntimeException('get_conversation_profile did not return the saved sidebar profile.');
    }

    echo "Customer profile upsert checks passed.\n";
}
