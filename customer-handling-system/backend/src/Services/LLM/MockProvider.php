<?php
declare(strict_types=1);

/**
 * Deterministic offline provider used for embeddings and isolated tests.
 * It does not generate tenant-specific customer answers.
 */
final class MockProvider implements LLMProvider
{
    public function complete(array $messages, array $opts = []): array
    {
        $text = json_encode([
            'reply' => 'The offline mock model cannot verify or answer customer requests. Configure an active AI provider model.',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
        $in = self::estimateTokens((string) json_encode(AgentTrace::redact($messages), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $out = self::estimateTokens($text);
        return [
            'text' => $text,
            'inputTokens' => $in,
            'outputTokens' => $out,
            'inputTokenSource' => 'estimated',
            'outputTokenSource' => 'estimated',
            'provider' => 'Mock LLM',
            'model' => $opts['model'] ?? 'mock-replier-1',
            'finish' => 'stop',
        ];
    }

    public function embed(string $text): array
    {
        return Util::pseudoEmbedding($text);
    }

    public function name(): string
    {
        return 'Mock LLM';
    }

    public static function estimateTokens(string $text): int
    {
        return (int) max(1, ceil(str_word_count($text) * 1.35));
    }
}
