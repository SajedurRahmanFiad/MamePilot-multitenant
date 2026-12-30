<?php
declare(strict_types=1);

final class Database
{
    public static array $results = [];
    public static array $queries = [];

    public static function fetchOne(string $query, array $params = []): ?array
    {
        self::$queries[] = ['query' => $query, 'params' => $params];
        return array_shift(self::$results);
    }
}

final class TestResponse extends RuntimeException
{
    public function __construct(public readonly array $payload, public readonly int $status)
    {
        parent::__construct('Response emitted');
    }
}

final class Response
{
    public static function json(mixed $data, int $status = 200): never
    {
        throw new TestResponse((array) $data, $status);
    }

    public static function error(string $message, int $status = 400): never
    {
        throw new TestResponse(['error' => $message], $status);
    }
}

final class TestAuth
{
    public function requireTenantId(Request $req): string
    {
        return 'tenant-a';
    }
}

final class Request
{
    public TestAuth $auth;

    public function __construct(private readonly array $query)
    {
        $this->auth = new TestAuth();
    }

    public function q(string $key, mixed $default = null): mixed
    {
        return $this->query[$key] ?? $default;
    }
}

require_once __DIR__ . '/../src/Controllers/InboxControlStateController.php';

$check = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

$routes = (string) file_get_contents(__DIR__ . '/../routes/api.php');
$frontController = (string) file_get_contents(__DIR__ . '/../public/index.php');
$check(str_contains($routes, "'/inbox/control-state', [InboxControlStateController::class, 'show']"), 'The control-state route must be registered.');
$check(str_contains($frontController, "Controllers/InboxControlStateController.php"), 'The control-state controller must be loaded by the API front controller.');

$invoke = static function (Request $req): TestResponse {
    try {
        InboxControlStateController::show($req);
    } catch (TestResponse $response) {
        return $response;
    }
    throw new RuntimeException('Expected a JSON response.');
};

Database::$results = [
    ['id' => 'customer-a'],
    ['id' => 'conversation-a', 'handoff' => 1, 'status' => 'needs_human'],
];
Database::$queries = [];
$response = $invoke(new Request(['channel' => 'messenger', 'externalContactId' => 'psid-a']));
$check($response->status === 200, 'Existing conversation state should return HTTP 200.');
$check($response->payload === ['conversationId' => 'conversation-a', 'handoff' => true, 'status' => 'needs_human'], 'Existing control state should include its conversation ID, handoff flag, and status.');
$check(Database::$queries[0]['params'] === ['t' => 'tenant-a', 'e' => 'fb_psid-a'], 'Customer lookup must be tenant-scoped and channel-prefixed.');
$check(Database::$queries[1]['params'] === ['t' => 'tenant-a', 'c' => 'customer-a', 'ch' => 'messenger'], 'Conversation lookup must be tenant-, customer-, and channel-scoped.');

Database::$results = [null];
Database::$queries = [];
$response = $invoke(new Request(['channel' => 'whatsapp', 'externalContactId' => 'waid-a']));
$check($response->payload === ['conversationId' => null, 'handoff' => false, 'status' => null], 'Unknown customers should return an empty control state.');
$check(count(Database::$queries) === 1, 'Unknown customers should not query conversations.');

Database::$results = [];
Database::$queries = [];
$response = $invoke(new Request(['channel' => 'email', 'externalContactId' => 'contact-a']));
$check($response->status === 422, 'Unsupported channels should be rejected.');
$check(Database::$queries === [], 'Unsupported channels must not query customer data.');

echo "Inbox control-state checks passed.\n";
