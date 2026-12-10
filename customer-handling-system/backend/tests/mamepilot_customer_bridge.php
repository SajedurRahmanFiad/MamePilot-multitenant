<?php
declare(strict_types=1);

namespace App {
    final class Database
    {
        public function fetchAll(string $sql, array $params = []): array
        {
            if (str_contains($sql, 'FROM customers c')) {
                return [[
                    'id' => 'mamepilot-customer-1',
                    'mamepilot_customer_id' => 'mamepilot-customer-1',
                    'customer_number' => '',
                    'name' => 'Alice Main',
                    'phone' => '8801712345678',
                    'email' => '',
                    'city' => '',
                    'address' => 'Dhaka',
                ]];
            }
            if (str_contains($sql, 'FROM ch_customers ch')) {
                return [[
                    'id' => 'local-customer-1',
                    'mamepilot_customer_id' => '',
                    'customer_number' => 'CUS-001',
                    'name' => 'Alice Local',
                    'phone' => '8801711111111',
                    'email' => '',
                    'city' => '',
                    'address' => 'Chattogram',
                ]];
            }
            return [];
        }

        public function fetchOne(string $sql, array $params = []): ?array
        {
            if (str_contains($sql, 'FROM customers WHERE id = :id')) {
                return [
                    'id' => 'mamepilot-customer-1',
                    'name' => 'Alice Main',
                    'phone' => '+880 1712345678',
                    'address' => 'Dhaka',
                ];
            }
            return null;
        }
    }
}

namespace {
    require_once __DIR__ . '/../src/Services/MamePilotService.php';

    final class MamePilotTenantContext
    {
        public static function tenantId(): string
        {
            return 'tenant-one';
        }
    }

    final class Database
    {
        public static array $customers = [];
        public static array $links = [];
        public static int $insertCount = 0;

        public static function fetchAll(string $sql, array $params = []): array
        {
            return [];
        }

        public static function fetchOne(string $sql, array $params = []): ?array
        {
            if (str_contains($sql, 'FROM mamepilot_record_links')) {
                $localId = self::$links[(string) ($params['external_id'] ?? '')] ?? null;
                return $localId === null ? null : ['local_id' => $localId];
            }
            if (str_contains($sql, 'external_id = :external_id')) {
                foreach (self::$customers as $customer) {
                    if ($customer['external_id'] === ($params['external_id'] ?? null)) return ['id' => $customer['id']];
                }
                return null;
            }
            if (str_contains($sql, 'FROM customers WHERE tenant_id = :tenant_id AND id = :id')) {
                $customer = self::$customers[(string) ($params['id'] ?? '')] ?? null;
                return $customer === null ? null : ['id' => $customer['id']];
            }
            return null;
        }

        public static function insert(string $table, array $values): void
        {
            self::$customers[(string) $values['id']] = $values;
            self::$insertCount++;
        }

        public static function update(string $table, array $values, string $where, array $params = []): void
        {
            $id = (string) ($params['id'] ?? '');
            if (isset(self::$customers[$id])) self::$customers[$id] = array_merge(self::$customers[$id], $values);
        }

        public static function run(string $sql, array $params = []): void
        {
            if (str_contains($sql, 'INSERT INTO mamepilot_record_links')) {
                self::$links[(string) $params['root_id']] = (string) $params['local_id'];
            }
        }

        public static function transaction(callable $callback): mixed
        {
            return $callback();
        }

        public static function now(): string
        {
            return '2026-12-10 12:00:00';
        }
    }

    final class Util
    {
        public static function id(string $prefix): string
        {
            return $prefix . '_bridge_test';
        }
    }

    $GLOBALS['mamepilot_database'] = new \App\Database();
    $candidates = MamePilotService::searchCustomerCandidates('tenant-one', 'Alice');
    if (count($candidates) !== 2) throw new RuntimeException('Customer search did not include both MamePilot and unlinked tenant records.');
    if (($candidates[0]['id'] ?? '') !== 'mamepilot-customer-1') throw new RuntimeException('Customer search did not return the MamePilot customer ID.');
    if (($candidates[1]['id'] ?? '') !== 'local-customer-1') throw new RuntimeException('Customer search did not preserve an unlinked tenant customer.');

    $localId = MamePilotService::ensureLocalCustomer('tenant-one', 'mamepilot-customer-1');
    if ($localId !== 'cus_bridge_test') throw new RuntimeException('A MamePilot customer was not mirrored into the tenant workspace.');
    $customer = Database::$customers[$localId] ?? [];
    if (($customer['phone'] ?? '') !== '8801712345678' || ($customer['delivery_address'] ?? '') !== 'Dhaka') {
        throw new RuntimeException('The tenant customer mirror did not normalize core MamePilot fields.');
    }
    if (Database::$insertCount !== 1) throw new RuntimeException('The tenant customer mirror was inserted an unexpected number of times.');

    $sameLocalId = MamePilotService::ensureLocalCustomer('tenant-one', 'mamepilot-customer-1');
    if ($sameLocalId !== $localId || Database::$insertCount !== 1) throw new RuntimeException('Repeated customer resolution created a duplicate tenant customer.');

    echo "MamePilot customer search and order-link checks passed.\n";
}
