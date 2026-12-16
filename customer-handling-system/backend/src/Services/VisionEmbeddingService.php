<?php
declare(strict_types=1);

/** Backend-only multimodal embedding adapter and product image indexing worker. */
final class VisionEmbeddingService
{
    public static function profile(): array
    {
        $config = $GLOBALS['mamepilot_config'] ?? null;
        if (!$config instanceof \App\Config) throw new RuntimeException('Shared platform configuration is unavailable.');
        $settings = (new \App\CentralPlatformSettings($config))->get('llmSettings') ?? [];
        $id = trim((string) ($settings['visionEmbeddingAssignment'] ?? ''));
        foreach ((array) ($settings['visionEmbeddingConfigurations'] ?? []) as $profile) {
            if (is_array($profile) && ($profile['id'] ?? '') === $id && !empty($profile['enabled']) && trim((string) ($profile['apiKey'] ?? '')) !== '') return $profile;
        }
        throw new RuntimeException('No enabled vision embedding profile is assigned in Platform Console > Shared settings > LLMs.');
    }

    public static function embedImage(string $bytes, string $mime, ?array $profile = null): array
    {
        $profile ??= self::profile();
        if ($bytes === '' || strlen($bytes) > 20 * 1024 * 1024) throw new RuntimeException('Image is empty or exceeds the 20 MB processing limit.');
        $mime = strtolower(trim(explode(';', $mime, 2)[0]));
        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) throw new RuntimeException('The selected image type is not supported for visual search.');
        $provider = strtolower(trim((string) ($profile['provider'] ?? '')));
        $protocol = strtolower(trim((string) (($profile['additionalConfig']['protocol'] ?? '') ?: $provider)));
        if (in_array($protocol, ['google', 'gemini', 'google_genai'], true)) {
            if (!in_array($mime, ['image/jpeg', 'image/png'], true)) {
                if (!function_exists('imagecreatefromstring') || !function_exists('imagepng')) throw new RuntimeException('This Google embedding profile requires JPEG/PNG images and GD image conversion is unavailable.');
                $image = @imagecreatefromstring($bytes);
                if ($image === false) throw new RuntimeException('The image could not be decoded for Google visual embeddings.');
                ob_start();
                try {
                    if (!imagepng($image, null, 6)) throw new RuntimeException('The image could not be converted for Google visual embeddings.');
                    $converted = ob_get_contents();
                } finally {
                    ob_end_clean();
                    imagedestroy($image);
                }
                if (!is_string($converted) || $converted === '' || strlen($converted) > 20 * 1024 * 1024) throw new RuntimeException('The converted image is empty or exceeds the 20 MB embedding limit.');
                $bytes = $converted;
                $mime = 'image/png';
            }
            return self::embedGoogle($bytes, $mime, $profile);
        }
        $endpoint = trim((string) ($profile['baseUrl'] ?? ''));
        $template = $profile['additionalConfig']['requestTemplate'] ?? null;
        $responsePath = trim((string) ($profile['additionalConfig']['responseVectorPath'] ?? 'data.0.embedding'));
        if ($endpoint === '' || !is_array($template)) throw new RuntimeException('This vision provider needs an API endpoint and a JSON request template in Additional configuration.');
        $encoded = base64_encode($bytes);
        $body = self::replaceTemplate($template, ['{{model}}' => (string) $profile['model'], '{{mime_type}}' => $mime, '{{image_base64}}' => $encoded, '{{task_type}}' => (string) ($profile['taskType'] ?? ''), '{{dimensions}}' => (string) ($profile['dimensions'] ?? '')]);
        return self::send($endpoint, $body, $profile, $responsePath);
    }

    private static function embedGoogle(string $bytes, string $mime, array $profile): array
    {
        if (!in_array($mime, ['image/jpeg', 'image/png'], true)) throw new RuntimeException('Google image embeddings accept JPEG or PNG input.');
        $base = rtrim((string) ($profile['baseUrl'] ?: 'https://generativelanguage.googleapis.com/v1beta'), '/');
        $base = preg_replace('~/v1beta$~', '/v1beta', $base) ?: $base;
        $model = ltrim((string) $profile['model'], '/');
        $body = ['model' => 'models/' . $model, 'content' => ['parts' => [['inlineData' => ['mimeType' => $mime, 'data' => base64_encode($bytes)]]]]];
        // Gemini Embedding 2 uses outputDimensionality; task_type is not part of its request contract.
        if ((int) ($profile['dimensions'] ?? 0) > 0) $body['outputDimensionality'] = (int) $profile['dimensions'];
        elseif (trim((string) ($profile['taskType'] ?? '')) !== '' && !str_contains(strtolower($model), 'embedding-2')) $body['taskType'] = strtoupper((string) $profile['taskType']);
        $body = array_replace_recursive($body, (array) ($profile['additionalConfig']['requestOptions'] ?? []));
        return self::send($base . '/models/' . rawurlencode($model) . ':embedContent', $body, $profile, 'embedding.values', 'x-goog-api-key');
    }

    public static function profileKey(array $profile): string
    {
        return hash('sha256', implode("\0", [(string) ($profile['id'] ?? ''), (string) ($profile['provider'] ?? ''), (string) ($profile['model'] ?? ''), (string) ($profile['baseUrl'] ?? ''), (string) ($profile['dimensions'] ?? ''), (string) ($profile['taskType'] ?? '')]));
    }

    public static function filterIndexedProductImages(string $tenantId, array $matches, string $profileKey): array
    {
        $db = $GLOBALS['mamepilot_database'] ?? null;
        if (!$db instanceof \App\Database || $matches === []) return [];
        $valid = [];
        foreach ($matches as $match) {
            $row = $db->fetchOne("SELECT id FROM product_image_embeddings WHERE tenant_id = :t AND product_id = :p AND image_key = :k AND profile_id = :profile AND status = 'indexed' LIMIT 1", [':t' => $tenantId, ':p' => (string) ($match['productId'] ?? ''), ':k' => (string) ($match['imageKey'] ?? ''), ':profile' => $profileKey]);
            if ($row !== null) $valid[] = $match;
        }
        return $valid;
    }

    private static function loadProductImage(string $tenantId, string $url): ?array
    {
        $path = parse_url($url, PHP_URL_PATH);
        if (is_string($path) && $path === '/api/') {
            $query = [];
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            if (($query['action'] ?? '') === 'serveTenantUpload' && is_string($query['path'] ?? null)) $path = $query['path'];
        }
        if (is_string($path) && str_starts_with($path, '/uploads/')) return AgentToolExecutor::productImageBytes($tenantId, $path);
        $parts = parse_url($url);
        if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || empty($parts['host']) || (isset($parts['port']) && (int) $parts['port'] !== 443) || isset($parts['user']) || isset($parts['pass'])) return null;
        $host = strtolower((string) $parts['host']);
        if (filter_var($host, FILTER_VALIDATE_IP) !== false || !function_exists('dns_get_record') || !function_exists('curl_init')) return null;
        $records = dns_get_record($host, DNS_A);
        $addresses = array_values(array_unique(array_filter(array_map(static fn(array $record): string => (string) ($record['ip'] ?? ''), is_array($records) ? $records : []))));
        if (!$addresses) return null;
        foreach ($addresses as $address) if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) return null;
        $pinned = $addresses[0];
        $ch = curl_init($url); $bytes = '';
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => false, CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 20,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_RESOLVE => [$host . ':443:' . $pinned],
            CURLOPT_HTTPHEADER => ['Accept: image/jpeg,image/png,image/webp,image/gif'],
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$bytes): int {
                if (strlen($bytes) + strlen($chunk) > 20 * 1024 * 1024) return 0;
                $bytes .= $chunk; return strlen($chunk);
            },
        ]);
        curl_exec($ch); $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE); $contentType = strtolower(trim(explode(';', (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE), 2)[0])); curl_close($ch);
        if ($status < 200 || $status >= 300 || $bytes === '' || !in_array($contentType, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) return null;
        return ['bytes' => $bytes, 'mimeType' => $contentType];
    }

    private static function send(string $endpoint, array $body, array $profile, string $vectorPath, string $keyParameter = ''): array
    {
        if (!function_exists('curl_init')) throw new RuntimeException('PHP cURL is required for vision embeddings.');
        $headers = ['Accept: application/json', 'Content-Type: application/json'];
        if ($keyParameter !== '') $headers[] = $keyParameter . ': ' . (string) $profile['apiKey'];
        else $headers[] = 'Authorization: Bearer ' . (string) $profile['apiKey'];
        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => 45, CURLOPT_HTTPHEADER => $headers, CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]);
        $raw = curl_exec($ch); $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE); $error = curl_error($ch); curl_close($ch);
        if (!is_string($raw) || $raw === '' || $status < 200 || $status >= 300) throw new RuntimeException('Vision embedding request failed' . ($status ? ' (HTTP ' . $status . ')' : '') . ($error !== '' ? ': network error' : '.'));
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) throw new RuntimeException('Vision embedding provider returned invalid JSON.');
        $value = $decoded;
        foreach (explode('.', $vectorPath) as $segment) $value = is_array($value) ? ($value[$segment] ?? null) : null;
        if (!is_array($value) || count($value) < 1) throw new RuntimeException('Vision embedding provider returned no vector.');
        foreach ($value as $number) if (!is_numeric($number) || !is_finite((float) $number)) throw new RuntimeException('Vision embedding provider returned an invalid vector.');
        if (!empty($profile['dimensions']) && count($value) !== (int) $profile['dimensions']) throw new RuntimeException('Vision embedding dimension did not match the selected profile.');
        return array_values(array_map('floatval', $value));
    }

    private static function replaceTemplate(array $value, array $replacements): array|string|int|float|bool|null
    {
        foreach ($value as $key => $child) $value[$key] = is_array($child) ? self::replaceTemplate($child, $replacements) : (is_string($child) ? strtr($child, $replacements) : $child);
        return $value;
    }

    public static function processPending(string $tenantId, int $limit = 5): int
    {
        $db = $GLOBALS['mamepilot_database'] ?? null;
        if (!$db instanceof \App\Database) throw new RuntimeException('Tenant product database is unavailable to the image indexing worker.');
        $rows = $db->fetchAll("SELECT id, product_id, image_key, image_url, content_hash, profile_id, embedding_dimensions, status FROM product_image_embeddings WHERE tenant_id = :t AND (status IN ('pending','deleted') OR (status = 'failed' AND TIMESTAMPDIFF(SECOND, updated_at, UTC_TIMESTAMP()) >= LEAST(300, POW(2, LEAST(attempts, 8)))) OR (status = 'processing' AND updated_at < UTC_TIMESTAMP() - INTERVAL 5 MINUTE)) ORDER BY updated_at ASC LIMIT " . max(1, min(20, $limit)), [':t' => $tenantId]);
        $profile = null; $profileKey = '';
        if (array_filter($rows, static fn(array $row): bool => $row['status'] !== 'deleted')) {
            try { $profile = self::profile(); $profileKey = self::profileKey($profile); }
            catch (Throwable $error) {
                $db->execute("UPDATE product_image_embeddings SET status = 'failed', last_error = :error, updated_at = UTC_TIMESTAMP() WHERE tenant_id = :t AND status = 'pending'", [':error' => mb_substr($error->getMessage(), 0, 480), ':t' => $tenantId]);
            }
        }
        if ($profileKey !== '' && count($rows) < max(1, min(20, $limit))) {
            $remaining = max(1, min(20, $limit)) - count($rows);
            $staleProfileRows = $db->fetchAll("SELECT id, product_id, image_key, image_url, content_hash, profile_id, embedding_dimensions, status FROM product_image_embeddings WHERE tenant_id = :t AND status = 'indexed' AND profile_id <> :profile ORDER BY updated_at ASC LIMIT " . $remaining, [':t' => $tenantId, ':profile' => $profileKey]);
            $rows = array_merge($rows, $staleProfileRows);
        }
        $done = 0;
        foreach ($rows as $row) {
            try {
                if ($row['status'] !== 'deleted' && !is_array($profile)) continue;
                $claim = $db->execute("UPDATE product_image_embeddings SET status = 'processing', updated_at = UTC_TIMESTAMP() WHERE id = :id AND tenant_id = :t AND status = :status AND image_url = :url", [':id' => $row['id'], ':t' => $tenantId, ':status' => $row['status'], ':url' => $row['image_url']]);
                if ($claim < 1) continue;
                if ($row['status'] === 'deleted') {
                    if (!empty($row['profile_id']) && !empty($row['embedding_dimensions'])) TenantVectorStore::deleteProductImage($tenantId, (string) $row['product_id'], (string) $row['image_key'], (string) $row['profile_id'], (int) $row['embedding_dimensions']);
                    $db->execute('DELETE FROM product_image_embeddings WHERE id = :id AND tenant_id = :t', [':id' => $row['id'], ':t' => $tenantId]); $done++; continue;
                }
                $media = self::loadProductImage($tenantId, (string) $row['image_url']);
                if (!is_array($media)) throw new RuntimeException('Saved product image could not be resolved from tenant uploads.');
                $hash = hash('sha256', $media['bytes']);
                if ($hash === (string) $row['content_hash'] && $row['status'] === 'indexed' && $row['profile_id'] === $profileKey) { $done++; continue; }
                $vector = null;
                $duplicate = $db->fetchOne("SELECT product_id, image_key, embedding_dimensions FROM product_image_embeddings WHERE tenant_id = :t AND content_hash = :hash AND profile_id = :profile AND status = 'indexed' AND id <> :id LIMIT 1", [':t' => $tenantId, ':hash' => $hash, ':profile' => $profileKey, ':id' => $row['id']]);
                if (is_array($duplicate) && (int) ($duplicate['embedding_dimensions'] ?? 0) > 0) {
                    $vector = TenantVectorStore::findProductImageVector($tenantId, (string) $duplicate['product_id'], (string) $duplicate['image_key'], $profileKey, (int) $duplicate['embedding_dimensions']);
                }
                if (!is_array($vector)) $vector = self::embedImage($media['bytes'], $media['mimeType'], $profile);
                TenantVectorStore::upsertProductImage($tenantId, (string) $row['product_id'], (string) $row['image_key'], (string) $row['image_url'], $profileKey, $vector);
                if (!empty($row['profile_id']) && !empty($row['embedding_dimensions']) && $row['profile_id'] !== $profileKey) TenantVectorStore::deleteProductImage($tenantId, (string) $row['product_id'], (string) $row['image_key'], (string) $row['profile_id'], (int) $row['embedding_dimensions']);
                $db->execute("UPDATE product_image_embeddings SET content_hash = :hash, profile_id = :profile, embedding_dimensions = :dimensions, status = 'indexed', attempts = 0, last_error = NULL, updated_at = UTC_TIMESTAMP() WHERE id = :id AND tenant_id = :t AND image_url = :url AND status = 'processing'", [':hash' => $hash, ':profile' => $profileKey, ':dimensions' => count($vector), ':id' => $row['id'], ':t' => $tenantId, ':url' => $row['image_url']]); $done++;
            } catch (Throwable $error) {
                $failureStatus = $row['status'] === 'deleted' ? 'deleted' : 'failed';
                $db->execute("UPDATE product_image_embeddings SET status = :status, attempts = attempts + 1, last_error = :error, updated_at = UTC_TIMESTAMP() WHERE id = :id AND tenant_id = :t AND status = 'processing'", [':status' => $failureStatus, ':error' => mb_substr($error->getMessage(), 0, 480), ':id' => $row['id'], ':t' => $tenantId]);
            }
        }
        return $done;
    }
}
