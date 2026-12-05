<?php

declare(strict_types=1);

namespace App;

use RuntimeException;

final class PlatformAuth
{
    private ?array $resolvedAdmin = null;
    private ?string $resolvedToken = null;

    public function __construct(private Config $config, private PlatformDatabase $platform)
    {
    }

    public function issueToken(array $admin): string
    {
        $header = $this->base64UrlEncode(json_encode(['alg' => 'HS256', 'typ' => 'JWT']) ?: '{}');
        $payload = $this->base64UrlEncode(json_encode([
            'sub' => $admin['id'],
            'kind' => 'platform',
            'role' => $admin['role'],
            'iat' => time(),
            'exp' => time() + 28800,
        ]) ?: '{}');
        $signature = hash_hmac('sha256', $header . '.' . $payload, $this->secret(), true);
        return $header . '.' . $payload . '.' . $this->base64UrlEncode($signature);
    }

    public function requireAdmin(): array
    {
        $token = Http::bearerToken();
        if ($token === null || $token === '') throw new RuntimeException('Authentication required.');
        $payload = $this->decodeToken($token);
        $id = (string) ($payload['sub'] ?? '');
        if ($id === '') throw new RuntimeException('Authentication required.');
        $admin = $this->platform->fetchOne(
            'SELECT * FROM platform_administrators WHERE id = :id AND deleted_at IS NULL LIMIT 1',
            [':id' => $id]
        );
        if (!is_array($admin) || (string) ($admin['status'] ?? '') !== 'active') {
            throw new RuntimeException('Authentication required.');
        }
        $this->resolvedAdmin = $admin;
        $this->resolvedToken = $token;
        return $admin;
    }

    private function decodeToken(string $token): array
    {
        if ($this->resolvedToken === $token && is_array($this->resolvedAdmin)) {
            return ['sub' => $this->resolvedAdmin['id'], 'kind' => 'platform'];
        }
        $parts = explode('.', $token);
        if (count($parts) !== 3) throw new RuntimeException('Authentication required.');
        [$header, $payload, $signature] = $parts;
        $decodedHeader = json_decode($this->base64UrlDecode($header), true);
        if (!is_array($decodedHeader) || ($decodedHeader['alg'] ?? '') !== 'HS256' || ($decodedHeader['typ'] ?? '') !== 'JWT') {
            throw new RuntimeException('Authentication required.');
        }
        $expected = $this->base64UrlEncode(hash_hmac('sha256', $header . '.' . $payload, $this->secret(), true));
        if (!hash_equals($expected, $signature)) throw new RuntimeException('Authentication required.');
        $decoded = json_decode($this->base64UrlDecode($payload), true);
        if (!is_array($decoded) || (int) ($decoded['exp'] ?? 0) <= time() || (int) ($decoded['iat'] ?? 0) > time() + 60 || ($decoded['kind'] ?? '') !== 'platform') {
            throw new RuntimeException('Authentication required.');
        }
        return $decoded;
    }

    private function secret(): string
    {
        $secret = (string) $this->config->get('PLATFORM_JWT_SECRET', '');
        if (strlen($secret) < 32 || str_contains($secret, 'replace-with')) {
            throw new RuntimeException('PLATFORM_JWT_SECRET must be configured with at least 32 characters.');
        }
        return $secret;
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $value): string
    {
        $padding = strlen($value) % 4;
        if ($padding !== 0) $value .= str_repeat('=', 4 - $padding);
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);
        return $decoded === false ? '' : $decoded;
    }
}
