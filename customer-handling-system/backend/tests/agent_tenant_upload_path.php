<?php
declare(strict_types=1);

namespace App {
    final class TenantContext
    {
        public static function tenantId(): ?string { return 'tenant-test'; }
        public static function uploadScopeKey(): string { return str_repeat('a', 24); }
    }

    final class Config
    {
        public function get(string $key, mixed $default = null): mixed
        {
            return $key === 'UPDATE_PUBLIC_ROOT' ? ($GLOBALS['test_public_root'] ?? $default) : $default;
        }
    }
}

namespace {
    require_once __DIR__ . '/../src/Services/AgentToolExecutor.php';

    $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mamepilot-agent-upload-' . bin2hex(random_bytes(6));
    $scope = \App\TenantContext::uploadScopeKey();
    $directory = $root . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'tenants' . DIRECTORY_SEPARATOR . $scope . DIRECTORY_SEPARATOR . 'messenger';
    if (!mkdir($directory, 0777, true) && !is_dir($directory)) {
        throw new RuntimeException('Could not create temporary upload test directory.');
    }

    $file = $directory . DIRECTORY_SEPARATOR . 'inbound.webp';
    file_put_contents($file, 'verified attachment bytes');
    $GLOBALS['test_public_root'] = $root;
    $GLOBALS['mamepilot_config'] = new \App\Config();

    $resolver = new \ReflectionMethod(AgentToolExecutor::class, 'resolveTenantUploadPath');
    $resolver->setAccessible(true);
    try {
        $resolved = $resolver->invoke(null, '/uploads/tenants/' . $scope . '/messenger/inbound.webp');
        if ($resolved !== realpath($file)) {
            throw new RuntimeException('Tenant-local Messenger uploads must resolve to their file under the public root.');
        }
        if ($resolver->invoke(null, '/uploads/tenants/' . str_repeat('b', 24) . '/messenger/inbound.webp') !== null) {
            throw new RuntimeException('A different tenant upload scope must not resolve.');
        }
        if ($resolver->invoke(null, '/uploads/tenants/' . $scope . '/messenger/../inbound.webp') !== null) {
            throw new RuntimeException('Upload path traversal must not resolve.');
        }
    } finally {
        unlink($file);
        rmdir($directory);
        rmdir(dirname($directory));
        rmdir(dirname(dirname($directory)));
        rmdir(dirname(dirname(dirname($directory))));
        rmdir($root);
    }

    echo "Tenant-local attachment path checks passed.\n";
}
