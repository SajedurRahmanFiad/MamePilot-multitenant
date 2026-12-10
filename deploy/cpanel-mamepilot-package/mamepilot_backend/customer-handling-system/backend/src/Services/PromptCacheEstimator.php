<?php
declare(strict_types=1);

/**
 * Conservative, Playground-only estimate of reusable input prefixes.
 * Provider-reported cache usage always remains a separate measurement.
 */
final class PromptCacheEstimator
{
    private array $priorCalls = [];

    public function __construct(array $conversationMessages)
    {
        foreach ($conversationMessages as $message) {
            foreach ((array) ($message['activity'] ?? []) as $event) {
                if (($event['stage'] ?? '') === 'model_call') $this->remember($event);
            }
        }
    }

    public function annotate(array $event): array
    {
        if (($event['stage'] ?? '') !== 'model_call' || !is_array($event['request']['messages'] ?? null)) return $event;
        $usage = (array) ($event['tokenUsage'] ?? []);
        $currentMessages = $event['request']['messages'];
        $currentProvider = strtolower((string) ($event['provider'] ?? ''));
        $currentModel = (string) ($event['modelId'] ?? $event['request']['options']['model'] ?? '');
        $best = 0;
        $bestConfidence = 'low';
        foreach ($this->priorCalls as $prior) {
            if ($currentProvider === '' || $currentModel === '' || $prior['provider'] !== $currentProvider || $prior['model'] !== $currentModel) continue;
            $prefix = $this->sharedPrefixTokens($prior['messages'], $currentMessages);
            if ($prefix > $best) {
                $best = $prefix;
                $bestConfidence = $prior['inputTokens'] !== null ? 'moderate' : 'low';
            }
        }
        $knownInput = is_numeric($usage['inputTokens'] ?? null) ? max(0, (int) $usage['inputTokens']) : null;
        if ($knownInput !== null) $best = min($best, $knownInput);
        $event['tokenUsage'] = $usage + [];
        $event['tokenUsage']['estimatedReusablePrefixTokens'] = $best;
        $event['tokenUsage']['cacheEstimateMethod'] = 'same-conversation exact common message prefix; approximate tokenization';
        $event['tokenUsage']['cacheEstimateConfidence'] = $best > 0 ? $bestConfidence : 'none';
        $this->remember($event);
        return $event;
    }

    private function remember(array $event): void
    {
        $messages = $event['request']['messages'] ?? null;
        if (!is_array($messages)) return;
        if (!is_numeric($event['tokenUsage']['inputTokens'] ?? null)
            && !in_array($event['status'] ?? '', ['completed', 'retrying', 'failed'], true)) return;
        $provider = strtolower(trim((string) ($event['provider'] ?? '')));
        $model = (string) ($event['modelId'] ?? $event['request']['options']['model'] ?? '');
        if ($provider === '' || $model === '') return;
        $input = $event['tokenUsage']['inputTokens'] ?? null;
        $this->priorCalls[] = ['provider' => $provider, 'model' => $model, 'messages' => $messages, 'inputTokens' => is_numeric($input) ? max(0, (int) $input) : null];
        if (count($this->priorCalls) > 120) array_shift($this->priorCalls);
    }

    private function sharedPrefixTokens(array $previous, array $current): int
    {
        $sharedCharacters = 0;
        $previousCharacters = 0;
        foreach ($previous as $message) $previousCharacters += mb_strlen(json_encode($message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '');
        $priorInput = null;
        foreach ($this->priorCalls as $prior) if ($prior['messages'] === $previous && $prior['inputTokens'] !== null) { $priorInput = $prior['inputTokens']; break; }
        $limit = min(count($previous), count($current));
        for ($i = 0; $i < $limit; $i++) {
            $left = json_encode($previous[$i], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
            $right = json_encode($current[$i], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
            if ($left !== $right) break;
            $sharedCharacters += mb_strlen($left);
        }
        if ($sharedCharacters === 0) return 0;
        // Calibrate character-to-token ratio from this model's prior reported
        // input usage where available. This handles multilingual prompts better
        // than an English word-count heuristic. The fallback is explicitly low
        // confidence and remains a reuse estimate, never a cache-hit count.
        $ratio = $priorInput !== null && $previousCharacters > 0 ? $priorInput / $previousCharacters : 0.35;
        return max(0, (int) floor($sharedCharacters * $ratio));
    }
}
