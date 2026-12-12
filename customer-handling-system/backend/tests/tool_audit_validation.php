<?php
declare(strict_types=1);

namespace App {
    final class Config
    {
    }

    final class CentralPlatformSettings
    {
        public function __construct(Config $config)
        {
        }

        public function get(string $key): ?array
        {
            return $GLOBALS['tool_audit_settings'][$key] ?? null;
        }
    }
}

namespace {
    use App\Config;

    require_once __DIR__ . '/../src/Services/AgentToolExecutor.php';

    final class Database
    {
        public static array $inserts = [];
        public static bool $profileAvailable = true;
        public static int $profileLookups = 0;

        public static function fetchOne(string $sql, array $params = []): ?array
        {
            if (str_contains($sql, 'JOIN customers')) {
                self::$profileLookups++;
                if (!self::$profileAvailable) return null;
                return ['profile_name' => '', 'profile_phone' => '', 'profile_address' => '', 'interested_products' => null, 'profile_summary' => '', 'customer_name' => '', 'customer_phone' => '', 'customer_address' => '', 'memory_notes' => ''];
            }
            if (str_contains($sql, 'FROM agent_tools')) return ['name' => $params['n'] ?? 'place_order'];
            return null;
        }

        public static function decodeJson(mixed $value): mixed
        {
            return null;
        }

        public static function insert(string $table, array $row): void
        {
            self::$inserts[] = ['table' => $table, 'row' => $row];
        }

        public static function json(mixed $value): string
        {
            return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: 'null';
        }

        public static function scalar(string $sql, array $params = []): mixed
        {
            return null;
        }
    }

    final class Util
    {
        public static function id(string $prefix): string
        {
            return $prefix . '-test';
        }

        public static function mask(string $value, int $visible = 4): string
        {
            return 'masked';
        }
    }

    $GLOBALS['mamepilot_config'] = new Config();
    $GLOBALS['tool_audit_settings'] = ['customerHandlingTools' => [
        'toolSettings' => ['place_order' => ['enabled' => true, 'approvalRequirement' => 'autonomous']],
    ]];

    $rejected = false;
    try {
        AgentToolExecutor::execute(
            'tenant-1', 'conversation-1', 'customer-1', 'place_order',
            ['phone' => 'not-a-phone', 'items' => [['product_id' => 'p-1', 'quantity' => 1]]],
            'corr-1', 'run-1', true, true,
        );
    } catch (InvalidArgumentException $error) {
        $rejected = str_contains($error->getMessage(), 'phone must be a valid Bangladesh mobile number');
    }
    if (!$rejected) throw new RuntimeException('Invalid place_order input was not rejected before execution.');

    $auditRows = array_values(array_filter(Database::$inserts, static fn(array $insert): bool => $insert['table'] === 'tool_audit_logs'));
    if (count($auditRows) !== 1) throw new RuntimeException('Rejected tool input was not recorded in the tool audit log.');
    $row = $auditRows[0]['row'];
    if (($row['tool_name'] ?? '') !== 'place_order') throw new RuntimeException('The rejected tool audit row has the wrong tool.');
    if (($row['auth_decision'] ?? '') !== 'blocked_by_guardrail') throw new RuntimeException('The rejected tool audit row was not marked as a guardrail block.');
    if (($row['execution_status'] ?? '') !== 'failed') throw new RuntimeException('The rejected tool audit row was not marked as failed.');
    if (!str_contains((string) ($row['guardrail_reason'] ?? ''), 'Input validation')) throw new RuntimeException('The rejected tool audit row omitted the validation guardrail reason.');
    if (!str_contains((string) ($row['result_summary'] ?? ''), 'valid Bangladesh mobile number')) throw new RuntimeException('The rejected tool audit row omitted the validation error summary.');
    $payload = json_decode((string) ($row['input_payload'] ?? '{}'), true);
    if (!is_array($payload) || ($payload['phone'] ?? '') !== '[phone redacted]') {
        throw new RuntimeException('The rejected tool audit row exposed the rejected phone value.');
    }

    Database::$profileAvailable = false;
    $lookupsBefore = Database::$profileLookups;
    $suppliedDetailsRejected = false;
    try {
        AgentToolExecutor::execute(
            'tenant-1', 'conversation-1', 'customer-1', 'place_order',
            ['name' => 'Test Customer', 'phone' => 'not-a-phone', 'delivery_address' => 'Dhaka', 'items' => [['product_id' => 'p-1', 'quantity' => 1]]],
            'corr-2', 'run-2', true, true,
        );
    } catch (InvalidArgumentException $error) {
        $suppliedDetailsRejected = str_contains($error->getMessage(), 'phone must be a valid Bangladesh mobile number');
    }
    if (!$suppliedDetailsRejected) throw new RuntimeException('place_order must validate supplied details even when the conversation profile is unavailable.');
    if (Database::$profileLookups !== $lookupsBefore) throw new RuntimeException('place_order must not require the conversation profile when all customer details were supplied.');

    $suppliedDetailsRejected = false;
    try {
        AgentToolExecutor::execute(
            'tenant-1', 'conversation-1', 'customer-1', 'place_order',
            ['phone' => 'not-a-phone', 'items' => [['product_id' => 'p-1', 'quantity' => 1]]],
            'corr-3', 'run-3', true, true,
        );
    } catch (InvalidArgumentException $error) {
        $suppliedDetailsRejected = str_contains($error->getMessage(), 'phone must be a valid Bangladesh mobile number');
    }
    if (!$suppliedDetailsRejected) throw new RuntimeException('An unavailable conversation profile must not block place_order input validation.');

    echo "Tool-audit validation checks passed.\n";
}
