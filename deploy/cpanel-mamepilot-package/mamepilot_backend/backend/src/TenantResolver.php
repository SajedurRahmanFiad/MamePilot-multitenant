<?php

declare(strict_types=1);

namespace App;

use RuntimeException;

final class TenantResolver
{
    public function __construct(private Config $config, private PlatformDatabase $platform)
    {
    }

    public function resolveForHostname(string $hostname): ?array
    {
        $hostname = strtolower(trim(rtrim($hostname, '.')));
        if (!preg_match('/^(?:\[[0-9a-f:.]+\]|[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?)$/i', $hostname)) {
            throw new RuntimeException('Invalid request hostname.');
        }

        $domain = $this->platform->fetchOne(
            'SELECT d.*, t.*,
                    d.status AS domain_status,
                    t.status AS tenant_status,
                    t.id AS tenant_id
             FROM tenant_domains d
             JOIN tenants t ON t.id = d.tenant_id
             WHERE LOWER(d.hostname) = :hostname
             LIMIT 1',
            [':hostname' => $hostname]
        );
        if ($domain === null) {
            return null;
        }

        $tenantStatus = (string) ($domain['tenant_status'] ?? '');
        $domainStatus = (string) ($domain['domain_status'] ?? '');
        if (in_array($tenantStatus, [
            'suspended',
            'maintenance',
            'archived',
            'deletion_scheduled',
            'deleting',
            'deleted',
            'deprovisioning',
            'provisioning_failed',
        ], true)) {
            throw new RuntimeException('This tenant is currently unavailable.');
        }
        if ($domainStatus !== 'active') {
            throw new RuntimeException('This tenant domain is not active.');
        }

        $infrastructure = $this->platform->fetchOne(
            'SELECT * FROM tenant_infrastructure WHERE tenant_id = :tenant_id LIMIT 1',
            [':tenant_id' => $domain['tenant_id']]
        );
        if (!is_array($infrastructure) || trim((string) ($infrastructure['database_name'] ?? '')) === '') {
            throw new RuntimeException('This tenant has not finished provisioning.');
        }

        $aiSupport = null;
        if (
            trim((string) ($infrastructure['ai_support_database_name'] ?? '')) !== ''
            && trim((string) ($infrastructure['ai_support_database_username'] ?? '')) !== ''
        ) {
            $aiSupport = [
                'host' => (string) ($infrastructure['host'] ?? $this->config->get('DB_HOST', '127.0.0.1')),
                'port' => (int) ($infrastructure['port'] ?? $this->config->get('DB_PORT', '3306')),
                'database' => (string) $infrastructure['ai_support_database_name'],
                'username' => (string) $infrastructure['ai_support_database_username'],
                'password' => $this->decryptPassword((string) ($infrastructure['ai_support_credentials_encrypted'] ?? '')),
            ];
        }

        return [
            'tenant' => [
                'id' => (string) $domain['tenant_id'],
                'slug' => (string) ($domain['slug'] ?? ''),
                'name' => (string) ($domain['name'] ?? ''),
                'owner_name' => (string) ($domain['owner_name'] ?? ''),
                'owner_email' => (string) ($domain['owner_email'] ?? ''),
                'owner_phone' => (string) ($domain['owner_phone'] ?? ''),
                'status' => $tenantStatus,
                'timezone' => (string) ($domain['timezone'] ?? 'Asia/Dhaka'),
                'currency' => (string) ($domain['currency'] ?? 'BDT'),
            ],
            'domain' => $domain,
            'infrastructure' => array_merge($infrastructure, [
                'password' => $this->decryptPassword((string) ($infrastructure['credentials_encrypted'] ?? '')),
                'ai_support' => $aiSupport,
            ]),
        ];
    }

    private function decryptPassword(string $encrypted): string
    {
        if (!str_starts_with($encrypted, 'v2:') || !extension_loaded('openssl')) {
            throw new RuntimeException('Tenant database credentials are unavailable or use an unsupported encryption format.');
        }
        $key = (string) $this->config->get('PLATFORM_CREDENTIALS_KEY', '');
        if ($key === '') throw new RuntimeException('PLATFORM_CREDENTIALS_KEY is required to resolve tenant databases.');
        $raw = base64_decode(substr($encrypted, 3), true);
        if ($raw === false || strlen($raw) < 29) throw new RuntimeException('Stored tenant database credentials are invalid.');
        $nonce = substr($raw, 0, 12);
        $tag = substr($raw, 12, 16);
        $ciphertext = substr($raw, 28);
        $plaintext = openssl_decrypt($ciphertext, 'aes-256-gcm', hash('sha256', $key, true), OPENSSL_RAW_DATA, $nonce, $tag);
        $decoded = json_decode($plaintext === false ? '' : $plaintext, true);
        if (!is_array($decoded) || trim((string) ($decoded['password'] ?? '')) === '') {
            throw new RuntimeException('Stored tenant database credentials could not be decrypted.');
        }
        return (string) $decoded['password'];
    }

    public function isPlatformHostname(string $hostname): bool
    {
        $hostname = strtolower(trim(rtrim($hostname, '.')));
        $root = strtolower(trim((string) $this->config->get('PLATFORM_ROOT_DOMAIN', ''), '.'));
        $configured = trim((string) $this->config->get('PLATFORM_HOSTNAMES', ''), ', ');
        $names = [];
        if ($configured !== '') {
            foreach (explode(',', $configured) as $name) {
                $name = strtolower(trim($name));
                if ($name !== '') $names[] = $name;
            }
        }
        if ($root !== '') {
            $names[] = $root;
            $names[] = 'admin.' . $root;
            $names[] = 'api.' . $root;
            $names[] = 'www.' . $root;
        }
        return in_array($hostname, $names, true);
    }

    public static function requestHostname(): string
    {
        $host = $_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? 'localhost';
        $host = strtolower(trim((string) $host));
        if (str_contains($host, ':')) {
            $host = substr($host, 0, strrpos($host, ':'));
        }
        return rtrim($host, '.');
    }
}
