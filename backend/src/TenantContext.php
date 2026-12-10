<?php

declare(strict_types=1);

namespace App;

final class TenantContext
{
    private static ?array $tenant = null;
    private static ?array $domain = null;

    public static function set(array $tenant, array $domain): void
    {
        self::$tenant = $tenant;
        self::$domain = $domain;
    }

    public static function tenant(): ?array
    {
        return self::$tenant;
    }

    public static function domain(): ?array
    {
        return self::$domain;
    }

    public static function tenantId(): ?string
    {
        $id = self::$tenant['id'] ?? null;
        return is_string($id) && $id !== '' ? $id : null;
    }

    public static function tenantSlug(): ?string
    {
        $slug = self::$tenant['slug'] ?? null;
        return is_string($slug) && $slug !== '' ? $slug : null;
    }

    public static function scopeKey(string $standaloneDatabase = ''): string
    {
        $tenantId = self::tenantId();
        $scope = $tenantId !== null ? 'tenant:' . $tenantId : 'database:' . $standaloneDatabase;
        return substr(hash('sha256', $scope), 0, 24);
    }

    public static function uploadScopeKey(): string
    {
        $tenantId = self::tenantId();
        return $tenantId !== null ? substr(hash('sha256', $tenantId), 0, 24) : '';
    }

    public static function clear(): void
    {
        self::$tenant = null;
        self::$domain = null;
    }
}
