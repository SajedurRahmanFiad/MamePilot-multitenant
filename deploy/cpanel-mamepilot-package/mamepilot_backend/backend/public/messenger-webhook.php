<?php

declare(strict_types=1);

use App\Auth;
use App\Config;
use App\Database;
use App\MessengerApi;
use App\CentralMetaWebhookRouter;
use App\PlatformDatabase;
use App\TenantContext;
use App\CentralPlatformSettings;

require_once dirname(__DIR__) . '/bootstrap.php';

$config = Config::load(dirname(__DIR__, 2));
$centralMode = (bool) filter_var($config->get('CENTRAL_MODE_ENABLED', 'false'), FILTER_VALIDATE_BOOLEAN);
$database = new Database($config);
$auth = new Auth($config, $database);
$messenger = new MessengerApi($database, $auth, $config);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    if ($centralMode) {
        $mode = trim((string) ($_GET['hub_mode'] ?? $_GET['hub.mode'] ?? ''));
        $token = trim((string) ($_GET['hub_verify_token'] ?? $_GET['hub.verify_token'] ?? ''));
        $challenge = trim((string) ($_GET['hub_challenge'] ?? $_GET['hub.challenge'] ?? ''));
        $shared = (new CentralPlatformSettings($config))->get('metaMessaging') ?? [];
        $expected = trim((string) ($shared['verifyToken'] ?? $config->get('CENTRAL_MESSENGER_VERIFY_TOKEN', $config->get('MESSENGER_VERIFY_TOKEN', ''))));
        if ($mode === 'subscribe' && $token !== '' && $challenge !== '' && $expected !== '' && hash_equals($expected, $token)) {
            http_response_code(200); header('Content-Type: text/plain; charset=utf-8'); echo $challenge; exit;
        }
        http_response_code(403); echo 'Webhook verification failed.'; exit;
    }
    $challenge = $messenger->webhookVerification(
        trim((string) ($_GET['hub_mode'] ?? $_GET['hub.mode'] ?? '')),
        trim((string) ($_GET['hub_verify_token'] ?? $_GET['hub.verify_token'] ?? '')),
        trim((string) ($_GET['hub_challenge'] ?? $_GET['hub.challenge'] ?? ''))
    );
    if ($challenge !== null) {
        http_response_code(200);
        header('Content-Type: text/plain; charset=utf-8');
        echo $challenge;
        exit;
    }
    http_response_code(403);
    echo 'Webhook verification failed.';
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'POST') !== 'POST') {
    http_response_code(405);
    header('Allow: GET, POST');
    echo 'Method not allowed.';
    exit;
}

$rawBody = file_get_contents('php://input');
try {
    $payload = json_decode((string) $rawBody, true);
    $result = null;
    if ($centralMode) {
        $shared = (new CentralPlatformSettings($config))->get('metaMessaging') ?? [];
        $provider = is_array($payload) && ($payload['object'] ?? '') === 'instagram' ? 'instagram' : 'messenger';
        $secret = trim((string) ($shared['appSecret'] ?? $shared['messengerAppSecret'] ?? ''));
        if ($secret === '' && $provider === 'instagram') $secret = trim((string) ($shared['instagramAppSecret'] ?? ''));
        if ($secret === '') $secret = trim((string) $config->get('CENTRAL_MESSENGER_APP_SECRET', $config->get('MESSENGER_APP_SECRET', '')));
        $signature = trim((string) ($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? ''));
        if ($secret === '' || $signature === '' || !hash_equals('sha256=' . hash_hmac('sha256', (string) $rawBody, $secret), $signature)) {
            throw new RuntimeException('Invalid Messenger webhook signature.');
        }
        $platform = new PlatformDatabase($config);
        $router = new CentralMetaWebhookRouter($config, $platform);
        $route = is_array($payload) ? $router->resolve($provider, $payload) : null;
        if (!is_array($route)) {
            $router->record($provider, 'unmapped', is_array($payload) ? $payload : [], null, 'No active Meta asset mapping found.');
            http_response_code(404);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['error' => $provider === 'instagram' ? 'Unknown Instagram asset.' : 'Unknown Messenger asset.']);
            exit;
        }
        TenantContext::set(
            [
                'id' => (string) $route['tenant']['id'],
                'slug' => (string) $route['tenant']['slug'],
                'name' => (string) $route['tenant']['name'],
                'status' => (string) $route['tenant']['status'],
            ],
            is_array($route['domain']) ? $route['domain'] : []
        );
        $database = new Database($config);
        $database->useTenantConnection($route['connection']);
        $auth = new Auth($config, $database);
        $messenger = new MessengerApi($database, $auth, $config);
        try {
            $result = $messenger->handleWebhook((string) $rawBody, $_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? null, true);
            $router->record($provider, 'processed', is_array($payload) ? $payload : [], $route);
        } finally {
            TenantContext::clear();
            $database->useTenantConnection([]);
        }
    } else {
        $result = $messenger->handleWebhook((string) $rawBody, $_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? null);
    }
    http_response_code(200);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $exception) {
    http_response_code($exception->getMessage() === 'Invalid Messenger webhook signature.' ? 403 : 400);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => $exception->getMessage()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
