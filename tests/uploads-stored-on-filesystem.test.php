<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/backend/bootstrap.php';

use App\Auth;
use App\BaseService;
use App\Config;
use App\Database;
use App\TenantContext;

$config = new Config(['APP_JWT_SECRET' => str_repeat('s', 48)]);
$database = new Database($config);
$auth = new Auth($config, $database);
$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mamepilot-upload-test-' . bin2hex(random_bytes(6));
$uploads = new class($database, $auth, $config, $root) extends BaseService {
    public function __construct(Database $database, Auth $auth, Config $config, private string $testRoot)
    {
        parent::__construct($database, $auth, $config);
    }

    protected function uploadPublicPath(string $category): string
    {
        return $this->testRoot . DIRECTORY_SEPARATOR . $this->uploadRelativePath($category);
    }

    public function store(string $data, string $category): ?string
    {
        return $this->normalizeUploadedFileValue($data, $category, 'test.png');
    }

    public function path(string $category): string
    {
        return $this->uploadPublicPath($category);
    }
};

TenantContext::set(['id' => 'upload-tenant-a', 'slug' => 'upload-a'], ['hostname' => 'upload-a.example.test']);
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/lC8AAAAASUVORK5CYII=', true);
if ($png === false) throw new RuntimeException('Invalid embedded test image.');
$dataUrl = 'data:image/png;base64,' . base64_encode($png);
$storedValue = $uploads->store($dataUrl, 'logos');
if (!is_string($storedValue) || str_starts_with($storedValue, 'data:') || !str_starts_with($storedValue, '/uploads/tenants/')) {
    throw new RuntimeException('An uploaded file must be persisted as a tenant-scoped file path, never as base64 database content.');
}
$filename = basename($storedValue);
if (!is_file($uploads->path('logos') . DIRECTORY_SEPARATOR . $filename)) {
    throw new RuntimeException('The uploaded file must exist on the hosting filesystem.');
}
if (filesize($uploads->path('logos') . DIRECTORY_SEPARATOR . $filename) === 0) {
    throw new RuntimeException('The uploaded file must not be empty.');
}

try {
    $uploads->store('data:text/html;base64,' . base64_encode('<script>alert(1)</script>'), 'logos');
    throw new RuntimeException('Executable HTML uploads must be rejected.');
} catch (RuntimeException $exception) {
    if ($exception->getMessage() === 'Executable HTML uploads must be rejected.') throw $exception;
}

$file = $uploads->path('logos') . DIRECTORY_SEPARATOR . $filename;
if (is_file($file)) unlink($file);
$directory = dirname($file);
if (is_dir($directory)) rmdir($directory);
$tenantDirectory = dirname($directory);
if (is_dir($tenantDirectory)) rmdir($tenantDirectory);
$tenantsDirectory = dirname($tenantDirectory);
if (is_dir($tenantsDirectory)) rmdir($tenantsDirectory);
if (is_dir($root)) rmdir($root);
TenantContext::clear();

echo "Filesystem upload checks passed.\n";
