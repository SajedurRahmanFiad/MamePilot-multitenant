<?php
declare(strict_types=1);

final class AgentConfigService
{
    public static function promptPipelineLayers(string $tenantId, string $layer): array { return [['guidanceNotes' => '']]; }
}
final class AgentToolExecutor
{
    public static function ensureCatalog(string $tenantId): void {}
    public static function defaultCatalog(): array
    {
        return array_map(static fn(string $name): array => ['name' => $name, 'description' => $name, 'inputSchema' => ['type' => 'object', 'properties' => []]], ['search_products', 'get_conversation_profile', 'upsert_customer']);
    }
    public static function isWriteTool(string $name): bool { return $name === 'upsert_customer'; }
}
final class Database
{
    public static function fetchOne(string $sql, array $params = []): ?array { return ['name' => $params['n'] ?? 'tool']; }
}
final class AgentRegistry
{
    public static function get(string $agentId): array { return ['settings' => []]; }
}

require_once __DIR__ . '/../src/Services/AgentPlaygroundToolAgent.php';

$definitions = new ReflectionMethod(AgentPlaygroundToolAgent::class, 'toolDefinitions');
$definitions->setAccessible(true);
$playgroundTools = $definitions->invoke(null, 'tenant', [], 'playground', true);
$inboxTools = $definitions->invoke(null, 'tenant', [], 'automatic', false);
$playgroundNames = array_column($playgroundTools, 'name');
$inboxNames = array_column($inboxTools, 'name');
$productSearch = array_values(array_filter($playgroundTools, static fn(array $tool): bool => ($tool['name'] ?? '') === 'search_products'))[0] ?? [];
if (($productSearch['parameters']['required'] ?? []) !== ['query'] || (int) ($productSearch['parameters']['properties']['query']['minLength'] ?? 0) < 1) {
    throw new RuntimeException('The Primary Agent must provide a meaningful search phrase instead of accidentally browsing the catalog.');
}
if (in_array('get_conversation_profile', $playgroundNames, true)) throw new RuntimeException('Playground advertised inbox-only profile tools.');
if (!in_array('get_conversation_profile', $inboxNames, true) || !in_array('upsert_customer', $inboxNames, true)) throw new RuntimeException('Live inbox conversations lost customer profile tools.');
if (in_array('update_conversation_profile', $playgroundNames, true) || in_array('update_conversation_profile', $inboxNames, true)) throw new RuntimeException('The retired profile update tool is still exposed.');
if (!in_array('handover_to_human', $inboxNames, true)) throw new RuntimeException('The Primary Agent must retain its live human-handoff tool.');

echo "Playground tool-context checks passed.\n";
