<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Services/AgentToolExecutor.php';
require_once __DIR__ . '/../src/Services/VisionEmbeddingService.php';

function visualCheck(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$validate = new ReflectionMethod(AgentToolExecutor::class, 'validateProductSearchInput');
$validate->setAccessible(true);
$text = $validate->invoke(null, ['query' => 'silver watch'], true);
visualCheck($text === ['search_mode' => 'text', 'query' => 'silver watch'], 'Legacy text-only input must remain valid and default to text mode.');
$image = $validate->invoke(null, ['search_mode' => 'image', 'image_url' => 'attachment_123'], true);
visualCheck($image === ['search_mode' => 'image', 'image_url' => 'attachment_123'], 'Image-only input must not require a text query.');
$hybrid = $validate->invoke(null, ['search_mode' => 'hybrid', 'query' => 'silver watch', 'image_url' => 'attachment_123'], true);
visualCheck($hybrid['search_mode'] === 'hybrid' && $hybrid['query'] === 'silver watch' && $hybrid['image_url'] === 'attachment_123', 'Hybrid input must preserve both query and owned attachment reference.');
$invalidRejected = false;
try { $validate->invoke(null, ['search_mode' => 'hybrid', 'image_url' => 'attachment_123'], true); }
catch (Throwable) { $invalidRejected = true; }
visualCheck($invalidRejected, 'Hybrid mode must require text and image.');
$urlRejected = false;
try { $validate->invoke(null, ['search_mode' => 'image', 'image_url' => 'https://example.com/image.jpg'], true); }
catch (Throwable) { $urlRejected = true; }
visualCheck($urlRejected, 'Image input must be a secure attachment reference, not an arbitrary URL.');
$profile = ['id' => 'profile-a', 'provider' => 'google', 'model' => 'gemini-embedding-2', 'baseUrl' => '', 'dimensions' => 768, 'taskType' => ''];
visualCheck(VisionEmbeddingService::profileKey($profile) === VisionEmbeddingService::profileKey($profile), 'A profile must keep a stable Qdrant namespace key.');
$changed = $profile; $changed['dimensions'] = 1536;
visualCheck(VisionEmbeddingService::profileKey($profile) !== VisionEmbeddingService::profileKey($changed), 'Different dimensions must use separate Qdrant namespaces.');
echo "Visual product search tests passed.\n";
