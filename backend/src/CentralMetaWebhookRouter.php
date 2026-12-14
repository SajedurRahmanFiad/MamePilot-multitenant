<?php

declare(strict_types=1);

namespace App;

use RuntimeException;

final class CentralMetaWebhookRouter
{
    public function __construct(
        private Config $config,
        private PlatformDatabase $platform,
    ) {
    }

    public function resolve(string $provider, array $payload): ?array
    {
        $assetId = '';
        if ($provider === 'messenger' || $provider === 'instagram') {
            foreach ((array) ($payload['entry'] ?? []) as $entry) {
                if (is_array($entry) && trim((string) ($entry['id'] ?? '')) !== '') {
                    $assetId = trim((string) $entry['id']);
                    break;
                }
            }
        } elseif ($provider === 'whatsapp') {
            foreach ((array) ($payload['entry'] ?? []) as $entry) {
                foreach ((array) ($entry['changes'] ?? []) as $change) {
                    $value = is_array($change['value'] ?? null) ? $change['value'] : [];
                    $metadata = is_array($value['metadata'] ?? null) ? $value['metadata'] : [];
                    $candidate = trim((string) ($metadata['phone_number_id'] ?? ''));
                    if ($candidate !== '') {
                        $assetId = $candidate;
                        break 2;
                    }
                }
            }
        }

        if ($assetId === '') {
            return null;
        }

        $mapping = $this->platform->fetchOne(
            'SELECT m.*, t.status AS tenant_status
             FROM meta_asset_mappings m
             JOIN tenants t ON t.id = m.tenant_id
             WHERE m.asset_type = :asset_type AND m.asset_id = :asset_id AND m.status = :status
             LIMIT 1',
            [
                ':asset_type' => $provider,
                ':asset_id' => $assetId,
                ':status' => 'active',
            ]
        );
        if (!is_array($mapping) || (string) ($mapping['tenant_status'] ?? '') !== 'active') {
            return null;
        }

        $infrastructure = $this->platform->fetchOne(
            'SELECT * FROM tenant_infrastructure WHERE tenant_id = :tenant_id LIMIT 1',
            [':tenant_id' => (string) $mapping['tenant_id']]
        );
        if (!is_array($infrastructure) || trim((string) ($infrastructure['database_name'] ?? '')) === '') {
            return null;
        }

        $tenant = $this->platform->fetchOne('SELECT * FROM tenants WHERE id = :id LIMIT 1', [':id' => (string) $mapping['tenant_id']]);
        if (!is_array($tenant)) {
            return null;
        }

        $domain = $this->platform->fetchOne(
            'SELECT * FROM tenant_domains WHERE tenant_id = :tenant_id AND is_primary = 1 AND status = :status LIMIT 1',
            [':tenant_id' => (string) $mapping['tenant_id'], ':status' => 'active']
        );
        if (!is_array($domain)) return null;

        $password = $this->decryptPassword((string) ($infrastructure['credentials_encrypted'] ?? ''));
        if ($password === '') {
            throw new RuntimeException('Tenant database credentials are unavailable.');
        }

        return [
            'tenant' => $tenant,
            'domain' => $domain,
            'assetId' => $assetId,
            'connection' => [
                'host' => (string) $infrastructure['host'],
                'port' => (int) $infrastructure['port'],
                'database' => (string) $infrastructure['database_name'],
                'username' => (string) $infrastructure['database_username'],
                'password' => $password,
            ],
        ];
    }

    public function record(string $provider, string $status, array $payload, ?array $route, ?string $error = null): void
    {
        $eventKey = (string) ($payload['entry'][0]['id'] ?? '') . ':' . hash('sha256', json_encode($payload) ?: '');
        $this->platform->execute(
            'INSERT INTO platform_webhook_events
             (id, provider, event_key, tenant_id, asset_id, status, payload_json, error_message, received_at, processed_at)
             VALUES (:id, :provider, :event_key, :tenant_id, :asset_id, :status, :payload, :error, UTC_TIMESTAMP(), UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE status = VALUES(status), tenant_id = VALUES(tenant_id), processed_at = UTC_TIMESTAMP(), error_message = VALUES(error_message)',
            [
                ':id' => bin2hex(random_bytes(16)),
                ':provider' => $provider,
                ':event_key' => substr($eventKey, 0, 255),
                ':tenant_id' => is_array($route) ? (string) ($route['tenant']['id'] ?? '') : null,
                ':asset_id' => is_array($route) ? (string) ($route['assetId'] ?? '') : null,
                ':status' => $status,
                ':payload' => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                ':error' => $error,
            ]
        );
    }

    private function decryptPassword(string $encrypted): string
    {
        if (!str_starts_with($encrypted, 'v2:') || !extension_loaded('openssl')) {
            return '';
        }
        $key = (string) $this->config->get('PLATFORM_CREDENTIALS_KEY', '');
        if ($key === '') return '';
        $raw = base64_decode(substr($encrypted, 3), true);
        if ($raw === false || strlen($raw) < 29) return '';
        $nonce = substr($raw, 0, 12);
        $tag = substr($raw, 12, 16);
        $ciphertext = substr($raw, 28);
        $plaintext = openssl_decrypt($ciphertext, 'aes-256-gcm', hash('sha256', $key, true), OPENSSL_RAW_DATA, $nonce, $tag);
        $decoded = json_decode($plaintext === false ? '' : $plaintext, true);
        return is_array($decoded) ? (string) ($decoded['password'] ?? '') : '';
    }
}
