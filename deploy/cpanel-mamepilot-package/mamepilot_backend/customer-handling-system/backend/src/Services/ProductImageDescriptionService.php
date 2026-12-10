<?php
declare(strict_types=1);

/** Background image-gallery compilation through the configured attachment specialist. */
final class ProductImageDescriptionService
{
    private const MAX_IMAGES = 12;
    private const MAX_TOTAL_BYTES = 48 * 1024 * 1024;

    public static function enqueue(string $tenantId, string $productId): array
    {
        $product = Database::fetchOne('SELECT id, image_url, image_urls FROM products WHERE id = :id AND tenant_id = :t', ['id' => $productId, 't' => $tenantId]);
        if (!$product) throw new RuntimeException('Product not found.');
        $urls = self::imageUrls($product);
        if (!$urls) throw new InvalidArgumentException('Add at least one product image before compiling its gallery description.');
        $specialist = AgentRegistry::get('attachment_understanding');
        if (!$specialist || !$specialist['isEnabled']) throw new RuntimeException('Enable the Attachment Understanding specialist before compiling product images.');
        if (!is_string($specialist['modelId'] ?? null) || $specialist['modelId'] === '') throw new RuntimeException('Assign a model to the Attachment Understanding specialist before compiling product images.');
        $maxImages = min(self::MAX_IMAGES, max(1, (int) ($specialist['settings']['maxAttachments'] ?? 10)));
        if (count($urls) > $maxImages) throw new InvalidArgumentException("This gallery has more than the specialist's configured limit of {$maxImages} images.");

        $jobId = JobDispatcher::dispatch('compile_product_image_description', ['productId' => $productId], $tenantId, 3, null, 1);
        return ['jobId' => $jobId, 'status' => 'pending'];
    }

    public static function status(string $tenantId, string $productId, string $jobId): array
    {
        $job = Database::fetchOne("SELECT id, status, result, error_message, payload FROM jobs WHERE id = :id AND tenant_id = :t AND kind = 'compile_product_image_description'", ['id' => $jobId, 't' => $tenantId]);
        $payload = Database::decodeJson($job['payload'] ?? null) ?: [];
        if (!$job || ($payload['productId'] ?? null) !== $productId) throw new RuntimeException('Image description job not found.');
        return [
            'id' => $job['id'], 'status' => $job['status'],
            'result' => Database::decodeJson($job['result'] ?? null) ?: null,
            'error' => $job['error_message'] ?: null,
        ];
    }

    public static function execute(array $job): array
    {
        $tenantId = (string) ($job['tenant_id'] ?? '');
        $payload = Database::decodeJson($job['payload'] ?? null) ?: [];
        $productId = (string) ($payload['productId'] ?? '');
        $product = Database::fetchOne('SELECT id, sku, name, image_url, image_urls FROM products WHERE id = :id AND tenant_id = :t', ['id' => $productId, 't' => $tenantId]);
        if (!$product) throw new RuntimeException('Product not found in this tenant.');
        $urls = self::imageUrls($product);
        if (!$urls) throw new RuntimeException('The product no longer has any images to compile.');
        $config = AgentRegistry::get('attachment_understanding');
        if (!$config || !$config['isEnabled']) throw new RuntimeException('Attachment Understanding is disabled.');
        $maxImages = min(self::MAX_IMAGES, max(1, (int) ($config['settings']['maxAttachments'] ?? 10)));
        if (count($urls) > $maxImages) throw new RuntimeException('The gallery exceeds the current Attachment Understanding image limit.');

        $media = [];
        $bytesTotal = 0;
        foreach ($urls as $index => $url) {
            [$bytes, $mime] = self::resolveImage($url);
            if (!is_string($bytes) || !str_starts_with(strtolower((string) $mime), 'image/')) {
                throw new RuntimeException('Product gallery image ' . ($index + 1) . ' could not be safely loaded as an image.');
            }
            $bytesTotal += strlen($bytes);
            if ($bytesTotal > self::MAX_TOTAL_BYTES) throw new RuntimeException('The combined product gallery is too large to analyze in one request.');
            $media[] = ['id' => 'catalog-image-' . ($index + 1), 'name' => 'Product gallery image ' . ($index + 1), 'mimeType' => $mime, 'bytes' => $bytes];
        }

        [$provider, $modelId] = AgentRegistry::providerFor('attachment_understanding');
        $schemaJson = json_encode($config['outputSchema'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $system = trim((string) $config['systemPrompt'])
            . "\n\n[Product gallery visual evidence contract]\nThis task is a visual-only catalog gallery review. Inspect every supplied image carefully and return an unusually detailed, well-structured account of what is plainly visible. Record visible object shapes, colors, components, labels, printed words and numbers, packaging, arrangement, controls, markings, and differences between views when clear. Transcribe text only when legible and preserve its visible spelling. Explicitly say when a feature or text is unclear. Do not identify a model, capability, material, size, contents, condition, authenticity, compatibility, intended use, or function unless that fact is literally and clearly shown in the image. Do not infer, assume, predict, complete obscured text, or use product names or outside knowledge to fill gaps. Separate direct visual observations from uncertainty. The compiled text will be used to search products; unsupported guesses can create incorrect product matches. Return only the configured JSON schema: " . $schemaJson;
        $userParts = [[
            'type' => 'text',
            'text' => json_encode(['attachmentIds' => array_column($media, 'id'), 'taskPrompt' => 'Inspect the complete product image gallery. Return one detailed description for each supplied image and preserve all clearly visible identifying information.'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]];
        foreach ($media as $file) $userParts[] = ['type' => 'media', 'mimeType' => $file['mimeType'], 'fileName' => $file['name'], 'base64' => base64_encode($file['bytes'])];
        $messages = [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $userParts]];
        $cacheKey = substr(hash('sha256', $tenantId . ':product-gallery:' . $productId), 0, 64);
        $result = AgentRegistry::completeStructuredWithRetry('attachment_understanding', $provider, $messages, ['model' => $modelId, 'temperature' => min(0.2, (float) $config['temperature']), 'cacheSessionId' => $cacheKey], null, 3);
        $attachments = (array) ($result['output']['attachments'] ?? []);
        if (count($attachments) !== count($media)) throw new RuntimeException('Attachment Understanding did not return a description for every gallery image.');

        $sections = ['Product gallery visual description', 'Compiled from ' . count($media) . ' product image(s). Statements below record visible evidence only; unclear details are explicitly marked.'];
        foreach ($media as $index => $file) {
            $item = (array) ($attachments[$index] ?? []);
            $section = ['Image ' . ($index + 1) . ': ' . $file['name']];
            foreach ([
                'Overview' => $item['overview'] ?? null,
                'Detailed visual observations' => $item['detailedDescription'] ?? null,
                'Visible text' => $item['extractedText'] ?? null,
                'Observed details' => !empty($item['keyObservations']) ? implode("\n- ", array_map('strval', (array) $item['keyObservations'])) : null,
                'Unclear or unreadable details' => !empty($item['limitations']) ? implode("\n- ", array_map('strval', (array) $item['limitations'])) : null,
            ] as $label => $value) {
                if (is_string($value) && trim($value) !== '') $section[] = $label . ': ' . trim($value);
            }
            $sections[] = implode("\n\n", $section);
        }
        $description = mb_substr(implode("\n\n", $sections), 0, 200000);
        Database::update('products', ['image_description' => $description], 'id = :id AND tenant_id = :t', ['id' => $productId, 't' => $tenantId]);
        return [
            'productId' => $productId, 'imageCount' => count($media), 'imageDescription' => $description,
            'provider' => $result['completion']['provider'] ?? $provider->name(), 'model' => $result['completion']['model'] ?? $modelId,
            'inputTokens' => $result['completion']['inputTokens'] ?? null, 'outputTokens' => $result['completion']['outputTokens'] ?? null,
        ];
    }

    private static function imageUrls(array $product): array
    {
        $urls = array_merge([(string) ($product['image_url'] ?? '')], Database::decodeJson($product['image_urls'] ?? null) ?: []);
        $unique = [];
        foreach ($urls as $url) {
            if (!is_string($url) || trim($url) === '') continue;
            $duplicate = false;
            foreach ($unique as $index => $existing) {
                if (!str_starts_with($url, 'data:image/') || !str_starts_with($existing, 'data:image/')) {
                    if ($url === $existing) { $duplicate = true; break; }
                    continue;
                }
                // Older rows may have a data URL truncated by image_url's
                // former VARCHAR(255) limit. Retain the full gallery version.
                if (str_starts_with($url, $existing)) {
                    $unique[$index] = $url;
                    $duplicate = true;
                    break;
                }
                if (str_starts_with($existing, $url)) { $duplicate = true; break; }
            }
            if (!$duplicate) $unique[] = $url;
        }
        return array_values($unique);
    }

    /** @return array{?string,?string} */
    private static function resolveImage(string $url): array
    {
        if (preg_match('#^data:(image/[a-zA-Z0-9.+-]+);base64,(.+)$#s', $url, $match)) {
            $bytes = base64_decode($match[2], true);
            if (!is_string($bytes) || strlen($bytes) > Uploads::MAX_BYTES) return [null, null];
            return [$bytes, Uploads::normalizeMimeType($match[1], 'image')];
        }
        $path = parse_url($url, PHP_URL_PATH);
        if (is_string($path) && str_starts_with($path, '/storage/uploads/products/')) {
            $base = realpath((string) Config::get('APP_BASE_PATH') . '/storage/uploads/products');
            $file = realpath((string) Config::get('APP_BASE_PATH') . $path);
            if (!$base || !$file || !str_starts_with($file, $base . DIRECTORY_SEPARATOR) || !is_file($file) || filesize($file) > Uploads::MAX_BYTES) return [null, null];
            $bytes = file_get_contents($file);
            return [is_string($bytes) ? $bytes : null, Uploads::mimeType($file, basename($file))];
        }
        if (str_starts_with(strtolower($url), 'https://')) return AgentToolExecutor::downloadPublicAttachment($url);
        return [null, null];
    }
}
