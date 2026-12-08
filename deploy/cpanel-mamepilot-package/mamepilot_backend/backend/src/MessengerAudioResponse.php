<?php

declare(strict_types=1);

namespace App;

final class MessengerAudioResponse
{
    private const MAX_AUDIO_BYTES = 25 * 1024 * 1024;

    public static function serve(Database $database, Config $config, array $params): never
    {
        $messageId = trim((string) ($params['messageId'] ?? ''));
        $expires = (int) ($params['expires'] ?? 0);
        $signature = strtolower(trim((string) ($params['signature'] ?? '')));
        $tenantId = (string) (TenantContext::tenantId() ?? '');
        $secret = trim((string) $config->get('APP_JWT_SECRET', ''));
        if (Http::method() !== 'GET' || $messageId === '' || $tenantId === '' || strlen($secret) < 32
            || $expires < time() || $expires > time() + 3 * 3600 || !preg_match('/^[a-f0-9]{64}$/', $signature)) self::notFound();
        $expected = hash_hmac('sha256', $tenantId . "\n" . $messageId . "\n" . $expires, $secret);
        if (!hash_equals($expected, $signature)) self::notFound();

        $message = $database->fetchOne(
            "SELECT attachment_url, media_mime_type FROM messenger_messages WHERE id = :id AND message_type = 'audio' LIMIT 1",
            [':id' => $messageId]
        );
        $url = trim((string) ($message['attachment_url'] ?? ''));
        if ($message === null || !self::isTrustedMetaMediaUrl($url) || !function_exists('curl_init')) self::notFound();

        $bytes = self::download($url);
        if ($bytes === null || $bytes === '') self::notFound();
        $detectedMime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        $storedMime = trim((string) ($message['media_mime_type'] ?? ''));
        $mime = preg_match('~^(audio|video)/[a-z0-9.+-]+$~i', $storedMime) === 1 ? $storedMime : (is_string($detectedMime) ? $detectedMime : 'application/octet-stream');
        if (!preg_match('~^(audio|video)/[a-z0-9.+-]+$~i', $mime) && $mime !== 'application/octet-stream') self::notFound();

        http_response_code(200);
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . strlen($bytes));
        header('X-Content-Type-Options: nosniff');
        header('Cross-Origin-Resource-Policy: same-origin');
        header('Cache-Control: private, max-age=900');
        echo $bytes;
        exit;
    }

    private static function download(string $url): ?string
    {
        for ($redirect = 0; $redirect <= 3; $redirect++) {
            if (!self::isTrustedMetaMediaUrl($url)) return null;
            $body = '';
            $location = '';
            $handle = curl_init($url);
            curl_setopt_array($handle, [
                CURLOPT_RETURNTRANSFER => false,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 20,
                CURLOPT_HTTPHEADER => ['Accept: audio/*, video/mp4, application/octet-stream'],
                CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$location): int {
                    if (stripos($line, 'Location:') === 0) $location = trim(substr($line, 9));
                    return strlen($line);
                },
                CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$body): int {
                    if (strlen($body) + strlen($chunk) > self::MAX_AUDIO_BYTES) return 0;
                    $body .= $chunk;
                    return strlen($chunk);
                },
            ]);
            $ok = curl_exec($handle);
            $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
            curl_close($handle);
            if ($status >= 300 && $status < 400 && $location !== '') {
                $url = self::resolveLocation($url, $location);
                continue;
            }
            return $ok !== false && $status >= 200 && $status < 300 && $body !== '' ? $body : null;
        }
        return null;
    }

    private static function resolveLocation(string $base, string $location): string
    {
        if (str_starts_with($location, 'https://')) return $location;
        $parts = parse_url($base);
        $origin = 'https://' . (string) ($parts['host'] ?? '');
        if (str_starts_with($location, '//')) return 'https:' . $location;
        if (str_starts_with($location, '/')) return $origin . $location;
        $path = (string) ($parts['path'] ?? '/');
        return $origin . substr($path, 0, (int) strrpos($path, '/') + 1) . $location;
    }

    private static function isTrustedMetaMediaUrl(string $url): bool
    {
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        return ($parts['scheme'] ?? '') === 'https'
            && ($host === 'cdn.fbsbx.com' || str_ends_with($host, '.fbcdn.net'));
    }

    private static function notFound(): never
    {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        echo 'Not found.';
        exit;
    }
}
