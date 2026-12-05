<?php

declare(strict_types=1);

namespace App;

use RuntimeException;

/** Shared configuration for all domains registered to the central platform. */
final class CentralPlatformSettings
{
    private PlatformDatabase $platform;

    public function __construct(private Config $config)
    {
        $this->platform = new PlatformDatabase($config);
    }

    public function all(): array
    {
        $rows = $this->platform->fetchAll('SELECT setting_key, setting_value FROM platform_shared_settings');
        $settings = [];
        foreach ($rows as $row) {
            $value = $this->decode((string) ($row['setting_value'] ?? ''));
            if (is_array($value)) $settings[(string) $row['setting_key']] = $value;
        }
        return $settings;
    }

    public function get(string $key): ?array
    {
        $row = $this->platform->fetchOne('SELECT setting_value FROM platform_shared_settings WHERE setting_key = :key LIMIT 1', [':key' => $key]);
        if ($row === null) return null;
        $value = $this->decode((string) ($row['setting_value'] ?? ''));
        return is_array($value) ? $value : null;
    }

    public function save(string $key, array $value, string $actorId): void
    {
        $encoded = $this->encode($value);
        $this->platform->execute(
            'INSERT INTO platform_shared_settings (setting_key, setting_value, updated_by, updated_at)
             VALUES (:key, :value, :actor, UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by), updated_at = UTC_TIMESTAMP()',
            [':key' => $key, ':value' => $encoded, ':actor' => $actorId]
        );
    }

    private function encode(array $value): string
    {
        $plain = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $key = (string) $this->config->get('PLATFORM_CREDENTIALS_KEY', '');
        if ($key === '' || !extension_loaded('openssl')) throw new RuntimeException('PLATFORM_CREDENTIALS_KEY and OpenSSL are required for shared settings.');
        $nonce = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt($plain, 'aes-256-gcm', hash('sha256', $key, true), OPENSSL_RAW_DATA, $nonce, $tag);
        if ($ciphertext === false) throw new RuntimeException('Could not encrypt shared platform settings.');
        return 'v1:' . base64_encode($nonce . $tag . $ciphertext);
    }

    private function decode(string $encoded): ?array
    {
        if (!str_starts_with($encoded, 'v1:')) return null;
        $key = (string) $this->config->get('PLATFORM_CREDENTIALS_KEY', '');
        if ($key === '' || !extension_loaded('openssl')) return null;
        $raw = base64_decode(substr($encoded, 3), true);
        if ($raw === false || strlen($raw) < 29) return null;
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', hash('sha256', $key, true), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        $value = json_decode($plain === false ? '' : $plain, true);
        return is_array($value) ? $value : null;
    }
}
