<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Services/AgentTrace.php';
require_once __DIR__ . '/../src/Services/AgentPlaygroundToolAgent.php';

$provider = new class {
    public function name(): string { return 'test-provider'; }
    public function complete(array $messages, array $options = []): array { throw new RuntimeException('HTTP 503 Authorization: Bearer top-secret at https://provider.test/call?key=api-secret'); }
};
$events = [];
$method = new ReflectionMethod(AgentPlaygroundToolAgent::class, 'completeWithFallback');
$method->setAccessible(true);
$failed = false;
try {
    $method->invoke(null, [['provider' => $provider, 'modelId' => 'test-model']], [], [], static function (array $event) use (&$events): void { $events[] = $event; });
} catch (RuntimeException $error) {
    $failed = str_contains($error->getMessage(), 'All configured Primary Agent models');
}
if (!$failed || count($events) !== 3) throw new RuntimeException('Provider failures were not retried and reported as activity events.');
if (($events[0]['status'] ?? '') !== 'retrying' || ($events[2]['status'] ?? '') !== 'failed' || !str_contains((string) ($events[2]['error'] ?? ''), 'HTTP 503')) {
    throw new RuntimeException('Provider failure activity omitted retry status or the sanitized provider error.');
}
if (str_contains((string) ($events[2]['error'] ?? ''), 'top-secret') || str_contains((string) ($events[2]['error'] ?? ''), 'api-secret')) {
    throw new RuntimeException('Provider failure activity exposed a credential from an exception.');
}

echo "Playground provider-failure diagnostics checks passed.\n";
