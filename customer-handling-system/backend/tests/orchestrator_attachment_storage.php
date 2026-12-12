<?php
declare(strict_types=1);

final class Database
{
    public static function json(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES) ?: 'null';
    }
}

require_once __DIR__ . '/../src/Services/Orchestrator.php';

$store = new ReflectionMethod(Orchestrator::class, 'attachmentStorageRecord');
$store->setAccessible(true);
$longUrl = 'https://cdn.example.test/media?' . str_repeat('signed-token', 32);
$longRecord = $store->invoke(null, ['type' => 'audio', 'url' => $longUrl, 'name' => 'voice.ogg', 'insights' => ['mimeType' => 'audio/ogg']]);
$longInsights = json_decode($longRecord['insights'], true);
if ($longRecord['url'] !== '' || ($longInsights['_sourceUrl'] ?? null) !== $longUrl) {
    throw new RuntimeException('Long signed media URLs must be preserved outside the short URL column.');
}
if (($longInsights['mimeType'] ?? null) !== 'audio/ogg') {
    throw new RuntimeException('Attachment media metadata must be preserved with the source URL.');
}

$shortUrl = '/uploads/tenants/' . str_repeat('a', 24) . '/messenger/image.webp';
$shortRecord = $store->invoke(null, ['type' => 'image', 'url' => $shortUrl, 'name' => 'image.webp']);
if ($shortRecord['url'] !== $shortUrl || $shortRecord['type'] !== 'image') {
    throw new RuntimeException('Short tenant upload URLs must remain directly addressable.');
}

echo "Orchestrator attachment storage checks passed.\n";
