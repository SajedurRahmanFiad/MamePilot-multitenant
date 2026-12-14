<?php
declare(strict_types=1);

/** Qdrant adapter with tenant-isolated collections and local embedding requests. */
final class TenantVectorStore
{
    private const VECTOR_SIZE = 384;
    private const EMBEDDING_BATCH_SIZE = 32;

    public static function syncTenant(string $tenantId, array $documents): void
    {
        self::syncCollection($tenantId, 'knowledge', $documents);
    }

    public static function syncTenantProducts(string $tenantId, array $products): void
    {
        $documents = [];
        foreach ($products as $product) {
            if (!is_array($product) || trim((string) ($product['id'] ?? '')) === '') continue;
            $variants = is_string($product['variants'] ?? null)
                ? (string) $product['variants']
                : (json_encode($product['variants'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '');
            $documents[] = [
                'key' => 'product:' . (string) $product['id'],
                'sourceType' => 'product_catalog',
                'title' => (string) ($product['name'] ?? ''),
                'text' => implode("\n", array_filter([
                    'Product: ' . (string) ($product['name'] ?? ''),
                    'SKU: ' . (string) ($product['sku'] ?? ''),
                    'Category: ' . (string) ($product['category'] ?? ''),
                    'Description: ' . (string) ($product['description'] ?? ''),
                    'Variants: ' . $variants,
                    'Image description: ' . (string) ($product['image_description'] ?? ''),
                    'Price: ' . (string) ($product['price'] ?? '') . ' ' . (string) ($product['currency'] ?? ''),
                    'Discounted price: ' . (string) ($product['discounted_price'] ?? ''),
                    'Inventory: ' . (string) ($product['inventory_status'] ?? ''),
                ], static fn(string $line): bool => trim($line) !== '')),
            ];
        }
        self::syncCollection($tenantId, 'products', $documents);
    }

    private static function syncCollection(string $tenantId, string $scope, array $documents): void
    {
        $collection = self::collectionName($tenantId, $scope);
        self::ensureCollection($collection);
        $existing = self::scroll($collection);
        $desired = [];
        foreach ($documents as $document) {
            if (!is_array($document)) continue;
            $key = trim((string) ($document['key'] ?? ''));
            $text = trim((string) ($document['text'] ?? ''));
            if ($key === '' || $text === '') continue;
            $document['key'] = $key;
            $document['text'] = $text;
            $document['contentHash'] = hash('sha256', implode("\0", [
                (string) ($document['sourceType'] ?? 'knowledge'),
                (string) ($document['title'] ?? ''),
                $text,
            ]));
            $desired[$key] = $document;
        }

        $changed = [];
        foreach ($desired as $key => $document) {
            if (($existing[$key]['contentHash'] ?? null) !== $document['contentHash']) $changed[$key] = $document;
        }
        foreach (array_chunk($changed, self::EMBEDDING_BATCH_SIZE, true) as $batch) {
            $texts = array_values(array_map(static fn(array $document): string => $document['text'], $batch));
            $vectors = self::embed($texts);
            $points = [];
            $index = 0;
            foreach ($batch as $key => $document) {
                $points[] = [
                    'id' => self::pointId($tenantId, $scope, (string) $key),
                    'vector' => $vectors[$index++],
                    'payload' => [
                        'docKey' => (string) $key,
                        'contentHash' => $document['contentHash'],
                        'sourceType' => (string) ($document['sourceType'] ?? 'knowledge'),
                        'title' => (string) ($document['title'] ?? ''),
                        'text' => (string) $document['text'],
                    ],
                ];
            }
            self::request('PUT', '/collections/' . $collection . '/points?wait=true', ['points' => $points]);
        }

        $staleIds = [];
        foreach ($existing as $key => $record) {
            if (!isset($desired[$key])) $staleIds[] = $record['pointId'];
        }
        foreach (array_chunk($staleIds, 500) as $batch) {
            self::request('POST', '/collections/' . $collection . '/points/delete?wait=true', ['points' => $batch]);
        }
    }

    public static function searchTenant(string $tenantId, string $query, int $limit = 6): array
    {
        return self::searchCollection($tenantId, 'knowledge', $query, $limit);
    }

    public static function searchProductCatalog(string $tenantId, string $query, int $limit = 60): array
    {
        return self::searchCollection($tenantId, 'products', $query, $limit);
    }

    public static function upsertProductImage(string $tenantId, string $productId, string $imageKey, string $imageUrl, string $profileId, array $vector): void
    {
        $dimensions = count($vector);
        if ($dimensions < 1) throw new RuntimeException('Vision embedding returned an empty vector.');
        foreach ($vector as $value) if (!is_numeric($value) || !is_finite((float) $value)) throw new RuntimeException('Vision embedding returned an invalid vector value.');
        $collection = self::imageCollection($profileId, $dimensions);
        self::ensureDimensionCollection($collection, $dimensions);
        $key = $productId . ':' . $imageKey;
        self::request('PUT', '/collections/' . $collection . '/points?wait=true', ['points' => [[
            'id' => self::pointId($tenantId, 'product-images-' . $profileId, $key),
            'vector' => array_values(array_map('floatval', $vector)),
            'payload' => ['tenantId' => $tenantId, 'productId' => $productId, 'imageKey' => $imageKey, 'imageUrl' => $imageUrl, 'profileId' => $profileId, 'dimensions' => $dimensions],
        ]]]);
    }

    public static function searchProductImages(string $tenantId, string $profileId, array $vector, int $limit = 30): array
    {
        $dimensions = count($vector);
        if ($dimensions < 1) return [];
        $collection = self::imageCollection($profileId, $dimensions);
        self::ensureDimensionCollection($collection, $dimensions);
        $response = self::request('POST', '/collections/' . $collection . '/points/query', [
            'query' => array_values(array_map('floatval', $vector)), 'limit' => max(1, min(100, $limit)), 'with_payload' => true,
            'filter' => ['must' => [['key' => 'tenantId', 'match' => ['value' => $tenantId]]]],
        ]);
        return array_values(array_map(static function (array $point): array {
            $payload = (array) ($point['payload'] ?? []);
            return ['productId' => (string) ($payload['productId'] ?? ''), 'imageKey' => (string) ($payload['imageKey'] ?? ''), 'score' => (float) ($point['score'] ?? 0)];
        }, array_filter((array) ($response['result']['points'] ?? []), 'is_array')));
    }

    public static function deleteProductImage(string $tenantId, string $productId, string $imageKey, string $profileId, int $dimensions): void
    {
        if ($dimensions < 1) return;
        $collection = self::imageCollection($profileId, $dimensions);
        self::request('POST', '/collections/' . $collection . '/points/delete?wait=true', ['points' => [self::pointId($tenantId, 'product-images-' . $profileId, $productId . ':' . $imageKey)]], [404]);
    }

    public static function findProductImageVector(string $tenantId, string $productId, string $imageKey, string $profileId, int $dimensions): ?array
    {
        $collection = self::imageCollection($profileId, $dimensions);
        $response = self::request('POST', '/collections/' . $collection . '/points', ['ids' => [self::pointId($tenantId, 'product-images-' . $profileId, $productId . ':' . $imageKey)], 'with_vector' => true], [404]);
        if (($response['_status'] ?? 0) === 404) return null;
        $vector = $response['result'][0]['vector'] ?? null;
        return is_array($vector) && count($vector) === $dimensions ? array_values(array_map('floatval', $vector)) : null;
    }

    private static function imageCollection(string $profileId, int $dimensions): string
    {
        return 'ch_product_images_' . substr(hash('sha256', $profileId), 0, 16) . '_' . $dimensions;
    }

    private static function ensureDimensionCollection(string $collection, int $dimensions): void
    {
        $response = self::request('GET', '/collections/' . $collection, null, [404]);
        if (($response['_status'] ?? 0) !== 404) {
            $size = (int) ($response['result']['config']['params']['vectors']['size'] ?? 0);
            if ($size !== $dimensions) throw new RuntimeException('Vision vector collection dimension mismatch.');
            return;
        }
        self::request('PUT', '/collections/' . $collection, ['vectors' => ['size' => $dimensions, 'distance' => 'Cosine']], [409]);
    }

    private static function searchCollection(string $tenantId, string $scope, string $query, int $limit): array
    {
        $collection = self::collectionName($tenantId, $scope);
        self::ensureCollection($collection);
        $vectors = self::embed([mb_substr(trim($query), 0, 4000)]);
        $filter = $scope === 'products'
            ? ['must' => [['key' => 'sourceType', 'match' => ['value' => 'product_catalog']]]]
            : ['must_not' => [['key' => 'sourceType', 'match' => ['value' => 'primary_system_instruction']]]];
        $response = self::request('POST', '/collections/' . $collection . '/points/query', [
            'query' => $vectors[0],
            'limit' => max(1, min(100, $limit)),
            'with_payload' => true,
            'filter' => $filter,
        ]);
        $points = $response['result']['points'] ?? [];
        if (!is_array($points)) throw new RuntimeException('Vector database returned an invalid search result.');
        return array_values(array_map(static function (array $point): array {
            $payload = (array) ($point['payload'] ?? []);
            return [
                'id' => (string) ($payload['docKey'] ?? ''),
                'sourceType' => (string) ($payload['sourceType'] ?? 'knowledge'),
                'title' => (string) ($payload['title'] ?? ''),
                'text' => (string) ($payload['text'] ?? ''),
                'score' => (float) ($point['score'] ?? 0),
            ];
        }, array_filter($points, 'is_array')));
    }

    private static function collectionName(string $tenantId, string $scope): string
    {
        return 'ch_' . $scope . '_tenant_' . substr(hash('sha256', $tenantId), 0, 32);
    }

    private static function pointId(string $tenantId, string $scope, string $documentKey): string
    {
        $hex = substr(hash('sha1', $tenantId . "\0" . $scope . "\0" . $documentKey), 0, 32);
        $hex[12] = '5';
        $hex[16] = 'a';
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20, 12);
    }

    private static function ensureCollection(string $collection): void
    {
        $response = self::request('GET', '/collections/' . $collection, null, [404]);
        if (($response['_status'] ?? 0) !== 404) return;
        $created = self::request('PUT', '/collections/' . $collection, [
            'vectors' => ['size' => self::VECTOR_SIZE, 'distance' => 'Cosine'],
        ], [409]);
        if (($created['_status'] ?? 200) === 409) {
            self::request('GET', '/collections/' . $collection);
        }
    }

    private static function scroll(string $collection): array
    {
        $records = [];
        $offset = null;
        for ($page = 0; $page < 100; $page++) {
            $body = ['limit' => 1000, 'with_payload' => true, 'with_vector' => false];
            if ($offset !== null) $body['offset'] = $offset;
            $response = self::request('POST', '/collections/' . $collection . '/points/scroll', $body);
            $result = $response['result'] ?? [];
            foreach ((array) ($result['points'] ?? []) as $point) {
                if (!is_array($point)) continue;
                $payload = (array) ($point['payload'] ?? []);
                $key = (string) ($payload['docKey'] ?? '');
                if ($key !== '') $records[$key] = ['pointId' => (string) ($point['id'] ?? ''), 'contentHash' => (string) ($payload['contentHash'] ?? '')];
            }
            $offset = $result['next_page_offset'] ?? null;
            if ($offset === null) return $records;
        }
        throw new RuntimeException('Vector index is larger than the supported synchronization page limit.');
    }

    private static function embed(array $texts): array
    {
        $baseUrl = rtrim(self::configValue('VECTOR_EMBEDDING_URL', 'http://127.0.0.1:8081'), '/');
        $token = trim(self::configValue('VECTOR_EMBEDDING_TOKEN', ''));
        $headers = $token !== '' ? ['Authorization' => 'Bearer ' . $token] : [];
        $response = self::httpRequest($baseUrl . '/embed', 'POST', ['texts' => array_values($texts)], $headers, 90);
        $vectors = $response['vectors'] ?? null;
        if (!is_array($vectors) || count($vectors) !== count($texts)) throw new RuntimeException('Embedding service returned an invalid vector batch.');
        foreach ($vectors as $vector) {
            if (!is_array($vector) || count($vector) !== self::VECTOR_SIZE) throw new RuntimeException('Embedding service returned a vector with an unsupported dimension.');
            foreach ($vector as $value) if (!is_numeric($value) || !is_finite((float) $value)) throw new RuntimeException('Embedding service returned an invalid vector value.');
        }
        return $vectors;
    }

    private static function request(string $method, string $path, ?array $body = null, array $acceptedStatuses = []): array
    {
        $baseUrl = rtrim(self::configValue('VECTOR_DB_URL', 'http://127.0.0.1:6333'), '/');
        $apiKey = trim(self::configValue('VECTOR_DB_API_KEY', ''));
        if ($apiKey === '') throw new RuntimeException('VECTOR_DB_API_KEY must be configured before using Playground knowledge retrieval.');
        $response = self::httpRequest($baseUrl . $path, $method, $body, ['api-key' => $apiKey], 30, $acceptedStatuses);
        return $response;
    }

    private static function configValue(string $key, string $default): string
    {
        $config = $GLOBALS['mamepilot_config'] ?? null;
        if ($config instanceof \App\Config) return (string) ($config->get($key, $default) ?? $default);
        $value = getenv($key);
        return is_string($value) && $value !== '' ? $value : $default;
    }

    private static function httpRequest(
        string $url,
        string $method,
        ?array $body,
        array $headers,
        int $timeout,
        array $acceptedStatuses = [],
    ): array {
        if (!function_exists('curl_init')) throw new RuntimeException('PHP cURL is required for the Playground vector services.');
        $handle = curl_init($url);
        if ($handle === false) throw new RuntimeException('Could not initialize a vector service request.');
        $requestHeaders = ['Accept: application/json'];
        foreach ($headers as $name => $value) $requestHeaders[] = $name . ': ' . $value;
        if ($body !== null) $requestHeaders[] = 'Content-Type: application/json';
        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_HTTPHEADER => $requestHeaders,
            CURLOPT_POSTFIELDS => $body === null ? null : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ]);
        $raw = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error = curl_error($handle);
        curl_close($handle);
        if (!is_string($raw)) throw new RuntimeException('Vector service request failed: ' . ($error !== '' ? $error : 'no response'));
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) throw new RuntimeException('Vector service returned invalid JSON.');
        if ($status >= 400 && !in_array($status, $acceptedStatuses, true)) {
            $message = (string) ($decoded['status']['error'] ?? $decoded['detail'] ?? $decoded['message'] ?? 'request rejected');
            throw new RuntimeException('Vector service returned HTTP ' . $status . ': ' . mb_substr($message, 0, 180));
        }
        $decoded['_status'] = $status;
        return $decoded;
    }
}
