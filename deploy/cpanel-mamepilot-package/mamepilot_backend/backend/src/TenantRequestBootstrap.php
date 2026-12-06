<?php

declare(strict_types=1);

namespace App;

use RuntimeException;

final class TenantRequestBootstrap
{
    public static function connectTenantDatabase(Config $config, Database $database): void
    {
        if (!filter_var($config->get('CENTRAL_MODE_ENABLED', 'false'), FILTER_VALIDATE_BOOLEAN)) return;

        $platform = new PlatformDatabase($config);
        $resolved = (new TenantResolver($config, $platform))->resolveForHostname(TenantResolver::requestHostname());
        if (!is_array($resolved)) throw new RuntimeException('Unknown tenant domain.');

        TenantContext::set($resolved['tenant'], $resolved['domain']);
        $database->useTenantConnection([
            'host' => (string) $resolved['infrastructure']['host'],
            'port' => (int) $resolved['infrastructure']['port'],
            'database' => (string) $resolved['infrastructure']['database_name'],
            'username' => (string) $resolved['infrastructure']['database_username'],
            'password' => (string) ($resolved['infrastructure']['password'] ?? ''),
        ]);
    }
}
