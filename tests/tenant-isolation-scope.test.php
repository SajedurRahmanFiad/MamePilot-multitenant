<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/backend/bootstrap.php';

use App\TenantContext;
use App\Auth;
use App\Config;
use App\Database;
use App\BaseService;
use App\Http;

$domain = ['hostname' => 'tenant-a.example.test'];
TenantContext::set(['id' => 'tenant-a-id', 'slug' => 'tenant-a'], $domain);
$tenantA = TenantContext::scopeKey('legacy-db');
if ($tenantA !== TenantContext::scopeKey('legacy-db')) {
    throw new RuntimeException('A tenant scope key must be stable during a tenant request.');
}

TenantContext::set(['id' => 'tenant-b-id', 'slug' => 'tenant-b'], ['hostname' => 'tenant-b.example.test']);
$tenantB = TenantContext::scopeKey('legacy-db');
if ($tenantA === $tenantB) {
    throw new RuntimeException('Different tenants must have different shared-storage and lock scope keys.');
}

$config = new Config(['APP_JWT_SECRET' => str_repeat('s', 48)]);
$auth = new Auth($config, new Database($config));
$uploads = new class(new Database($config), $auth, $config) extends BaseService {
    public function path(string $category): string { return $this->uploadRelativePath($category); }
    public function normalizePath(string $path): string { return $this->ensurePublicUploadedFileValue($path); }
};
TenantContext::set(['id' => 'tenant-a-id', 'slug' => 'tenant-a'], $domain);
$tenantAUploadPath = $uploads->path('logos');
if ($tenantAUploadPath !== 'tenants/' . TenantContext::uploadScopeKey() . '/logos') {
    throw new RuntimeException('Tenant uploads must use a tenant-specific storage directory.');
}
$tenantToken = $auth->issueToken(['id' => 'user-a', 'phone' => '10000000', 'role' => 'Admin']);
TenantContext::set(['id' => 'tenant-b-id', 'slug' => 'tenant-b'], ['hostname' => 'tenant-b.example.test']);
if ($auth->userFromToken($tenantToken) !== null) {
    throw new RuntimeException('A tenant token must not authenticate in a different tenant.');
}
TenantContext::set(['id' => 'tenant-a-id', 'slug' => 'tenant-a'], $domain);
$tenantBAsset = '/uploads/tenants/' . substr(hash('sha256', 'tenant-b-id'), 0, 24) . '/logos/private.png';
if ($uploads->normalizePath($tenantBAsset) !== '') {
    throw new RuntimeException('A tenant must not receive another tenant\'s namespaced upload path.');
}

$tenantAAsset = '/uploads/tenants/' . TenantContext::uploadScopeKey() . '/messenger/image.webp';
ob_start();
Http::ok(['image' => $tenantAAsset]);
$tenantResponse = json_decode((string) ob_get_clean(), true);
$expectedUploadUrl = '/api/?action=serveTenantUpload&path=' . rawurlencode($tenantAAsset);
if (($tenantResponse['image'] ?? null) !== $expectedUploadUrl) {
    throw new RuntimeException('A tenant response must preserve and safely route its own upload URL.');
}

TenantContext::clear();
$standalone = TenantContext::scopeKey('legacy-db');
if ($standalone === $tenantA || $standalone === $tenantB) {
    throw new RuntimeException('Standalone data must not share a tenant scope key.');
}

ob_start();
Http::ok(['admin' => null, 'error' => 'Invalid credentials']);
$loginError = json_decode((string) ob_get_clean(), true);
if (($loginError['error'] ?? null) !== 'Invalid credentials') {
    throw new RuntimeException('Standalone platform responses with string values must be serialized.');
}

TenantContext::set(['id' => 'tenant-a-id', 'slug' => 'tenant-a'], $domain);
ob_start();
Http::ok(['image' => $tenantBAsset]);
$tenantResponse = json_decode((string) ob_get_clean(), true);
if (($tenantResponse['image'] ?? null) !== '') {
    throw new RuntimeException('Tenant responses must still filter another tenant\'s upload path.');
}

echo "Tenant isolation scope checks passed.\n";
