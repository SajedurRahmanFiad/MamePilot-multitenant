<?php

declare(strict_types=1);

namespace App;

final class TenantUploadResponse
{
    /** Streams one tenant-owned file, after its tenant scope has been verified. */
    public static function serve(string $relativeUrl): never
    {
        $tenantId = TenantContext::tenantId();
        $scope = $tenantId !== null ? substr(hash('sha256', $tenantId), 0, 24) : '';
        if ($scope === '' || preg_match('~^/uploads/tenants/([a-f0-9]{24})/([a-zA-Z0-9_-]+)/([a-zA-Z0-9_.-]+)$~', $relativeUrl, $matches) !== 1
            || !hash_equals($scope, $matches[1])) {
            self::notFound();
        }

        $documentRoot = trim((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''));
        $script = trim((string) ($_SERVER['SCRIPT_FILENAME'] ?? ''));
        if ($script !== '' && strtolower(basename(dirname($script))) === 'api') $documentRoot = dirname(dirname($script));
        if (PHP_SAPI === 'cli-server') $documentRoot = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'public';
        $root = $documentRoot !== '' ? realpath($documentRoot) : false;
        if ($root === false || !is_dir($root)) self::notFound();
        $candidate = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, ltrim($relativeUrl, '/'));
        $path = realpath($candidate);
        $rootNormalized = rtrim(str_replace('\\', '/', strtolower($root)), '/') . '/';
        $pathNormalized = $path !== false ? str_replace('\\', '/', strtolower($path)) : '';
        if ($path === false || !str_starts_with($pathNormalized, $rootNormalized) || !is_file($path)) self::notFound();

        $size = filesize($path);
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        if (!is_int($size) || !is_string($mime) || $mime === '' || $mime === 'text/html' || $mime === 'image/svg+xml') self::notFound();

        $start = 0;
        $end = max(0, $size - 1);
        $status = 200;
        $range = trim((string) ($_SERVER['HTTP_RANGE'] ?? ''));
        if ($range !== '' && preg_match('/^bytes=(\d*)-(\d*)$/', $range, $rangeMatches) === 1) {
            if ($rangeMatches[1] === '' && $rangeMatches[2] === '') self::notFound();
            if ($rangeMatches[1] === '') {
                $suffixLength = (int) $rangeMatches[2];
                if ($suffixLength <= 0) self::notFound();
                $start = max(0, $size - $suffixLength);
            } else {
                $start = (int) $rangeMatches[1];
                $end = $rangeMatches[2] !== '' ? min($end, (int) $rangeMatches[2]) : $end;
            }
            if ($start > $end || $start >= $size) {
                http_response_code(416);
                header('Content-Range: bytes */' . $size);
                self::notFound();
            }
            $status = 206;
        } elseif ($range !== '') {
            self::notFound();
        }

        http_response_code($status);
        header('Content-Type: ' . $mime);
        header('X-Content-Type-Options: nosniff');
        header('Cross-Origin-Resource-Policy: same-site');
        header('Cache-Control: private, max-age=300');
        header('Accept-Ranges: bytes');
        header('Content-Length: ' . ($end - $start + 1));
        header('Content-Disposition: inline; filename="' . str_replace('"', '', basename($path)) . '"');
        if ($status === 206) header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
        if (Http::method() === 'HEAD') exit;

        $handle = fopen($path, 'rb');
        if ($handle === false || fseek($handle, $start) !== 0) self::notFound();
        $remaining = $end - $start + 1;
        while ($remaining > 0 && !feof($handle)) {
            $chunk = fread($handle, min(8192, $remaining));
            if (!is_string($chunk) || $chunk === '') break;
            echo $chunk;
            $remaining -= strlen($chunk);
        }
        fclose($handle);
        exit;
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
