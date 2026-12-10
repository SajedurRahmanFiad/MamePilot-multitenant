<?php
declare(strict_types=1);

/**
 * Chooses a provider for a model_id using the ai_provider_models registry.
 * Falls back to MockProvider when the model is unknown / disabled / keyless.
 */
final class LLMFactory
{
    private static array $cache = [];

    public static function forModel(?string $modelId, bool $allowMock = true): LLMProvider
    {
        if ($modelId) {
            if (self::isPlatformModelReference($modelId)) {
                $provider = self::platformProvider($modelId);
                if ($provider) return $provider;
                if (!$allowMock) throw new RuntimeException("Shared model '{$modelId}' is unavailable. Check its platform LLM profile.");
                return self::mock();
            }
            $cacheKey = $modelId;
            if (isset(self::$cache[$cacheKey])) return self::$cache[$cacheKey];

            $row = Database::fetchOne(
                'SELECT * FROM ai_provider_models WHERE model_id = :m AND status != :s LIMIT 1',
                ['m' => $modelId, 's' => 'disabled']
            );
            if ($row) {
                $provider = self::build($row);
                if ($provider) {
                    return self::$cache[$cacheKey] = $provider;
                }
            }
        }
        if (!$allowMock) {
            $target = $modelId ? "Model '{$modelId}'" : 'No model';
            throw new RuntimeException($target . ' is unavailable. Select an enabled model and configure its provider credentials.');
        }
        return self::mock();
    }

    public static function platformModelReference(string $profileId): string
    {
        return 'platform:' . $profileId;
    }

    public static function isPlatformModelReference(string $modelId): bool
    {
        return str_starts_with($modelId, 'platform:');
    }

    public static function platformModelAvailable(string $modelId): bool
    {
        return self::platformProfile($modelId) !== null;
    }

    private static function platformProvider(string $modelId): ?LLMProvider
    {
        $profile = self::platformProfile($modelId);
        if ($profile === null) return null;
        $cacheKey = $modelId . ':' . hash('sha256', serialize($profile));
        if (isset(self::$cache[$cacheKey])) return self::$cache[$cacheKey];

        $providerName = (string) ($profile['provider'] ?? '');
        $apiKey = trim((string) ($profile['apiKey'] ?? ''));
        $baseUrl = trim((string) ($profile['baseUrl'] ?? ''));
        $model = trim((string) ($profile['model'] ?? ''));
        if ($apiKey === '' || $model === '' || empty($profile['enabled'])) return null;
        $provider = match ($providerName) {
            'google' => new GeminiProvider($apiKey, $baseUrl ?: 'https://generativelanguage.googleapis.com'),
            'anthropic' => new AnthropicProvider($apiKey, $baseUrl ?: 'https://api.anthropic.com'),
            'openai' => new OpenAICompatibleProvider($apiKey, $baseUrl ?: 'https://api.openai.com/v1', 'OpenAI'),
            'openrouter' => new OpenAICompatibleProvider($apiKey, $baseUrl ?: 'https://openrouter.ai/api/v1', 'OpenRouter'),
            'groq' => new OpenAICompatibleProvider($apiKey, $baseUrl ?: 'https://api.groq.com/openai/v1', 'Groq / Llama'),
            'deepseek' => new OpenAICompatibleProvider($apiKey, $baseUrl ?: 'https://api.deepseek.com', 'DeepSeek'),
            default => null,
        };
        if (!$provider instanceof ConcurrentLLMProvider) return null;
        return self::$cache[$cacheKey] = new ConfiguredModelProvider($provider, $model);
    }

    private static function platformProfile(string $modelId): ?array
    {
        if (!self::isPlatformModelReference($modelId)) return null;
        $profileId = substr($modelId, strlen('platform:'));
        $config = $GLOBALS['mamepilot_config'] ?? null;
        if ($profileId === '' || !$config instanceof \App\Config) return null;
        $settings = (new \App\CentralPlatformSettings($config))->get('llmSettings') ?? [];
        $profiles = $settings['configurations'] ?? [];
        if (!is_array($profiles)) return null;
        foreach ($profiles as $profile) {
            if (is_array($profile) && ($profile['id'] ?? null) === $profileId && !empty($profile['enabled'])) return $profile;
        }
        return null;
    }

    public static function defaultProvider(): LLMProvider
    {
        $row = Database::fetchOne(
            'SELECT * FROM ai_provider_models WHERE is_default = 1 AND status = :s LIMIT 1',
            ['s' => 'active']
        );
        if ($row && ($p = self::build($row))) return $p;
        return self::mock();
    }

    private static function build(array $row): ?LLMProvider
    {
        $key = trim((string) ($row['api_key'] ?? ''));
        $url = (string) ($row['endpoint_url'] ?? '');
        $modelId = (string) $row['model_id'];
        $name = (string) $row['provider'];

        return match ($name) {
            'Google Gemini' => ($key !== '') ? new GeminiProvider($key, $url ?: 'https://generativelanguage.googleapis.com') : null,
            'OpenAI', 'OpenRouter', 'Groq / Llama', 'Ollama Dedicated' => self::openAiCompatible($name, $key, $url, $modelId, (bool) ($row['reasoning_enabled'] ?? false)),
            'Anthropic' => ($key !== '') ? new AnthropicProvider($key, $url ?: 'https://api.anthropic.com/v1') : null,
            default => null,
        };
    }

    private static function openAiCompatible(string $name, string $key, string $url, string $modelId, bool $reasoningEnabled = false): ?LLMProvider
    {
        $defaultUrls = [
            'OpenAI' => 'https://api.openai.com/v1',
            'OpenRouter' => 'https://openrouter.ai/api/v1',
            'Groq / Llama' => 'https://api.groq.com/openai/v1',
            'Ollama Dedicated' => 'http://127.0.0.1:11434/v1',
        ];
        if ($name === 'Ollama Dedicated') {
            return new OpenAICompatibleProvider($key ?: 'ollama', $url ?: $defaultUrls[$name], 'Ollama Dedicated');
        }
        if ($key === '' && $name === 'Groq / Llama') {
            return new OpenAICompatibleProvider('groq-dev', $url ?: $defaultUrls[$name], $name);
        }
        return ($key !== '') ? new OpenAICompatibleProvider($key, $url ?: $defaultUrls[$name], $name, $name === 'OpenRouter' && $reasoningEnabled) : null;
    }

    public static function mock(): LLMProvider
    {
        return self::$cache['__mock'] ??= new MockProvider();
    }

    /** Stable, tenant-isolated provider affinity key for one conversation. */
    public static function cacheSessionId(string $tenantId, string $conversationId): string
    {
        return substr(hash('sha256', $tenantId . ':' . $conversationId), 0, 64);
    }

    /** Cost estimate in USD from a provider model row. */
    public static function costUsd(?string $modelId, int $inputTokens, int $outputTokens): float
    {
        if (!$modelId) return 0.0;
        $row = Database::fetchOne(
            'SELECT cost_per_million_input_usd, cost_per_million_output_usd FROM ai_provider_models WHERE model_id = :m',
            ['m' => $modelId]
        );
        if (!$row) return 0.0;
        return ($inputTokens / 1e6) * (float) $row['cost_per_million_input_usd']
             + ($outputTokens / 1e6) * (float) $row['cost_per_million_output_usd'];
    }
}
