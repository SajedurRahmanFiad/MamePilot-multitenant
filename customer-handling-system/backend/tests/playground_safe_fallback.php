<?php
declare(strict_types=1);

final class AgentConfigService
{
    public static array $identity = [];

    public static function liveConfig(string $tenantId): array
    {
        return ['instructions' => [
            'failureResponseEnglish' => 'Configured temporary response.',
            'failureResponseBangla' => 'দুঃখিত, পরে আবার চেষ্টা করুন।',
        ], 'identity' => self::$identity];
    }
}

require_once __DIR__ . '/../src/Services/AgentPlaygroundToolAgent.php';

$fallback = new ReflectionMethod(AgentPlaygroundToolAgent::class, 'safeFallbackReply');
$fallback->setAccessible(true);
$english = $fallback->invoke(null, 'tenant-a', 'What is the price?', []);
if ($english !== 'Configured temporary response.') throw new RuntimeException('The final-generation fallback did not use the editable tenant failure response.');

$bengali = $fallback->invoke(null, 'tenant-a', 'মোঃ সাজেদুর রহমান ফিয়াদ', [], [
    ['role' => 'assistant', 'text' => 'আপনি কি অর্ডার করতে চান?'],
]);
if ($bengali !== 'দুঃখিত, পরে আবার চেষ্টা করুন।') throw new RuntimeException('The final-generation fallback did not preserve language using the editable tenant failure response.');

AgentConfigService::$identity = ['primaryLanguage' => 'Bangla', 'supportedLanguages' => ['Bangla'], 'banglishReplyStyle' => 'bangla_script'];
$banglish = $fallback->invoke(null, 'tenant-a', 'somadhan?', []);
if ($banglish !== 'দুঃখিত, পরে আবার চেষ্টা করুন।') throw new RuntimeException('The final-generation fallback ignored the tenant Banglish-to-Bangla-script preference.');

$order = $fallback->invoke(null, 'tenant-a', 'Please confirm my order.', [[
    'name' => 'place_order', 'ok' => true,
    'result' => ['external_order_id' => 'ORD-1001', 'order_id' => 'ord-1001', 'created' => true, 'total_amount' => 1200, 'currency_code' => 'BDT'],
]]);
if (!str_contains($order, 'ORD-1001') || !str_contains($order, '1200 BDT')) throw new RuntimeException('The final-generation fallback did not confirm an order from its authoritative tool result.');

echo "Playground safe fallback checks passed.\n";
