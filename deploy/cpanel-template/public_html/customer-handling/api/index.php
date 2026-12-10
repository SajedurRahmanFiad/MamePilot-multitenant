<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'api' . DIRECTORY_SEPARATOR . 'app-root.php';

$backendRoot = mamepilotResolveAppRoot();
if (!is_file($backendRoot . DIRECTORY_SEPARATOR . 'backend' . DIRECTORY_SEPARATOR . 'bootstrap.php')) {
    $sourceRoot = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'source';
    if (is_file($sourceRoot . DIRECTORY_SEPARATOR . 'backend' . DIRECTORY_SEPARATOR . 'bootstrap.php')) {
        $backendRoot = $sourceRoot;
    }
}
$entryPoint = $backendRoot
    . DIRECTORY_SEPARATOR . 'customer-handling-system'
    . DIRECTORY_SEPARATOR . 'backend'
    . DIRECTORY_SEPARATOR . 'public'
    . DIRECTORY_SEPARATOR . 'index.php';

if (!is_file($entryPoint)) {
    error_log('[customer-handling] Backend entry point is not installed.');
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['message' => 'Customer handling is temporarily unavailable.']);
    exit;
}

$requestUri = (string) ($_SERVER['REQUEST_URI'] ?? '/customer-handling/api');
$requestPath = parse_url($requestUri, PHP_URL_PATH);
$query = parse_url($requestUri, PHP_URL_QUERY);
$mountPath = '/customer-handling/api';
if (is_string($requestPath) && ($requestPath === $mountPath || str_starts_with($requestPath, $mountPath . '/'))) {
    $requestPath = substr($requestPath, strlen($mountPath)) ?: '/';
    $_SERVER['REQUEST_URI'] = $requestPath . (is_string($query) && $query !== '' ? '?' . $query : '');
}

require $entryPoint;
