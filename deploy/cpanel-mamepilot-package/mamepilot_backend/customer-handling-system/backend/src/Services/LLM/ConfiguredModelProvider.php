<?php
declare(strict_types=1);

/** Binds a shared platform profile's vendor model to the provider contract. */
final class ConfiguredModelProvider implements ConcurrentLLMProvider
{
    public function __construct(private ConcurrentLLMProvider $provider, private string $model) {}

    public function complete(array $messages, array $opts = []): array
    {
        return $this->provider->complete($messages, $this->withModel($opts));
    }

    public function embed(string $text): array
    {
        return $this->provider->embed($text);
    }

    public function name(): string
    {
        return $this->provider->name();
    }

    public function batchRequest(array $messages, array $opts = []): array
    {
        return $this->provider->batchRequest($messages, $this->withModel($opts));
    }

    public function parseBatchResponse(array $response, array $messages, array $opts = []): array
    {
        return $this->provider->parseBatchResponse($response, $messages, $this->withModel($opts));
    }

    private function withModel(array $opts): array
    {
        $opts['model'] = $this->model;
        return $opts;
    }
}
